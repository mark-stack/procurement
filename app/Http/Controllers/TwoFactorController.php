<?php

namespace App\Http\Controllers;

use App\Support\Totp;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Two-factor for the platform admin: set it up, answer it at sign-in, replace the recovery codes.
 *
 * Enforced by AdminMiddleware, not here - these are only the screens. The panel, Telescope and
 * impersonation all ask the same question of the session.
 */
class TwoFactorController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    public function challenge(Request $request): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() || ! $user->hasTwoFactorEnabled()) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/TwoFactorChallenge');
    }

    public function verify(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->isAdmin() || ! $user->hasTwoFactorEnabled()) {
            return redirect()->route('dashboard');
        }

        $request->validate([
            'code' => ['nullable', 'string', 'max:32'],
            'recovery_code' => ['nullable', 'string', 'max:32'],
        ]);

        //Per user, not per address: whoever is answering this already holds the password
        $key = 'two-factor:'.$user->id;

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            throw ValidationException::withMessages([
                'code' => 'Too many attempts. Try again in '.RateLimiter::availableIn($key).' seconds.',
            ]);
        }

        if ($this->accepted($request, $user)) {
            RateLimiter::clear($key);

            $request->session()->regenerate();
            $request->session()->put('two_factor_passed_for', $user->id);

            return redirect()->intended(route('admin.users.index'));
        }

        RateLimiter::hit($key, 300);

        throw ValidationException::withMessages([
            'code' => 'That code is not valid.',
        ]);
    }

    public function setup(Request $request): Response
    {
        $user = $request->user();

        if ($user->hasTwoFactorEnabled()) {
            return Inertia::render('AdminTwoFactorSetup', [
                'enabled' => true,
                'secret' => null,
                'uri' => null,
                'recoveryCodes' => $request->session()->get('two_factor_new_codes'),
                'recoveryCodesLeft' => count($user->two_factor_recovery_codes ?? []),
            ]);
        }

        $secret = $request->session()->get('two_factor_pending_secret');

        if (! $secret) {
            $secret = Totp::generateSecret();
            $request->session()->put('two_factor_pending_secret', $secret);
        }

        return Inertia::render('AdminTwoFactorSetup', [
            'enabled' => false,
            'secret' => $secret,
            'uri' => Totp::uri($secret, $user->email, config('app.name')),
            'recoveryCodes' => null,
            'recoveryCodesLeft' => 0,
        ]);
    }

    /**
     * Switch it on, but only once a code from the app has been read back: a secret that was never
     * proved to work would lock the admin out of the panel on the next sign-in.
     */
    public function confirm(Request $request): RedirectResponse
    {
        $user = $request->user();
        $secret = $request->session()->get('two_factor_pending_secret');

        $request->validate(['code' => ['required', 'string', 'max:32']]);

        $step = $secret && ! $user->hasTwoFactorEnabled() ? Totp::verify($secret, (string) $request->code) : null;

        if ($step === null) {
            throw ValidationException::withMessages(['code' => 'That code is not valid. Check the key was entered in the app and try again.']);
        }

        $codes = $this->newRecoveryCodes();

        $user->forceFill([
            'two_factor_secret' => $secret,
            'two_factor_recovery_codes' => $codes,
            'two_factor_confirmed_at' => now(),
            'two_factor_last_step' => $step,
        ])->save();

        $request->session()->forget('two_factor_pending_secret');
        $request->session()->put('two_factor_passed_for', $user->id);
        $request->session()->flash('two_factor_new_codes', $codes);

        return redirect()->route('admin.two-factor.setup');
    }

    public function regenerateRecoveryCodes(Request $request): RedirectResponse
    {
        $codes = $this->newRecoveryCodes();

        $request->user()->forceFill(['two_factor_recovery_codes' => $codes])->save();

        $request->session()->flash('two_factor_new_codes', $codes);

        return redirect()->route('admin.two-factor.setup');
    }

    private function accepted(Request $request, $user): bool
    {
        if (filled($request->recovery_code)) {
            $given = Str::lower(trim((string) $request->recovery_code));
            $codes = $user->two_factor_recovery_codes ?? [];

            foreach ($codes as $i => $code) {
                if (hash_equals($code, $given)) {
                    //Single use
                    unset($codes[$i]);
                    $user->forceFill(['two_factor_recovery_codes' => array_values($codes)])->save();

                    return true;
                }
            }

            return false;
        }

        $step = Totp::verify($user->two_factor_secret, (string) $request->code, $user->two_factor_last_step);

        if ($step === null) {
            return false;
        }

        $user->forceFill(['two_factor_last_step' => $step])->save();

        return true;
    }

    /**
     * @return list<string>
     */
    private function newRecoveryCodes(): array
    {
        return collect(range(1, 8))
            ->map(fn () => Str::lower(Str::random(5).'-'.Str::random(5)))
            ->all();
    }
}
