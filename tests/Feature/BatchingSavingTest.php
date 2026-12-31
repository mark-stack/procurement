<?php

use App\Services\BatchingSaving;
use App\Services\DataClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Two jobs that each leave a bar part-empty on their own and fill one between them.
 */
function twoProjectsOnOneBar(): array
{
    $business = createBusiness('admin');
    $user = createUser(1, $business, true, true);
    test()->actingAs($user);
    seedMasterMaterials();

    $service = new DataClassificationService;
    $pieces = collect();

    foreach ([[4000, 1], [4000, 1]] as $cut) {
        $project = createProject($user);
        $bom = sampleBOM($project, $service, [$cut]);
        $pieces = $pieces->merge(createPieces($bom, $project, $service));
    }

    return [$user, $business, $pieces];
}

it('reports less steel bought when projects are nested together than apart', function () {
    [, $business, $pieces] = twoProjectsOnOneBar();

    $pieces = \App\Models\Piece::query()->with('project')->orderBy('id')->get();

    $saving = (new BatchingSaving)->forPieces($pieces, $business);

    expect($saving)->not->toBeNull();
    expect($saving['projects'])->toBe(2);
    expect($saving['batched_yield'])->toBeGreaterThan($saving['separate_yield']);
    //Two 4,000mm cuts fit one 9,000mm bar; alone each buys its own
    expect($saving['steel_saved_mm'])->toBe(9000);
    expect($saving['cost_saved'])->toBeGreaterThan(0.0);
});

it('has nothing to compare for a single project', function () {
    [$user, $business] = twoProjectsOnOneBar();

    $first = \App\Models\Piece::query()->with('project')->orderBy('id')->get()->groupBy('project_id')->first();

    expect((new BatchingSaving)->forPieces($first, $business))->toBeNull();
});

it('answers the open batch through the endpoint', function () {
    [$user] = twoProjectsOnOneBar();

    $this->actingAs($user)
        ->getJson(route('batching.saving'))
        ->assertOk()
        ->assertJsonPath('saving.projects', 2);
});

it('writes the saving down once and counts it in the year to date', function () {
    [$user, $business] = twoProjectsOnOneBar();

    $batch = \App\Models\Batch::factory()->create(['user_id' => $user->id]);
    \App\Models\Piece::query()->update(['batch_id' => $batch->id]);
    \App\Models\BatchMeasurement::create(['batch_id' => $batch->id, 'nested_at' => now()]);

    $recorder = new \App\Services\BatchMeasurements;
    $recorder->recordBatchingSaving($batch, $business);
    $again = $recorder->recordBatchingSaving($batch, $business);

    expect($again->batching_saved_mm)->toBe(9000)
        ->and($again->batching_saved_cost)->toBeGreaterThan(0.0)
        ->and(\App\Models\BatchMeasurement::whereNotNull('batching_measured_at')->count())->toBe(1);

    $this->actingAs($user)->get(route('dashboard'))->assertOk();
});
