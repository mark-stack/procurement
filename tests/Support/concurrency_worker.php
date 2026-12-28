<?php

/**
 * One side of a real race, run as its own PHP process against a scratch MySQL/MariaDB database.
 * Driven by tests/Feature/OffcutConcurrencyTest.php - never run by hand against a real database.
 *
 *   claim <offcutId> <batchId> <syncDir>   plan a nest that consumes the offcut, then sit on the transaction
 *   hold  <offcutId> <syncDir>             lock the offcut, then remove it by hand a moment later
 *   quote <userId> <name> <syncDir>        press "Start quoting" once both presses hold the same waiting list
 *   scrap <userId> <offcutId> <syncDir>    press "scrap" on the cleanout list
 */

use App\Actions\Bar\CreateBarsAndOffcuts;
use App\Actions\Batch\StartQuoting;
use App\Formatters\NestingFormatter;
use App\Enums\OffcutRemovalEnums;
use App\Exceptions\UnorderableNestException;
use App\Http\Controllers\OffcutScrapController;
use App\Http\Requests\ScrapOffcutsRequest;
use App\Models\Batch;
use App\Models\Offcut;
use App\Models\User;
use App\Services\OffcutCleanout;
use App\Services\ScrapLedger;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

//Refuses to touch anything but a scratch database
if (! str_contains((string) config('database.connections.'.config('database.default').'.database'), 'concurrency')) {
    fwrite(STDERR, "refusing: not a concurrency scratch database\n");
    exit(2);
}

[, $mode] = $argv;
$out = fn (string $result) => print(json_encode(['result' => $result])."\n");

if ($mode === 'claim') {
    [, , $offcutId, $batchId, $sync] = $argv;
    $o = Offcut::findOrFail($offcutId);
    $plan = ['METERAGE' => collect([(object) [
        'product_category' => $o->product_category, 'material' => $o->material, 'grade' => $o->grade,
        'surface' => $o->surface, 'product_derived_label' => '200PFC',
        'nested' => ['utilisedBars' => [], 'bestResultOffcuts' => ['utilisedOffcutBars' => [[
            'sourceOffcut' => ['offcutId' => $o->id, 'cuts' => []],
            'offcutFromOffcut' => ['reusableLength' => 0],
        ]]]],
    ]])];

    try {
        DB::transaction(function () use ($plan, $batchId, $sync) {
            CreateBarsAndOffcuts::run($plan, Batch::findOrFail($batchId));
            touch($sync.'/claimed-'.$batchId);
            //Hold the transaction open, so the other nest runs while this one has not committed
            usleep(1_500_000);
        });
        $out('ok');
    } catch (UnorderableNestException) {
        $out('refused');
    }
} elseif ($mode === 'hold') {
    [, , $offcutId, $sync] = $argv;
    $user = User::query()->firstOrFail();

    DB::transaction(function () use ($offcutId, $sync, $user) {
        $offcut = Offcut::query()->whereKey($offcutId)->lockForUpdate()->firstOrFail();
        touch($sync.'/locked');
        usleep(1_500_000);
        $offcut->removeFromInventory($user, OffcutRemovalEnums::TAKEN, 'taken while a scrap was pressed');
    });
    $out('ok');
} elseif ($mode === 'scrap') {
    [, , $userId, $offcutId, $sync] = $argv;
    $user = User::findOrFail($userId);

    $request = ScrapOffcutsRequest::create('/offcuts/scrap', 'POST', ['offcut_ids' => [(int) $offcutId]]);
    $request->setContainer($app)->setRedirector($app->make('redirect'));
    $request->setUserResolver(fn () => $user);
    $request->setLaravelSession($app->make('session.store'));
    $request->validateResolved();

    //Everything up to here is the stale read: the candidate list has been built before the lock
    $response = (new OffcutScrapController)($request, $app->make(OffcutCleanout::class), $app->make(ScrapLedger::class));

    $session = $app->make('session.store');
    $out($session->has('success') ? 'scrapped' : 'nothing');
} elseif ($mode === 'quote') {
    [, , $userId, $name, $sync] = $argv;
    $user = User::findOrFail($userId);

    //Both presses read the waiting list before either one claims it: that is the race
    $pieces = (new NestingFormatter)->piecesReadyForBatching($user->business);
    touch($sync.'/read-'.$name);

    $deadline = microtime(true) + 20;
    while (count(glob($sync.'/read-*')) < 2 && microtime(true) < $deadline) {
        usleep(10_000);
    }

    $batch = StartQuoting::run($user, $user->business, $pieces);
    $out($batch === null ? 'nothing' : 'batch');
}
