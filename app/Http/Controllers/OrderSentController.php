<?php

namespace App\Http\Controllers;

use App\Actions\Bar\AttachBarsToOrder;
use App\Actions\Order\SetOrderSentForBatchSupplierGroup;
use App\Actions\OrderApproval\UpdateOrderApprovalStatus;
use App\Actions\Piece\AttachPiecesToOrder;
use App\Models\Batch;
use App\Models\Order;
use App\Services\NotificationImplementations\NotificationColleagueOrderedImplementation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrderSentController extends Controller
{
    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request, Batch $batch): RedirectResponse
    {
        /**
         * Update or create quote & order based on BATCH and SUPPLIER_CATEGORY
         * Action 1: SetOrderSentForBatchSupplierGroup
         *   Action 1A: UpdateOrderSentStatus
         * Action 2: AttachPiecesToOrder
         * Action 3: UpdateOrderApprovalsForBatch
         */

        Gate::authorize('owned', $batch);

        $validated = $request->validate([
            'order_id' => ['required', 'integer'],
        ]);

        $orderedOrder = Order::findOrFail($validated['order_id']);

        /*
         * The gate above only covers the batch. order_id arrives from the request, so it needs its own
         * check - otherwise your own batch id plus somebody else's order id marked their order sent and
         * pointed your pieces at it.
         */
        Gate::authorize('owned', $orderedOrder);
        abort_if($batch->done, 403, 'This batch is closed, so its orders are part of its record and cannot be changed.');
        abort_if($orderedOrder->batch_id !== $batch->id, 404);

        //Bought or delivered off the application already: a real order beside that mark is a second answer to "has it arrived"
        abort_if($batch->isCommittedByMarks(), 403, 'This batch has already been marked bought or delivered, so an order cannot be placed on it now.');

        /*
         * Somebody else in this supplier group has already had their steel delivered.
         *
         * Sending this one would un-send theirs - that is what the action does to keep one sent order
         * per group - and un-sending a delivered order is exactly what the undo route refuses
         * (OrderUndoSentController). Refused here too, with the reason, rather than leaving a row that
         * is delivered but not sent: the certificate trail reads order_sent and the offcut inventory
         * reads is_delivered, so the two would disagree about the same steel.
         */
        /*
         * One transaction under a lock on the batch: the flag, the pieces, the bars and the approvals
         * are one fact, and two orders for one merchant sent at once must not both end up sent.
         * Already sent is a second click, not a second order - nothing is rewritten or re-notified.
         */
        $outcome = DB::transaction(function () use ($batch, $orderedOrder, $request): string {
            Batch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();
            $orderedOrder->refresh();

            if ($orderedOrder->order_sent) {
                return 'already';
            }

            $delivered = SetOrderSentForBatchSupplierGroup::make()->deliveredSibling($orderedOrder, $batch);

            if ($delivered !== null) {
                return 'delivered';
            }

            //Only 1 order in the batch supplier group can be TRUE
            SetOrderSentForBatchSupplierGroup::run($orderedOrder, $batch);

            //Attach pieces to order
            AttachPiecesToOrder::run($batch, $orderedOrder);

            //And the bars, the other half of the same fact - see App\Actions\Bar\AttachBarsToOrder
            AttachBarsToOrder::run($batch, $orderedOrder);

            //Ordering is approved for the batch by the person who pressed the button
            UpdateOrderApprovalStatus::run($batch, true, $request->user());

            return 'sent';
        });

        if ($outcome === 'delivered') {
            return back()->withErrors([
                'order' => 'Another order for these materials has already been delivered, so this '
                    .'one cannot be marked as placed as well. The delivery would have to be undone '
                    .'first.',
            ]);
        }

        if ($outcome === 'already') {
            return back();
        }

        /*
         * And tell them, which recording it does not do. approved_by_user_id makes the truth
         * auditable afterwards; this is what puts it in front of the person whose approval was given.
         * Once per project per batch, so undoing and re-sending an order does not ring twice.
         */
        (new NotificationColleagueOrderedImplementation)->notifyAffectedProjectManagers($batch, $request->user());

        return back();
    }
}
