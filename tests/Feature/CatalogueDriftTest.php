<?php

use App\Models\Product;
use App\Services\CatalogueDrift;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * A catalogue fix lands in the committed file, but the template re-run reads the database. A database
 * the deploy script never touched must not judge the old catalogue and call a fix failed.
 */
it('would be a disaster if a re-run judged a catalogue that lacked a product the file has', function () {
    seedMasterMaterials();

    $missing = Product::where('description', 'M16x150 GR4.6 SS316')->firstOrFail();
    $missing->delete();

    $added = app(CatalogueDrift::class)->addMissing();

    expect($added)->toHaveCount(1)
        ->and(Product::where('description', 'M16x150 GR4.6 SS316')->exists())->toBeTrue();
});

it('does nothing when the database already matches the file', function () {
    seedMasterMaterials();

    $count = Product::count();

    expect(app(CatalogueDrift::class)->addMissing())->toBe([])
        ->and(Product::count())->toBe($count);
});

it('refuses to overwrite or remove anything on its own', function () {
    seedMasterMaterials();

    Product::where('description', 'M16x150 GR4.6 SS316')->update(['pack_size_1' => '7']);

    expect(fn () => app(CatalogueDrift::class)->addMissing())
        ->toThrow(RuntimeException::class, 'catalogue:sync');

    //The corrected value was not put back behind anybody's back
    expect(Product::where('description', 'M16x150 GR4.6 SS316')->value('pack_size_1'))->toBe('7');
});
