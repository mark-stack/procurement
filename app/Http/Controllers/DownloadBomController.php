<?php

namespace App\Http\Controllers;

use App\Formatters\NestingFormatter;
use App\Formatters\ProductFormatter;
use App\Models\Business;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Services\ProductService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class DownloadBomController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, Project $project): JsonResponse
    {
        /**
         * Single purpose: upload, clarify, and display consolidated BOM for a project
         */
        Gate::authorize('owned', $project);

        //Formatter
        $nestingFormatter = new NestingFormatter();
        $productService = new ProductService();

        //Prerequisite variables
        $user = $project->user;
        $business = $user->business;

        /**
         * Sort the user's material rows into groups:
         * 1) Non-price book (will be user custom product)
         * 2) Price book exact match
         * 3) price book partial match (requires confirmation)
         */
        $materialListRows = [];
        $productCategories = [];
        $partialProductMatches = [];
        $allCertificateProductLabels = $nestingFormatter->getCertificateProductLabels();
        $hasCertificateProducts = []; //todo: get from master_materials
        $requiresCustom = [];

        /**
         * status() reads the piece, its order and its quotes for every row, so without
         * this a BOM of any size costs three queries a line.
         */
        $rawMaterialQuotes = $project->rawMaterialQuotes()
            ->with('piece.order', 'piece.quotes')
            ->get();

        //Loop user's material rows
        foreach ($rawMaterialQuotes as $rawMaterialQuote) {
            //Append Array
            $nesting_algo = ($rawMaterialQuote->product_category && $nestingFormatter->getNestingLabelsFromProductCategory($rawMaterialQuote->product_category))
                ? $nestingFormatter->getNestingLabelsFromProductCategory($rawMaterialQuote->product_category)[0]
                : null;
            $rawMaterialQuote->nesting_algo = $nesting_algo;
            $rawMaterialQuote->status = $rawMaterialQuote->status();

            //If should include row based on plan. e.g only "steel merchant" supplier group
            $getProductMatchOptions = $productService->getProductMatchOptions($business, $rawMaterialQuote);

            if ($getProductMatchOptions) {
                /**
                 * 1) Non-price book (will be user custom product)
                 * if business "allow_custom_products"
                 */
                if ($getProductMatchOptions['status'] === 'CUSTOM') {
                    if ($business->allow_custom_products) {
                        $requiresCustom[] = (new ProductFormatter())->requiresCustomForm($rawMaterialQuote);
                    }
                }

                /**
                 * 2) Price book exact match
                 */
                elseif ($getProductMatchOptions['status'] === 'EXACT') {
                    //Supplier group belongs to current plan
                    $supplierGroup = $getProductMatchOptions['supplierGroup'];
                    if ($business->supplierGroupIsCurrentPlan($supplierGroup)) {
                        $rawMaterialQuote['product'] = $getProductMatchOptions['decodedOption'];
                    }
                }

                /**
                 * 3) Price book partial match (requires confirmation)
                 */
                elseif ($getProductMatchOptions['status'] === 'PARTIAL') {
                    //Supplier group belongs to current plan
                    $supplierGroup = $getProductMatchOptions['supplierGroup'];
                    if ($business->supplierGroupIsCurrentPlan($supplierGroup)) {
                        //What this business chose for the same line before, if anything - offered, never applied
                        $suggested = $getProductMatchOptions['custom']
                            ? null
                            : $this->previouslyChosenOption($business, $rawMaterialQuote, $getProductMatchOptions['decodedOptions']);

                        $partialProductMatches[] = [
                            'selected' => $suggested,
                            'suggested' => $suggested,
                            'data' => $rawMaterialQuote, //todo needs "nesting_algo"
                            'options' => $getProductMatchOptions['decodedOptions'],
                            'custom' => $getProductMatchOptions['custom'],
                        ];
                    }
                }
            }

            /**
             * product categories
             */
            $productCategories[] = $rawMaterialQuote['product_category'];

            /**
             * Mill products //todo: get from master_materials
             */
            foreach ($allCertificateProductLabels as $mp) {
                //Could be enum or string
                $value = gettype($mp) === 'object' ? $mp->value : $mp;

                if (strtoupper($rawMaterialQuote->product_category) == strtoupper($value)) {
                    $hasCertificateProducts = true;
                }
            }

            //Append Array
            $materialListRows[] = $rawMaterialQuote;
        }

        /**
         * Sense checks
         */
        $productCategories = array_filter(array_unique($productCategories));
        $senseChecks = $productService->senseChecks($materialListRows, $productCategories, $hasCertificateProducts);

        /**
         * Custom options (form select options)
         */
        $allGrades = (new nestingFormatter())->allGradeLabels();
        $allMeasurements = $nestingFormatter->allMeasurementUnitLabels();
        $formDependentData = $nestingFormatter->buildDependencyArray2();

        /**
         * Nesting groups
         */
        $nestingGroups = $nestingFormatter->getNestingGroups($user);

        return response()->json([
            'downloadedBomData' => [
                'project_id' => $project->id,
                'data' => [
                    'unimportedItems' => $project->unimportedItems(),
                    'percentageOfMaterialsQuoted' => $project->percentageOfMaterialsQuoted(),
                    'percentageOfMaterialsOrdered' => $project->percentageOfMaterialsOrdered(),
                    'project' => $project,
                    'materialListRows' => $materialListRows,
                    'senseChecks' => $senseChecks,
                    'partialProductMatches' => $partialProductMatches,
                    'requiresCustom' => $requiresCustom,
                    'allMeasurements' => $allMeasurements,
                    'formDependentData' => $formDependentData,
                    'allGrades' => $allGrades,
                    'business' => $project->user->business,
                    'nestingGroups' => $nestingGroups,
                ],
            ],
        ]);
    }

    /**
     * The option this business picked the last time it was asked about the same line, as its index.
     *
     * A clarification is the same question every time a description turns up again, and nothing
     * remembered the answer. The choice is found where it was left: an earlier row of the business
     * with this description that settled on exactly one stocked product. Only offered - the radio
     * arrives ticked and the person still presses Save - so a wrong guess costs a click, not a
     * purchase.
     *
     * Compared on the fields that make two products different, not on the whole option, which also
     * carries the derived label and anything the price book adds later.
     *
     * @param  array<int, array<string, mixed>>  $options
     */
    private function previouslyChosenOption(Business $business, RawMaterialQuote $current, array $options): ?int
    {
        $description = trim((string) $current->description);

        if ($description === '') {
            return null;
        }

        $earlier = RawMaterialQuote::query()
            ->ownedBy($business)
            ->where('description', $description)
            ->where('id', '!=', $current->id)
            ->whereNotNull('general_product_matches')
            ->latest('id')
            ->limit(5)
            ->pluck('general_product_matches');

        $fields = ['product_category', 'material', 'grade', 'surface', 'nominal_units', 'nominal_length', 'nominal_width', 'nominal_height', 'wall', 'kg_per_m'];

        foreach ($earlier as $stored) {
            $decoded = @unserialize((string) $stored, ['allowed_classes' => false]);

            if (is_string($decoded)) {
                $decoded = @unserialize($decoded, ['allowed_classes' => false]);
            }

            $results = is_array($decoded) ? ($decoded['results'] ?? []) : [];

            //Only a settled answer: several results is a question that was never answered
            if (count($results) !== 1 || ! is_array($results[0])) {
                continue;
            }

            foreach ($options as $index => $option) {
                $same = true;

                foreach ($fields as $field) {
                    if (($option[$field] ?? null) != ($results[0][$field] ?? null)) {
                        $same = false;
                        break;
                    }
                }

                if ($same) {
                    return $index;
                }
            }
        }

        return null;
    }
}
