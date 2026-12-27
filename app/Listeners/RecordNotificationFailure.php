<?php

namespace App\Listeners;

use App\Models\NotificationDelivery;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The other half of RecordNotificationDelivery: a send that was attempted and did not go.
 *
 * Without it the log read "sent" or nothing, so a mailer refusal in the queue worker was invisible
 * to /admin/notifications. Recorded with the channel's own error text, and never allowed to throw
 * itself - this runs while a send is already failing.
 */
class RecordNotificationFailure
{
    public function handle(NotificationFailed $event): void
    {
        $notifiable = $event->notifiable;

        Log::warning('Notification failed', [
            'notification' => $event->notification::class,
            'channel' => $event->channel,
            'data' => $event->data,
        ]);

        if (! $notifiable instanceof Model) {
            return;
        }

        try {
            NotificationDelivery::create([
                'notification_id' => $event->notification->id,
                'notifiable_type' => $notifiable->getMorphClass(),
                'notifiable_id' => $notifiable->getKey(),
                'channel' => $event->channel,
                'status' => 'failed',
                'type' => $event->notification::class,
                'recipient_email' => $notifiable->email ?? null,
                'failure' => mb_substr((string) json_encode($event->data, JSON_PARTIAL_OUTPUT_ON_ERROR), 0, 2000),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
