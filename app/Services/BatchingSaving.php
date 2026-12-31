<?php

namespace App\Services;

use App\Enums\NestingEnums;
use App\Formatters\NestingFormatter;
use App\Models\Business;
use Illuminate\Support\Collection;

/**
 * What putting several projects on one batch saved, against nesting each of them on its own.
 *
 * Two nests are compared, both with the rack ignored: every project's steel nested alone, and all of
 * them nested together. The rack is left out of both on purpose. The batch that was actually bought
 * drew on whatever offcuts were on the shelf that day, and today's shelf is something else - so
 * running either side against it would credit (or blame) the batching for stock that has nothing to
 * do with it. What is left is the one thing batching changes: one bar can now hold cuts from two jobs.
 *
 * The dollars are an approximation and are labelled as one wherever they are shown: the steel that
 * would not have to be bought, in kilograms through each section's mass per metre, at the Steel price
 * on the profile page (or the merchant's own, for a section bought from one that overrides it). It is
 * not the nest's full cost - handling, delivery and offcut value are left out, because the question
 * being answered is how much less steel this took.
 */
class BatchingSaving
{
    /**
     * @param  Collection<int, \App\Models\Piece>  $pieces  Every piece on the batch, with its project loaded
     * @return array<string, mixed>|null Null when there is nothing to compare: fewer than two projects,
     *                                   or nothing among them that is bought by the metre
     */
    public function forPieces(Collection $pieces, Business $business): ?array
    {
        $pieces = $pieces->filter(fn ($piece) => $piece->nesting_algo === NestingEnums::METERAGE->value)->values();

        $byProject = $pieces->groupBy('project_id');

        if ($byProject->count() < 2) {
            return null;
        }

        $formatter = (new NestingFormatter)->withoutOffcuts();

        $together = $this->measure($formatter, $pieces, $business);

        $separate = ['purchased' => 0.0, 'consumed' => 0.0, 'used' => 0.0, 'kg' => 0.0, 'cost' => 0.0];

        foreach ($byProject as $projectPieces) {
            foreach ($this->measure($formatter, $projectPieces->values(), $business) as $key => $value) {
                $separate[$key] += $value;
            }
        }

        if ($separate['consumed'] <= 0 || $together['consumed'] <= 0) {
            return null;
        }

        $yield = fn (array $m): float => round($m['used'] / $m['consumed'] * 100, 1);

        return [
            'projects' => $byProject->count(),
            'batched_yield' => $yield($together),
            'separate_yield' => $yield($separate),
            'yield_gain' => round($yield($together) - $yield($separate), 1),
            'steel_saved_mm' => (int) round($separate['purchased'] - $together['purchased']),
            'steel_saved_kg' => (int) round($separate['kg'] - $together['kg']),
            'cost_saved' => round($separate['cost'] - $together['cost'], 2),
            'price_per_tonne' => (float) $business->material_cost_per_tonne,
        ];
    }

    /**
     * One nest of these pieces: the millimetres it bought, consumed and used, and what the bought steel weighs and costs.
     *
     * @return array{purchased: float, consumed: float, used: float, kg: float, cost: float}
     */
    private function measure(NestingFormatter $formatter, Collection $pieces, Business $business): array
    {
        $letters = $formatter->getLetterProjectArray($pieces);

        $nested = $formatter->piecesNested($pieces, $letters, $business);

        $usage = $formatter->usageStats($nested)[NestingEnums::METERAGE->value];

        $kg = 0.0;
        $cost = 0.0;

        foreach ($nested[NestingEnums::METERAGE->value] ?? [] as $product) {
            $bought = (float) ($product->nested['totals']['newStock']['total'] ?? 0);

            if ($bought <= 0) {
                continue;
            }

            $model = new NestingCostModel(
                $business,
                isset($product->kg_per_m) ? (float) $product->kg_per_m : null,
                null,
                SupplierGroupCosts::forProduct($product->product_category ?? null, $product->material ?? null),
            );

            $kg += $model->mmToKg($bought);
            $cost += $model->mmToBareCost($bought);
        }

        return [
            'purchased' => (float) $usage['totalPurchasedMaterial'],
            'consumed' => (float) $usage['totalConsumed'],
            'used' => (float) $usage['totalUsedMaterial'],
            'kg' => $kg,
            'cost' => $cost,
        ];
    }
}
