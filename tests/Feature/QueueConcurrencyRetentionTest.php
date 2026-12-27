<?php

use App\Jobs\HourlyNotificationsJob;
use App\Models\MaterialCertificate;
use App\Models\Project;
use App\Models\UploadImport;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Support\Facades\Storage;

function anUpload(array $attributes = []): UploadImport
{
    $project = Project::factory()->create();

    return UploadImport::create(array_merge([
        'user_id' => $project->user_id,
        'project_id' => $project->id,
        'kind' => UploadImport::KIND_NEW_PROJECT,
        'files' => [],
    ], $attributes));
}

it('will not turn an upload the sweeper already closed back into a running one', function () {
    $upload = anUpload();
    $stale = UploadImport::find($upload->id);

    expect($upload->finish(false, 'closed by the sweeper'))->toBeTrue();

    expect($stale->markRunning())->toBeFalse();
    expect($upload->fresh()->status)->toBe(UploadImport::FINISHED);
});

it('lets the first caller close an upload and leaves its answer standing', function () {
    $upload = anUpload();
    $other = UploadImport::find($upload->id);

    expect($upload->finish(true, 'first'))->toBeTrue()
        ->and($other->finish(false, 'second'))->toBeFalse();

    expect($upload->fresh()->message)->toBe('first')
        ->and($upload->fresh()->succeeded)->toBeTrue();
});

it('does not close a queued upload as stuck while a worker is holding another job', function () {
    $upload = anUpload();
    $upload->forceFill(['created_at' => now()->subMinutes(30)])->save();

    config(['queue.default' => 'database']);
    \Illuminate\Support\Facades\DB::table('jobs')->insert([
        'queue' => 'default', 'payload' => '{}', 'attempts' => 1,
        'reserved_at' => now()->subMinutes(2)->getTimestamp(),
        'available_at' => now()->subMinutes(3)->getTimestamp(),
        'created_at' => now()->subMinutes(3)->getTimestamp(),
    ]);

    $this->artisan('uploads:fail-stuck')->assertSuccessful();

    expect($upload->fresh()->status)->not->toBe(UploadImport::FINISHED);
});

it('closes a queued upload nobody has touched when no worker is alive', function () {
    $upload = anUpload();
    $upload->forceFill(['created_at' => now()->subMinutes(30)])->save();

    $this->artisan('uploads:fail-stuck')->assertSuccessful();

    expect($upload->fresh()->status)->toBe(UploadImport::FINISHED);
});

it('prunes finished upload rows past their period and nothing else', function () {
    $old = anUpload();
    $old->finish(true, 'ok');
    $old->forceFill(['finished_at' => now()->subDays(91)])->save();

    $recent = anUpload();
    $recent->finish(true, 'ok');

    $waiting = anUpload();

    $this->artisan('uploads:prune-finished')->assertSuccessful();

    expect(UploadImport::query()->whereKey($old->id)->exists())->toBeFalse()
        ->and(UploadImport::query()->whereKey($recent->id)->exists())->toBeTrue()
        ->and(UploadImport::query()->whereKey($waiting->id)->exists())->toBeTrue();
});

it('keeps only one hourly notifications job waiting at a time', function () {
    expect(new HourlyNotificationsJob)->toBeInstanceOf(ShouldBeUnique::class);
});

it('removes a certificate\'s PDF when its order is deleted', function () {
    Storage::fake(MaterialCertificate::DISK);

    [, $user, $batch] = nestedBatch([[2500, 5], [1500, 2]]);
    Storage::fake(MaterialCertificate::DISK);
    [, $order] = quoteAndOrder($user, $batch);

    Storage::disk(MaterialCertificate::DISK)->put('material-certificates/x/heat.pdf', 'pdf');
    MaterialCertificate::create([
        'order_id' => $order->id, 'user_id' => $user->id,
        'path' => 'material-certificates/x/heat.pdf', 'original_filename' => 'heat.pdf',
        'mime_type' => 'application/pdf', 'size_bytes' => 3,
    ]);

    $order->delete();

    Storage::disk(MaterialCertificate::DISK)->assertMissing('material-certificates/x/heat.pdf');
});
