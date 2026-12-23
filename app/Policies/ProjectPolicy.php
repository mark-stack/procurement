<?php

namespace App\Policies;

use App\Models\Project;
use App\Models\User;

class ProjectPolicy
{
    public function owned(User $user, Project $project): bool
    {
        /**
         * Is a user of this business
         */
        //Null-safe: a user with no business owns nothing, and is refused rather than given a 500
        return $user->business_id !== null
            && $project->user?->business_id === $user->business_id;
    }
}
