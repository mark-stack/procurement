<?php

namespace App\Services\NotificationImplementations;

use App\Models\Business;
use App\Models\Order;
use App\Models\Project;
use App\Notifications\DeliveryLateEmail;

/**
 * "The steel you ordered should be here by now and nobody has booked it in."
 *
 * The one step of the board that waits on somebody outside the shop, and until this existed the one
 * with nothing chasing it: an order sent and never received sat in the Delivering column for good,
 * because the batch cannot close while a sent order is still out.
 *
 * Late means the business's own delivery time (Business::delivery_days, the figure it set in its
 * profile) has passed since the order was sent. It says "booked in" rather than "not arrived"
 * because the app cannot tell those apart - a delivery that came and was never ticked reads exactly
 * like one that has not come, and both want the same person to look.
 */
class NotificationDeliveryLateImplementation extends StepReminderImplementation
{
    protected function key(): string
    {
        return 'order_id';
    }

    protected function notificationClass(): string
    {
        return DeliveryLateEmail::class;
    }

    protected function subjects(): iterable
    {
        $addInterval = $this->addInterval;

        return Order::query()
            ->where('order_sent', true)
            ->where('is_delivered', false)
            ->whereNotNull('order_sent_at')
            ->whereHas('batch', fn ($batch) => $batch->active())
            ->with(['user.business', 'batch'])
            ->get()
            ->filter(function (Order $order) use ($addInterval) {
                //A user with no business (business_id is nullable) falls back to the platform default
                $business = $order->user?->business;
                $days = $business instanceof Business ? $business->delivery_days : Business::DEFAULT_DELIVERY_DAYS;

                return $order->order_sent_at->copy()->$addInterval($days)->isPast();
            });
    }

    protected function recipientFor(object $subject): ?object
    {
        return $subject->user;
    }

    protected function dataFor(object $subject): array
    {
        return [
            'order_id' => $subject->id,
            'batch_id' => $subject->batch_id,
            'project_name' => $this->projectName($subject->batch),
        ];
    }

    protected function sentence(array $data): string
    {
        return 'An order for the batch containing "'.($data['project_name'] ?? 'a project')
            .'" should have been delivered by now and has not been booked in. Chase the merchant, or mark it delivered if it has arrived.';
    }

    private function projectName(object $batch): ?string
    {
        return Project::query()
            ->whereIn('id', $batch->pieces()->select('project_id'))
            ->value('name');
    }
}
