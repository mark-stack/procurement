<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Piece;
use App\Models\Product;
use Illuminate\Support\Collection;

/**
 * A short fingerprint of everything a nest is built from, so a press can say which plan it was shown.
 *
 * The nest is deterministic - NestingFormatter seeds its randomiser from the cuts, the stock lengths
 * and the offcut rack - which is what lets "Start quoting" re-run it rather than carry the suggestion
 * across. That only gives the plan the user looked at while the inputs have not moved. A delivery
 * landing, a colleague's list joining the batch, a piece edited or a setting changed all move them, and
 * the press would then lock a plan nobody saw. The page sends this down, the press sends it back, and
 * StartQuoting refuses when the two no longer agree.
 *
 * Inputs, not output: the plan is a pure function of them, and hashing them costs a few reads rather
 * than a nest.
 */
class NestingFingerprint
{
    /**
     * @param  Collection<int, Piece>  $pieces  what is waiting to be nested
     */
    public static function of(Business $business, Collection $pieces): string
    {
        $pieceKeys = $pieces
            ->map(fn (Piece $piece) => $piece->id.'@'.$piece->updated_at?->getTimestamp())
            ->sort()
            ->values()
            ->all();

        $rack = $business->availableOffcuts()
            ->get(['offcuts.id', 'offcuts.length', 'offcuts.created_at'])
            //Age in whole 30-day blocks, because that is the grain the cost model reads it at
            ->map(fn ($offcut) => $offcut->id.':'.(float) $offcut->length.':'.intdiv(max(0, (int) $offcut->created_at?->diffInDays(now(), true)), 30))
            ->all();

        $settings = NestingSettings::inForce($business);
        $settings['cap_12m_stock'] = (bool) $business->cap_12m_stock;

        /*
         * The catalogue the nest buys from. Stock lengths and mass per metre come off products, so a
         * catalogue edit between the suggestion and the press changes the plan as surely as a delivery
         * does. Aggregates rather than rows: this runs on every press and the catalogue is large.
         */
        $catalogue = Product::query()
            ->availableForBusiness($business)
            ->selectRaw('count(*) as n, max(updated_at) as touched, sum(nominal_length) as lengths, sum(kg_per_m) as mass')
            ->first();

        return sha1(json_encode([$pieceKeys, $rack, $settings, $catalogue?->only(['n', 'touched', 'lengths', 'mass'])], JSON_THROW_ON_ERROR));
    }
}
