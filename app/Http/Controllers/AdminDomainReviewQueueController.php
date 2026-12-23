<?php

namespace App\Http\Controllers;

use App\Models\Business;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Email domains nobody has approved yet, newest and most urgent first.
 *
 * Every new domain lands here, because every new business starts unapproved. The ones that matter
 * are the ones with somebody held on them - a second person who tried to join - and those come
 * first. The question for each is "is this a company, or a free mail service nobody listed?": if it
 * is a company, approve it; if it is a mailbox anyone can open, reject it, which also closes it to
 * further registrations.
 */
class AdminDomainReviewQueueController extends Controller
{
    private const SHOWN = 100;

    public function __invoke(Request $request): Response
    {
        /** @var \Illuminate\Database\Eloquent\Collection<int, Business> $businesses */
        $businesses = Business::query()
            ->whereNull('domain_approved_at')
            ->withCount(['users as held_count' => fn ($users) => $users->whereNotNull('membership_pending_since')])
            ->withCount('users as users_count')
            ->with(['users' => fn ($users) => $users
                ->select(['id', 'business_id', 'name', 'email', 'email_verified_at', 'membership_pending_since', 'created_at'])
                ->orderBy('id')])
            ->orderByDesc('held_count')
            ->orderByDesc('id')
            ->limit(self::SHOWN)
            ->get();

        return Inertia::render('AdminDomainReviewQueue', [
            'businesses' => $businesses->map(fn (Business $business): array => [
                'id' => $business->id,
                'domain' => $business->domain,
                'rejected' => $business->domain_rejected_at !== null,
                'created_at' => $business->created_at?->toIso8601String(),
                'held_count' => (int) $business->held_count,
                'users' => $business->users->map(fn (\App\Models\User $user): array => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'verified' => $user->email_verified_at !== null,
                    'held' => $user->membership_pending_since !== null,
                ])->values()->all(),
            ])->values()->all(),
            'notShown' => max(0, Business::query()->whereNull('domain_approved_at')->count() - self::SHOWN),
        ]);
    }
}
