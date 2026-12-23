<?php

namespace App\Services;

use App\Listeners\AnnounceVerifiedColleague;
use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An admin's decision about a business's email domain.
 *
 * Approving says "this is a company, not a free mail service": everyone held on it is let in, and
 * anyone who registers on it afterwards joins straight away. Rejecting says the opposite: nobody
 * else can register on the domain, and those already held stay held. A rejected domain can still be
 * approved afterwards, which is why nothing is deleted.
 */
class DomainApproval
{
    /**
     * @return int how many held accounts were let in
     */
    public function approve(Business $business): int
    {
        $released = [];

        DB::transaction(function () use ($business, &$released): void {
            $business->forceFill([
                'domain_approved_at' => now(),
                'domain_rejected_at' => null,
            ])->save();

            $held = User::query()
                ->where('business_id', $business->id)
                ->whereNotNull('membership_pending_since')
                ->get();

            foreach ($held as $user) {
                $user->forceFill(['membership_pending_since' => null])->save();
                $released[] = $user;
            }
        });

        //Colleagues were told nothing while the account was held, so tell them now - once verified
        foreach ($released as $user) {
            if ($user->hasVerifiedEmail()) {
                app(AnnounceVerifiedColleague::class)->handle(new \Illuminate\Auth\Events\Verified($user));
            }
        }

        return count($released);
    }

    public function reject(Business $business): void
    {
        $business->forceFill([
            'domain_approved_at' => null,
            'domain_rejected_at' => now(),
        ])->save();
    }
}
