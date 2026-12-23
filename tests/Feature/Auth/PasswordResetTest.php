<?php

use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Notification;

test('reset password link screen can be rendered', function () {
    $response = $this->get('/forgot-password');

    $response->assertStatus(200);
});

test('reset password link can be requested', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class);
});

test('reset password screen can be rendered', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) {
        $response = $this->get('/reset-password/'.$notification->token);

        $response->assertStatus(200);

        return true;
    });
});

test('password can be reset with valid token', function () {
    Notification::fake();

    $user = User::factory()->create();

    $this->post('/forgot-password', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, function ($notification) use ($user) {
        $response = $this->post('/reset-password', [
            'token' => $notification->token,
            'email' => $user->email,
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $response
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('login'));

        return true;
    });
});

test('the reset form answers the same whether or not the address has an account', function () {
    Notification::fake();
    $user = User::factory()->create();

    $known = $this->post('/forgot-password', ['email' => $user->email]);
    $unknown = $this->post('/forgot-password', ['email' => 'nobody@nowhere.example']);
    //A second ask inside the broker's throttle window must not read differently either
    $again = $this->post('/forgot-password', ['email' => $user->email]);

    foreach ([$known, $unknown, $again] as $r) {
        $r->assertSessionHasNoErrors();
        expect($r->getSession()->get('status'))->toBe($known->getSession()->get('status'));
    }

    Notification::assertNotSentTo(User::factory()->make(['email' => 'nobody@nowhere.example']), ResetPassword::class);
});

test('a reset refusal does not say whether the address has an account', function () {
    $user = User::factory()->create();

    $badToken = $this->post('/reset-password', [
        'token' => 'nope', 'email' => $user->email,
        'password' => 'password', 'password_confirmation' => 'password',
    ]);
    $noUser = $this->post('/reset-password', [
        'token' => 'nope', 'email' => 'nobody@nowhere.example',
        'password' => 'password', 'password_confirmation' => 'password',
    ]);

    expect(session('errors')->get('email'))->not->toBeEmpty();
    $badToken->assertSessionHasErrors('email');
    $noUser->assertSessionHasErrors('email');
    expect($noUser->getSession()->get('errors')->get('email'))
        ->toBe($badToken->getSession()->get('errors')->get('email'));
});
