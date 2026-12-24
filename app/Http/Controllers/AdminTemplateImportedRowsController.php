<?php

namespace App\Http\Controllers;

use App\Enums\NestingEnums;
use App\Formatters\NestingFormatter;
use App\Models\Business;
use App\Models\RawMaterialQuote;
use App\Models\Template;
use App\Models\TemplateReviewRound;
use App\Models\TemplateRowReview;
use App\Services\CellReference;
use App\Services\DataClassificationService;
use App\Services\ProductService;
use App\Services\SpreadsheetGrid;
use App\Services\TemplateReread;
use Illuminate\Http\JsonResponse;

/**
 * What the importer kept from the upload a template was first used on, for an admin checking the
 * template against the sheet. Fetched when the edit form opens rather than put in the page props,
 * because a bill of materials can be hundreds of rows and most Edit clicks never look at it.
 */
class AdminTemplateImportedRowsController extends Controller
{
    //The skip reason for a recognised row whose supplier group no plan covers; the auto review keys on it
    public const OUTSIDE_PLAN = 'Recognised, but outside this business\'s plan';

    public const LIMIT = 500;

    //The sheet pane is a look at the file, not a copy of it
    public const SHEET_ROWS = 300;

    public const SHEET_COLUMNS = 20;

    public function __invoke(Business $business, Template $template): JsonResponse
    {
        return response()->json($this->view($business, $template));
    }

    /**
     * What the review panel shows: the sample as read now once a round exists, else as first stored.
     * Anything that judges "is the review complete" must use this, not payload(), or it counts a
     * different sheet from the one the reviewer was looking at.
     *
     * @return array<string, mixed>
     */
    public function view(Business $business, Template $template): array
    {
        return $this->current($business, $template) ?? $this->payload($business, $template);
    }

    /**
     * The sample as the importer reads it NOW, once a re-run has been done.
     *
     * Until then the panel shows what was stored when the file was first imported, which is what the
     * reviewer judged. After a re-run that stored import is out of date by definition - it is the
     * very thing the fix changed - and showing it beside the new verdicts is how fifty rows looked
     * still wrong after the round said four were. Read on a scratch project that is rolled back, the
     * same way the re-run reads it.
     *
     * @return array<string, mixed>|null  null when there is no round yet, or no sample to re-read
     */
    private function current(Business $business, Template $template): ?array
    {
        if (! TemplateReviewRound::where('template_id', $template->id)->exists()) {
            return null;
        }

        $sample = TemplateController::sourceFileFor($template);

        if ($sample === null) {
            return null;
        }

        try {
            return app(TemplateReread::class)->dryRun($sample, fn ($scratch) => $this->payload($business, $template, $scratch));
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(Business $business, Template $template, ?\App\Models\MaterialListFile $sample = null): array
    {
        //A re-run reads a scratch copy of the sample, so it is passed in rather than looked up
        $file = $sample ?? TemplateController::sourceFileFor($template);

        if ($file === null) {
            return ['file' => null, 'sheet' => [], 'rows' => [], 'total' => 0, 'progress' => ['done' => 0, 'total' => 0]];
        }

        $query = RawMaterialQuote::query()->where('material_list_file_id', $file->id);

        $products = new ProductService;

        $grid = SpreadsheetGrid::fromPath($file->disk()->path($file->path));

        //Row numbers count from one, as the template form's cell references do
        $sheet = collect($grid?->rows() ?? [])
            ->take(self::SHEET_ROWS)
            ->map(fn ($row, $index) => [
                'n' => $index + 1,
                'cells' => collect(array_values((array) $row))->take(self::SHEET_COLUMNS)
                    ->map(fn ($cell) => is_scalar($cell) ? (string) $cell : '')->all(),
            ])->values()->all();

        $rows = $query->orderBy('csv_index')->orderBy('id')->limit(self::LIMIT)
            ->get(['id', 'csv_index', 'assembly_mark', 'description', 'product_category', 'material', 'grade', 'nominal_units', 'length_required', 'width_required', 'sub_qty', 'general_product_matches', 'custom_product_matches'])
            ->map(fn (RawMaterialQuote $row) => $this->parsed($row, $products))
            ->all();

        //csv_index counts from zero, so the sheet row an imported row came from is one more
        $byRow = [];
        foreach ($rows as $row) {
            $byRow[(int) $row['csv_index'] + 1][] = $row;
        }

        $allReviews = TemplateRowReview::where('template_id', $template->id)->get();
        $reviews = $allReviews->where('column_index', -1)->keyBy('sheet_row');
        //A skipped row is checked twice: -2 is "should skip", -3 is "product match"
        $skipReviews = $allReviews->where('column_index', -2)->keyBy('sheet_row');
        $matchReviews = $allReviews->where('column_index', -3)->keyBy('sheet_row');

        //Rows from the first data row until the table's first blank row that imported nothing were meant to be data
        $first = $template->firstDataRow();
        $inTable = $first !== null;

        $sheet = array_map(function (array $line) use ($byRow, $reviews, $skipReviews, $matchReviews, $first, &$inTable, $template, $business, $file, $products) {
            $line['parsed'] = $byRow[$line['n']] ?? [];

            $blank = ! array_filter($line['cells'], fn ($c) => trim($c) !== '');
            if ($first !== null && $line['n'] >= $first && $blank && ! $line['parsed']) {
                $inTable = false;
            }
            //A sum row is not a data row the importer failed to read: nothing is expected of it, so it has nothing to review
            $line['skipped'] = $first !== null && $line['n'] >= $first && $inTable && ! $line['parsed'] && ! $blank && ! $this->isSummaryRow($line['cells']);
            if ($line['skipped']) {
                $line['parsed'] = [$this->classifySkipped($line['cells'], $template, $business, $file->user, $products)];
            }
            $line['verdict'] = $reviews->get($line['n'])?->verdict;
            $line['comment'] = $reviews->get($line['n'])?->comment;
            //Which of its verdicts the auto review gave, so a second run can redo those and only those
            $line['ai_row'] = (bool) $reviews->get($line['n'])?->by_ai;
            $line['ai_skip'] = (bool) $skipReviews->get($line['n'])?->by_ai;
            $line['ai_match'] = (bool) $matchReviews->get($line['n'])?->by_ai;
            $line['ai'] = (bool) ($reviews->get($line['n'])?->by_ai || $skipReviews->get($line['n'])?->by_ai || $matchReviews->get($line['n'])?->by_ai);

            if ($line['skipped']) {
                $line['skip_verdict'] = $skipReviews->get($line['n'])?->verdict;
                $line['match_verdict'] = $matchReviews->get($line['n'])?->verdict;
                $line['skip_comment'] = $skipReviews->get($line['n'])?->comment;
                $line['match_comment'] = $matchReviews->get($line['n'])?->comment;
                $line['verdict'] = in_array(TemplateRowReview::INCORRECT, [$line['skip_verdict'], $line['match_verdict']], true)
                    ? TemplateRowReview::INCORRECT
                    : ($line['skip_verdict'] && $line['match_verdict'] ? TemplateRowReview::CORRECT : null);
            }

            return $line;
        }, $sheet);

        //The heading row is the first one holding every label the template looks for
        $labels = array_map('mb_strtolower', $template->expected_heading_labels ?? []);
        $heading = null;
        foreach ($sheet as $line) {
            $cells = array_map(fn ($c) => mb_strtolower(trim($c)), $line['cells']);
            if ($labels && ! array_diff($labels, $cells)) {
                $heading = $line['n'];
                break;
            }
        }

        //Everything there is to give a verdict on: each imported row, each skipped row, each labelled heading column
        $columns = $heading ? $this->columns($sheet[$heading - 1]['cells'], $template, $allReviews->where('sheet_row', $heading)->keyBy('column_index')) : [];
        $rowUnits = array_filter($sheet, fn ($l) => $l['parsed'] !== []);
        $progress = [
            'done' => array_sum(array_map(fn ($l) => $l['skipped']
                ? (int) ($l['skip_verdict'] !== null) + (int) ($l['match_verdict'] !== null)
                : (int) ($l['verdict'] !== null), $rowUnits)) + count(array_filter($columns, fn ($c) => $c['verdict'] !== null)),
            //Reviewed is not the same as right: this is how many of the verdicts given are a pass
            //Of what is on screen only: a verdict left on a row that has since changed shape (a skipped row now imported) is not a unit any more
            'incorrect' => count(array_filter($rowUnits, fn ($l) => $l['verdict'] === TemplateRowReview::INCORRECT))
                + count(array_filter($columns, fn ($c) => $c['verdict'] === TemplateRowReview::INCORRECT)),
            //A skipped row has two checks
            'total' => array_sum(array_map(fn ($l) => $l['skipped'] ? 2 : 1, $rowUnits)) + count($columns),
        ];

        return [
            'file' => $file->original_filename,
            'progress' => $progress,
            'heading_row' => $heading,
            'columns' => $columns,
            'incorrect' => $reviews->where('verdict', TemplateRowReview::INCORRECT)->sortKeys()
                ->map(fn ($r) => ['sheet_row' => $r->sheet_row, 'description' => $r->description, 'matched_label' => $r->matched_label])
                ->values()->all(),
            'sheet' => $sheet,
            'sheet_total' => $grid?->rowCount() ?? 0,
            'total' => (clone $query)->count(),
            'rows' => $rows,
        ];
    }

    /**
     * Each labelled column of the heading row, and what the template reads it as. The template
     * measures its columns from the heading run, so they are placed from where the first expected
     * label actually sits in this file.
     *
     * @param  list<string>  $cells
     * @return list<array<string, mixed>>
     */
    private function columns(array $cells, Template $template, $reviews): array
    {
        $names = [
            'first_description_cell' => 'Description', 'first_material_cell' => 'Material', 'first_grade_cell' => 'Grade',
            'first_surface_cell' => 'Surface', 'first_length_required_cell' => 'Length', 'first_width_required_cell' => 'Width',
            'first_sub_qty_cell' => 'Quantity',
        ];

        $labels = array_map('mb_strtolower', $template->expected_heading_labels ?? []);
        $lower = array_map(fn ($c) => mb_strtolower(trim($c)), $cells);
        $start = null;
        foreach ($labels as $label) {
            $at = array_search($label, $lower, true);
            if ($at !== false) {
                $start = $start === null ? $at : min($start, $at);
            }
        }

        $anchor = $template->headingCell()?->columnIndex;
        $usedFor = [];
        foreach ($names as $field => $name) {
            $ref = CellReference::tryFrom($template->{$field});
            if ($ref && $anchor !== null && $start !== null) {
                $usedFor[$start + ($ref->columnIndex - $anchor)][] = $name;
            }
        }

        $out = [];
        foreach ($cells as $i => $cell) {
            if (trim($cell) === '') {
                continue;
            }
            $out[] = ['index' => $i, 'label' => trim($cell), 'used_for' => $usedFor[$i] ?? [], 'verdict' => $reviews->get($i)?->verdict, 'comment' => $reviews->get($i)?->comment, 'ai' => (bool) $reviews->get($i)?->by_ai];
        }

        return $out;
    }

    /**
     * "Total for 18 assemblies:", "Subtotal", "Sum", "Grand total": a line that adds up the rows around
     * it. A band of a bill of materials is often closed with one, and it is never an item to buy.
     *
     * @param  list<string>  $cells
     */
    private function isSummaryRow(array $cells): bool
    {
        $text = trim(implode(' ', array_filter($cells, fn ($c) => trim($c) !== '')));

        return preg_match('/^\W*(?:grand\s+|sub\s*-?\s*)?(?:totals?|sum)\b/i', $text) === 1;
    }

    /**
     * A section or bar sold by the metre: it has a length and no width worth showing.
     *
     * @var array<string, bool>
     */
    private array $linearMemo = [];

    private function isLinear(?string $category): bool
    {
        if ($category === null) {
            return false;
        }

        return $this->linearMemo[$category] ??= in_array(
            NestingEnums::METERAGE->value,
            (new NestingFormatter)->getNestingLabelsFromProductCategory($category),
            true,
        );
    }

    /**
     * The products a row could be, when it is more than one. Capped: a bare "PLATE" can match hundreds.
     *
     * @param  array<int, array<string, mixed>>  $matches
     * @return list<string>
     */
    private function candidates(array $matches, ProductService $products): array
    {
        if (count($matches) < 2) {
            return [];
        }

        $labels = array_map(fn ($m) => $products->getDerivedProductLabel($m), array_slice($matches, 0, 25));

        if (count($matches) > 25) {
            $labels[] = '…and '.(count($matches) - 25).' more';
        }

        return $labels;
    }

    /**
     * What a skipped row would have been, read from its description the way the importer reads it,
     * and why it went no further. The template's material, grade and surface cells are read as the
     * import reads them: matching on the description alone offered the galvanised GR250 twin for a
     * row whose Grade cell said C350, which the import refuses.
     *
     * @param  list<string>  $cells
     * @return array<string, mixed>
     */
    private function classifySkipped(array $cells, Template $template, Business $business, $user, ProductService $products): array
    {
        $column = CellReference::tryFrom($template->first_description_cell)?->columnIndex;
        $description = trim($column !== null ? ($cells[$column] ?? '') : '');
        $description = $description !== '' ? $description : trim(implode(' ', array_filter($cells, fn ($c) => trim($c) !== '')));

        $base = ['id' => 'skipped', 'csv_index' => null, 'assembly_mark' => null, 'description' => $description,
            'matched' => 'none', 'matched_label' => null, 'product_category' => null, 'material' => null, 'grade' => null,
            'length_required' => null, 'width_required' => null, 'sub_qty' => null, 'skip_reason' => null];

        $classifier = new DataClassificationService;
        $config = $classifier->findProductConfigFromText($description);

        if (! $config) {
            return [...$base, 'skip_reason' => 'Not recognised as a material, so nothing was imported'];
        }

        $declared = [];
        foreach (['material' => $template->first_material_cell, 'grade' => $template->first_grade_cell, 'surface' => $template->first_surface_cell] as $key => $reference) {
            $index = $reference !== null ? CellReference::tryFrom($reference)?->columnIndex : null;
            $text = $index !== null ? trim($cells[$index] ?? '') : '';
            $declared[$key] = $text !== '' ? $text : null;
        }

        $match = $classifier->findGeneralProductMatchesFromText($description, $user, $declared)['results'] ?? [];
        $spec = count($match) === 1 ? $match[0] : null;
        $base = [...$base,
            'matched' => $spec ? 'matched' : (count($match) > 1 ? 'several' : 'none'),
            'matched_label' => $spec ? $products->getDerivedProductLabel($spec) : (count($match) > 1 ? count($match).' possible products' : null),
            'candidates' => $this->candidates($match, $products),
            'linear' => $this->isLinear($config['productCategory'] ?? null),
            'product_category' => $config['productCategory'] ?? null,
            'material' => $spec['material'] ?? null,
            'grade' => $spec['grade'] ?? null,
        ];

        $group = $config['supplierGroup']->value;

        $reason = match (true) {
            ! $business->supplierGroupIsCurrentPlan($group) => self::OUTSIDE_PLAN,
            count($match) === 0 && array_filter($declared) !== [] => 'Recognised, but no catalogue product matches the '.implode(', ', array_keys(array_filter($declared))).' the sheet names ('.implode(', ', array_filter($declared)).')',
            count($match) === 0 => 'Recognised, but no catalogue product matches',
            default => 'Recognised and matched, but skipped (plan, quantity or length)',
        };

        return [...$base, 'skip_reason' => $reason];
    }

    /**
     * A row as the importer understood it: the catalogue product it matched, not the words the sheet
     * used for it. The template's own Material and Grade cells are usually blank, so those come from
     * the match, which is what the rest of the app goes on to nest and price.
     *
     * @return array<string, mixed>
     */
    private function parsed(RawMaterialQuote $row, ProductService $products): array
    {
        $general = $products->decodeProductMatches($row->general_product_matches)['results'] ?? [];
        $custom = $products->decodeProductMatches($row->custom_product_matches);

        $spec = count($general) === 1 ? $general[0] : null;
        //Counted once, so the branches below read a number rather than re-asking PHPStan what an array's size can be
        $generalCount = count($general);
        $matched = match (true) {
            $spec !== null => 'matched',
            $generalCount > 1 => 'several',
            count($custom) > 0 => 'custom',
            default => 'none',
        };

        $label = match ($matched) {
            'matched' => $products->getDerivedProductLabel($spec),
            'several' => $generalCount.' possible products, awaiting clarification',
            'custom' => 'Not in the catalogue: '.$products->getDerivedProductLabel(reset($custom)),
            default => null,
        };

        return [
            'id' => $row->id,
            'csv_index' => $row->csv_index,
            'assembly_mark' => $row->assembly_mark,
            'description' => $row->description,
            'matched' => $matched,
            'matched_label' => $label,
            'candidates' => $this->candidates($general, $products),
            'linear' => $this->isLinear($spec['product_category'] ?? $row->product_category),
            'product_category' => $spec['product_category'] ?? $row->product_category,
            'material' => $spec['material'] ?? $row->material,
            'grade' => $spec['grade'] ?? $row->grade,
            'length_required' => $row->length_required,
            'width_required' => $row->width_required,
            'sub_qty' => $row->sub_qty,
        ];
    }
}
