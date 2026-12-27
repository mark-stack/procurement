<?php

namespace App\Services;

use App\Models\CatalogueReview;

/**
 * Whether the periodic catalogue review has lapsed. Nothing used to ask: a record of reviews says
 * when the last one was, and only a clock says that the next one is late.
 */
class CatalogueReviewDue
{
    /**
     * @return array{days: ?int, interval: int}|null Null while the review is in date
     */
    public function overdue(): ?array
    {
        $interval = (int) config('catalogue.review.interval_days');
        $last = CatalogueReview::query()->latestFirst()->value('reviewed_at');
        $days = $last ? (int) \Illuminate\Support\Carbon::parse($last)->diffInDays(now(), true) : null;

        return $days === null || $days > $interval ? ['days' => $days, 'interval' => $interval] : null;
    }
}
