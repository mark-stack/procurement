<?php

namespace App\Policies;

use App\Models\Quote;
use App\Models\User;

class QuotePolicy
{
    public function owned(User $user, Quote $quote): bool
    {
        /**
         * Is a user of this business
         */
        //Null-safe: a user with no business owns nothing, and is refused rather than given a 500
        return $user->business_id !== null
            && $quote->user?->business_id === $user->business_id;
    }
}
