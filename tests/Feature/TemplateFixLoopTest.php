<?php

use App\Models\ImportRun;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Models\Template;
use App\Models\TemplateReviewRound;
use App\Models\TemplateRowReview;
use App\Notifications\TemplateReviewedEmail;
use App\Services\TemplateRelease;
use App\Services\TemplateReread;
use App\Services\TemplateReverification;
use App\Services\UploadImporter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAnthropic;

/*
 * The whole fix loop on one real sheet: an AI-written template read it, a reviewer marked a row wrong,
 * the code was "fixed" (simulated by restoring the row's reading), a re-run came back clean, and the
 * release re-read the customer's list, lifted the hold and emailed what changed.
 *
 * The wrong reading is simulated by tampering with the stored row, because that is exactly the state a
 * customer's list is in after the importer has since been fixed.
 */

function loopWorld(): array
{
    Storage::fake('local');
    seedMasterMaterials();

    $business = createBusiness('fabricator');
    $user = createUser(1, $business, false, true);
    test()->actingAs($user);

    $template = $business->templates()->create([
        'name' => 'Loop list', 'source' => 'TEKLA', 'type' => 'CAD_BILL_OF_MATERIALS',
        'heading_cell' => 'A1', 'expected_heading_labels' => ['Profile', 'Qty', 'Length (mm)'],
        'first_description_cell' => 'A2', 'first_sub_qty_cell' => 'B2', 'first_length_required_cell' => 'C2',
        'assembly_mark_rule' => 'NONE', 'length_width_units' => 'mm',
        'active' => true, 'generated_by_ai' => true,
    ]);

    $project = createProject($user);
    $file = UploadedFile::fake()->createWithContent('loop.csv', "Profile,Qty,Length (mm)\n250PFC,4,9000\n310UB40,6,12000\n");
    $outcome = app(UploadImporter::class)->intoNewProject($project, [$file], $user);

    expect($outcome->succeeded)->toBeTrue();

    return [$business, $user, $template->fresh(), $project->fresh()];
}

function tamperWithRowTwo(Project $project): void
{
    //As if an old importer had read the 250PFC as something else
    $row = RawMaterialQuote::where('project_id', $project->id)->where('csv_index', 1)->first();
    $row->update(['general_product_matches' => serialize(['results' => [], 'hint' => null])]);
}

it('re-reads a list with the current code and says what changed', function () {
    [, , $template, $project] = loopWorld();
    $file = $project->materialListFile ?? App\Models\MaterialListFile::where('project_id', $project->id)->first();

    $reread = app(TemplateReread::class);
    expect($reread->apply($file))->toHaveKey('changes')
        ->and($reread->apply($file)['changes'])->toBe(['added' => [], 'removed' => [], 'changed' => []]);

    tamperWithRowTwo($project);

    $result = $reread->apply($file);

    expect($result['changes']['changed'])->toHaveCount(1)
        ->and($result['changes']['changed'][0]['sheet_row'])->toBe(2);
});

it('leaves a list alone when any of it is already on a batch', function () {
    [, , , $project] = loopWorld();
    $file = App\Models\MaterialListFile::where('project_id', $project->id)->first();

    App\Models\Piece::where('project_id', $project->id)->update(['batch_id' => App\Models\Batch::forceCreate(['user_id' => $project->user_id])->id]);

    expect(app(TemplateReread::class)->apply($file))->toHaveKey('skipped');
})->skip(fn () => ! Schema::hasColumn('batches', 'user_id'), 'batch shape differs');

it('dry-runs the sample without touching the customer\'s list, and verifies on a clean round', function () {
    [$business, $user, $template, $project] = loopWorld();
    $admin = createUser(2, createBusiness('platform'), true, true);

    tamperWithRowTwo($project);
    $before = RawMaterialQuote::where('project_id', $project->id)->orderBy('id')->pluck('general_product_matches', 'id')->all();

    //The reviewer marked the wrongly read row; everything else was right
    foreach ([[2, -1, 'incorrect'], [3, -1, 'correct'], [1, 0, 'correct'], [1, 1, 'correct'], [1, 2, 'correct']] as [$row, $col, $verdict]) {
        TemplateRowReview::create(['template_id' => $template->id, 'sheet_row' => $row, 'column_index' => $col, 'verdict' => $verdict, 'comment' => $verdict === 'incorrect' ? 'not matched' : null]);
    }

    $fake = FakeAnthropic::sequence(['verdicts' => [['id' => '2', 'verdict' => 'correct', 'comment' => null]]]);

    $round = app(TemplateReverification::class)->run($template->fresh(), $admin);

    expect($round->number)->toBe(1)
        ->and($round->incorrect)->toBe(0)
        ->and($round->passed())->toBeTrue()
        ->and($template->fresh()->verified_at)->not->toBeNull()
        //Only the wrong row, whose reading changed, was asked about
        ->and($fake->calls)->toHaveCount(1)
        ->and($fake->calls[0]['input'])->toContain('"id":"2"')->not->toContain('"id":"3"')
        //And the customer's list is exactly as it was
        ->and(RawMaterialQuote::where('project_id', $project->id)->orderBy('id')->pluck('general_product_matches', 'id')->all())->toBe($before)
        ->and(Project::where('name', 'like', 'Template re-run%')->count())->toBe(0)
        ->and(TemplateReviewRound::count())->toBe(1);
});

it('does not verify while a row is still wrong', function () {
    [, , $template, $project] = loopWorld();
    tamperWithRowTwo($project);

    FakeAnthropic::sequence(['verdicts' => [['id' => '2', 'verdict' => 'incorrect', 'comment' => 'still wrong']]]);

    $round = app(TemplateReverification::class)->run($template->fresh());

    expect($round->passed())->toBeFalse()->and($template->fresh()->verified_at)->toBeNull();
});

it('releases only a verified template, re-reads the lists, lifts the hold and emails what changed', function () {
    Notification::fake();
    [, $user, $template, $project] = loopWorld();
    $admin = createUser(2, createBusiness('platform'), true, true);
    tamperWithRowTwo($project);

    $template->update(['released_at' => null, 'verified_at' => null]);

    expect(fn () => app(TemplateRelease::class)->release($template->fresh(), $admin))->toThrow(RuntimeException::class);

    $template->update(['verified_at' => now()]);
    $result = app(TemplateRelease::class)->release($template->fresh(), $admin);

    expect($result)->toBe(['files' => 1, 'skipped' => 0, 'emailed' => 1])
        ->and($template->fresh()->released_at)->not->toBeNull()
        ->and($template->fresh()->released_by_user_id)->toBe($admin->id);

    Notification::assertSentTo($user, TemplateReviewedEmail::class, function (TemplateReviewedEmail $mail) use ($user) {
        $text = collect($mail->toMail($user)->introLines)->implode("\n");

        return $mail->projects[0]['changes']['changed'] !== [] && str_contains($text, 'Changed (1)') && str_contains($text, 'No action is needed');
    });
});

it('does not release a template on "Mark reviewed" while anything is marked incorrect', function () {
    $business = createBusiness('fabricator');
    $admin = createUser(1, createBusiness('platform'), true, true);
    $template = $business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'generated_by_ai' => true, 'reviewed_at' => null, 'released_at' => null,
    ]);

    app()->bind(App\Http\Controllers\AdminTemplateImportedRowsController::class, fn () => new class extends App\Http\Controllers\AdminTemplateImportedRowsController
    {
        public function payload(App\Models\Business $business, Template $template, ?App\Models\MaterialListFile $sample = null): array
        {
            return ['progress' => ['done' => 2, 'total' => 2, 'incorrect' => 1]];
        }
    });

    $this->actingAs($admin)->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))->assertSessionHas('warning');

    $template->refresh();

    expect($template->reviewed_at)->not->toBeNull()
        ->and($template->verified_at)->toBeNull()
        ->and($template->released_at)->toBeNull();
});

it('shows the new reading and a count of what is wrong NOW once a round has run, not the stored import', function () {
    [$business, , $template, $project] = loopWorld();
    $admin = createUser(2, createBusiness('platform'), true, true);

    tamperWithRowTwo($project);

    foreach ([[2, -1, 'incorrect'], [3, -1, 'correct'], [1, 0, 'correct'], [1, 1, 'correct'], [1, 2, 'correct'],
        //Left over from when this row was skipped: a question nobody is asking now that it imports
        [2, -2, 'incorrect'], [2, -3, 'incorrect']] as [$row, $col, $verdict]) {
        TemplateRowReview::create(['template_id' => $template->id, 'sheet_row' => $row, 'column_index' => $col, 'verdict' => $verdict, 'comment' => null]);
    }

    $panel = fn () => app(\App\Http\Controllers\AdminTemplateImportedRowsController::class)($business, $template->fresh())->getData(true);

    //Before any round the panel is the stored import: the tampered row is still unmatched (stale -2/-3 verdicts no longer count)
    expect($panel()['progress']['incorrect'])->toBe(1);

    FakeAnthropic::sequence(['verdicts' => [['id' => '2', 'verdict' => 'correct', 'comment' => null]]]);
    app(TemplateReverification::class)->run($template->fresh(), $admin);

    $after = $panel();

    expect($after['progress']['incorrect'])->toBe(0)
        ->and(collect($after['sheet'])->firstWhere('n', 2)['verdict'])->toBe('correct')
        ->and(collect($after['sheet'])->firstWhere('n', 2)['parsed'][0]['matched_label'] ?? null)->not->toBeNull()
        //The customer's own list is still as the old importer left it
        ->and(RawMaterialQuote::where('project_id', $project->id)->where('csv_index', 1)->first()->general_product_matches)
        ->toBe(serialize(['results' => [], 'hint' => null]));
});
