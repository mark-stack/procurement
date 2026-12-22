<?php

namespace App\Http\Controllers;

use App\Billing\Plans;
use App\Models\Business;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Records that a business has paid, by invoice or any other way that did not go through the provider.
 *
 * It writes the manual grant (manual_plan, manual_access_until) that App\Billing\Billing honours
 * ahead of any driver. Per business, not per user: access belongs to the business, so everyone in
 * it is covered. Pressing it again on a business that already has a grant replaces the grant, which
 * is how a renewal is recorded.
 *
 * forceFill, because those columns are deliberately not mass assignable - see Business::$guarded.
 */
class AdminBusinessPaidStoreController extends Controller
{
    public function __invoke(Request $request, Business $business, Plans $plans): RedirectResponse
    {
        $validated = $request->validate([
            'plan' => ['required', 'string', Rule::in(array_keys($plans->all()))],
            //Blank means no end date. A date in the past would record a grant that is already over.
            'until' => ['nullable', 'date', 'after:today'],
        ]);

        $business->forceFill([
            'manual_plan' => $validated['plan'],
            'manual_access_until' => isset($validated['until']) ? Carbon::parse($validated['until'])->endOfDay() : null,
        ])->save();

        return back()->with('success', sprintf(
            '%s marked as paid (%s%s).',
            $business->domain,
            $validated['plan'],
            isset($validated['until']) ? ', until '.Carbon::parse($validated['until'])->toFormattedDateString() : ', no end date'
        ));
    }
}
