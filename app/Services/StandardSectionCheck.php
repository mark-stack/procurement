<?php

namespace App\Services;

use App\Enums\MaterialEnums;
use App\Models\Product;
use Illuminate\Support\Facades\Validator;

/**
 * Whether a size a customer's list asks for, and the catalogue does not hold, is a real standard
 * section - and if it is, the rows that would stock it.
 *
 * This is the gate in front of letting anything into the catalogue unreviewed. It decides nothing by
 * judgment and writes nothing. Everything it relies on is either arithmetic or something the
 * catalogue already says:
 *
 *  - A size is standard only if its diameter or leg is one the catalogue already carries for that
 *    family, and its wall is one the family already carries. The catalogue was digested from supplier
 *    catalogues; a size absent from it is a combination of published dimensions that has not been
 *    entered, not a dimension nobody publishes. A 33.7 tube in a 3.3 wall, or a 17.2 round bar, is
 *    refused - that is a typo or a custom section, and the answer is a person.
 *  - Mass is DERIVED, never read from the model or the sheet. When another row of the catalogue
 *    carries the same dimensions in another material, its published mass is scaled by the density
 *    ratio, which keeps the rolled-section fillets that geometry leaves out. Otherwise it is the
 *    section's own geometry, the same formula that reproduces every mass the catalogue already holds
 *    (asserted in the test, which is the evidence for using it).
 *  - Stock lengths are the ones the catalogue already buys that material, grade and surface in. No
 *    such rows means no length is known, and a row nobody can order is refused rather than invented.
 *
 * Only CHS, ROUND and EA have a rule. Every other category answers "no standards rule", which keeps
 * the rest of the catalogue exactly as hand-authored as it was.
 *
 * @phpstan-type Result array{standard: bool, reasons: list<string>, mass: array{kg_per_m: float, source: string}|null, rows: list<array<string, mixed>>}
 */
class StandardSectionCheck
{
    /** kg per cubic metre. A material not listed has no rule: guessing a density is guessing a price. */
    private const DENSITY = [
        'PLAIN_CARBON_STEEL' => 7850.0,
        'STAINLESS_STEEL' => 8000.0,
        'ALUMINIUM' => 2700.0,
    ];

    /**
     * How far a mass may sit from referenceMass() before the review queue calls it out. An angle's
     * is wide because the reference leaves the root and toe radii out.
     */
    public const REVIEW_TOLERANCE = ['CHS' => 0.02, 'ROUND' => 0.05, 'EA' => 0.2];
    //RHS and SHS have no geometry rule (corner radii), so a mass comes from a sibling or not at all

    /**
     * What the section's own cross-section says it should weigh, for the reviewer to hold the stored
     * mass against. Approximate for an angle (no radii). Null when the row lacks the dimensions.
     */
    public function referenceMass(Product $product): ?float
    {
        $density = self::DENSITY[$product->material] ?? null;
        $wall = (float) $product->wall;

        if ($density === null || ($product->product_category !== 'ROUND' && $wall <= 0)) {
            return null;
        }

        return match ($product->product_category) {
            'CHS' => (float) $product->precise_width > $wall
                ? round($this->geometry('CHS', $product->getAttributes(), $density), 3)
                : null,
            'ROUND' => (float) $product->nominal_width > 0
                ? round($this->geometry('ROUND', $product->getAttributes(), $density), 3)
                : null,
            'EA' => (float) $product->nominal_width > 0 && (float) $product->nominal_height > 0
                ? round(((float) $product->nominal_width + (float) $product->nominal_height - $wall) * $wall * $density / 1e6, 3)
                : null,
            default => null,
        };
    }

    /** Categories with a rule. */
    private const CATEGORIES = ['CHS', 'ROUND', 'EA', 'RHS', 'SHS'];

    /**
     * How far the geometry mass may sit from the mass the catalogue already holds, by category, as
     * asserted by the test over the whole catalogue. Round bar runs about 2.5% heavy in the supplier
     * guide it was taken from, which is why that bound is wider than a tube's.
     *
     * There is no entry for EA because there is no geometry rule for it: a rolled angle has root and
     * toe radii that geometry leaves out, and the catalogue's own angles sit anywhere from 3% to 20%
     * from the cross-section. An angle is derived from a sibling or not at all.
     */
    public const GEOMETRY_TOLERANCE = ['CHS' => 0.02, 'ROUND' => 0.05];

    /** @var array<string, \Illuminate\Support\Collection<int, Product>> */
    private array $family = [];

    /**
     * @param  array<string, mixed>  $spec  product_category, material, grade, surface, wall and the
     *                                      dimensions the category identifies a size by
     * @return Result
     */
    public function check(array $spec): array
    {
        $category = (string) ($spec['product_category'] ?? '');

        if (! in_array($category, self::CATEGORIES, true)) {
            return $this->refused(["There is no standards rule for {$category}, so it is not proposed."]);
        }

        $material = (string) ($spec['material'] ?? '');

        if (! isset(self::DENSITY[$material])) {
            return $this->refused(["No density is known for {$material}, so a mass cannot be derived."]);
        }

        $dimensions = match ($category) {
            'CHS' => $this->chs($spec),
            'ROUND' => $this->round($spec),
            'EA' => $this->angle($spec),
            'RHS', 'SHS' => $this->box($spec, $category),
        };

        if ($dimensions['reasons'] !== []) {
            return $this->refused($dimensions['reasons']);
        }

        $mass = $this->mass($category, $dimensions['attributes'], $material);

        if ($mass === null) {
            return $this->refused(['No published mass is held for this section in any material, and geometry is not accurate enough for a rolled angle. A person has to supply it.']);
        }

        $lengths = $this->stockLengths($category, [...$spec, ...$dimensions['attributes']]);

        if ($lengths === []) {
            return $this->refused([sprintf(
                'The catalogue buys no %s %s in %s, so there is no stock length to offer. A person has to say where it is bought.',
                $category,
                $spec['grade'] ?? '',
                $material,
            )], $mass);
        }

        $rows = [];

        foreach ($lengths as $length) {
            $row = [
                'product_category' => $category,
                'material' => $material,
                'grade' => (string) ($spec['grade'] ?? ''),
                'surface' => (string) ($spec['surface'] ?? ''),
                'nominal_length' => (string) $length,
                'kg_per_m' => $mass['kg_per_m'],
                'certificates' => null,
                'deprecated' => false,
                ...$dimensions['attributes'],
            ];
            $row['description'] = $this->describe($row);
            $rows[] = $this->complete($row);
        }

        $reasons = [];

        foreach ($rows as $row) {
            $validator = Validator::make($row, ProductRules::rules(false));

            if ($validator->fails()) {
                $reasons[] = $row['description'].': '.implode(' ', $validator->errors()->all());
            }

            if ($this->alreadyStocked($row)) {
                $reasons[] = $row['description'].' is already in the catalogue.';
            }
        }

        if ($reasons !== []) {
            return $this->refused($reasons, $mass);
        }

        return ['standard' => true, 'reasons' => [], 'mass' => $mass, 'rows' => $rows];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{attributes: array<string, mixed>, reasons: list<string>}
     */
    private function chs(array $spec): array
    {
        $od = $this->number($spec['precise_width'] ?? null);
        $wall = $this->number($spec['wall'] ?? null);

        if ($od === null || $wall === null) {
            return $this->incomplete('A round hollow section needs an outside diameter and a wall.');
        }

        $known = $this->family('CHS')->first(fn (Product $p) => $this->same($p->precise_width, $od));

        if (! $known) {
            return $this->incomplete("Ø{$od} is not an outside diameter the catalogue carries for round hollow section.");
        }

        $reasons = [];
        $nb = (string) $known->nominal_width;

        if (filled($spec['nominal_width'] ?? null) && ! $this->same($spec['nominal_width'], $nb)) {
            $reasons[] = "Ø{$od} is {$nb}nb in the catalogue, not {$spec['nominal_width']}.";
        }

        array_push($reasons, ...$this->wallReasons('CHS', $wall, $od, 'precise_width'));

        return [
            'attributes' => ['nominal_width' => $nb, 'precise_width' => $this->plain($od), 'wall' => $wall],
            'reasons' => $reasons,
        ];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{attributes: array<string, mixed>, reasons: list<string>}
     */
    private function round(array $spec): array
    {
        $d = $this->number($spec['nominal_width'] ?? null);

        if ($d === null) {
            return $this->incomplete('A round bar needs a diameter.');
        }

        if (! $this->family('ROUND')->contains(fn (Product $p) => $this->same($p->nominal_width, $d))) {
            return $this->incomplete("{$d}mm is not a bar diameter the catalogue carries.");
        }

        return ['attributes' => ['nominal_width' => $this->plain($d), 'wall' => null], 'reasons' => []];
    }

    /**
     * @param  array<string, mixed>  $spec
     * @return array{attributes: array<string, mixed>, reasons: list<string>}
     */
    private function angle(array $spec): array
    {
        $leg = $this->number($spec['nominal_width'] ?? null);
        $other = $this->number($spec['nominal_height'] ?? null);
        $wall = $this->number($spec['wall'] ?? null);

        if ($leg === null || $wall === null) {
            return $this->incomplete('An angle needs a leg and a thickness.');
        }

        if ($other !== null && $other !== $leg) {
            return $this->incomplete('The catalogue only carries equal angles, and the legs differ.');
        }

        if (! $this->family('EA')->contains(fn (Product $p) => $this->same($p->nominal_width, $leg))) {
            return $this->incomplete("{$leg}mm is not an angle leg the catalogue carries.");
        }

        return [
            'attributes' => [
                'nominal_width' => $this->plain($leg),
                'nominal_height' => $this->plain($leg),
                'wall' => $wall,
            ],
            'reasons' => $this->wallReasons('EA', $wall, $leg, 'nominal_width'),
        ];
    }

    /**
     * A rectangular or square hollow section: both dimensions and the wall must be ones the family
     * already carries, the wall inside the family's proportions. The catalogue stores the short side as
     * the width and the long side as the height, so a list that writes 150x100 and one that writes
     * 100x150 ask for the same section.
     *
     * @param  array<string, mixed>  $spec
     * @return array{attributes: array<string, mixed>, reasons: list<string>}
     */
    private function box(array $spec, string $category): array
    {
        $a = $this->number($spec['nominal_width'] ?? null);
        $b = $this->number($spec['nominal_height'] ?? null) ?? ($category === 'SHS' ? $a : null);
        $wall = $this->number($spec['wall'] ?? null);

        if ($a === null || $b === null || $wall === null) {
            return $this->incomplete("A {$category} needs two dimensions and a wall.");
        }

        if ($category === 'SHS' && $a !== $b) {
            return $this->incomplete('A square hollow section has equal sides, and these differ.');
        }

        [$width, $height] = [min($a, $b), max($a, $b)];

        $family = $this->family($category);

        foreach ([['width', 'nominal_width', $width], ['height', 'nominal_height', $height]] as [$label, $column, $value]) {
            if (! $family->contains(fn (Product $p) => $this->same($p->{$column}, $value))) {
                return $this->incomplete("{$value}mm is not a {$label} the catalogue carries for {$category}.");
            }
        }

        return [
            'attributes' => [
                'nominal_width' => $this->plain($width),
                'nominal_height' => $this->plain($height),
                'wall' => $wall,
            ],
            'reasons' => $this->wallReasons($category, $wall, $width, 'nominal_width'),
        ];
    }

    /**
     * A wall has to be one the family already carries, and sit inside the envelope the family spans.
     *
     * The envelope is the thinnest and thickest wall relative to the size that the catalogue holds:
     * it is what stops a known wall on an unknown proportion, a 12.7 wall on a 26.9 tube, being
     * taken for standard.
     *
     * @return list<string>
     */
    private function wallReasons(string $category, float $wall, float $size, string $sizeColumn): array
    {
        $family = $this->family($category)->filter(fn (Product $p) => $p->wall !== null && $this->number($p->{$sizeColumn}) > 0);

        if (! $family->contains(fn (Product $p) => $this->same($p->wall, $wall))) {
            return ["A {$wall}mm wall is not one the catalogue carries for {$category}."];
        }

        $ratios = $family->map(fn (Product $p) => (float) $p->wall / $this->number($p->{$sizeColumn}));
        $ratio = $wall / $size;

        //A tenth either side: the thinnest and thickest the catalogue holds are where the sizes it
        //happens to stock end, not where the standard does (a 3.2 wall on a 26.9 tube misses by 0.3%)
        if ($ratio < $ratios->min() * 0.9 || $ratio > $ratios->max() * 1.1) {
            return [sprintf(
                'A %smm wall on a %smm size is outside the proportions the catalogue carries for %s.',
                $wall,
                $size,
                $category,
            )];
        }

        return [];
    }

    /**
     * Mass per metre, and where it came from.
     *
     * @param  array<string, mixed>  $attributes
     * @return array{kg_per_m: float, source: string}|null
     */
    private function mass(string $category, array $attributes, string $material): ?array
    {
        $density = self::DENSITY[$material];

        $sibling = $this->family($category)->first(function (Product $p) use ($attributes) {
            return $p->kg_per_m !== null
                && isset(self::DENSITY[$p->material])
                && $this->same($p->nominal_width, $attributes['nominal_width'] ?? null)
                && $this->same($p->precise_width, $attributes['precise_width'] ?? null)
                && $this->same($p->nominal_height, $attributes['nominal_height'] ?? null)
                && $this->same($p->wall, $attributes['wall'] ?? null);
        });

        if ($sibling) {
            $derived = round((float) $sibling->kg_per_m * $density / self::DENSITY[$sibling->material], 3);

            /*
             * A sibling is only as good as the row it was copied from. Where geometry can check it
             * and the two disagree by more than the catalogue's own rows do, the sibling is the
             * suspect, so the size is left for a person rather than stocked at a mass that is
             * already known to be off.
             */
            if (isset(self::GEOMETRY_TOLERANCE[$category])) {
                $geometry = $this->geometry($category, $attributes, $density);

                if ($geometry > 0 && abs($derived - $geometry) / $geometry > self::GEOMETRY_TOLERANCE[$category]) {
                    return null;
                }
            }

            return [
                'kg_per_m' => round((float) $sibling->kg_per_m * $density / self::DENSITY[$sibling->material], 3),
                'source' => 'sibling',
            ];
        }

        if (! isset(self::GEOMETRY_TOLERANCE[$category])) {
            return null;
        }

        return ['kg_per_m' => round($this->geometry($category, $attributes, $density), 3), 'source' => 'geometry'];
    }

    /**
     * kg per metre from the cross-section alone. Public so the test can hold it against every mass
     * the catalogue already carries.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function geometry(string $category, array $attributes, float $density): float
    {
        $wall = (float) ($attributes['wall'] ?? 0);

        return match ($category) {
            //pi * t * (OD - t): the AS/NZS 1163 definition, taken across the true outside diameter
            'CHS' => M_PI * $wall * ((float) $attributes['precise_width'] - $wall) * $density / 1e6,
            'ROUND' => M_PI * ((float) $attributes['nominal_width']) ** 2 / 4 * $density / 1e6,
            default => throw new \InvalidArgumentException("No geometry rule for {$category}."),
        };
    }

    /**
     * The lengths this material, grade and surface is bought in.
     *
     * @param  array<string, mixed>  $spec
     * @return list<int>
     */
    private function stockLengths(string $category, array $spec): array
    {
        $lengths = fn ($rows) => $rows->map(fn (Product $p) => (int) $p->nominal_length)
            ->filter()->unique()->sort()->values()->all();

        $exact = $lengths($this->family($category)
            ->filter(fn (Product $p) => $p->material === ($spec['material'] ?? null)
                && $p->grade === ($spec['grade'] ?? null)
                && $p->surface === ($spec['surface'] ?? null)));

        if ($exact !== []) {
            return $exact;
        }

        /*
         * A grade or finish the catalogue does not yet buy this family in. CAD lists name grades the
         * way a detailer's template does (a hollow section tagged 300PLUS, say), so the section is
         * real and only the grade is new. Offered in the lengths the SAME size is already bought in,
         * in the same material - which still refuses a material the catalogue holds nothing of - and
         * the row stays unreviewed for an admin to confirm the grade and where it is bought.
         */
        return $lengths($this->family($category)
            ->filter(fn (Product $p) => $p->material === ($spec['material'] ?? null)
                && $this->same($p->nominal_width, $spec['nominal_width'] ?? $p->nominal_width)
                && $this->same($p->precise_width, $spec['precise_width'] ?? $p->precise_width)
                && $this->same($p->nominal_height, $spec['nominal_height'] ?? $p->nominal_height)
                && $this->same($p->wall, $spec['wall'] ?? null)));
    }

    /**
     * Every column the form and the importer write, because the rules ask for each to be present.
     * A blank is '' in a measurement or pack size, as it has been since the first import, and null
     * where the column is a note nobody has written.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function complete(array $row): array
    {
        foreach (ProductRules::EDITABLE as $column) {
            if (! array_key_exists($column, $row)) {
                $row[$column] = in_array($column, ['baseline_supplier', 'accepted_reason'], true) ? null : '';
            }
        }

        return $row;
    }

    /** @param  array<string, mixed>  $row */
    private function alreadyStocked(array $row): bool
    {
        //Retired rows count: a size an admin retired must not be proposed again by the next upload that asks for it
        return $this->family($row['product_category'], includeRetired: true)->contains(fn (Product $p) => $p->material === $row['material']
            && $p->grade === $row['grade']
            && $p->surface === $row['surface']
            && $this->same($p->nominal_length, $row['nominal_length'])
            && $this->same($p->nominal_width, $row['nominal_width'])
            && $this->same($p->nominal_height, $row['nominal_height'] ?? null)
            && $this->same($p->precise_width, $row['precise_width'] ?? null)
            && $this->same($p->wall, $row['wall'] ?? null));
    }

    /** @param  array<string, mixed>  $row */
    private function describe(array $row): string
    {
        $metres = $this->plain((int) $row['nominal_length'] / 1000);
        $material = MaterialEnums::from($row['material']);
        $suffix = $material->isSteel() ? '' : ' '.$material->label();

        return match ((string) $row['product_category']) {
            'CHS' => "CHS {$row['nominal_width']}nb (Ø{$row['precise_width']}x{$this->tube($row['wall'])}) {$metres}m",
            'EA' => "{$row['nominal_width']}x{$row['nominal_width']}x{$this->plain($row['wall'])} EA {$metres}m",
            'RHS', 'SHS' => "{$row['nominal_height']}x{$row['nominal_width']}x{$this->tube($row['wall'])} {$row['product_category']}",
            default => "{$row['nominal_width']}mm ROUND",
        }.$suffix;
    }

    /**
     * Every product of a category that is in service, whichever business it belongs to or none.
     *
     * @return \Illuminate\Support\Collection<int, Product>
     */
    private function family(string $category, bool $includeRetired = false)
    {
        return $this->family[$category.($includeRetired ? '+retired' : '')] ??= Product::query()
            ->platformCreated()
            ->when(! $includeRetired, fn ($query) => $query->active())
            ->where('product_category', $category)
            ->get();
    }

    private function number(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    private function same(mixed $a, mixed $b): bool
    {
        $x = $this->number($a);
        $y = $this->number($b);

        return $x === null || $y === null ? $x === $y : abs($x - $y) < 1e-6;
    }

    /** The catalogue writes a tube wall to one decimal place: 4.0, not 4. */
    private function tube(float|int $wall): string
    {
        return str_contains($plain = $this->plain($wall), '.') ? $plain : $plain.'.0';
    }

    /** 33.70 and 33.7 are one number, and 6.0 reads as 6 in a description. */
    private function plain(float|int|null $value): string
    {
        return $value === null ? '' : rtrim(rtrim(number_format((float) $value, 3, '.', ''), '0'), '.');
    }

    /** @return array{attributes: array<string, mixed>, reasons: list<string>} */
    private function incomplete(string $reason): array
    {
        return ['attributes' => [], 'reasons' => [$reason]];
    }

    /**
     * @param  list<string>  $reasons
     * @param  array{kg_per_m: float, source: string}|null  $mass
     * @return Result
     */
    private function refused(array $reasons, ?array $mass = null): array
    {
        return ['standard' => false, 'reasons' => $reasons, 'mass' => $mass, 'rows' => []];
    }
}
