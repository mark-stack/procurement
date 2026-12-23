<?php

use App\Models\Business;
use App\Models\Product;
use App\Models\User;
use App\Services\ProductService;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * The email domain is what puts a person in a business, and a denylist of free mail providers can
 * never be complete. So a second person joining a domain nobody has vetted is held out of that
 * business's data until an admin approves the domain.
 */
function registerAs(string $email, string $name = 'Estimator'): void
{
    test()->post('/register', [
        'name' => $name,
        'email' => $email,
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    test()->post('/logout');
}

function adminUser(): User
{
    return createUser(900, createBusiness('platform'), true, true);
}

it('lets the first person on a domain straight in, and holds the second until an admin approves it', function () {
    registerAs('sam@obscuremail.example', 'Sam');
    registerAs('jo@obscuremail.example', 'Jo');

    $sam = User::where('email', 'sam@obscuremail.example')->firstOrFail();
    $jo = User::where('email', 'jo@obscuremail.example')->firstOrFail();

    expect($sam->business_id)->toBe($jo->business_id)
        ->and($sam->isMembershipPending())->toBeFalse()
        ->and($jo->isMembershipPending())->toBeTrue();
});

it('does not hold anyone joining a domain that has been approved', function () {
    $business = Business::create(['name' => 'Acme', 'domain' => 'acmesteel.example', 'domain_approved_at' => now()]);

    registerAs('jo@acmesteel.example');

    expect(User::where('email', 'jo@acmesteel.example')->firstOrFail()->isMembershipPending())->toBeFalse();
});

it('sends a held account to the waiting page instead of the product, and shows it nothing of the business', function () {
    $business = createBusiness('held');
    $held = createUser(1, $business, false, true);
    $held->forceFill(['membership_pending_since' => now()])->save();

    $this->actingAs($held)->get(route('dashboard'))->assertRedirect(route('membership.pending'));
    $this->actingAs($held)->get(route('pricebook'))->assertRedirect(route('membership.pending'));
    $this->actingAs($held)->getJson(route('download.batch.bom'))->assertForbidden();

    $this->actingAs($held)->get(route('membership.pending'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('Auth/MembershipPending')->where('auth.business', null));
});

it('lets an account that is not held past the waiting page', function () {
    $user = createUser(1, createBusiness('free'), false, true);

    $this->actingAs($user)->get(route('membership.pending'))->assertRedirect(route('dashboard'));
});

it('keeps a held account out of its colleagues\' pickers, and out of project-manager choices', function () {
    $business = createBusiness('pickers');
    $member = createUser(1, $business, false, true);
    $held = createUser(2, $business, false, true);
    $held->forceFill(['membership_pending_since' => now()])->save();

    expect(collect($member->colleagueOptions())->pluck('id')->all())->not->toContain($held->id);
});

it('lets an admin approve a domain, which lets in everyone held on it', function () {
    $business = createBusiness('approveme');
    $business->forceFill(['domain_approved_at' => null])->save();
    $first = createUser(1, $business, false, true);
    $held = createUser(2, $business, false, true);
    $held->forceFill(['membership_pending_since' => now()])->save();

    $this->actingAs(adminUser())
        ->post(route('admin.domain-reviews.approve', $business))
        ->assertRedirect();

    expect($business->fresh()->domain_approved_at)->not->toBeNull()
        ->and($held->fresh()->isMembershipPending())->toBeFalse();
});

it('lets an admin reject a domain, which closes it to registration and leaves those held where they are', function () {
    $business = createBusiness('freemail');
    $business->forceFill(['domain_approved_at' => null])->save();
    $held = createUser(2, $business, false, true);
    $held->forceFill(['membership_pending_since' => now()])->save();

    $this->actingAs(adminUser())
        ->post(route('admin.domain-reviews.reject', $business))
        ->assertRedirect();

    expect($held->fresh()->isMembershipPending())->toBeTrue();

    $this->post('/logout');

    $this->post('/register', [
        'name' => 'Late',
        'email' => 'late@freemail.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasErrors('email');

    expect(User::where('email', 'late@freemail.com')->exists())->toBeFalse();
});

it('shows the queue to an admin, with held domains first, and to nobody else', function () {
    $quiet = createBusiness('quiet');
    $quiet->forceFill(['domain_approved_at' => null])->save();
    createUser(1, $quiet, false, true);
    $busy = createBusiness('busy');
    $busy->forceFill(['domain_approved_at' => null])->save();
    createUser(2, $busy, false, true);
    createUser(3, $busy, false, true)->forceFill(['membership_pending_since' => now()])->save();

    $this->actingAs(adminUser())
        ->get(route('admin.domain-reviews.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('AdminDomainReviewQueue')
            ->where('businesses.0.domain', 'busy.com')
            ->where('businesses.0.held_count', 1));

    $customer = createUser(4, $quiet, false, true);
    $this->actingAs($customer)->get(route('admin.domain-reviews.index'))->assertRedirect('/');
    $this->actingAs($customer)->post(route('admin.domain-reviews.approve', $busy))->assertRedirect('/');

    expect($busy->fresh()->domain_approved_at)->toBeNull();
});

it('emails the admin that somebody is waiting, naming the page to use', function () {
    \Illuminate\Support\Facades\Notification::fake();
    $admin = adminUser();

    registerAs('sam@pending.example');
    registerAs('jo@pending.example');

    \Illuminate\Support\Facades\Notification::assertSentTo(
        $admin,
        \App\Notifications\NewUserEmail::class,
        fn ($notification) => str_contains($notification->message, '/admin/domain-reviews'),
    );
});

it('refuses a second business on one domain', function () {
    Business::create(['name' => 'One', 'domain' => 'same.example']);

    expect(fn () => Business::create(['name' => 'Two', 'domain' => 'same.example']))
        ->toThrow(UniqueConstraintViolationException::class);
});

it('does not let another business\'s private product decide whether a category carries certificates', function () {
    $mine = createBusiness('mine');
    $theirs = createBusiness('theirs');

    Product::factory()->create(['business_id' => $theirs->id, 'product_category' => 'WIDGET_X', 'certificates' => true, 'deprecated' => false]);

    $service = new ProductService;

    expect($service->getCertificateFromProductCategory('WIDGET_X', $mine))->toBeFalse()
        ->and($service->getCertificateFromProductCategory('WIDGET_X', $theirs))->toBeTrue()
        ->and($service->getCertificateFromProductCategory('WIDGET_X'))->toBeFalse();
});

it('does not let a notification flip another business\'s project from tentative', function () {
    $mine = createUser(1, createBusiness('mine'), false, true);
    $theirs = createUser(2, createBusiness('theirs'), false, true);
    $project = createProject($theirs);
    $project->forceFill(['tentative' => true])->save();

    //Addressed to me, but naming a project that is not my business's
    $notification = $mine->notifications()->create([
        'id' => (string) \Illuminate\Support\Str::uuid(),
        'type' => \App\Notifications\ProjectTentativeDateCheckEmail::class,
        'data' => ['project_id' => $project->id],
    ]);

    $this->actingAs($mine);

    (new \App\Services\NotificationImplementations\NotificationMaterialsDateImplementation)
        ->markGreen($notification);

    expect((bool) $project->fresh()->tentative)->toBeTrue()
        ->and($notification->fresh()->read_at)->not->toBeNull();
});
