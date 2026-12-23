<?php

use App\Models\User;

it('turns a signed-out visitor away from the admin dashboard', function () {
    $this->get('/admin')->assertRedirect();
});

it('turns a non-admin away from the admin dashboard', function () {
    $this->actingAs(User::factory()->create())->get('/admin')->assertRedirect();
});

it('shows an admin the dashboard with the four work queues', function () {
    $admin = createUser(900, createBusiness('platform'), true, true);

    $this->actingAs($admin)->get('/admin')
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('AdminDashboard')
            ->has('tasks', 4)
            ->has('totals')
            ->has('recent'));
});
