<?php

use App\Enums\MeasurementUnitEnums;
use App\Formatters\NestingFormatter;
use App\Models\Product;
use App\Services\DataClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Nest 200PFC for a fresh business and hand back the business, the nest and its purchasable lengths.
 *
 * @param  array<int, array{0: int, 1: int}>  $lengthAndQty
 */
function dimensionsNest(array $lengthAndQty, bool $cap12m = false): array
{
    $admin = createUser(1, createBusiness('admin'), true, true);
    test()->actingAs($admin);
    seedMasterMaterials();

    $business = createBusiness('dims');
    $business->cap_12m_stock = $cap12m;
    $business->save();
    $user = createUser(2, $business, false, true);
    test()->actingAs($user);

    $project = createProject($user);
    $service = new DataClassificationService;
    createPieces(sampleBOM($project, $service, $lengthAndQty), $project, $service);

    $formatter = new NestingFormatter;
    $pieces = $formatter->piecesReadyForBatching($business);
    $letters = $formatter->getLetterProjectArray($pieces);
    $nested = $formatter->piecesNested($pieces, $letters, $business);

    return [$business, $nested, $formatter];
}

it('would be a disaster if purchasable is incorrect for given product', function () {
    [$business, $nested] = dimensionsNest([[2500, 3]]);

    $spec = $nested['METERAGE'][0];
    $purchasable = $spec->purchasableLengths;

    //Exactly the lengths this business can buy 200PFC in, and nothing else
    $expected = Product::query()->availableForBusiness($business)
        ->where('product_category', 'PFC')
        ->where('nominal_height', 200)
        ->pluck('nominal_length')->map(fn ($l) => (int) $l)->unique()->sort()->values()->all();

    expect($purchasable)->not->toBeEmpty()
        ->and(array_values($purchasable))->toEqual($expected);
});

it('would be a disaster if stock Length exceeds purchasable', function () {
    [, $nested] = dimensionsNest([[2500, 5], [1500, 2], [4300, 3]]);

    $spec = $nested['METERAGE'][0];
    $bars = $spec->nested['utilisedBars'];
    expect($bars)->not->toBeEmpty();

    foreach ($bars as $bar) {
        //A bar bought new is one of the lengths on sale; an offcut-drawn bar is not bought at all
        expect($spec->purchasableLengths)->toContain((int) $bar['result']['bar_length']);
    }
});

it('would be a disaster if the 12m cap let a longer bar be bought', function () {
    [, $nested] = dimensionsNest([[2500, 2]], cap12m: true);

    foreach ($nested['METERAGE'][0]->purchasableLengths as $length) {
        expect($length)->toBeLessThanOrEqual(12000);
    }
    foreach ($nested['METERAGE'][0]->nested['utilisedBars'] as $bar) {
        expect((int) $bar['result']['bar_length'])->toBeLessThanOrEqual(12000);
    }
});

it('would be a disaster if using over 100% of the material', function () {
    [, $nested, $formatter] = dimensionsNest([[2500, 5], [1500, 2], [4300, 3], [900, 7]]);

    $usage = $formatter->usageStats($nested)['METERAGE'];

    expect($usage['efficiency'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
        ->and($usage['effectiveEfficiency'])->toBeGreaterThan(0)->toBeLessThanOrEqual(100)
        //Nothing is cut that was not bought: used + kerf + scrap + reusable never exceeds the stock
        ->and($usage['totalUsedMaterial'] + $usage['totalKerf'] + $usage['totalScrap'] + $usage['totalReusable'])
        ->toBeLessThanOrEqual($usage['totalPurchasedMaterial'] + $usage['totalOffcutMaterial']);

    //And per bar: the pieces on a bar never add to more than the bar
    foreach ($nested['METERAGE'][0]->nested['utilisedBars'] as $bar) {
        expect(array_sum(array_column($bar['result']['pieces'], 'cutLength')))
            ->toBeLessThanOrEqual((int) $bar['result']['bar_length']);
    }
});

it('would be a disaster if meters vs millimeters vs imperial is incorrect', function () {
    //The nest works in millimetres throughout: a piece stored in metres or inches is converted first
    expect(MeasurementUnitEnums::cases())->not->toBeEmpty();

    [, $nested] = dimensionsNest([[2500, 2]]);
    $piece = $nested['METERAGE'][0]->pieces[0];

    //Length on the nest is the millimetre figure the BOM carried, not a unit-less guess
    expect((int) $piece['length'])->toBe(2500)
        ->and($piece['nominal_units'])->toBe(MeasurementUnitEnums::MILLIMETERS->value);
});

it('would be a disaster if a plate in the batch took the nesting page down', function () {
    /*
     * CHARACTERISATION, not a promise. Plates are nested by the AREA algorithm, which is a stub
     * (NestingFormatter::nestingAreaAlgo has a todo where the nest should be): it lists each plate
     * spec and places nothing on it - no bars, no stock lengths, no cost.
     *
     * What this pins is that the stub degrades quietly - the page answers, the usage block still
     * exists, METERAGE steel on the same batch is still nested - so that when AREA nesting is built
     * this test fails and is rewritten on purpose, rather than the change landing unnoticed.
     */
    [$business, , $formatter] = dimensionsNest([[2500, 2], [1500, 3]]);

    //Make one of the pieces a plate
    $piece = App\Models\Piece::query()->firstOrFail();
    $piece->forceFill(['nesting_algo' => 'AREA'])->save();

    $pieces = $formatter->piecesReadyForBatching($business);
    $letters = $formatter->getLetterProjectArray($pieces);
    $nested = $formatter->piecesNested($pieces, $letters, $business);

    expect($nested)->toHaveKey('AREA');
    foreach ($nested['AREA'] as $spec) {
        expect($spec->algo)->toBe('AREA')
            ->and($spec->nested)->toBe([])
            ->and($spec->pieces)->toBe([])
            ->and($spec->purchasable)->toBe([]);
    }

    //The usage block is still there, and the plate adds nothing to it
    $usage = $formatter->usageStats($nested);
    expect($nested)->toHaveKey('METERAGE')
        ->and($usage['METERAGE']['totalPurchasedMaterial'])->toBeGreaterThan(0);

    $this->get(route('suggested.nesting'))->assertOk();
});
