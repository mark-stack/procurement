<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('lets an admin deactivate a leaver, who is then signed out and cannot sign back in', function () {
    $business = createBusiness('biz');
    $leaver = createUser(1, $business, false, true);
    $admin = createUser(2, createBusiness('platform'), true, true);

    $this->actingAs($admin)
        ->post(route('admin.users.deactivate', $leaver))
        ->assertRedirect();

    expect($leaver->fresh()->isDeactivated())->toBeTrue();

    //The session they already hold ends on its next request
    auth()->logout();
    $this->actingAs($leaver->fresh())->get(route('dashboard'))->assertRedirect(route('login'));

    //And the password no longer opens the door
    $leaver->update(['password' => bcrypt('a-long-passphrase-1')]);
    $this->post(route('login'), ['email' => $leaver->email, 'password' => 'a-long-passphrase-1'])
        ->assertSessionHasErrors('email');
    $this->assertGuest();

    $this->actingAs($admin)->post(route('admin.users.reactivate', $leaver))->assertRedirect();
    expect($leaver->fresh()->isDeactivated())->toBeFalse();
});

it('does not let anybody but an admin deactivate a colleague, nor an admin be deactivated', function () {
    $business = createBusiness('biz');
    $user = createUser(1, $business, false, true);
    $colleague = createUser(2, $business, false, true);
    $admin = createUser(3, createBusiness('platform'), true, true);

    $this->actingAs($user)->post(route('admin.users.deactivate', $colleague))->assertRedirect();
    expect($colleague->fresh()->deactivated_at)->toBeNull();

    $this->actingAs($admin)->post(route('admin.users.deactivate', $admin));
    expect($admin->fresh()->deactivated_at)->toBeNull();
});

it('leaves a deactivated person out of the colleague picker', function () {
    $business = createBusiness('biz');
    $user = createUser(1, $business, false, true);
    $gone = createUser(2, $business, false, true);
    $gone->forceFill(['deactivated_at' => now()])->save();

    expect(collect($user->colleagueOptions())->pluck('id'))->not->toContain($gone->id);
});
