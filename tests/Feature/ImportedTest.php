<?php

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Models\Product;
use App\Services\DataClassificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('would be a disaster if user custom products are not recognised again', function () {
    $business = createBusiness('biz1');
    $business->update(['allow_custom_products' => true]);
    $user = createUser(1, $business, false, true);
    $colleague = createUser(2, $business, false, true);

    $row = createRawMaterialQuote200Pfc(createProject($user), MaterialEnums::PLAIN_CARBON_STEEL, GradeEnums::GR300, 9000);

    $this->actingAs($user)
        ->post(route('raw.material.quote.customisations'), [
            'deletedIds' => [],
            [
                'data' => [
                    'id' => $row->id,
                    'description' => '200PFC',
                    'length_required' => 9000,
                    'width_required' => null,
                    'sub_qty' => 2,
                ],
                'selected' => [
                    'product_category' => ProductEnums::PFC->value,
                    'material' => MaterialEnums::PLAIN_CARBON_STEEL->value,
                    'grade' => GradeEnums::GR300->value,
                    'nominal_length' => null,
                    'nominal_width' => null,
                    'nominal_height' => null,
                    'nesting_algo' => NestingEnums::METERAGE->value,
                    'purchasable_length_1' => 6000,
                    'purchasable_length_2' => 9000,
                    'purchasable_length_3' => null,
                    'purchasable_width_1' => null,
                    'purchasable_width_2' => null,
                    'purchasable_width_3' => null,
                ],
                'selected_other' => ['product_category' => null, 'material' => null, 'grade' => null],
            ],
        ])
        ->assertRedirect();

    //Saved into the business's own price book, one row per length it can be bought in
    expect(Product::where('business_id', $business->id)->where('description', '200PFC')->count())->toBe(2)
        ->and((bool) $row->fresh()->custom_confirmed)->toBeTrue();

    //Recognised again: the same description on anybody in that business finds it, a stranger's does not
    $found = (new DataClassificationService)->findCustomProductMatches('200PFC', $colleague);
    $stranger = createUser(1, createBusiness('biz2'), false, true);

    expect($found)->not->toBeEmpty()
        ->and((new DataClassificationService)->findCustomProductMatches('200PFC', $stranger))->toBeEmpty();
});

//todo more
