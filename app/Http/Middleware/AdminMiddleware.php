<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $stage = null): Response
    {
        if (auth()->check() && auth()->user()->isAdmin()) {
            return $this->requireSecondFactor($request, $next, $stage);
        }

        /*
         * A signed-out admin used to be sent to '/' with no way back to the page they were
         * on. redirect()->guest() stores the url so logging in returns them to it.
         */
        if (! auth()->check()) {
            return redirect()->guest(route('login'));
        }

        /*
         * 'warning', not 'error': HandleInertiaRequests shares success, warning, project and
         * materials, so the old 'error' key was flashed to a page that had no way to read it and a
         * non-admin was bounced to '/' with no explanation at all.
         */
        return redirect('/')->with('warning', 'Unauthorized access.');
    }

    /**
     * An admin who has proved their password has not yet proved they are the admin.
     *
     * Everything behind this middleware can read and change every business's data, so a password
     * alone - guessed, reused from another breach, or typed into a look-alike page - is not enough.
     * Not yet set up sends them to set it up, which is the only place they can go; set up but not
     * yet answered this session sends them to the challenge. $stage 'setup' is the setup page
     * itself, which must be reachable before there is anything to answer.
     */
    private function requireSecondFactor(Request $request, Closure $next, ?string $stage): Response
    {
        //Local development only. Keyed on the environment name, not a flag, so it cannot be carried into production by a copied .env
        if (app()->environment('local') || ! config('auth.admin_requires_two_factor')) {
            return $next($request);
        }

        $user = $request->user();

        if (! $user->hasTwoFactorEnabled()) {
            return $stage === 'setup'
                ? $next($request)
                : redirect()->route('admin.two-factor.setup')->with('warning', 'Set up two-factor authentication to use the admin area.');
        }

        if (self::hasPassedSecondFactor($request)) {
            return $next($request);
        }

        return redirect()->guest(route('two-factor.challenge'));
    }

    public static function hasPassedSecondFactor(Request $request): bool
    {
        return $request->user() !== null
            && $request->hasSession()
            && $request->session()->get('two_factor_passed_for') === $request->user()->id;
    }
}
