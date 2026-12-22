<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;

/**
 * A per-business daily ceiling on the model calls an upload makes on its own account.
 *
 * Template learning has its own hourly allowance. The table-end and rescue calls had none, and an
 * upload is a button press, so a business - or a trial account made for the purpose - could spend the
 * API budget by uploading again and again. Over the ceiling the call is skipped, and every caller
 * already treats "no answer" as the import going ahead without the suggestion.
 */
class AnthropicBudget
{
    /**
     * Take one call from the business's day, and say whether there was one to take.
     * A null business is unmetered: that is an admin testing a template, not a customer.
     */
    public static function spend(?int $businessId): bool
    {
        $limit = (int) config('anthropic.daily_calls_per_business');

        if ($businessId === null || $limit <= 0) {
            return $businessId === null;
        }

        $key = 'anthropic-calls:'.$businessId.':'.now()->format('Ymd');

        Cache::add($key, 0, now()->addDay());

        return Cache::increment($key) <= $limit;
    }
}
