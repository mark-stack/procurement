<?php

namespace App\Http\Controllers;

use App\Models\Product;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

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

        return back()->with('success', $count === 1 ? 'Row approved.' : "{$count} rows approved.");
    }

    public function deprecate(Request $request): RedirectResponse
    {
        $count = $this->close($request, deprecate: true);

        return back()->with('success', $count === 1 ? 'Row retired.' : "{$count} rows retired.");
    }

    private function close(Request $request, bool $deprecate): int
    {
        $validated = $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:100'],
            'ids.*' => ['integer'],
        ]);

        $count = 0;

        //One at a time, through the model, so each decision is written to the change log
        Product::query()
            ->platformCreated()
            ->awaitingReview()
            ->whereIn('id', $validated['ids'])
            ->get()
            ->each(function (Product $product) use ($deprecate, &$count) {
                $product->update([
                    'reviewed_at' => now(),
                    'reviewed_by' => auth()->id(),
                    ...($deprecate ? ['deprecated' => true] : []),
                ]);
                $count++;
            });

        return $count;
    }
}
