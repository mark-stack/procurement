<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrderReleaseHoldController extends Controller
{
    /**
     * Release the offcuts of a delivery booked in with a wrong-grade, wrong-size, damaged or short
     * fault into inventory. The receipt is never edited; this records who accepted the steel.
     */
    public function __invoke(Request $request, Order $order): RedirectResponse
    {
        Gate::authorize('owned', $order);
        abort_if($order->batch?->done, 403, 'This batch is closed, so its orders are part of its record and cannot be changed.');

        abort_if(! $order->is_delivered || $order->receipt_nonconformance === null, 403);

        if ($order->receipt_hold_released_at === null) {
            $order->forceFill([
                'receipt_hold_released_at' => now(),
                'receipt_hold_released_by_user_id' => $request->user()->id,
            ])->save();
        }

        return back()->with('success', 'The offcuts from this order are now in inventory.');
    }
}
