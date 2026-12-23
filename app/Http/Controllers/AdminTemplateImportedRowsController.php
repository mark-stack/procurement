<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\RawMaterialQuote;
use App\Models\Template;
use App\Services\ProductService;
use App\Services\SpreadsheetGrid;
use Illuminate\Http\JsonResponse;

/**
 * What the importer kept from the upload a template was first used on, for an admin checking the
 * template against the sheet. Fetched when the edit form opens rather than put in the page props,
 * because a bill of materials can be hundreds of rows and most Edit clicks never look at it.
 */
class AdminTemplateImportedRowsController extends Controller
{
    public const LIMIT = 500;

    //The sheet pane is a look at the file, not a copy of it
    public const SHEET_ROWS = 300;

    public const SHEET_COLUMNS = 20;

    public function __invoke(Business $business, Template $template): JsonResponse
    {
        $file = TemplateController::sourceFileFor($template);

        if ($file === null) {
            return response()->json(['file' => null, 'sheet' => [], 'rows' => [], 'total' => 0]);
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

        return response()->json([
            'file' => $file->original_filename,
            'sheet' => $sheet,
            'sheet_total' => $grid?->rowCount() ?? 0,
            'total' => (clone $query)->count(),
            'rows' => $query->orderBy('csv_index')->orderBy('id')->limit(self::LIMIT)
                ->get(['id', 'csv_index', 'assembly_mark', 'description', 'product_category', 'material', 'grade', 'nominal_units', 'length_required', 'width_required', 'sub_qty', 'general_product_matches', 'custom_product_matches'])
                ->map(fn (RawMaterialQuote $row) => $this->parsed($row, $products))
                ->all(),
        ]);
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
        $matched = $spec !== null ? 'matched' : (count($general) > 1 ? 'several' : (count($custom) > 0 ? 'custom' : 'none'));

        $label = match ($matched) {
            'matched' => $products->getDerivedProductLabel($spec),
            'several' => count($general).' possible products, awaiting clarification',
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
            'product_category' => $spec['product_category'] ?? $row->product_category,
            'material' => $spec['material'] ?? $row->material,
            'grade' => $spec['grade'] ?? $row->grade,
            'length_required' => $row->length_required,
            'width_required' => $row->width_required,
            'sub_qty' => $row->sub_qty,
        ];
    }
}
