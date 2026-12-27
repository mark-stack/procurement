<?php

namespace App\Http\Controllers;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\SurfaceEnums;
use App\Models\RawMaterialQuote;
use App\Services\DataClassificationService;
use App\Services\PieceService;
use App\Formatters\NestingFormatter;
use App\Services\ProductService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class RawMaterialListClarificationsController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        /**
         * Single purpose: the user confirms exact product.
         * The user is given a bunch of partial matches to chose from to clarify.
         * It's saved by making the "general_product_matches" field = 1x product.
         */

        $request->validate([
            'deletedIds' => ['present', 'array'],
            'deletedIds.*' => ['integer'],
        ]);

        $user = $request->user();
        $business = $this->businessOf($request);
        $deletedIds = array_map('intval', $request->input('deletedIds'));

        //Services
        $dataClassificationService = new DataClassificationService;
        $pieceService = new PieceService;
        $productService = new ProductService;
        $nestingFormatter = new NestingFormatter;

        /*
         * The answers, minus the rows being deleted (the form still carries those, unanswered).
         * Checked before anything is written, so a bad request changes nothing rather than half of it.
         */
        $answers = collect($request->except('deletedIds'))
            ->filter(fn ($item) => is_array($item) && isset($item['data']['id']))
            ->reject(fn ($item) => in_array((int) $item['data']['id'], $deletedIds, true));

        $errors = [];
        foreach ($answers as $item) {
            $selected = $item['selected'] ?? null;
            if ($selected === null || $selected === '' || ($selected !== 'customise' && ! ctype_digit((string) $selected))) {
                $errors['selected'] = 'Choose an option for every item, or remove the ones you don\'t need.';
            }
        }
        if ($errors) {
            throw ValidationException::withMessages(['clarifications' => $errors['selected']]);
        }

        $unresolved = [];

        DB::transaction(function () use ($user, $business, $deletedIds, $answers, $dataClassificationService, $pieceService, $productService, $nestingFormatter, &$unresolved) {
            /*
             * Delete the "promised to delete" items.
             * The owner's rows only, not the business's - the modal offers this form on a
             * colleague's project while hiding the upload and the row-delete checkboxes
             * beside it. See RawMaterialQuote::scopeOwnedByUser.
             */
            RawMaterialQuote::query()
                ->ownedByUser($user)
                ->whereIn('id', $deletedIds)
                ->with('project', 'piece.quotes', 'piece.order')
                ->get()
                //Same refusals as the bulk delete: a locked row, or one that already has a piece, stays
                ->reject(fn (RawMaterialQuote $row) => $row->isLocked() || $row->piece !== null)
                ->each(fn (RawMaterialQuote $row) => $row->delete());

            foreach ($answers as $formData) {
                /**
                 * Scoped rather than a bare find: the id comes from the request body, so an id
                 * belonging to somebody else - another business, or a colleague's project -
                 * must not resolve here.
                 */
                $rawMaterialQuote = RawMaterialQuote::query()
                    ->ownedByUser($user)
                    ->findOrFail($formData['data']['id']);

                //Finished, batched or bought: the choice is settled and the row is no longer ours to change
                if ($rawMaterialQuote->isLocked()) {
                    continue;
                }

                /*
                 * The options are re-derived from the row, never read back from the request: the
                 * index the user picked is only meaningful against the list the server holds.
                 * A row that is no longer awaiting a choice (a second tab, a double click) is skipped.
                 */
                $matchOptions = $productService->getProductMatchOptions($business, $rawMaterialQuote);
                if (! $matchOptions || $matchOptions['status'] !== 'PARTIAL') {
                    continue;
                }

                $options = $matchOptions['decodedOptions'];
                $custom = (bool) $matchOptions['custom'];
                $selected = $formData['selected'];
                $label = (string) $rawMaterialQuote->description;

                //Customise option (selected "other")
                if ($selected === 'customise') {
                    if (! $business->allow_custom_products) {
                        $unresolved[] = $label;

                        continue;
                    }

                    if ($custom) {
                        $rawMaterialQuote->custom_product_matches = serialize([]);
                    } else {
                        $rawMaterialQuote->general_product_matches = serialize([
                            'allFields' => false,
                            'allFieldsIndividual' => [],
                            'results' => [],
                        ]);
                    }
                    $rawMaterialQuote->save();

                    continue;
                }

                //Selected a product
                $selectedProduct = $options[(int) $selected] ?? null;
                if (! $selectedProduct) {
                    $unresolved[] = $label;

                    continue;
                }

                /**
                 * Custom product (won't have a general match)
                 */
                if ($custom) {
                    unset($selectedProduct['product_derived_label']);

                    $rawMaterialQuote->custom_product_matches = serialize([$selectedProduct]);
                    $rawMaterialQuote->custom_confirmed = true;
                    $rawMaterialQuote->save();

                    continue;
                }

                /**
                 * Regular product (must have a single general match)
                 */
                try {
                    $generalProductMatches = $dataClassificationService->findGeneralProductMatches(
                        $user,
                        $selectedProduct['product_category'],
                        MaterialEnums::from($selectedProduct['material']),
                        [GradeEnums::from($selectedProduct['grade'])],
                        SurfaceEnums::from($selectedProduct['surface']),
                        isset($selectedProduct['nominal_units']) ? MeasurementUnitEnums::from($selectedProduct['nominal_units']) : null,
                        $selectedProduct['nominal_length'] ?? null,
                        $selectedProduct['nominal_width'] ?? null,
                        $selectedProduct['nominal_height'] ?? null,
                        $selectedProduct['wall'] ?? null,
                        $selectedProduct['kg_per_m'] ?? null,
                    );
                } catch (\ValueError $e) {
                    report($e);
                    $unresolved[] = $label;

                    continue;
                }

                $algo = $nestingFormatter->getNestingLabelsFromProductCategory($rawMaterialQuote->product_category)[0] ?? null;

                /*
                 * One stocked product is the answer. Not also "allFields": that flag is false for
                 * every CHS lookup, whose mandatory precise_width is matched through the nominal one
                 * and never flagged, so requiring it refused every tube - and, unreported until the
                 * warning below existed, left the row waiting for ever. Nothing else reads it.
                 */
                if (count($generalProductMatches['results']) !== 1 || ! $algo) {
                    Log::warning('Clarification did not resolve to a single product', [
                        'raw_material_quote_id' => $rawMaterialQuote->id,
                        'matches' => count($generalProductMatches['results']),
                    ]);
                    $unresolved[] = $label;

                    continue;
                }

                $rawMaterialQuote->general_product_matches = serialize($generalProductMatches);
                $rawMaterialQuote->save();

                $pieceService->createPieceFromProductSpec($generalProductMatches['results'][0], $rawMaterialQuote, $algo);
            }
        });

        if ($unresolved) {
            return back()->with('warning', 'We couldn\'t confirm a single product for: '.implode(', ', $unresolved).'. They are still waiting for you to choose.');
        }

        return back();
    }
}
