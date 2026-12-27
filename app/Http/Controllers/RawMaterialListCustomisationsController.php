<?php

namespace App\Http\Controllers;

use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\SurfaceEnums;
use App\Models\Business;
use App\Models\Product;
use App\Models\RawMaterialQuote;
use App\Services\CsvService;
use App\Services\DataClassificationService;
use App\Services\PieceService;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

class RawMaterialListCustomisationsController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        /**
         * Single purpose: save the non-price book product as user-custom product
         */
        $request->validate([
            'deletedIds' => ['present', 'array'],
            'deletedIds.*' => ['integer'],
        ]);

        $business = $this->businessOf($request);
        $deletedIds = $request->input('deletedIds');

        //The business's own setting, as the clarification form and the match options already honour it
        abort_unless($business->allow_custom_products, 403, 'Custom products are not enabled for this business.');

        /*
         * The material rows are the owner's; the price book the custom products land in is the
         * whole business's. Only the first of those is narrowed here - see
         * RawMaterialQuote::scopeOwnedByUser.
         */
        $user = $request->user();

        $productService = new ProductService;
        $csvService = new CsvService;
        $dataClassificationService = new DataClassificationService;
        $pieceService = new PieceService;

        $rows = $request->all();

        $validation = $productService->validationUserCustom($rows, $deletedIds);

        //Has errors
        if ($validation['validationErrors'] > 0) {
            throw new ValidationException($validation['validator']);
        } else {
            /*
             * Delete the "promised to delete" items
             */
            $deleteRawMaterialQuotes = RawMaterialQuote::query()
                ->ownedByUser($user)
                ->whereIn('id', $deletedIds)
                ->with('project', 'piece.quotes', 'piece.order')
                ->get();
            foreach($deleteRawMaterialQuotes as $rawMaterialQuote){
                //A piece on a batch that was bought, delivered or cut carries cut records: leave it
                if ($rawMaterialQuote->isLocked()) {
                    continue;
                }

                //Delete piece
                $piece = $rawMaterialQuote->piece;
                if($piece){
                    $piece->delete();
                }

                //Delete RawMaterialQuote
                $rawMaterialQuote->delete();
            }

            foreach ($rows as $formData) {
                $id = isset($formData['data']) ? $formData['data']['id'] : null;

                if ($id && ! in_array($id, $deletedIds)) {
                    /**
                     * Scoped rather than a bare find: the id comes from the request body, so an id
                     * belonging to somebody else - another business, or a colleague's project -
                     * must not resolve here.
                     */
                    $rawMaterialQuote = RawMaterialQuote::query()
                        ->ownedByUser($user)
                        ->findOrFail($id);

                    //Finished, batched or bought: its spec was settled, and rewriting the row would
                    //leave it saying something other than what was costed
                    if ($rawMaterialQuote->isLocked()) {
                        continue;
                    }

                    //Prepare single product item
                    $preparedFormData = $this->preparedFormDataSingleProduct($formData);

                    //Prepare product variations (e.g lengths)
                    $productVariations = $this->productVariations($preparedFormData, $business);

                    /*
                     * Create product variations.
                     *
                     * firstOrCreate on what identifies a section, for the same reason the piece below
                     * is written once: this form is re-postable, and a second post used to put another
                     * copy of every variation into the price book the whole business shares. That is
                     * not merely untidy - a description matching two identical rows is a PARTIAL match
                     * (ProductService::getProductMatchOptions counts them), so saving a custom product
                     * twice sent the row straight back to the clarification queue it had just left.
                     */
                    foreach ($productVariations as $productVariation) {
                        Product::firstOrCreate(
                            Arr::only($productVariation, [
                                'business_id',
                                'product_category',
                                'material',
                                'grade',
                                'surface',
                                'nominal_length',
                                'nominal_width',
                                'nominal_height',
                            ]),
                            $productVariation,
                        );
                    }

                    /**
                     * Custom product matches
                     */
                    $customProductMatches = $dataClassificationService->findCustomProductMatches(
                        $formData['data']['description'],
                        $user,
                    );

                    $rawMaterialQuote->product_category = $preparedFormData['product_category'];
                    $rawMaterialQuote->custom_product_matches = serialize($customProductMatches);
                    $rawMaterialQuote->custom_confirmed = true;
                    $rawMaterialQuote->save();

                    /**
                     * Create 'Pieces'
                     *
                     * Through PieceService, so this form is re-postable without minting a second cut
                     * for the same material row - see PieceService::writePiece. This endpoint takes
                     * its whole payload from the request body, and a double click used to have the
                     * nest buy and cut the line twice.
                     */
                    //Take the project from the owned row, not from the request body
                    $project = $rawMaterialQuote->project;
                    $lengthRequired = $formData['data']['length_required'];
                    $widthRequired = $formData['data']['width_required'];
                    $algo = $preparedFormData['nesting_algo'];

                    $pieceService->writePiece($rawMaterialQuote, [
                        'project_id' => $project->id,
                        'product_category' => $preparedFormData['product_category'],
                        'material' => $preparedFormData['material'],
                        'grade' => $preparedFormData['grade'],
                        'surface' => SurfaceEnums::NONE->value,
                        'nominal_units' => MeasurementUnitEnums::MILLIMETERS->value,
                        'nesting_algo' => $algo,
                        'nominal_length' => $preparedFormData['nominal_length'] ?? null,
                        'precise_length' => $preparedFormData['precise_length'] ?? null,
                        'nominal_width' => $preparedFormData['nominal_width'] ?? null,
                        'precise_width' => $preparedFormData['precise_width'] ?? null,
                        'nominal_height' => $preparedFormData['nominal_height'] ?? null,
                        'precise_height' => $preparedFormData['precise_height'] ?? null,
                        'actual_length' => $csvService->normalisedLength($algo, $lengthRequired),
                        'actual_width' => $csvService->normalisedWidth($algo, $widthRequired),
                        'wall' => $formData['data']['wall'] ?? null,
                        'kg_per_m' => $formData['kg_per_m'] ?? null, //todo this is not retrieving data
                        'actual_qty' => $formData['data']['sub_qty'],
                    ]);
                }
            }

            return back();
        }
    }

    private function preparedFormDataSingleProduct(array $formData): array
    {
        /**
         * Single purpose: prepare data array for single product
         */

        return [
            'description' => $formData['data']['description'],
            'product_category' => $formData['selected']['product_category'] === 'Other'
                ? $formData['selected_other']['product_category']
                : $formData['selected']['product_category'],
            'material' => $formData['selected']['material'] === 'Other'
                ? $formData['selected_other']['material']
                : $formData['selected']['material'],
            'grade' => $formData['selected']['grade'] === 'Other'
                ? $formData['selected_other']['grade']
                : $formData['selected']['grade'],
            'nominal_length' => $formData['selected']['nominal_length'],
            'nominal_width' => $formData['selected']['nominal_width'],
            'nominal_height' => $formData['selected']['nominal_height'],
            //"nominal_units" => $formData["selected"]["quantify"],
            'nesting_algo' => $formData['selected']['nesting_algo'],
            'purchasable_length_1' => $formData['selected']['purchasable_length_1'],
            'purchasable_length_2' => $formData['selected']['purchasable_length_2'],
            'purchasable_length_3' => $formData['selected']['purchasable_length_3'],
            'purchasable_width_1' => $formData['selected']['purchasable_width_1'],
            'purchasable_width_2' => $formData['selected']['purchasable_width_2'],
            'purchasable_width_3' => $formData['selected']['purchasable_width_3'],
        ];
    }

    private function productVariations(array $preparedFormData, Business $business): array
    {
        /**
         * Prepare product variations.
         * 1) METERAGE: lengths are the variations
         * 2) AREA: length AND width combinations are the variations
         * 3) BUNDLE: no variations
         */
        $productService = new ProductService;
        $variations = [];

        /*
         * METERAGE
         */
        if ($preparedFormData['nesting_algo'] === NestingEnums::METERAGE->value) {
            if ($preparedFormData['purchasable_length_1']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_1'],
                    'nominal_width' => $preparedFormData['nominal_width'] ?? null,
                    'nominal_height' => $preparedFormData['nominal_height'] ?? null,
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
            if ($preparedFormData['purchasable_length_2']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_2'],
                    'nominal_width' => $preparedFormData['nominal_width'] ?? null,
                    'nominal_height' => $preparedFormData['nominal_height'] ?? null,
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
            if ($preparedFormData['purchasable_length_3']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_3'],
                    'nominal_width' => $preparedFormData['nominal_width'] ?? null,
                    'nominal_height' => $preparedFormData['nominal_height'] ?? null,
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
        }
        /*
         * AREA
         */
        if ($preparedFormData['nesting_algo'] === NestingEnums::AREA->value) {
            if ($preparedFormData['purchasable_length_1'] && $preparedFormData['purchasable_width_1']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_1'],
                    'nominal_width' => $preparedFormData['purchasable_width_1'],
                    'nominal_height' => $preparedFormData['nominal_height'],
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
            if ($preparedFormData['purchasable_length_2'] && $preparedFormData['purchasable_width_2']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_2'],
                    'nominal_width' => $preparedFormData['purchasable_width_2'],
                    'nominal_height' => $preparedFormData['nominal_height'],
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
            if ($preparedFormData['purchasable_length_3'] && $preparedFormData['purchasable_width_3']) {
                $variations[] = [
                    'nominal_length' => $preparedFormData['purchasable_length_3'],
                    'nominal_width' => $preparedFormData['purchasable_width_3'],
                    'nominal_height' => $preparedFormData['nominal_height'],
                    'pack_size_1' => 1, //Can purchase 1
                    'pack_size_2' => null,
                    'pack_size_3' => null,
                ];
            }
        }
        /*
         * BUNDLE
         */
        if ($preparedFormData['nesting_algo'] === NestingEnums::BUNDLE->value) {
            $variations[] = [
                'nominal_length' => $preparedFormData['nominal_length'],
                'nominal_width' => $preparedFormData['nominal_width'],
                'nominal_height' => $preparedFormData['nominal_height'],
                'pack_size_1' => $preparedFormData['purchasable_length_1'],
                'pack_size_2' => $preparedFormData['purchasable_length_2'],
                'pack_size_3' => $preparedFormData['purchasable_length_3'],
            ];
        }

        $results = [];
        foreach ($variations as $variation) {
            $results[] = [
                'description' => $preparedFormData['description'],
                'product_category' => $preparedFormData['product_category'],
                'material' => $preparedFormData['material'],
                'grade' => $preparedFormData['grade'],
                'surface' => SurfaceEnums::NONE->value, //todo this is ok?,
                'nominal_units' => MeasurementUnitEnums::MILLIMETERS->value,
                'nesting_algo' => $preparedFormData['nesting_algo'],
                'certificates' => $productService->getCertificateFromProductCategory($preparedFormData['product_category'], $business),
                'nominal_length' => $variation['nominal_length'],
                'nominal_width' => $variation['nominal_width'],
                'nominal_height' => $variation['nominal_height'],
                'pack_size_1' => $variation['pack_size_1'],
                'pack_size_2' => $variation['pack_size_2'],
                'pack_size_3' => $variation['pack_size_3'],
                'kg_per_m' => 0.0, //todo can get this from somewhere?
                'business_id' => $business->id,
                'deprecated' => false,
            ];
        }

        return $results;
    }
}
