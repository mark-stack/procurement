<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds an account out of its business until an admin has approved the business's email domain.
 *
 * The email domain is what puts someone in a business, and a denylist of free mail providers cannot
 * be complete, so a second person joining a domain nobody has vetted waits for an admin to look at
 * it. The first person at a domain is never held - they share nothing with anyone - and neither is
 * anyone joining a domain that has already been approved.
 *
 * Applied to every signed-in route that reads or writes a business's data. The page it sends people
 * to, and logging out, are outside it.
 */
class EnsureMembershipApproved
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        //Deactivated while signed in: the session ends here rather than at its next login
        if ($user !== null && $user->isDeactivated()) {
            auth()->guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $request->expectsJson() && ! $request->header('X-Inertia')
                ? abort(403, 'This account has been deactivated.')
                : redirect()->route('login')->with('warning', 'This account has been deactivated.');
        }

        if ($user !== null && $user->isMembershipPending()) {
            //JSON callers (the Nesting page's fetches) get a status they can read, not a redirect to HTML
            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                abort(403, 'Your account is waiting for your company\'s email domain to be approved.');
            }

            return redirect()->route('membership.pending');
        }

        return $next($request);
    }
}
