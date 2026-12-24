<?php

use App\Models\Batch;
use App\Models\ImportRun;
use App\Models\Template;
use App\Services\TemplateFixBrief;

/*
 * A customer can upload, edit and nest on rows a machine-written template read, but cannot close the
 * batch (the "Close batch & start quoting" press) until a person has reviewed that template and every
 * failing row has been fixed and released.
 */

function gateProject(App\Models\User $user): App\Models\Project
{
    $service = new App\Services\DataClassificationService;
    $project = createProject($user);
    createPieces(sampleBOM($project, $service, [[2500, 5], [1500, 2]]), $project, $service);

    return $project->fresh();
}

function gatedTemplate(int $businessId, array $overrides = []): Template
{
    return Template::query()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'business_id' => $businessId,
        'generated_by_ai' => true,
        'released_at' => null,
        ...$overrides,
    ]);
}

it('refuses to close a batch on rows an unreleased template read, and says why', function () {
    test()->actingAs(createUser(1, createBusiness('admin'), true, true));
    seedMasterMaterials();

    $business = createBusiness('fabricator');
    $user = createUser(1, $business, false, true);
    $project = gateProject($user);

    $template = gatedTemplate($business->id);
    ImportRun::create(['project_id' => $project->id, 'template_id' => $template->id, 'rows_seen' => 1, 'rows_imported' => 1]);

    $this->actingAs($user);
    $this->post(route('quotes.store'))->assertSessionHasErrors('batch');
    expect(Batch::count())->toBe(0);

    //Released, the same press goes through
    $template->update(['released_at' => now()]);
    $this->post(route('quotes.store'))->assertRedirect();
    expect(Batch::count())->toBe(1);
});

it('does not gate a project read by a person-written or other template', function () {
    test()->actingAs(createUser(1, createBusiness('admin'), true, true));
    seedMasterMaterials();

    $business = createBusiness('fabricator');
    $user = createUser(1, $business, false, true);
    $project = gateProject($user);

    $typed = gatedTemplate($business->id, ['generated_by_ai' => false]);
    ImportRun::create(['project_id' => $project->id, 'template_id' => $typed->id, 'rows_seen' => 1, 'rows_imported' => 1]);

    $this->actingAs($user);
    $this->post(route('quotes.store'))->assertRedirect();
    expect(Batch::count())->toBe(1);
});

it('lists only incorrect units in the fix brief, with the reviewer comment', function () {
    $template = new Template(['name' => 'Advance Steel']);
    $template->id = 7;

    $payload = [
        'file' => 'bom.xlsx',
        'progress' => ['done' => 3, 'total' => 3],
        'columns' => [],
        'sheet' => [
            ['n' => 2, 'cells' => ['CHS26.9*3.2', 'C350'], 'skipped' => false, 'verdict' => 'incorrect', 'comment' => 'No CHS 26.9x3.2 in catalogue',
                'parsed' => [['matched' => 'none', 'matched_label' => null]]],
            ['n' => 3, 'cells' => ['310UB40', ''], 'skipped' => false, 'verdict' => 'correct', 'comment' => null,
                'parsed' => [['matched' => 'matched', 'matched_label' => '310UB40']]],
        ],
    ];

    $brief = (new TemplateFixBrief)->build($template, $payload);

    expect($brief)->toContain('Row 2')->toContain('No CHS 26.9x3.2 in catalogue')->toContain('MasterMaterials.php')
        ->and($brief)->not->toContain('310UB40');
});
