<?php

use App\Models\Business;
use App\Models\User;
use App\Rules\BusinessEmailDomain;
use Illuminate\Support\Facades\Validator;

test('registration screen can be rendered', function () {
    $response = $this->get('/register');

    $response->assertStatus(200);
});

test('new users can register', function () {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->assertGuest();
    $response->assertRedirect(route('login'));
    expect(User::where('email', 'test@example.com')->exists())->toBeTrue();
});

/*
 * The domain is the tenancy key, so who is let through it decides who can read whose work.
 */
test('colleagues on one domain join the one business', function () {
    $this->post('/register', [
        'name' => 'First Estimator',
        'email' => 'sam@acmesteel.com.au',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->post('/logout');

    $this->post('/register', [
        'name' => 'Second Estimator',
        'email' => 'jo@acmesteel.com.au',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(Business::where('domain', 'acmesteel.com.au')->count())->toBe(1);
    expect(User::where('email', 'sam@acmesteel.com.au')->value('business_id'))
        ->toBe(User::where('email', 'jo@acmesteel.com.au')->value('business_id'));
});

test('two companies get two businesses', function () {
    $this->post('/register', [
        'name' => 'Acme',
        'email' => 'sam@acmesteel.com.au',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $this->post('/logout');

    $this->post('/register', [
        'name' => 'Bolt Co',
        'email' => 'sam@boltco.com.au',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(User::where('email', 'sam@acmesteel.com.au')->value('business_id'))
        ->not->toBe(User::where('email', 'sam@boltco.com.au')->value('business_id'));
});

/*
 * Two strangers who both use Gmail are not colleagues. Letting them register would put them in
 * one "gmail.com" business, reading each other's cutting lists and sharing one free trial.
 */
test('a personal email address cannot register', function (string $email) {
    $response = $this->post('/register', [
        'name' => 'Sole Trader',
        'email' => $email,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasErrors('email');
    $this->assertGuest();

    expect(User::where('email', $email)->exists())->toBeFalse();
    expect(Business::count())->toBe(0);
})->with([
    'consumer webmail' => 'sam@gmail.com',
    'webmail, other spelling' => 'sam@googlemail.com',
    'microsoft' => 'sam@outlook.com',
    'apple' => 'sam@icloud.com',
    'an australian isp' => 'sam@bigpond.com.au',
    'another australian isp' => 'sam@optusnet.com.au',
    'throwaway' => 'sam@mailinator.com',
    'a regional microsoft domain' => 'sam@hotmail.co.nz',
    'a regional yahoo domain' => 'sam@yahoo.co.nz',
    'a new zealand isp' => 'sam@xtra.co.nz',
    'an apple hide-my-email relay' => 'sam@privaterelay.appleid.com',
]);

test('the refusal names the provider it refused', function () {
    $response = $this->post('/register', [
        'name' => 'Sole Trader',
        'email' => 'sam@gmail.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasErrors([
        'email' => 'Please use your work email address. gmail.com is a personal email provider, and an account here is shared by everyone at your company.',
    ]);
});

/*
 * A development machine is typing whatever a form filler invented, and there is nobody there to
 * share a business with. See config/registration.php.
 */
test('an allowed domain gets through the check', function () {
    config(['registration.allowed_email_domains' => ['mailinator.com']]);

    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'sam@mailinator.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors();
    expect(User::where('email', $email ?? 'sam@mailinator.com')->exists())->toBeTrue();
});

test('allowing one domain does not allow the rest', function () {
    config(['registration.allowed_email_domains' => ['mailinator.com']]);

    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => 'sam@gmail.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

/*
 * The whole check is what keeps two unrelated companies out of one business, so a stray line in a
 * deployed .env - a copied file, a reused deployment template - must not be able to switch it off.
 *
 * Against the rule rather than the route, because moving the app into production also switches CSRF
 * verification back on and the post would be refused at the door for an unrelated reason.
 */
test('the allowance is ignored in production', function () {
    config(['registration.allowed_email_domains' => ['mailinator.com']]);

    $validate = fn () => Validator::make(
        ['email' => 'sam@mailinator.com'],
        ['email' => [new BusinessEmailDomain]],
    )->fails();

    expect($validate())->toBeFalse();

    app()->detectEnvironment(fn () => 'production');

    expect($validate())->toBeTrue();
});

/*
 * A company domain that happens to contain a blocked one as a substring is still a company.
 */
test('a company domain that merely resembles a blocked one is allowed', function (string $email) {
    $response = $this->post('/register', [
        'name' => 'Test User',
        'email' => $email,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors();
    expect(User::where('email', $email ?? 'sam@mailinator.com')->exists())->toBeTrue();
})->with([
    'gmail in the name' => 'sam@gmailers.com.au',
    'a real company on a long tld' => 'sam@steelworks.international',
    'a subdomain of its own' => 'sam@mail.acmesteel.com.au',
]);

/*
 * The domain used to come from an unanchored regex with the TLD capped at six letters, so
 * shop.international matched only as far as "shop.intern" and the business was named after a
 * domain nobody owns - which a genuine shop.intern would then have been merged into.
 */
test('a long top-level domain is not truncated', function () {
    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'sam@steelworks.international',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect(Business::where('domain', 'steelworks.international')->exists())->toBeTrue();
    expect(Business::where('domain', 'steelworks.intern')->exists())->toBeFalse();
});

test('the domain is read from the last at sign, and lower-cased', function (?string $email, ?string $expected) {
    expect(User::domainFromEmail($email))->toBe($expected);
})->with([
    ['sam@acmesteel.com.au', 'acmesteel.com.au'],
    ['SAM@AcmeSteel.com.au', 'acmesteel.com.au'],
    ['sam@steelworks.international', 'steelworks.international'],
    ['"odd@local"@acmesteel.com.au', 'acmesteel.com.au'],
    ['sam+quotes@acmesteel.com.au', 'acmesteel.com.au'],
    ['nodomain', null],
    ['sam@localhost', null],
    ['sam@', null],
    ['', null],
    [null, null],
]);

it('would be a disaster if an unverified registrant were handed the business they joined', function () {
    /**
     * Registration finds the Business by email domain and logs the user straight in - that is the
     * feature, a second estimator signs up and is already in the right place. It also means anyone
     * who types name@somefabricator.com.au is inside that tenant before proving they can read the
     * mailbox, and the shared Inertia prop used to hand them the whole business row on the very next
     * response: among its columns, what the company pays its people and its steel merchant.
     *
     * Nothing about the business until the address is confirmed, and named fields after that.
     */
    $victim = Business::query()->create([
        'name' => 'Acme Steel',
        'domain' => 'acmesteel.test',
        'labour_rate_per_hour' => 137.50,
        'material_cost_per_tonne' => 2450.00,
    ]);

    $this->post('/register', [
        'name' => 'Outsider',
        'email' => 'outsider@acmesteel.test',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $outsider = User::query()->where('email', 'outsider@acmesteel.test')->firstOrFail();

    expect($outsider->business_id)->toBe($victim->id)
        ->and($outsider->hasVerifiedEmail())->toBeFalse();

    $this->actingAs($outsider)
        ->get(route('verification.notice'))
        ->assertStatus(200)
        ->assertInertia(fn ($page) => $page->where('auth.business', null));
});

it('shares only the named business fields once the address is verified', function () {
    $business = createBusiness('acmesteel');
    $business->labour_rate_per_hour = 137.50;
    $business->material_cost_per_tonne = 2450.00;
    $business->stripe_id = 'cus_secret';
    $business->save();

    $user = createUser(1, $business, false, true);

    //projects.index, not dashboard - the dashboard is only ever a redirect to it
    $this->actingAs($user)
        ->get(route('dashboard'))
        ->assertStatus(200)
        ->assertInertia(fn ($page) => $page
            //What the modals branch on, and enough to identify the company
            ->where('auth.business.allow_custom_products', false)
            ->where('auth.business.domain', 'acmesteel.com')
            //What the browser has no use for: the cost model and the payment provider's ids
            ->missing('auth.business.labour_rate_per_hour')
            ->missing('auth.business.material_cost_per_tonne')
            ->missing('auth.business.stripe_id')
            ->missing('auth.business.pm_last_four')
        );
});

it('would be a disaster if a colleague were announced before they verified', function () {
    /**
     * The announcement named a stranger as a colleague in every real employee's bell, on the
     * strength of an address nobody had checked. See App\Listeners\AnnounceVerifiedColleague - and
     * NotificationBellTest, which pins down that verifying still announces them.
     */
    $business = createBusiness('acmesteel');
    $existing = createUser(1, $business, false, true);

    $this->post('/register', [
        'name' => 'Outsider',
        'email' => 'outsider@'.$business->domain,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    expect($existing->notifications()->count())->toBe(0);
});

test('an uppercase email is folded rather than refused', function () {
    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'Bob@Acme-Steel.example',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect();

    expect(User::where('email', 'bob@acme-steel.example')->exists())->toBeTrue();
});

test('registration is throttled per address', function () {
    foreach (range(1, 7) as $i) {
        $response = $this->post('/register', ['name' => 'x', 'email' => 'bad', 'password' => 'x']);
    }

    $response->assertStatus(429);
});

test('a failed verification mail does not strand the new account', function () {
    \Illuminate\Support\Facades\Event::listen(
        \Illuminate\Auth\Events\Registered::class,
        fn () => throw new RuntimeException('smtp down'),
    );

    $this->post('/register', [
        'name' => 'Test User',
        'email' => 'test@mailfail.example',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertRedirect(route('login'));

    expect(User::where('email', 'test@mailfail.example')->exists())->toBeTrue();
});


/*
 * An address that already has an account must look, to the person typing it, exactly like one that
 * does not - otherwise the form is a free list of who is a customer.
 */
test('registering an address that already has an account looks like any other registration', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $existing = User::factory()->create(['email' => 'sam@acmesteel.com.au']);

    $fresh = $this->post('/register', [
        'name' => 'New', 'email' => 'jo@acmesteel.com.au',
        'password' => 'password', 'password_confirmation' => 'password',
    ]);
    $repeat = $this->post('/register', [
        'name' => 'Imposter', 'email' => 'sam@acmesteel.com.au',
        'password' => 'password', 'password_confirmation' => 'password',
    ]);

    expect($repeat->getTargetUrl())->toBe($fresh->getTargetUrl());
    expect($repeat->getSession()->get('status'))->toBe($fresh->getSession()->get('status'));
    $repeat->assertSessionHasNoErrors();
    $this->assertGuest();

    //Nothing was created or changed, and the owner was told instead
    expect(User::where('email', 'sam@acmesteel.com.au')->count())->toBe(1);
    expect($existing->fresh()->name)->toBe($existing->name);
    \Illuminate\Support\Facades\Notification::assertSentTo($existing, \App\Notifications\RegistrationAttemptedEmail::class);
});

test('the owner of an address is mailed once an hour however often it is registered', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $existing = User::factory()->create(['email' => 'sam@acmesteel.com.au']);

    foreach (range(1, 3) as $i) {
        $this->post('/register', [
            'name' => 'x', 'email' => 'sam@acmesteel.com.au',
            'password' => 'password', 'password_confirmation' => 'password',
        ]);
    }

    \Illuminate\Support\Facades\Notification::assertSentToTimes($existing, \App\Notifications\RegistrationAttemptedEmail::class, 1);
});
