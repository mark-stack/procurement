<?php

use App\Support\Totp;
use Illuminate\Support\Facades\Auth;

beforeEach(function () {
    config(['auth.admin_requires_two_factor' => true]);
});

function adminWithTwoFactor(): array
{
    $admin = createUser(1, createBusiness('Business A'), true, true);
    $secret = Totp::generateSecret();
    $admin->forceFill([
        'two_factor_secret' => $secret,
        'two_factor_recovery_codes' => ['abcde-fghij', 'klmno-pqrst'],
        'two_factor_confirmed_at' => now(),
    ])->save();

    return [$admin, $secret];
}

it('matches the RFC 6238 test vectors', function () {
    //RFC 6238 appendix B, SHA-1, secret "12345678901234567890", last six digits of the 8-digit values
    $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    expect(Totp::codeAt($secret, intdiv(59, 30)))->toBe('287082')
        ->and(Totp::codeAt($secret, intdiv(1111111109, 30)))->toBe('081804')
        ->and(Totp::codeAt($secret, intdiv(2000000000, 30)))->toBe('279037');
});

it('would be a disaster if an admin without a second factor could reach the panel', function () {
    $admin = createUser(1, createBusiness('Business A'), true, true);

    $this->actingAs($admin)->get(route('admin.users.index'))
        ->assertRedirect(route('admin.two-factor.setup'));
});

it('would be a disaster if the password alone opened the panel for an admin with two-factor on', function () {
    [$admin] = adminWithTwoFactor();

    foreach ([route('admin.users.index'), route('proof'), route('measures.index')] as $url) {
        $this->actingAs($admin)->get($url)->assertRedirect(route('two-factor.challenge'));
    }

    $this->actingAs($admin)->post(route('admin.impersonate', createUser(2, $admin->business, false, true)))
        ->assertRedirect(route('two-factor.challenge'));
});

it('opens the panel after a valid code, and only once per code', function () {
    [$admin, $secret] = adminWithTwoFactor();
    $code = Totp::codeAt($secret, intdiv(time(), 30));

    $this->actingAs($admin)->post(route('two-factor.verify'), ['code' => $code])
        ->assertSessionHasNoErrors();
    $this->get(route('admin.users.index'))->assertOk();

    //The same code from a second session is a replay
    $this->flushSession();
    $this->actingAs($admin->fresh())->post(route('two-factor.verify'), ['code' => $code])
        ->assertSessionHasErrors('code');
    $this->get(route('admin.users.index'))->assertRedirect(route('two-factor.challenge'));
});

it('refuses a wrong code and locks out after five', function () {
    [$admin] = adminWithTwoFactor();

    foreach (range(1, 5) as $i) {
        $this->actingAs($admin)->post(route('two-factor.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');
    }

    //Even the right one is refused while locked
    $right = Totp::codeAt($admin->two_factor_secret, intdiv(time(), 30));
    $this->actingAs($admin)->post(route('two-factor.verify'), ['code' => $right])
        ->assertSessionHasErrors('code');
    $this->get(route('admin.users.index'))->assertRedirect(route('two-factor.challenge'));
});

it('accepts a recovery code once', function () {
    [$admin] = adminWithTwoFactor();

    $this->actingAs($admin)->post(route('two-factor.verify'), ['recovery_code' => 'ABCDE-FGHIJ'])
        ->assertSessionHasNoErrors();
    $this->get(route('admin.users.index'))->assertOk();

    expect($admin->fresh()->two_factor_recovery_codes)->toBe(['klmno-pqrst']);

    $this->flushSession();
    $this->actingAs($admin->fresh())->post(route('two-factor.verify'), ['recovery_code' => 'abcde-fghij'])
        ->assertSessionHasErrors('code');
});

it('turns two-factor on only when the app has proved it holds the secret', function () {
    $admin = createUser(1, createBusiness('Business A'), true, true);

    $this->actingAs($admin)->get(route('admin.two-factor.setup'))->assertOk();
    $secret = session('two_factor_pending_secret');

    $this->post(route('admin.two-factor.confirm'), ['code' => '000000'])->assertSessionHasErrors('code');
    expect($admin->fresh()->hasTwoFactorEnabled())->toBeFalse();

    $this->post(route('admin.two-factor.confirm'), ['code' => Totp::codeAt($secret, intdiv(time(), 30))])
        ->assertSessionHasNoErrors();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeTrue()
        ->and($admin->fresh()->two_factor_recovery_codes)->toHaveCount(8);
    $this->get(route('admin.users.index'))->assertOk();
});

it('would be a disaster if a hijacked session could swap the secret of an admin who has two-factor', function () {
    [$admin] = adminWithTwoFactor();

    $this->actingAs($admin)->get(route('admin.two-factor.setup'))->assertRedirect(route('two-factor.challenge'));
    $this->post(route('admin.two-factor.confirm'), ['code' => '123456'])->assertRedirect(route('two-factor.challenge'));
});

it('would be a disaster if the secret reached the browser', function () {
    [$admin, $secret] = adminWithTwoFactor();

    expect($admin->toArray())->not->toHaveKeys(['two_factor_secret', 'two_factor_recovery_codes'])
        ->and(json_encode($admin))->not->toContain($secret);
});

it('keeps the admin through impersonating and back', function () {
    [$admin, $secret] = adminWithTwoFactor();
    $target = createUser(2, $admin->business, false, true);

    $this->actingAs($admin)->withSession([
        'two_factor_passed_for' => $admin->id,
        'auth.password_confirmed_at' => time(),
    ])->post(route('admin.impersonate', $target));
    $this->assertAuthenticatedAs($target);

    $this->post(route('admin.stop.impersonating'));
    $this->assertAuthenticatedAs($admin);
    $this->get(route('admin.users.index'))->assertOk();
});

it('lets the console remove a lost second factor, and only for an admin', function () {
    [$admin] = adminWithTwoFactor();
    $other = createUser(2, $admin->business, false, true);

    $this->artisan('admin:reset-two-factor', ['email' => $other->email])->assertFailed();
    $this->artisan('admin:reset-two-factor', ['email' => $admin->email])->assertSuccessful();

    expect($admin->fresh()->hasTwoFactorEnabled())->toBeFalse();
});

it('does not ask a non-admin for anything', function () {
    $user = createUser(1, createBusiness('Business A'), false, true);

    $this->actingAs($user)->get(route('two-factor.challenge'))->assertRedirect(route('dashboard'));
    $this->actingAs($user)->get(route('admin.users.index'))->assertRedirect('/');
});
