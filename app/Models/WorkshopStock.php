<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A section at a length that this business keeps on its own shelves, so the material order does not
 * ask a merchant for it - "we always hold 150PFC at 9m".
 *
 * It changes what is ORDERED and nothing else. The nest still counts that bar as bought stock: the
 * bar is cut, scrapped and costed exactly as before, and BatchingSaving compares the two nests on those
 * raw totals. Batching saves steel whether the steel came off the workshop shelf or off a lorry, so a
 * stocked length must never move that figure. See WorkshopStockFilter for where the order drops it.
 */
class WorkshopStock extends Model
{
    protected $guarded = [];

    /** @return BelongsTo<Business, $this> */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * A section label as it is compared. The catalogue's labels carry stray trailing spaces ("75PFC  "
     * when there is no surface), and the nest and the picker build them separately.
     */
    public static function normalise(string $section): string
    {
        return mb_strtoupper(trim(preg_replace('/\s+/', ' ', $section) ?? $section));
    }
}
