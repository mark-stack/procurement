<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Illuminate\Http\RedirectResponse;

/**
 * Where an account waiting for its email domain to be approved is sent instead of the product.
 * See App\Http\Middleware\EnsureMembershipApproved. Anyone not waiting is sent on to the home page.
 */
class MembershipPendingController extends Controller
{
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->isMembershipPending()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/MembershipPending', [
            'domain' => $user->business?->domain,
            'rejected' => $user->business?->domain_rejected_at !== null,
        ]);
    }
}
