<?php

use App\Models\WorkshopStock;
use App\Services\BatchingSaving;
use App\Services\DataClassificationService;
use App\Services\WorkshopStockFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function workshopTwoProjects(): array
{
    $business = createBusiness('admin');
    $user = createUser(1, $business, true, true);
    test()->actingAs($user);
    seedMasterMaterials();

    $service = new DataClassificationService;
    $pieces = collect();

    foreach ([[4000, 1], [4000, 1]] as $cut) {
        $project = createProject($user);
        $pieces = $pieces->merge(createPieces(sampleBOM($project, $service, [$cut]), $project, $service));
    }

    return [$user, $business];
}

function orderLines($response): array
{
    return collect($response->json('orderList.groups'))
        ->flatMap(fn ($group) => collect($group['batchGroup'])->flatMap(fn ($item) => $item['nested']['orderList']))
        ->all();
}

it('leaves a stocked section and length off the material order but says so', function () {
    [$user, $business] = workshopTwoProjects();

    $before = $this->getJson(route('batch.order.list'))->assertOk();
    expect(orderLines($before))->not->toBeEmpty();

    $section = $before->json('orderList.groups.0.batchGroup.0.product_derived_label');
    WorkshopStock::create(['business_id' => $business->id, 'section' => $section, 'length_mm' => 9000]);

    $after = $this->getJson(route('batch.order.list'))->assertOk();

    expect(orderLines($after))->toBeEmpty();
    expect($after->json('orderList.groups.0.batchGroup.0.nested.fromWorkshop'))->not->toBeEmpty();
});

it('does not touch the batching saving', function () {
    [, $business] = workshopTwoProjects();
    $pieces = \App\Models\Piece::query()->with('project')->orderBy('id')->get();

    $without = (new BatchingSaving)->forPieces($pieces, $business);

    $label = $this->getJson(route('batch.order.list'))->json('orderList.groups.0.batchGroup.0.product_derived_label');
    WorkshopStock::create(['business_id' => $business->id, 'section' => $label, 'length_mm' => 9000]);

    expect((new BatchingSaving)->forPieces($pieces, $business))->toBe($without);
});

it('only lets a business stock a length the catalogue sells, and only its own rows go', function () {
    [$user, $business] = workshopTwoProjects();

    $options = WorkshopStockFilter::options($business);
    $section = array_key_first($options);

    $this->post(route('workshop.stock.store'), ['section' => $section, 'length_mm' => 1])->assertSessionHasErrors('length_mm');
    $this->post(route('workshop.stock.store'), ['section' => $section, 'length_mm' => $options[$section][0]])->assertSessionDoesntHaveErrors();
    expect($business->workshopStock()->count())->toBe(1);

    $other = WorkshopStock::create(['business_id' => createBusiness('other')->id, 'section' => $section, 'length_mm' => 9000]);
    $this->delete(route('workshop.stock.destroy', $other))->assertNotFound();

    $this->delete(route('workshop.stock.destroy', $business->workshopStock()->first()))->assertRedirect();
    expect($business->workshopStock()->count())->toBe(0);
});

function unansweredWorkshop(): array
{
    $business = createBusiness('lean');
    $business->forceFill(['workshop_stock_answered_at' => null])->save();
    $user = createUser(1, $business, false, true);
    test()->actingAs($user);
    seedMasterMaterials();

    return [$user, $business];
}

it('holds a business at the setup page until it has answered', function () {
    unansweredWorkshop();

    $this->get(route('dashboard'))->assertRedirect(route('workshop.stock.setup'));
    $this->get(route('profile.edit'))->assertRedirect(route('workshop.stock.setup'));
    $this->getJson(route('batch.order.list'))->assertStatus(409);
    $this->get(route('workshop.stock.setup'))->assertOk();
    $this->get(route('billing.index'))->assertOk();
});

it('lets a lean workshop proceed only by saying so', function () {
    [, $business] = unansweredWorkshop();

    $this->post(route('workshop.stock.complete'))->assertSessionHasErrors('none');
    expect($business->fresh()->hasAnsweredWorkshopStock())->toBeFalse();

    $this->post(route('workshop.stock.complete'), ['none' => true])->assertRedirect(route('dashboard'));
    expect($business->fresh()->hasAnsweredWorkshopStock())->toBeTrue();

    $this->get(route('dashboard'))->assertOk();
});

it('lets a business proceed with listed stock but not claim none alongside it', function () {
    [, $business] = unansweredWorkshop();

    $options = WorkshopStockFilter::options($business);
    $section = array_key_first($options);
    $this->post(route('workshop.stock.store'), ['section' => $section, 'length_mm' => $options[$section][0]]);

    $this->post(route('workshop.stock.complete'), ['none' => true])->assertSessionHasErrors('none');
    $this->post(route('workshop.stock.complete'))->assertRedirect(route('dashboard'));
    expect($business->fresh()->hasAnsweredWorkshopStock())->toBeTrue();
});
