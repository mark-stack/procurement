<?php

namespace App\Policies;

use App\Models\Order;
use App\Models\User;

class OrderPolicy
{
    public function owned(User $user, Order $order): bool
    {
        /**
         * Is a user of this business
         */
        //Null-safe: a user with no business owns nothing, and is refused rather than given a 500
        return $user->business_id !== null
            && $order->user?->business_id === $user->business_id;
    }
}
