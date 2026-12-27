<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Models\RecordChange;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * What an admin decides about a row a customer's upload added.
 *
 * Two answers, and neither is the importer's business:
 *
 *  - approve records who looked and when. The row was live all along and stays exactly as it is, so
 *    the only thing that changes is that it stops being listed as unreviewed.
 *  - deprecate retires it. Deprecating is the safe way to say a row was wrong, whether or not work
 *    already used it: it only stops new matches, where editing a spec column on a used row would
 *    detach what was cut to it (see ProductSpec). An admin who wants a different mass or a different
 *    description edits the row on the materials screen, which is recorded, and then approves it.
 *
 * Both close the row's review - a retired row is as read as an approved one - and both are limited
 * to rows that are actually awaiting review, so a stale page cannot be used to retire or re-sign a
 * hand-authored product.
 */
class AdminCatalogueProposalController extends Controller
{
    public function approve(Request $request): RedirectResponse
    {
        $count = $this->close($request, deprecate: false);

        return $this->answer($request, $count, 'approved');
    }

    public function deprecate(Request $request): RedirectResponse
    {
        $count = $this->close($request, deprecate: true);

        return $this->answer($request, $count, 'retired');
    }

    private function answer(Request $request, int $count, string $verb): RedirectResponse
    {
        $asked = count($request->input('ids', []));

        if ($count === 0) {
            return back()->with('warning', 'Nothing was '.$verb.': the rows were already decided, or their mass changed since the page loaded. Reload and look again.');
        }

        $message = $count === 1 ? "Row {$verb}." : "{$count} rows {$verb}.";

        return back()->with($count < $asked ? 'warning' : 'success', $count < $asked ? $message.' Some were skipped - already decided, or their mass changed. Reload to check.' : $message);
    }

    private function close(Request $request, bool $deprecate): int
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
            //What the page showed, id => kg_per_m. A row whose mass has moved since is left for another look
            'masses' => ['required', 'array'],
            'masses.*' => ['nullable', 'numeric'],
        ]);

        $seen = $validated['masses'] ?? [];

        //Locked, so two admins deciding on one size cannot both pass the awaiting-review test
        return DB::transaction(function () use ($validated, $seen, $deprecate) {
            $count = 0;

            //One at a time, through the model, so each decision is written to the change log
            Product::query()
                ->platformCreated()
                ->awaitingReview()
                ->whereIn('id', $validated['ids'])
                ->lockForUpdate()
                ->get()
                ->each(function (Product $product) use ($deprecate, $seen, &$count) {
                    //No mass sent for a row means the page never showed it: skip it rather than sign it off unseen.
                    //A key sent as null is a row the page showed with no mass, and matches a null mass only
                    if (! array_key_exists($product->id, $seen) || abs((float) $seen[$product->id] - (float) $product->kg_per_m) > 0.0001
                        || (($seen[$product->id] === null) !== ($product->kg_per_m === null))) {
                        return;
                    }

                    //A retired row has nothing left to approve; signing it would only read as endorsed
                    if (! $deprecate && $product->deprecated) {
                        return;
                    }

                    //Optional second pair of eyes: whoever changed the row cannot also be the one who signs it
                    if (config('catalogue.review.separate_editor') && RecordChange::query()
                        ->where('record_type', $product->getMorphClass())
                        ->where('record_id', $product->id)
                        ->where('event', RecordChange::UPDATED)
                        ->where('user_id', auth()->id())
                        ->exists()) {
                        return;
                    }

                    $product->update([
                        'reviewed_at' => now(),
                        'reviewed_by' => auth()->id(),
                        ...($deprecate ? ['deprecated' => true] : []),
                    ]);
                    $count++;
                });

            return $count;
        });
    }
}
