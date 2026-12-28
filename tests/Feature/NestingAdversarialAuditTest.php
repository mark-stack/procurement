<?php

use App\Formatters\NestingFormatter;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function auditNest(array $cuts, array $stock, array $offcuts = [], int $kerf = 0): array
{
    return (new NestingFormatter())->meterageAlgorithm($cuts, $stock, $offcuts, [1 => 'A'], nestingBusiness(1000, $kerf), nestingSection(20.0));
}

function auditBars(array $result): int
{
    return array_sum(array_column($result['utilisedBars'], 'count'));
}

it('would be a disaster if the last cut on a bar was charged a blade pass it never makes', function () {
    //2 x 2,998 + a 3mm pass between them is 5,999mm; the last mm is swept by the blade. One bar, not two
    $result = auditNest(nestingCuts([[2998, 2]]), [6000], [], 3);

    expect(auditBars($result))->toBe(1);

    $bar = $result['utilisedBars'][0]['result'];
    expect($bar['kerf'])->toBe(4)
        ->and($bar['unused'])->toBe(0)
        ->and(array_sum(array_column($bar['pieces'], 'cutLength')) + $bar['kerf'] + $bar['unused'])->toBe($bar['bar_length']);
});

it('would be a disaster if a leftover shorter than the kerf was treated as room for a cut', function () {
    //2,999 + 3 pass leaves 2,998: short of the second 2,999, so it needs its own bar
    expect(auditBars(auditNest(nestingCuts([[2999, 2]]), [6000], [], 3)))->toBe(2);
});

it('would be a disaster if three cuts that fill a bar to the millimetre bought a second one', function () {
    //3 x 3,998 + two 3mm passes is exactly 12,000
    $result = auditNest(nestingCuts([[3998, 3]]), [12000], [], 3);

    expect(auditBars($result))->toBe(1)
        ->and($result['utilisedBars'][0]['result']['unused'])->toBe(0);
});

it('would be a disaster if the last cut in an offcut was charged a blade pass it never makes', function () {
    $result = auditNest(nestingCuts([[2998, 2]]), [6000], [nestingOffcut(1, 5999)], 3);

    expect($result['bestResultOffcuts']['utilisedOffcutBars'])->toHaveCount(1)
        ->and(auditBars($result))->toBe(0);
});

it('would be a disaster if a negative cut handed its bar more room than the bar has', function () {
    $result = auditNest(nestingCuts([[-5000, 1], [3000, 1]]), [6000]);

    expect($result['tooLong'])->toHaveCount(1)
        ->and($result['tooLong'][0]['piece_id'])->toBe(1);

    $bar = $result['utilisedBars'][0]['result'];
    expect($bar['unused'])->toBe(3000)
        ->and($result['efficiency'])->toBe(50.0);
});

it('would be a disaster if a zero, blank or non-numeric length became a cut on the saw', function () {
    $cuts = [
        ['project' => 1, 'piece_id' => 1, 'length' => '0'],
        ['project' => 1, 'piece_id' => 2, 'length' => ''],
        ['project' => 1, 'piece_id' => 3, 'length' => 'abc'],
        ['project' => 1, 'piece_id' => 4, 'length' => null],
        ['project' => 1, 'piece_id' => 5, 'length' => '3000'],
    ];

    $result = auditNest($cuts, [6000]);

    expect($result['tooLong'])->toHaveCount(4)
        ->and(count($result['utilisedBars'][0]['result']['pieces']))->toBe(1);
});

it('would be a disaster if a big nest took so long the page timed out', function () {
    config(['env.nesting_iterations' => 1000]);

    $cuts = [];
    for ($i = 1; $i <= 3000; $i++) {
        $cuts[] = ['project' => 1, 'piece_id' => $i, 'length' => 300 + (($i * 7919) % 5700)];
    }

    $start = microtime(true);
    $first = auditNest($cuts, [6000, 9000, 12000]);
    $elapsed = microtime(true) - $start;

    //Cut by cut it used to take over 30s here. The plan must still account for every cut, and repeat
    //pcov makes this CPU-bound loop about twice as slow, so the clock only counts when coverage is off
    $coverage = count(preg_grep('/^--coverage/', $_SERVER['argv'] ?? [])) > 0;

    expect($coverage ? 0 : $elapsed)->toBeLessThan(25)
        ->and(array_sum(array_map(fn ($e) => $e['count'] * count($e['result']['pieces']), $first['utilisedBars'])))->toBe(3000)
        ->and(auditNest($cuts, [6000, 9000, 12000])['cost'])->toBe($first['cost']);
});

it('would be a disaster if a catalogue edit did not stale the plan a user was shown', function () {
    $business = nestingBusiness();
    $pieces = collect();

    $product = App\Models\Product::factory()->create(['kg_per_m' => 10, 'business_id' => null, 'deprecated' => false]);

    $before = App\Services\NestingFingerprint::of($business, $pieces);
    expect(App\Services\NestingFingerprint::of($business, $pieces))->toBe($before);

    $product->kg_per_m = ((float) $product->kg_per_m) + 1;
    $product->save();

    expect(App\Services\NestingFingerprint::of($business, $pieces))->not->toBe($before);
});

it('would be a disaster if offcuts that exactly cover the cuts still bought a bar', function () {
    //Six offcuts, each cut to the millimetre by 2-3 of these cuts (3mm kerf between them): a subset-sum fit
    $cuts = [2417, 1691, 1842, 1142, 2015, 2264, 2443, 1292, 1326, 2435, 2081, 2101, 2258, 802, 1687, 1005];
    $offcuts = [];
    foreach ([4665, 4704, 3020, 6038, 4404, 6000] as $i => $length) {
        $offcuts[] = nestingOffcut($i + 1, $length);
    }

    $rows = [];
    foreach ($cuts as $i => $length) {
        $rows[] = ['project' => 1, 'piece_id' => $i + 1, 'length' => $length];
    }

    $result = auditNest($rows, [6000], $offcuts, 3);

    expect(auditBars($result))->toBe(0)
        ->and($result['tooLong'])->toBe([])
        ->and($result['bestResultOffcuts']['utilisedOffcutBars'])->toHaveCount(6);
});

it('would be a disaster if every cut was placed on the shelf once and only once', function () {
    $cuts = nestingCuts([[2500, 4], [1800, 3], [900, 5]]);
    $result = auditNest($cuts, [6000], [nestingOffcut(1, 4400), nestingOffcut(2, 5200), nestingOffcut(3, 2700)], 3);

    $placed = [];
    foreach ($result['bestResultOffcuts']['utilisedOffcutBars'] as $bar) {
        foreach ($bar['sourceOffcut']['cuts'] as $cut) {
            $placed[] = $cut['piece_id'];
        }
    }
    foreach ($result['utilisedBars'] as $group) {
        foreach ($group['pieceIdSets'] as $set) {
            array_push($placed, ...$set);
        }
    }
    sort($placed);

    expect($placed)->toBe(range(1, 12));
});

it('would be a disaster if a rack of 500 remnants cost no more to add to than an empty one', function () {
    $business = nestingBusiness(1000);
    $empty = new App\Services\NestingCostModel($business, 20.0, 12000, null, 0);
    $full = new App\Services\NestingCostModel($business, 20.0, 12000, null, 500);

    expect($empty->crowding())->toBe(1.0)
        ->and($full->crowding())->toBe(13.5)
        ->and($full->offcutRackMinutes(2000))->toBeGreaterThan($empty->offcutRackMinutes(2000) * 13)
        ->and($full->offcutDrawMinutes(2000))->toBeGreaterThan($empty->offcutDrawMinutes(2000) * 13)
        //So the shortest piece worth racking climbs as the rack fills
        ->and($full->worthRackingFromMm())->toBeGreaterThan($empty->worthRackingFromMm());
});

it('would be a disaster if the comfortable rack size of zero did not switch crowding off', function () {
    $business = nestingBusiness(1000, 0, ['offcut_rack_comfortable_count' => 0]);

    expect((new App\Services\NestingCostModel($business, 20.0, 12000, null, 500))->crowding())->toBe(1.0);
});

it('would be a disaster if a remnant kept its full value however long it sat', function () {
    $model = new App\Services\NestingCostModel(nestingBusiness(1000), 20.0, 12000);

    expect($model->ageFactor(0))->toBe(1.0)
        //Inside the first 30-day block nothing changes, so a plan does not shift overnight
        ->and($model->ageFactor(29))->toBe(1.0)
        ->and($model->ageFactor(360))->toBeLessThan(0.52)
        ->and($model->ageFactor(730))->toBeLessThan($model->ageFactor(360));

    $off = nestingBusiness(1000, 0, ['offcut_age_half_life_days' => 0]);
    expect((new App\Services\NestingCostModel($off, 20.0, 12000))->ageFactor(3000))->toBe(1.0);
});

it('would be a disaster if a stale offcut was drawn at the same price as a fresh one', function () {
    $model = new App\Services\NestingCostModel(nestingBusiness(1000), 20.0, 12000);

    expect($model->openOffcutCost(5000, 2000, 0, 720))->toBeLessThan($model->openOffcutCost(5000, 2000, 0, 0));
});

it('would be a disaster if the landing page drew a keep-versus-buy curve the cost model would not', function () {
    $this->get('/')->assertInertia(fn ($page) => $page
        ->has('keepVsBuy.points')
        ->where('keepVsBuy.breakEven', fn ($length) => $length > 0)
        ->where('keepVsBuy.breakEvenCrowded', fn ($crowded) => $crowded > 1320)
    );
});
