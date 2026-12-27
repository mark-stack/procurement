<?php

namespace App\Notifications\Concerns;

/**
 * For a reminder sent through NotificationService::notifyOnce.
 *
 * notifyOnce claims a cache key before queueing, and the queued send can still fail afterwards - a
 * mail server that is down for an afternoon. Without a way back the claim outlived the send and the
 * reminder was silenced for its whole window. The key rides on the notification so the queue's
 * failure listener (AppServiceProvider) can release it once retries are spent, and the send is
 * retried a few times first so a blip never gets that far.
 */
trait ClaimedReminder
{
    public ?string $claimKey = null;

    public int $tries = 3;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [60, 300];
    }
}
