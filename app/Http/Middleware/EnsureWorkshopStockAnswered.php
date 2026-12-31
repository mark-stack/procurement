<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a business at the workshop-stock question until somebody has answered it.
 *
 * Answering is either listing the sections it holds or saying, explicitly, that it holds none - a
 * business running lean is a legitimate answer, but it has to be given rather than assumed, because a
 * silent default would quote steel the workshop already has.
 *
 * The setup routes are outside it (see authRoutes), billing and test mode are exempted by name, and the platform admin is never held:
 * they have no workshop, and impersonation should not force them through someone else's setup.
 */
class EnsureWorkshopStockAnswered
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $business = $user?->business;

        if ($user === null || $business === null || $user->isAdmin() || $business->hasAnsweredWorkshopStock()
            //Paying and leaving test mode must work from anywhere, as they do for a lapsed account
            || $request->routeIs('billing.*', 'sandbox.*')) {
            return $next($request);
        }

        //JSON callers (the Nesting page's fetches) get a status they can read, not a redirect to HTML
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            abort(409, 'Tell us which sections your workshop stocks before continuing.');
        }

        return redirect()->route('workshop.stock.setup');
    }
}
