<?php

use App\Models\Product;
use App\Services\StandardSectionCheck;
use Database\Seeders\MasterMaterialsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(MasterMaterialsSeeder::class);
    $this->check = new StandardSectionCheck;
});

/**
 * The formula is only worth trusting where nobody has to take it on faith, so the first test holds
 * it against every mass the committed catalogue already carries. A family that does not reproduce
 * its own catalogue within tolerance has no business deriving the next row.
 */
it('reproduces the mass of every catalogue row it has a rule for', function () {
    $out = [];

    foreach (array_keys(StandardSectionCheck::GEOMETRY_TOLERANCE) as $category) {
        //Steel only: the density passed is steel's, and aluminium rows are derived from steel's by 2700/7850
        Product::query()->active()->where('product_category', $category)->where('material', 'PLAIN_CARBON_STEEL')->whereNotNull('kg_per_m')->get()
            ->each(function (Product $p) use ($category, &$out) {
                $geometry = $this->check->geometry($category, $p->toArray(), 7850.0);
                $error = abs($geometry - $p->kg_per_m) / $p->kg_per_m;

                if ($error > StandardSectionCheck::GEOMETRY_TOLERANCE[$category]) {
                    $out[] = sprintf('%s: %.3f vs %.3f (%.1f%%)', $p->description, $geometry, $p->kg_per_m, $error * 100);
                }
            });
    }

    expect($out)->toBe([]);
});

it('accepts a real tube in a wall the family carries, and works out its mass and bore', function () {
    //33.7x3.2 C350 is stocked by hand now; this is about a size the catalogue lacks
    Product::query()->where('description', 'like', 'CHS % C350 6.5m')->delete();

    $result = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 33.7, 'wall' => 3.2,
    ]);

    expect($result['reasons'])->toBe([])
        ->and($result['standard'])->toBeTrue()
        //The galvanised GR250 tube of the same size already publishes 2.41, and same-metal siblings are preferred
        ->and($result['mass'])->toBe(['kg_per_m' => 2.41, 'source' => 'sibling'])
        //Whatever lengths the catalogue already buys GR350 tube in, shortest first
        ->and(collect($result['rows'])->pluck('nominal_length')->map(fn ($l) => (int) $l)->all())->toContain(9000, 12000)
        ->and($result['rows'][0]['nominal_width'])->toBe('25')
        ->and(collect($result['rows'])->pluck('description')->all())->toContain('CHS 25nb (Ø33.7x3.2) 9m');
});

it('falls back to geometry when no row of the catalogue has the size at all', function () {
    Product::query()->where('product_category', 'CHS')->where('precise_width', '33.7')->where('wall', 3.2)->delete();

    $result = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 33.7, 'wall' => 3.2,
    ]);

    expect($result['mass']['source'])->toBe('geometry')
        ->and($result['mass']['kg_per_m'])->toEqualWithDelta(2.41, 0.03);
});

it('refuses a wall nobody publishes, and a diameter the catalogue has never carried', function () {
    $wall = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 33.7, 'wall' => 3.3,
    ]);
    $diameter = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 35.0, 'wall' => 3.2,
    ]);

    expect($wall['standard'])->toBeFalse()->and($wall['rows'])->toBe([])
        ->and($diameter['standard'])->toBeFalse();
});

it('refuses a known wall on a size it has never been rolled in', function () {
    $result = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 26.9, 'wall' => 12.7,
    ]);

    expect($result['standard'])->toBeFalse();
});

it('does not stock a row the catalogue already holds', function () {
    $result = $this->check->check([
        'product_category' => 'CHS', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => 76.1, 'wall' => 4.0,
    ]);

    expect($result['standard'])->toBeFalse()
        ->and(implode(' ', $result['reasons']))->toContain('already in the catalogue');
});

it('scales a published mass by density for the same section in another metal', function () {
    //90x90x8 is steel-only; the aluminium angles stocked on 2026-12-24 stop at 100x100x8
    $result = $this->check->check([
        'product_category' => 'EA', 'material' => 'ALUMINIUM', 'grade' => 'GR6060', 'surface' => 'NONE',
        'nominal_width' => 90, 'nominal_height' => 90, 'wall' => 8,
    ]);

    //Steel 90x90x8 is 10.6, and aluminium is 2700/7850 of it - not geometry, which would drop the fillets
    expect($result['mass'])->toBe(['kg_per_m' => round(10.6 * 2700 / 7850, 3), 'source' => 'sibling']);
});

it('stocks aluminium angle at the mass its steel twin implies, so a derived mass and a stocked one agree', function () {
    $alu = Product::query()->where('description', '50x50x6 EA 6060 Aluminium 6m')->firstOrFail();

    expect((float) $alu->kg_per_m)->toBe(round(4.46 * 2700 / 7850, 3))
        ->and($this->check->check([
            'product_category' => 'EA', 'material' => 'ALUMINIUM', 'grade' => 'GR6060', 'surface' => 'NONE',
            'nominal_width' => 50, 'nominal_height' => 50, 'wall' => 6,
        ])['reasons'])->not->toBeEmpty();
});

it('will not derive an angle from its cross-section when no other metal gives a published mass', function () {
    $result = $this->check->check([
        'product_category' => 'EA', 'material' => 'PLAIN_CARBON_STEEL', 'grade' => 'GR300', 'surface' => 'NONE',
        'nominal_width' => 50, 'nominal_height' => 50, 'wall' => 4,
    ]);

    expect($result['standard'])->toBeFalse()->and($result['rows'])->toBe([]);
});

it('has no rule for a category it was not written for', function () {
    expect($this->check->check(['product_category' => 'UB', 'material' => 'PLAIN_CARBON_STEEL'])['standard'])->toBeFalse();
});


it('will not copy a tube mass from a sibling that disagrees with the cross-section', function () {
    //Corrupt the one published tube, so the sibling the size would be scaled from is wrong
    $sibling = Product::query()->where('product_category', 'CHS')->whereNotNull('kg_per_m')->where('wall', '>', 0)->first();
    Product::query()->where('product_category', 'CHS')
        ->where('precise_width', $sibling->precise_width)->where('wall', $sibling->wall)
        ->update(['kg_per_m' => $sibling->kg_per_m * 1.5]);

    $result = $this->check->check([
        'product_category' => 'CHS', 'material' => $sibling->material, 'grade' => 'GR350', 'surface' => 'NONE',
        'precise_width' => $sibling->precise_width, 'wall' => $sibling->wall,
    ]);

    expect($result['standard'])->toBeFalse();
});


it('stocks a CAD list\'s CHS and RHS under the grade the list names, unreviewed, in the lengths that size is already bought in', function () {
    /*
     * A Tekla export tags hollow sections 300PLUS. The sizes are real and stocked - under C250/C350 -
     * so the rows read as "not found". The size is what a CAD list is trusted for; the grade is the
     * admin's to confirm, which is what the unreviewed flag is.
     */
    config(['catalogue.proposals.enabled' => true]);
    test()->actingAs(createUser(1, createBusiness('admin'), true, true));
    seedMasterMaterials();
    $project = createProject(createUser(1, createBusiness('fab'), false, true));

    expect(app(App\Services\CatalogueProposer::class)->proposeFor('CHS114.3*5.4', ['grade' => '300PLUS'], $project))->toBe(3)
        ->and(app(App\Services\CatalogueProposer::class)->proposeFor('RHS150*100*6.0', ['grade' => '300PLUS'], $project))->toBe(2);

    $rhs = App\Models\Product::query()->awaitingReview()->where('product_category', 'RHS')->get();

    expect($rhs)->toHaveCount(2)
        ->and($rhs->pluck('grade')->unique()->all())->toBe(['GR300'])
        ->and($rhs->pluck('nominal_length')->map(fn ($l) => (int) $l)->sort()->values()->all())->toBe([8000, 12000])
        ->and((float) $rhs->first()->kg_per_m)->toBe(21.4);

    //An RHS dimension the catalogue has never carried is still left to a person
    expect(app(App\Services\CatalogueProposer::class)->proposeFor('RHS999*100*6.0', ['grade' => '300PLUS'], $project))->toBe(0);
});
