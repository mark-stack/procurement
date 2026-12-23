<?php

use App\Models\Product;
use App\Services\CatalogueTrust;

/**
 * The other half of CatalogueProposer: once a customer's upload has added rows to the live
 * catalogue, an admin has to be told, be able to find them, and be able to decide - and nothing
 * but a row actually awaiting review may be decided.
 */
function proposedRow(array $overrides = []): Product
{
    return Product::factory()->create([
        'description' => 'CHS 25nb (Ø33.7x3.2) 9m',
        'product_category' => 'CHS',
        'material' => 'PLAIN_CARBON_STEEL',
        'grade' => 'GR350',
        'surface' => 'NONE',
        'nominal_length' => '9000',
        'nominal_width' => '25',
        'precise_width' => '33.7',
        'wall' => 3.2,
        'kg_per_m' => 2.41,
        'certificates' => null,
        'proposed_at' => now(),
        ...$overrides,
    ]);
}

it('flags a proposed row as unreviewed in the trust report until somebody signs it off', function () {
    $row = proposedRow();
    $handAuthored = proposedRow(['description' => 'Hand authored', 'proposed_at' => null, 'nominal_width' => '40']);
    $trust = new CatalogueTrust;

    expect($trust->reasonsFor($row))->toContain(CatalogueTrust::UNREVIEWED)
        //Null review date alone is not unreviewed: every hand-authored row has one
        ->and($trust->reasonsFor($handAuthored))->not->toContain(CatalogueTrust::UNREVIEWED);

    $row->update(['reviewed_at' => now()]);

    expect($trust->reasonsFor($row->fresh()))->not->toContain(CatalogueTrust::UNREVIEWED);
});

it('lists proposed rows one line per size, oldest first, and keeps customers out', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $customer = createUser(2, createBusiness('somefab'), false, true);

    $old = proposedRow(['proposed_at' => now()->subHours(30)]);
    $oldTwin = proposedRow(['nominal_length' => '12000', 'description' => 'CHS 25nb (Ø33.7x3.2) 12m', 'proposed_at' => now()->subHours(30)]);
    $fresh = proposedRow(['precise_width' => '42.4', 'nominal_width' => '32', 'description' => 'CHS 32nb (Ø42.4x4.0) 9m', 'wall' => 4]);
    proposedRow(['reviewed_at' => now(), 'nominal_width' => '50', 'description' => 'already read']);
    proposedRow(['proposed_at' => null, 'nominal_width' => '65', 'description' => 'hand authored']);

    $this->actingAs($admin)->get(route('admin.catalogue-reviews.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('AdminCatalogueReviewQueue')
            ->has('sizes', 2)
            ->where('sizes.0.ids', [$old->id, $oldTwin->id])
            ->where('sizes.0.description', 'CHS 25nb (Ø33.7x3.2)')
            ->where('sizes.0.lengths', [9000, 12000])
            ->where('sizes.0.overdue', true)
            ->where('sizes.1.ids', [$fresh->id])
            ->where('sizes.1.overdue', false));

    $this->actingAs($customer)->get(route('admin.catalogue-reviews.index'))->assertRedirect('/');
});

it('records an approval without changing what the row is', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $row = proposedRow();

    $this->actingAs($admin)->post(route('admin.catalogue-reviews.approve'), ['ids' => [$row->id], 'masses' => [$row->id => 2.41]])->assertRedirect();

    $row->refresh();

    expect($row->reviewed_at)->not->toBeNull()
        ->and($row->reviewed_by)->toBe($admin->id)
        ->and($row->deprecated)->toBeFalse()
        ->and(Product::query()->awaitingReview()->count())->toBe(0);
});

it('retires a row it was told to, and closes its review', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $row = proposedRow();

    $this->actingAs($admin)->post(route('admin.catalogue-reviews.deprecate'), ['ids' => [$row->id], 'masses' => [$row->id => 2.41]])->assertRedirect();

    $row->refresh();

    expect($row->deprecated)->toBeTrue()
        ->and($row->reviewed_at)->not->toBeNull();
});

it('will not approve or retire a row that is not awaiting review', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $handAuthored = proposedRow(['proposed_at' => null]);
    $alreadyRead = proposedRow(['reviewed_at' => now()->subDay(), 'nominal_width' => '50']);

    $this->actingAs($admin)->post(route('admin.catalogue-reviews.deprecate'), ['ids' => [$handAuthored->id, $alreadyRead->id], 'masses' => [$handAuthored->id => 2.41, $alreadyRead->id => 2.41]])->assertRedirect();

    expect($handAuthored->fresh()->deprecated)->toBeFalse()
        ->and($handAuthored->fresh()->reviewed_at)->toBeNull()
        //The first review is the one that counts
        ->and($alreadyRead->fresh()->deprecated)->toBeFalse()
        ->and($alreadyRead->fresh()->reviewed_at->isSameDay(now()->subDay()))->toBeTrue();
});

it('keeps the decisions away from customers', function () {
    $customer = createUser(2, createBusiness('somefab'), false, true);
    $row = proposedRow();

    $this->actingAs($customer)->post(route('admin.catalogue-reviews.deprecate'), ['ids' => [$row->id], 'masses' => [$row->id => 2.41]])->assertRedirect('/');

    expect($row->fresh()->deprecated)->toBeFalse();
});

it('still counts a retired size as stocked, so the next upload cannot propose it back', function () {
    $retired = proposedRow(['deprecated' => true, 'reviewed_at' => now(), 'nominal_height' => null]);

    $check = new App\Services\StandardSectionCheck;
    $method = new ReflectionMethod($check, 'alreadyStocked');

    $row = [
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'nominal_length' => '9000', 'nominal_width' => '25', 'precise_width' => '33.7', 'wall' => 3.2,
    ];

    expect($method->invoke($check, $row))->toBeTrue()
        ->and($retired->deprecated)->toBeTrue();
});

it('skips a row whose mass changed since the page was drawn', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $row = proposedRow();

    $this->actingAs($admin)
        ->post(route('admin.catalogue-reviews.approve'), ['ids' => [$row->id], 'masses' => [$row->id => 2.0]])
        ->assertRedirect()
        ->assertSessionHas('warning');

    expect($row->fresh()->reviewed_at)->toBeNull();

    $this->actingAs($admin)
        ->post(route('admin.catalogue-reviews.approve'), ['ids' => [$row->id], 'masses' => [$row->id => 2.41]])
        ->assertSessionHas('success');

    expect($row->fresh()->reviewed_at)->not->toBeNull();
});

it('marks an unread row that was retired by hand', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    proposedRow(['deprecated' => true]);

    $this->actingAs($admin)->get(route('admin.catalogue-reviews.index'))
        ->assertInertia(fn ($page) => $page->where('sizes.0.retired', true));
});


it('refuses to decide a row when the page sent no mass for it', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $row = proposedRow();

    $this->actingAs($admin)->post(route('admin.catalogue-reviews.approve'), ['ids' => [$row->id]])->assertSessionHasErrors('masses');

    expect($row->fresh()->reviewed_at)->toBeNull();
});

it('says how far a proposed mass sits from the cross-section, and flags one that is far off', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    //33.7 x 3.2 CHS is about 2.41 kg/m; 3.5 is a long way out
    proposedRow(['kg_per_m' => 3.5]);

    $this->actingAs($admin)->get(route('admin.catalogue-reviews.index'))
        ->assertInertia(fn ($page) => $page
            ->where('sizes.0.mass_suspect', true)
            ->where('sizes.0.used_by', 0)
            ->where('notShown', 0));
});

it('does not flag a proposed mass that agrees with the cross-section', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    proposedRow();

    $this->actingAs($admin)->get(route('admin.catalogue-reviews.index'))
        ->assertInertia(fn ($page) => $page->where('sizes.0.mass_suspect', false));
});
