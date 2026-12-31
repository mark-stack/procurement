<?php

namespace App\Http\Controllers;

use App\Services\WorkshopStockFilter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The one-time question every business answers: what do you hold on your own shelves?
 *
 * Either it lists sections and lengths, or it says it holds none. Neither can be skipped past - see
 * EnsureWorkshopStockAnswered - and the answer can be changed later on /profile.
 */
class WorkshopStockSetupController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        $business = $request->user()->business;

        abort_if($business === null, 403);

        if ($business->hasAnsweredWorkshopStock()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('WorkshopStockSetup', [
            'workshopStock' => [
                'held' => $business->workshopStock()->orderBy('section')->orderBy('length_mm')->get(['id', 'section', 'length_mm']),
                'options' => (object) WorkshopStockFilter::options($business),
            ],
        ]);
    }

    public function complete(Request $request): RedirectResponse
    {
        $business = $request->user()->business;

        abort_if($business === null, 403);

        $data = $request->validate(['none' => ['sometimes', 'boolean']]);
        $holdsNone = (bool) ($data['none'] ?? false);
        $listed = $business->workshopStock()->count();

        /*
         * A lean workshop has to say so. Without the flag an empty list is an unanswered question, and
         * with it a non-empty list is a contradiction the form never offers.
         */
        if ($holdsNone && $listed > 0) {
            return back()->withErrors(['none' => 'Remove the sections you have listed first, or continue with them.']);
        }

        if (! $holdsNone && $listed === 0) {
            return back()->withErrors(['none' => 'Add the sections you stock, or say that you stock none.']);
        }

        $business->forceFill(['workshop_stock_answered_at' => now()])->save();

        return redirect()->route('dashboard');
    }
}
