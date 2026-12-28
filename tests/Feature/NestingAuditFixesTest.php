<?php

use App\Actions\Batch\PressStartQuoting;
use App\Models\Batch;
use App\Models\Piece;
use App\Services\BatchMeasurements;
use App\Services\NestingFingerprint;
use App\Services\NestingSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('would be a disaster if a plan was locked that the presser was never shown', function () {
    [$business, $user] = nestedBatch([[7000, 2], [1700, 7]]);

    //Everything nested is batched now; add a second job's worth of waiting material
    $project = createProject($user);
    $bom = sampleBOM($project, new App\Services\DataClassificationService, [[3000, 3]]);
    createPieces($bom, $project, new App\Services\DataClassificationService);

    //As the page and the press each see it: the user's business, read fresh
    $business = $user->fresh()->business;
    $pieces = (new App\Formatters\NestingFormatter)->piecesReadyForBatching($business);
    $shown = NestingFingerprint::of($business, $pieces);

    //Somebody edits a piece after the page was drawn
    $piece = $pieces->first();
    $piece->updated_at = now()->addMinute();
    $piece->saveQuietly();

    $press = PressStartQuoting::run($user, $shown);

    expect($press['batch'])->toBeNull()
        ->and($press['refusal'])->toContain('changed after this page was drawn')
        ->and(Batch::query()->count())->toBe(1);
});

it('locks the plan when nothing moved, and when no plan was named', function () {
    [$business, $user] = nestedBatch([[7000, 2], [1700, 7]]);

    $project = createProject($user);
    $bom = sampleBOM($project, new App\Services\DataClassificationService, [[3000, 3]]);
    createPieces($bom, $project, new App\Services\DataClassificationService);

    //As the page and the press each see it: the user's business, read fresh
    $business = $user->fresh()->business;
    $pieces = (new App\Formatters\NestingFormatter)->piecesReadyForBatching($business);
    $shown = NestingFingerprint::of($business, $pieces);

    expect(NestingFingerprint::of($business, $pieces))->toBe($shown);

    $press = PressStartQuoting::run($user, $shown);

    expect($press['refusal'])->toBeNull()
        ->and($press['batch'])->not->toBeNull();
});

it('records the day the steel arrived when the presser says it was not today', function () {
    [$business, , $batch] = nestedBatch([[7000, 2], [1700, 7]]);

    $batch->delivered_at = now();
    $batch->save();

    (new BatchMeasurements)->recordDelivery($batch, $business, now()->subDays(3));

    expect($batch->fresh()->measurement->delivered_on->toDateString())
        ->toBe(now()->subDays(3)->toDateString());
});

it('refuses an arrival date in the future', function () {
    [, $user, $batch] = nestedBatch([[7000, 2], [1700, 7]]);

    $this->actingAs($user)
        ->post(route('batch.all.delivered', $batch), ['delivered_on' => now()->addDay()->toDateString()])
        ->assertSessionHasErrors('delivered_on');
});

it('prices an old batch against the supplier groups and 12m cap it was nested under', function () {
    [, , $batch] = nestedBatch([[7000, 2], [1700, 7]]);

    expect($batch->nesting_settings)->toHaveKeys([NestingSettings::SUPPLIER_GROUPS_KEY, 'cap_12m_stock']);
});

it('would be a disaster if a stale plan wrote anything before it was refused', function () {
    [, $user] = nestedBatch([[7000, 2], [1700, 7]]);

    $project = createProject($user);
    $bom = sampleBOM($project, new App\Services\DataClassificationService, [[3000, 3]]);
    createPieces($bom, $project, new App\Services\DataClassificationService);

    $business = $user->fresh()->business;
    $pieces = (new App\Formatters\NestingFormatter)->piecesReadyForBatching($business);

    $batches = Batch::query()->count();
    $bars = App\Models\Bar::query()->count();
    $cuts = App\Models\Cut::query()->count();

    //A plan fingerprint that is not the one the rack would produce
    expect(fn () => App\Actions\Batch\StartQuoting::run($user, $business, $pieces, str_repeat('0', 64)))
        ->toThrow(App\Exceptions\StaleNestingPlanException::class);

    expect(Batch::query()->count())->toBe($batches)
        ->and(App\Models\Bar::query()->count())->toBe($bars)
        ->and(App\Models\Cut::query()->count())->toBe($cuts)
        //The waiting pieces are still waiting
        ->and(Piece::query()->whereIn('id', $pieces->pluck('id'))->whereNull('batch_id')->count())->toBe($pieces->count());
});
