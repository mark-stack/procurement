<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use function Illuminate\Support\defer;
use Inertia\Inertia;
use Inertia\Response;

class PasswordResetLinkController extends Controller
{
    /**
     * Display the password reset link request view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/ForgotPassword', [
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming password reset link request.
     */
    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => 'required|email',
        ]);

        /*
         * The same answer whether or not the address has an account.
         *
         * The broker's own statuses were being shown: "We can't find a user with that email address"
         * for an unknown one and "Please wait before retrying" for a known one inside a minute, so
         * the form was an oracle for who has an account here - and an account here is a company's
         * cutting lists. The outcome is no longer read at all.
         *
         * The send is deferred until the response has gone. Building the token and handing the mail
         * to the mailer takes longer than doing nothing, so a known address answered measurably
         * slower than an unknown one; now both return having done the same work. A failure in the
         * send is reported, not shown, for the same reason.
         *
         * defer() is imported from Illuminate\Support, not left to resolve as the global helper. The
         * production server has ext-swoole loaded, which registers its own global defer() that only
         * works inside a coroutine; Laravel's helper is guarded by function_exists, so Swoole's won.
         * Under FPM it threw "API must be called in the coroutine" and killed the worker (a 502).
         */
        $credentials = $request->only('email');

        defer(fn () => Password::sendResetLink($credentials));

        return back()->with('status', 'If that address has an account, we have emailed a link to reset the password.');
    }
}
