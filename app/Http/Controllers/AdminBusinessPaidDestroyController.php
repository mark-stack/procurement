<?php

namespace App\Http\Controllers;

use App\Models\Business;
use Illuminate\Http\RedirectResponse;

/**
 * Cancels a business's manual grant, so it is no longer marked as paid.
 *
 * Only the manual grant. A card subscription at the provider is not touched - that is cancelled by
 * the customer, or in the provider's dashboard - and a trial that is still running keeps running.
 */
class AdminBusinessPaidDestroyController extends Controller
{
    public function __invoke(Business $business): RedirectResponse
    {
        if ($business->manual_plan === null) {
            return back()->with('warning', "{$business->domain} has no paid status to cancel.");
        }

        $business->forceFill(['manual_plan' => null, 'manual_access_until' => null])->save();

        return back()->with('success', "Paid status cancelled for {$business->domain}.");
    }
}
