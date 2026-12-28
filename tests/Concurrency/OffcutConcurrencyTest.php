<?php

use App\Models\Batch;
use App\Models\Offcut;
use App\Models\Scrap;
use App\Enums\ScrapSourceEnums;
use Illuminate\Support\Facades\Artisan;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

//Deliberately outside tests/Feature: that folder is wrapped in RefreshDatabase on SQLite
uses(Tests\TestCase::class);

function agedOffcutForRace(int $lengthMm, int $daysOld, int $batchId): Offcut
{
    $offcut = create_offcut_200PFC($lengthMm, $batchId);
    $offcut->created_at = now()->subDays($daysOld);
    $offcut->save();

    return $offcut->fresh();
}

/**
 * Real races, between real PHP processes, on a real InnoDB/MariaDB database.
 *
 * The rest of the suite runs on in-memory SQLite, which has one connection and no row locks, so it
 * cannot say whether lockForUpdate does anything. These tests skip unless a scratch database is named:
 *
 *   CONCURRENCY_DB_HOST=127.0.0.1 CONCURRENCY_DB_PORT=3399 CONCURRENCY_DB_USERNAME=root \
 *   CONCURRENCY_DB_DATABASE=procurement_concurrency vendor/bin/pest tests/Concurrency/OffcutConcurrencyTest.php
 *
 * The database name must contain "concurrency": it is wiped with migrate:fresh.
 */

beforeEach(function () {
    $database = env('CONCURRENCY_DB_DATABASE');

    if (! $database || ! str_contains($database, 'concurrency')) {
        $this->markTestSkipped('Set CONCURRENCY_DB_DATABASE (a scratch database whose name contains "concurrency").');
    }

    $this->workerEnv = [
        'DB_CONNECTION' => 'mysql',
        'DB_HOST' => env('CONCURRENCY_DB_HOST', '127.0.0.1'),
        'DB_PORT' => env('CONCURRENCY_DB_PORT', '3306'),
        'DB_DATABASE' => $database,
        'DB_USERNAME' => env('CONCURRENCY_DB_USERNAME', 'root'),
        'DB_PASSWORD' => env('CONCURRENCY_DB_PASSWORD', ''),
        'APP_ENV' => 'testing',
        'CACHE_STORE' => 'array',
        'SESSION_DRIVER' => 'array',
    ];

    config(['database.connections.concurrency' => array_merge(config('database.connections.mysql'), [
        'host' => $this->workerEnv['DB_HOST'],
        'port' => $this->workerEnv['DB_PORT'],
        'database' => $database,
        'username' => $this->workerEnv['DB_USERNAME'],
        'password' => $this->workerEnv['DB_PASSWORD'],
    ])]);
    config(['database.default' => 'concurrency']);
    DB::purge('concurrency');

    Artisan::call('migrate:fresh', ['--database' => 'concurrency', '--force' => true]);

    $this->sync = sys_get_temp_dir().'/offcut-race-'.uniqid();
    mkdir($this->sync);
});

/** @return array{0: resource, 1: array<int, resource>} */
function startWorker(array $env, array $args)
{
    $process = proc_open(
        [PHP_BINARY, base_path('tests/Support/concurrency_worker.php'), ...array_map('strval', $args)],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        base_path(),
        $env + $_ENV + getenv(),
    );

    return [$process, $pipes];
}

function finishWorker(array $worker): array
{
    [$process, $pipes] = $worker;
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    proc_close($process);

    $decoded = json_decode(trim($stdout), true);

    return [$decoded['result'] ?? 'crashed: '.$stdout.$stderr];
}

function waitForFile(string $path): void
{
    $deadline = microtime(true) + 20;
    while (! file_exists($path)) {
        if (microtime(true) > $deadline) {
            throw new RuntimeException('Timed out waiting for '.$path);
        }
        usleep(20_000);
    }
}

it('lets only one of two simultaneous nests claim the same offcut', function () {
    $user = offcutsIndexUser();
    $a = Batch::factory()->forUser($user->id)->create();
    $b = Batch::factory()->forUser($user->id)->create();
    $offcut = create_offcut_200PFC(3000, batchWithDeliveredOrder($user)->id);

    $first = startWorker($this->workerEnv, ['claim', $offcut->id, $a->id, $this->sync]);
    //The second starts only once the first has claimed but not committed
    waitForFile($this->sync.'/claimed-'.$a->id);
    $second = startWorker($this->workerEnv, ['claim', $offcut->id, $b->id, $this->sync]);

    $results = [finishWorker($first)[0], finishWorker($second)[0]];

    expect($results)->toBe(['ok', 'refused'])
        ->and($offcut->fresh()->batch_to_id)->toBe($a->id);
});

it('does not scrap an offcut somebody removed while the scrap was being pressed', function () {
    $user = offcutsIndexUser();
    $batch = batchWithDeliveredOrder($user);
    Product::factory()->create(['kg_per_m' => 5.7, 'nominal_length' => '9000']);
    $offcut = agedOffcutForRace(1200, 400, $batch->id);

    $holder = startWorker($this->workerEnv, ['hold', $offcut->id, $this->sync]);
    waitForFile($this->sync.'/locked');
    $scrapper = startWorker($this->workerEnv, ['scrap', $user->id, $offcut->id, $this->sync]);

    finishWorker($holder);
    $result = finishWorker($scrapper)[0];

    expect($result)->toBe('nothing')
        ->and(Scrap::where('source', ScrapSourceEnums::CLEANOUT)->count())->toBe(0)
        ->and($offcut->fresh()->removed_reason)->toBe('TAKEN');
});

it('writes one cleanout row when two scrap presses arrive together', function () {
    $user = offcutsIndexUser();
    $batch = batchWithDeliveredOrder($user);
    Product::factory()->create(['kg_per_m' => 5.7, 'nominal_length' => '9000']);
    $offcut = agedOffcutForRace(1200, 400, $batch->id);

    $one = startWorker($this->workerEnv, ['scrap', $user->id, $offcut->id, $this->sync]);
    $two = startWorker($this->workerEnv, ['scrap', $user->id, $offcut->id, $this->sync]);

    $results = [finishWorker($one)[0], finishWorker($two)[0]];
    sort($results);

    expect($results)->toBe(['nothing', 'scrapped'])
        ->and(Scrap::where('offcut_id', $offcut->id)->where('source', ScrapSourceEnums::CLEANOUT)->count())->toBe(1);
});

it('puts two simultaneous "Start quoting" presses on one batch, not two', function () {
    $admin = createUser(1, createBusiness('admin'), true, true);
    $this->actingAs($admin);
    seedMasterMaterials();

    $business = createBusiness('racers');
    $user = createUser(2, $business, false, true);
    $project = createProject($user);
    $service = new App\Services\DataClassificationService;
    createPieces(sampleBOM($project, $service, [[2500, 5], [1500, 2]]), $project, $service);

    $waiting = App\Models\Piece::query()->whereNull('batch_id')->count();
    expect($waiting)->toBeGreaterThan(0);

    $one = startWorker($this->workerEnv, ['quote', $user->id, 'a', $this->sync]);
    $two = startWorker($this->workerEnv, ['quote', $user->id, 'b', $this->sync]);

    $results = [finishWorker($one)[0], finishWorker($two)[0]];
    sort($results);

    expect($results)->toBe(['batch', 'nothing'])
        ->and(Batch::query()->count())->toBe(1)
        ->and(App\Models\Piece::query()->whereNull('batch_id')->count())->toBe(0)
        //One set of cuts, not two: the loser wrote nothing
        ->and(App\Models\Cut::query()->count())->toBe(App\Models\Cut::query()->where('batch_id', Batch::first()->id)->count());
});
