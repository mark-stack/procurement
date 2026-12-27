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
    expect($elapsed)->toBeLessThan(25)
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
