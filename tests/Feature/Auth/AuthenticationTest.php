<?php

use App\Models\User;
use Database\Factories\UserFactory;

test('login screen can be rendered', function () {
    $response = $this->get('/login');

    $response->assertStatus(200);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => UserFactory::PASSWORD,
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('users can not authenticate with invalid password', function () {
    $user = User::factory()->create();

    $this->post('/login', [
        'email' => $user->email,
        'password' => 'wrong-password',
    ]);

    $this->assertGuest();
});

test('users can logout', function () {
    $business = createBusiness('admin');
    $user = createUser(1, $business, false, true);

    $response = $this->actingAs($user)->post(route('logout'));

    $this->assertGuest();
    $response->assertRedirect('/');
});

test('a wrong password and an unknown address get the same refusal', function () {
    $user = User::factory()->create();

    $wrong = $this->post('/login', ['email' => $user->email, 'password' => 'wrong-password']);
    $unknown = $this->post('/login', ['email' => 'nobody@nowhere.example', 'password' => 'wrong-password']);

    expect($unknown->getSession()->get('errors')->get('email'))
        ->toBe($wrong->getSession()->get('errors')->get('email'));
});

test('login is throttled per client, not only per address', function () {
    foreach (range(1, 21) as $i) {
        $response = $this->post('/login', ['email' => "guess{$i}@nowhere.example", 'password' => 'x']);
    }

    $response->assertStatus(429);
});
