<?php

namespace App\Notifications\Concerns;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Lets a reminder that finally failed in the queue be sent again next run.
 *
 * NotificationService::notifyOnce claims "this recipient has been told this" before the notification
 * is queued, and released the claim only if queueing threw. A job that was queued fine and then
 * failed for good in the worker (a mailer refusing it for every retry) left the claim standing, so
 * the reminder stayed silenced for the whole window with nothing in the bell either. Laravel calls
 * failed() on a queued notification when its job is out of tries.
 */
trait ReleasesClaimOnFailure
{
    /** The cache key notifyOnce took, set by it */
    public ?string $claimKey = null;

    public function failed(Throwable $e): void
    {
        if ($this->claimKey !== null) {
            Cache::forget($this->claimKey);
        }
    }
}
