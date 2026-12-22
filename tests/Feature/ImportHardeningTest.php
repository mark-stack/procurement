<?php

use App\Console\Commands\FailStuckUploadImports;
use App\Jobs\ProcessUploadImport;
use App\Models\UploadImport;
use App\Services\SheetReader;

it('keeps the queue from re-releasing an import before its own timeout', function () {
    $job = new ProcessUploadImport(1);

    expect((int) config('queue.connections.database.retry_after'))->toBeGreaterThan($job->timeout);
    expect($job->middleware())->toHaveCount(1);
});

it('reads a normal sheet through the size guard', function () {
    expect(SheetReader::firstSheet(base_path('public/examples/material_list.xlsx')))->not->toBeEmpty();
});

it('closes uploads that nothing is working on', function () {
    $user = App\Models\User::factory()->create();
    $project = createProject($user);

    $old = UploadImport::create(['user_id' => $user->id, 'project_id' => $project->id, 'kind' => UploadImport::KIND_ADD_MATERIALS, 'status' => UploadImport::QUEUED, 'files' => []]);
    $old->forceFill(['created_at' => now()->subHour()])->save();

    $this->artisan('uploads:fail-stuck')->assertSuccessful();

    expect($old->fresh()->isFinished())->toBeTrue()->and($old->fresh()->succeeded)->toBeFalse();
});

it('finds catalogue steel for the descriptors the classifier newly reads', function (string $descriptor) {
    $business = createBusiness('gmail');
    $user = createUser(1, $business, true, true);
    $this->actingAs($user);
    seedMasterMaterials();

    $matches = (new App\Services\DataClassificationService)->findGeneralProductMatchesFromText($descriptor, $user);

    expect($matches['results'])->not->toBeEmpty();
})->with(['RB20', 'Angle 75x75x6', 'Channel 380x100', '10 THK PL']);
