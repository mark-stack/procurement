<?php

use App\Models\Product;
use App\Services\CatalogueDrift;
use App\Services\CatalogueReviewDue;
use App\Services\MaterialsJsonImport;

/**
 * Found by the catalogue governance audit: the deploy sync used to wipe what an admin decided, and a
 * sign-off survived an edit to the thing it signed.
 */
function governedRow(array $overrides = []): Product
{
    return Product::factory()->create([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'nominal_length' => '9000', 'nominal_width' => '25', 'precise_width' => '33.7', 'wall' => 3.2,
        'kg_per_m' => 2.41, 'certificates' => null, 'description' => 'CHS governed 9m', ...$overrides,
    ]);
}

it('does not let the deploy sync clear an acceptance or un-retire a row', function () {
    seedMasterMaterials();
    $row = Product::query()->platformCreated()->first();
    $row->update(['accepted_reason' => 'checked against the mill cert', 'deprecated' => true]);

    $plan = (new CatalogueDrift)->plan();
    (new MaterialsJsonImport)->apply($plan);

    expect($plan['counts']['update'])->toBe(0)
        ->and($row->fresh()->accepted_reason)->toBe('checked against the mill cert')
        ->and($row->fresh()->deprecated)->toBeTrue();
});

it('does not blank a proposed row\'s provenance on import, and an omitted deprecated key leaves a retired row retired', function () {
    $row = governedRow(['proposed_at' => now(), 'baseline_supplier' => 'Proposed from project #1', 'deprecated' => true]);
    $import = new MaterialsJsonImport;

    $plan = $import->plan(['mode' => 'merge', 'products' => [[
        'description' => 'CHS governed 9m', 'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350',
        'surface' => 'NONE', 'nominal_length' => '9000', 'nominal_width' => '25', 'precise_width' => '33.7', 'wall' => 3.2,
        'kg_per_m' => 2.5, 'certificates' => null,
    ]]]);
    $import->apply($plan);

    expect($row->fresh()->baseline_supplier)->toBe('Proposed from project #1')
        ->and($row->fresh()->deprecated)->toBeTrue()
        ->and($row->fresh()->kg_per_m)->toBe(2.5);
});

it('sends a reviewed proposed row back to the queue when its mass is edited, and lapses an acceptance', function () {
    $row = governedRow(['proposed_at' => now(), 'reviewed_at' => now(), 'reviewed_by' => null, 'accepted_reason' => 'seen in the supplier guide']);

    $row->update(['kg_per_m' => 2.6]);

    expect($row->fresh()->reviewed_at)->toBeNull()
        ->and($row->fresh()->accepted_reason)->toBeNull()
        ->and(Product::query()->awaitingReview()->whereKey($row->id)->exists())->toBeTrue();

    $row->update(['reviewed_at' => now()]);
    $row->update(['certificates' => true]);
    expect($row->fresh()->reviewed_at)->not->toBeNull();
});

it('refuses a one-word acceptance reason', function () {
    expect(\Illuminate\Support\Facades\Validator::make(
        ['accepted_reason' => 'ok'],
        ['accepted_reason' => \App\Services\ProductRules::rules(true)['accepted_reason']],
    )->fails())->toBeTrue();
});

it('will not approve a retired row, and will approve one shown with no mass', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $retired = governedRow(['proposed_at' => now(), 'deprecated' => true]);
    $massless = governedRow(['proposed_at' => now(), 'kg_per_m' => null, 'nominal_width' => '40']);

    $this->actingAs($admin)->post(route('admin.catalogue-reviews.approve'), [
        'ids' => [$retired->id, $massless->id],
        'masses' => [$retired->id => 2.41, $massless->id => null],
    ]);

    expect($retired->fresh()->reviewed_at)->toBeNull()
        ->and($massless->fresh()->reviewed_at)->not->toBeNull();
});

it('can require that an editor is not the approver', function () {
    config(['catalogue.review.separate_editor' => true]);
    $admin = createUser(1, createBusiness('platform'), true, true);
    $row = governedRow(['proposed_at' => now()]);

    $this->actingAs($admin);
    $row->update(['description' => 'CHS governed, reworded 9m']);

    $this->post(route('admin.catalogue-reviews.approve'), ['ids' => [$row->id], 'masses' => [$row->id => 2.41]]);

    expect($row->fresh()->reviewed_at)->toBeNull();
});

it('reports the review overdue until one is recorded inside the interval', function () {
    expect((new CatalogueReviewDue)->overdue())->not->toBeNull();

    \App\Models\CatalogueReview::query()->create(['reviewed_at' => now()->subDays(10), 'products_reviewed' => 1, 'untrusted' => []]);
    expect((new CatalogueReviewDue)->overdue())->toBeNull();

    \App\Models\CatalogueReview::query()->latest('id')->update(['reviewed_at' => now()->subDays(200)]);
    expect((new CatalogueReviewDue)->overdue()['days'])->toBe(200);
});

it('stops one business using up the platform\'s daily proposal allowance', function () {
    config(['catalogue.proposals.max_rows_per_business_per_day' => 2, 'catalogue.proposals.max_rows_per_day' => 90, 'catalogue.proposals.max_rows_per_project' => 0]);
    $user = createUser(2, createBusiness('somefab'), false, true);
    $project = \App\Models\Project::factory()->create(['user_id' => $user->id]);
    governedRow(['proposed_at' => now(), 'proposed_from_project_id' => $project->id]);
    governedRow(['proposed_at' => now(), 'proposed_from_project_id' => $project->id, 'nominal_width' => '40']);

    $other = \App\Models\Project::factory()->create(['user_id' => $user->id]);
    $method = new ReflectionMethod(\App\Services\CatalogueProposer::class, 'overCap');
    $method->setAccessible(true);

    expect($method->invoke(new \App\Services\CatalogueProposer, $other->load('user'), 'CHS 50'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Cache::get(\App\Services\CatalogueProposer::REFUSALS_KEY)[0]['project_id'])->toBe($other->id);
});
