<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use App\Notifications\NewUserEmail;
use App\Notifications\RegistrationAttemptedEmail;
use App\Rules\BusinessEmailDomain;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RegisteredUserController extends Controller
{
    /**
     * Display the registration view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Register');
    }

    /**
     * Handle an incoming registration request.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function store(Request $request): RedirectResponse
    {
        /*
         * Normalised before validating. The lowercase rule used to reject Bob@Acme.com outright, and
         * the domain is the tenancy key, so the address is folded here rather than argued about.
         */
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => [
                'required',
                'string',
                'lowercase',
                //A domain that cannot receive mail cannot own a business or start a trial. Production only: tests and dev use made-up domains
                app()->environment('production') ? 'email:rfc,dns' : 'email',
                'max:255',
                new BusinessEmailDomain,
            ],
            'password' => ['required', 'confirmed', Rules\Password::defaults()],
        ]);

        /*
         * Not 'unique' in the rules above, which told anyone who asked that an address has an account.
         * A registration for an address that already has one now looks, to the caller, exactly like
         * one that worked; the owner of the address is told instead. See refuseQuietly().
         */
        if (User::query()->where('email', $request->email)->exists()) {
            return $this->refuseQuietly($request);
        }

        /*
         * The user was created first and given its business in a second save. If
         * anything between the two failed, the user was left with a null business_id
         * permanently, which then took down the whole admin users list.
         */
        try {
            $user = $this->createUser($request);
        } catch (UniqueConstraintViolationException) {
            //Lost a race with the same address registering twice at once: the same answer as above
            return $this->refuseQuietly($request);
        }

        /*
         * Admin notify. By the flag rather than by the configured address: the address stopped
         * deciding who the admin is in the 2026_09_30 migration, and a lookup that still asked the
         * old question would mail whoever currently holds that email instead of the admin.
         *
         * Every admin, not first(). A signup is the start of work only we can do - the templates
         * that let this business import anything - so the notice has to reach whoever is going to
         * do it. With one admin these are the same query; the day a second one exists, first()
         * silently picks by id and the other never hears about a customer at all.
         */
        $admins = User::query()->where('is_admin', true)->get();

        if ($admins->isNotEmpty()) {
            $message = $user->isMembershipPending()
                ? 'A new user signed up on a domain that is not approved yet, and is waiting for you to approve it at /admin/domain-reviews:'
                : 'A new user signed up:';
            Notification::send($admins, new NewUserEmail($user, $message));
        }

        /*
         * Colleague notify happens on verification, not here. A business is every user whose email
         * domain matched, so this line put a stranger in every real employee's bell as their
         * colleague on the strength of an address nobody had checked. See
         * App\Listeners\AnnounceVerifiedColleague.
         */

        /*
         * Not logged in. The person who registered used to be signed straight in and sent to the
         * dashboard, which is the one visible difference between "that worked" and "that address
         * already has an account". Both now end the same way - back at the login screen, told to
         * check their email - and the account is opened by signing in after the address is verified,
         * which the dashboard demanded anyway.
         *
         * The mail is sent in a try: the account is committed, and a mail failure used to return a
         * 500 to someone who owned an account they could not reach. It is reported, and they can
         * resend from the verification notice once signed in.
         */
        try {
            event(new Registered($user));
        } catch (\Throwable $e) {
            report($e);
        }

        return $this->registeredResponse();
    }

    /**
     * The business for this domain, and whether this registration just made it.
     *
     * businesses.domain is unique, so two people registering at one company in the same instant get
     * one business between them: the loser's insert is refused and it reads the winner's row.
     *
     * @return array{0: Business, 1: bool}
     */
    private function businessFor(string $domain): array
    {
        $existing = Business::query()->where('domain', $domain)->first();

        if ($existing !== null) {
            return [$existing, false];
        }

        try {
            return [Business::query()->create(['domain' => $domain, 'name' => $domain]), true];
        } catch (UniqueConstraintViolationException) {
            return [Business::query()->where('domain', $domain)->firstOrFail(), false];
        }
    }

    /**
     * Create the user and find or create its business, in one transaction.
     */
    private function createUser(Request $request): User
    {
        return DB::transaction(function () use ($request) {
            //Create user
            $user = User::create([
                'name' => $request->name,
                'email' => $request->email,
                'password' => Hash::make($request->password),
            ]);

            //Find or Create business
            $domain = $user->getDomainFromEmail();

            /*
             * Unreachable behind the email rules above, and a guard rather than a check: a null
             * domain used to be passed straight to firstOrCreate, which created one nameless
             * business and then pooled every later unreadable address into it. Refusing the
             * registration is the only safe answer - there is no domain, so there is no business
             * this person can be said to belong to.
             */
            if ($domain === null) {
                throw ValidationException::withMessages([
                    'email' => 'Please use your work email address.',
                ]);
            }

            [$business, $founded] = $this->businessFor($domain);

            /*
             * Joining a business whose domain no admin has approved holds the account out of that
             * business's data until one does - see EnsureMembershipApproved. The person who founds a
             * domain is never held, they share nothing with anyone, and neither is anyone joining a
             * domain that has already been approved.
             */
            if (! $founded && $business->domain_approved_at === null) {
                $user->membership_pending_since = now();
            }

            /*
             * A new business is given no templates. Its uploads are matched against its own
             * templates and nothing else, so it can import nothing until an admin records one -
             * which is the workflow: the customer emails us the reports they export, and we
             * build a template per report on /admin/businesses/{business}/templates.
             *
             * A shared starting set was tried and is deliberately gone: four Tekla reports that
             * fit one customer's export settings are not what the next customer's file looks
             * like, and a template that half-matches reads columns off the wrong offsets.
             */

            //Assign business to user
            $user->business_id = $business->id;
            $user->save();

            return $user;
        });
    }

    /**
     * An address that already has an account.
     *
     * Costs what a real registration costs - the password is hashed, as it would have been - so the
     * response time does not say which of the two happened, and mails the account's owner. One mail
     * an hour per address, so this cannot be used to flood somebody's inbox.
     */
    private function refuseQuietly(Request $request): RedirectResponse
    {
        Hash::make((string) $request->password);

        $user = User::query()->where('email', $request->email)->first();

        if ($user && Cache::add('registration-attempt-mail:'.sha1($user->email), true, now()->addHour())) {
            try {
                $user->notify(new RegistrationAttemptedEmail);
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $this->registeredResponse();
    }

    private function registeredResponse(): RedirectResponse
    {
        return redirect()->route('login')->with('status', 'Thanks. Check your email to confirm your address, then sign in.');
    }
}
