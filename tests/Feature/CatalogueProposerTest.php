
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
        ->and($rhs->pluck('nominal_length')->sort()->values()->all())->toBe(['12000', '8000'])
        ->and((float) $rhs->first()->kg_per_m)->toBe(21.4);

    //An RHS dimension the catalogue has never carried is still left to a person
    expect(app(App\Services\CatalogueProposer::class)->proposeFor('RHS999*100*6.0', ['grade' => '300PLUS'], $project))->toBe(0);
});
