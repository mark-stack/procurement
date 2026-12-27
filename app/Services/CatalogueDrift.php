<?php

namespace App\Services;

use Database\Seeders\Data\MasterMaterials;

/**
 * How far this database's catalogue is from the committed one, and the one repair that is safe to
 * make without anybody looking: adding products the file has and the database lacks.
 *
 * A fix to the catalogue lands in MasterMaterials.php, but everything that reads products reads the
 * DATABASE. Production is brought into line by `catalogue:sync --apply` in the deploy script; any
 * other database (a laptop, a staging copy) was not, and a template re-run there judged the old
 * catalogue and reported a fix as failed.
 *
 * Additions are the only thing applied here. An update overwrites a value somebody corrected in the
 * admin screen, and a removal deletes or deprecates - those are decisions for `catalogue:sync`,
 * whose plan is read before it is trusted.
 */
class CatalogueDrift
{
    /**
     * The sync plan, exactly as catalogue:sync builds it (replace mode, so absence counts).
     *
     * @return array<string, mixed>
     */
    public function plan(MaterialsJsonImport $import = new MaterialsJsonImport): array
    {
        return $import->plan([
            'mode' => 'replace',
            'products' => array_map(fn (array $row): array => [
                ...array_fill_keys(ProductRules::EDITABLE, null),
                'deprecated' => false,
                ...$row,
            ], MasterMaterials::rows()),
        ], deleteUnused: true, preserveDecisions: true);
    }

    /**
     * Adds what is missing. Returns the labels added, or throws when the drift is more than additions
     * (or the file is invalid) so the caller can say to run catalogue:sync instead of guessing.
     *
     * @return array<int, string>
     */
    public function addMissing(): array
    {
        $import = new MaterialsJsonImport;
        $plan = $this->plan($import);
        $counts = $plan['counts'];

        if ($plan['errors'] !== []) {
            throw new \RuntimeException('The committed catalogue has invalid rows, so it was not synced. Run catalogue:sync to see them.');
        }

        $other = $counts['update'] + $counts['deprecate'] + $counts['delete'];

        if ($other > 0) {
            throw new \RuntimeException(sprintf(
                'The catalogue in this database differs from the committed one by more than missing products (%d to update, %d to deprecate, %d to delete). Read the plan with `php artisan catalogue:sync`, then apply it with --apply.',
                $counts['update'],
                $counts['deprecate'],
                $counts['delete'],
            ));
        }

        if ($counts['create'] === 0) {
            return [];
        }

        $import->apply($plan);

        return array_column($plan['create'], 'label');
    }
}
