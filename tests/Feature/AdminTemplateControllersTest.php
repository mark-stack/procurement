<?php

use App\Http\Controllers\AdminTemplateImportedRowsController;
use App\Models\Template;
use App\Models\TemplateReviewRound;
use App\Models\TemplateRowReview;
use App\Services\TemplateAutoReview;
use App\Services\TemplateFixBrief;
use App\Services\TemplateRelease;
use App\Services\TemplateReverification;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * The six admin-only template routes that nothing exercised over HTTP. The services behind them
 * (release, re-run, auto review, fix brief) have their own tests; these are about what the
 * controllers add - who may call them, which template they act on, and how they answer.
 */

function ctlTemplate(?int $businessId = null): Template
{
    return Template::query()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'business_id' => $businessId ?? createBusiness('customer')->id,
        'generated_by_ai' => true,
        'released_at' => null,
    ]);
}

function ctlUrl(string $name, Template $template): string
{
    return route("admin.businesses.templates.$name", [$template->business_id, $template]);
}

function ctlAdmin()
{
    return createUser(1, createBusiness('admin'), true, true);
}

it('would be a disaster if a non-admin could drive a customer’s template review', function () {
    $template = ctlTemplate();
    $user = createUser(1, createBusiness('gmail'), false, true);

    //Nothing may be reached, so nothing is faked: a call getting through would try the real services
    $this->actingAs($user);
    $this->get(ctlUrl('source-file', $template))->assertRedirect('/');
    $this->get(ctlUrl('fix-brief', $template))->assertRedirect('/');
    $this->post(ctlUrl('row-reviews', $template), ['sheet_row' => 3, 'verdict' => 'correct'])->assertRedirect('/');
    $this->post(ctlUrl('rerun', $template))->assertRedirect('/');
    $this->post(ctlUrl('release', $template))->assertRedirect('/');
    $this->post(ctlUrl('auto-review', $template))->assertRedirect('/');

    expect(TemplateRowReview::count())->toBe(0)
        ->and($template->fresh()->released_at)->toBeNull();
});

it('would be a disaster if a template could be acted on through another business’s url', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();
    $elsewhere = createBusiness('somewhere-else');

    //Scoped bindings: the template does not belong to this business, so it is not found
    $url = fn (string $name) => route("admin.businesses.templates.$name", [$elsewhere->id, $template]);

    $this->post($url('row-reviews'), ['sheet_row' => 3, 'verdict' => 'correct'])->assertNotFound();
    $this->post($url('release'))->assertNotFound();
    $this->post($url('rerun'))->assertNotFound();
    $this->get($url('source-file'))->assertNotFound();

    expect(TemplateRowReview::count())->toBe(0);
});

it('records, overrules and clears an admin’s verdict on a row', function () {
    $admin = ctlAdmin();
    $this->actingAs($admin);
    $template = ctlTemplate();
    $url = ctlUrl('row-reviews', $template);

    //The model's call is on the row first; a click is a person's, and takes it over
    TemplateRowReview::create([
        'template_id' => $template->id, 'sheet_row' => 7, 'column_index' => 2,
        'verdict' => 'incorrect', 'comment' => 'wrong length', 'by_ai' => true,
    ]);

    $this->postJson($url, ['sheet_row' => 7, 'column_index' => 2, 'verdict' => 'correct'])
        ->assertOk()->assertJson(['ok' => true]);

    $review = TemplateRowReview::where('template_id', $template->id)->sole();
    expect($review->verdict)->toBe('correct')
        ->and((bool) $review->by_ai)->toBeFalse()
        ->and($review->reviewed_by)->toBe($admin->id)
        //A comment explains an incorrect verdict, so it goes when the verdict stops being one
        ->and($review->comment)->toBeNull();

    //Whole-row verdict and the two checks on a skipped row are separate verdicts
    $this->postJson($url, ['sheet_row' => 7, 'verdict' => 'incorrect', 'comment' => 'skipped in error', 'check' => 'skip'])->assertOk();
    $this->postJson($url, ['sheet_row' => 7, 'verdict' => 'correct', 'check' => 'match'])->assertOk();

    expect(TemplateRowReview::where('template_id', $template->id)->orderBy('column_index')->pluck('column_index')->all())
        ->toBe([-3, -2, 2]);

    //A null verdict clears it
    $this->postJson($url, ['sheet_row' => 7, 'column_index' => 2, 'verdict' => null])->assertOk();

    expect(TemplateRowReview::where('template_id', $template->id)->where('column_index', 2)->exists())->toBeFalse()
        ->and(TemplateRowReview::where('template_id', $template->id)->count())->toBe(2);
});

it('refuses a verdict that is neither correct nor incorrect', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();

    $this->postJson(ctlUrl('row-reviews', $template), ['sheet_row' => 3, 'verdict' => 'fine'])
        ->assertUnprocessable()->assertJsonValidationErrors('verdict');
    $this->postJson(ctlUrl('row-reviews', $template), ['sheet_row' => 0, 'verdict' => 'correct'])
        ->assertUnprocessable()->assertJsonValidationErrors('sheet_row');

    expect(TemplateRowReview::count())->toBe(0);
});

it('reports a release as a flash, and a refused one as a warning rather than an error page', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();

    $this->mock(TemplateRelease::class, fn ($m) => $m->shouldReceive('release')->once()
        ->andReturn(['files' => 1, 'skipped' => 2, 'emailed' => 3]));

    $this->post(ctlUrl('release', $template))
        ->assertRedirect()
        ->assertSessionHas('success', 'Released "'.$template->name.'": 1 list re-read, 2 left as they were, 3 customers emailed.');

    $this->mock(TemplateRelease::class, fn ($m) => $m->shouldReceive('release')->once()
        ->andThrow(new RuntimeException('Review every failing row first.')));

    $this->post(ctlUrl('release', $template))
        ->assertRedirect()
        ->assertSessionHas('warning', 'Review every failing row first.');
});

it('answers a re-run with the round, and a refused or crashed one in the shape the page reads', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()->andReturn(new TemplateReviewRound([
        'number' => 2, 'units' => 10, 'correct' => 9, 'incorrect' => 1, 'unjudged' => 0, 'error' => null,
    ])));

    $this->postJson(ctlUrl('rerun', $template))
        ->assertOk()
        ->assertJson(['ok' => true, 'round' => 2, 'units' => 10, 'correct' => 9, 'incorrect' => 1, 'unjudged' => 0, 'clean' => false]);

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()
        ->andThrow(new RuntimeException('No sample to re-run.')));

    $this->postJson(ctlUrl('rerun', $template))
        ->assertUnprocessable()->assertJson(['ok' => false, 'error' => 'No sample to re-run.']);

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()
        ->andThrow(new LogicException('boom')));

    $this->postJson(ctlUrl('rerun', $template))
        ->assertStatus(500)->assertJson(['ok' => false, 'error' => 'The re-run failed: boom']);
});

it('would be a disaster if the auto review overwrote a verdict a person gave', function () {
    $admin = ctlAdmin();
    $this->actingAs($admin);
    $template = ctlTemplate();

    $this->mock(AdminTemplateImportedRowsController::class, fn ($m) => $m->shouldReceive('payload')->andReturn(['file' => 'sample.xlsx']));

    $verdict = fn (int $row, string $v) => [
        'sheet_row' => $row, 'column_index' => 1, 'verdict' => $v,
        'comment' => 'model says', 'description' => '200PFC', 'matched_label' => '200 PFC',
    ];

    $this->mock(TemplateAutoReview::class, fn ($m) => $m->shouldReceive('review')->once()->andReturn([
        'verdicts' => [$verdict(4, 'incorrect'), $verdict(5, 'incorrect'), $verdict(6, 'correct')],
        'asked' => 3, 'remaining' => 0, 'error' => null,
    ]));

    //Row 4 a person called correct, row 5 the model called correct earlier, row 6 nobody has seen
    TemplateRowReview::create(['template_id' => $template->id, 'sheet_row' => 4, 'column_index' => 1, 'verdict' => 'correct', 'by_ai' => false]);
    TemplateRowReview::create(['template_id' => $template->id, 'sheet_row' => 5, 'column_index' => 1, 'verdict' => 'correct', 'by_ai' => true]);

    $this->postJson(ctlUrl('auto-review', $template))
        ->assertOk()->assertJson(['ok' => true, 'reviewed' => 3, 'remaining' => 0, 'error' => null]);

    $byRow = TemplateRowReview::where('template_id', $template->id)->get()->keyBy('sheet_row');

    expect($byRow[4]->verdict)->toBe('correct')
        ->and((bool) $byRow[4]->by_ai)->toBeFalse()
        ->and($byRow[5]->verdict)->toBe('incorrect')
        ->and((bool) $byRow[5]->by_ai)->toBeTrue()
        ->and($byRow[6]->verdict)->toBe('correct')
        ->and($byRow[6]->reviewed_by)->toBe($admin->id);
});

it('refuses an auto review when the sample spreadsheet is not kept', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();

    $this->mock(AdminTemplateImportedRowsController::class, fn ($m) => $m->shouldReceive('payload')->andReturn(['file' => null]));
    $this->mock(TemplateAutoReview::class, fn ($m) => $m->shouldNotReceive('review'));

    $this->postJson(ctlUrl('auto-review', $template))
        ->assertUnprocessable()
        ->assertJson(['ok' => false, 'error' => 'No sample to review: the source spreadsheet is not kept.']);
});

it('hands over the fix brief as markdown, and 404s on a source file that is not kept', function () {
    $this->actingAs(ctlAdmin());
    $template = ctlTemplate();

    $this->mock(AdminTemplateImportedRowsController::class, fn ($m) => $m->shouldReceive('payload')->andReturn(['file' => 'sample.xlsx']));
    $this->mock(TemplateFixBrief::class, fn ($m) => $m->shouldReceive('build')->once()->andReturn("# Fix brief\n"));

    $this->get(ctlUrl('fix-brief', $template))
        ->assertOk()
        ->assertHeader('Content-Type', 'text/markdown; charset=UTF-8')
        ->assertSee('# Fix brief');

    //No import has recorded this template reading a stored file
    $this->get(ctlUrl('source-file', $template))->assertNotFound();
});
