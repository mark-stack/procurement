<?php

namespace App\Policies;

use App\Models\Batch;
use App\Models\User;

class BatchPolicy
{
    public function owned(User $user, Batch $batch): bool
    {
        /**
         * Is a user of this business
         */
        //Null-safe: a user with no business owns nothing, and is refused rather than given a 500
        return $user->business !== null
            && $batch->user?->business?->id === $user->business->id;
    }
}
