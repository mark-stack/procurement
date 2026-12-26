<?php

use App\Enums\TemplateLearningEnums;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Models\Template;
use App\Models\TemplateLearningAttempt;
use App\Models\User;
use App\Notifications\TemplateLearnedEmail;
use App\Notifications\TemplateLearningFailedEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeAnthropic;

uses(RefreshDatabase::class);

/**
 * A customer uploads a spreadsheet nobody has recorded a template for, and it imports anyway.
 *
 * This is what replaced onboarding. A new business used to land on a page asking it to email us
 * example bills of materials, and wait up to two business days while somebody here read each one,
 * filled in the templates form, tested it and pressed Activate. The reading and the testing were
 * already automated and sat behind the admin templates screen; what was missing was letting a
 * customer's own upload trigger them.
 *
 * The gate is unchanged, which is the point. TemplateTestChecklist::passed() is what stops an admin
 * saving a template that would import nothing, and it is what stops one being written here - the same
 * function, over the same extraction, run by the same TemplateTestService. A template a customer's
 * upload wrote has cleared exactly what a template we type has to clear.
 *
 * So these cover the two halves: that a passing proposal becomes a live template and the file
 * imports, and that a failing one becomes nothing at all - no template, no half-template, no
 * inactive row - plus an attempt an admin can pick up and an email telling them to.
 */
function learningUpload(string $file = 'tekla_assembly_list.xlsx'): UploadedFile
{
    return new UploadedFile(
        public_path('examples/'.$file),
        $file,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        null,
        true,
    );
}

/**
 * The two Anthropic calls one learning attempt makes, in the order it makes them: the proposal that
 * describes the sheet, then the review that reads the extracted rows back.
 *
 * A sequence rather than one response for both, because they are different questions with different
 * schemas - and answering the review with the proposal's shape leaves looks_like_materials_list
 * absent, which reads as false and fails the template for a reason that is about the fake.
 *
 * @param  array<string, mixed>  $proposal
 * @param  array<string, mixed>  $review
 */
function fakeLearningCalls(array $proposal, array $review = []): FakeAnthropic
{
    //Exactly two answers: a third call fails the way a rate limit does
    return FakeAnthropic::sequence([
        'name' => 'Assembly List',
        'source' => 'TEKLA',
        'type' => 'CAD_BILL_OF_MATERIALS',
        'expected_heading_labels' => [],
        'heading_cell' => null,
        'first_description_cell' => null,
        'first_material_cell' => null,
        'first_grade_cell' => null,
        'first_surface_cell' => null,
        'first_length_required_cell' => null,
        'first_width_required_cell' => null,
        'first_sub_qty_cell' => null,
        'length_width_units' => 'mm',
        'confidence' => 'high',
        'notes' => 'Heading row 6, first data row 7.',
        ...$proposal,
    ], [
    'looks_like_materials_list' => true,
    'description_column_correct' => true,
    'columns_aligned' => true,
    'quantities_plausible' => true,
    'lengths_plausible' => true,
    'verdict' => 'valid',
    'confidence' => 'high',
    'summary' => 'Steel sections with lengths and quantities.',
    'issues' => [],
        ...$review,
    ]);
}

/**
 * The cells that really describe public/examples/tekla_assembly_list.xlsx - the same ones
 * Tests\Support\ExampleTemplates records by hand for it.
 *
 * Given as the model's answer because a model reading that sheet correctly is the case worth testing:
 * everything after the answer is ours, and all of it has to work on a right answer before being
 * trusted with a wrong one.
 *
 * @return array<string, mixed>
 */
function correctAssemblyListReading(): array
{
    return [
        'heading_cell' => 'A6',
        'expected_heading_labels' => ['Mark', 'Qty', 'Profile', 'Name', 'Finish', 'Length (mm)', 'Unit Area (m2)', 'Unit Weight (kg)'],
        'first_description_cell' => 'D7',
        'first_surface_cell' => 'O7',
        'first_length_required_cell' => 'S7',
        'first_sub_qty_cell' => 'B7',
        'length_width_units' => 'mm',
    ];
}

/**
 * Staff of a business with no templates at all, which is what registration creates.
 */
function customerWithNoTemplates(): User
{
    $business = createBusiness('newfabricator');

    return createUser(2, $business, false, true);
}

function uploadToNewProject(User $user, UploadedFile $file, string $name = 'First job'): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)
        ->from('/dashboard')
        ->post(route('projects.store'), [
            'name' => $name,
            'reference' => null,
            'date_materials_required' => null,
            'date_fabrication_begins' => now()->addMonth()->toDateString(),
            'tentative' => false,
            'excel' => [$file],
        ]);
}

it('would be a disaster if a customer with no template still had to email us their spreadsheet', function () {
    /*
     * The whole feature. A business nobody has set up uploads a Tekla report, and it imports - the
     * template is written, tested against that same file, and saved live on the way through.
     */
    seedMasterMaterials();
    fakeLearningCalls(correctAssemblyListReading());
    Notification::fake();

    $admin = createUser(1, createBusiness('platform'), true, true);
    $user = customerWithNoTemplates();

    expect($user->business->templates()->count())->toBe(0);

    uploadToNewProject($user, learningUpload());

    $template = $user->business->templates()->sole();

    expect($template->active)->toBeTrue()
        ->and($template->generated_by_ai)->toBeTrue()
        //Nobody has read it. That is the whole of what the flag is for
        ->and($template->reviewed_at)->toBeNull()
        ->and($template->canDetect())->toBeTrue();

    //The project was kept, and the materials came out of the file
    expect(Project::count())->toBe(1)
        ->and(RawMaterialQuote::count())->toBeGreaterThan(0);

    /*
     * And an admin is told. Only the failure used to be emailed, so the one outcome nobody here
     * heard about was a template written by a model, live, reading a customer's bills of materials
     * and never looked at by a person - with the only trace a badge on one business's screen.
     */
    Notification::assertSentTo($admin, TemplateLearnedEmail::class);
});

it('recognises the same format next time without asking anybody', function () {
    /*
     * The reason the template is saved rather than used once and thrown away. The second upload of a
     * format we have learned has to be an ordinary import: no Anthropic call, no attempt, no second
     * template describing the same table - which would read every row twice and import it twice.
     */
    seedMasterMaterials();
    $fake = fakeLearningCalls(correctAssemblyListReading());

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload(), 'First job');

    expect($user->business->templates()->count())->toBe(1);

    //Two calls were made and the fake refuses a third, so a second attempt would fail loudly
    uploadToNewProject($user, learningUpload(), 'Second job');

    expect($user->business->templates()->count())->toBe(1)
        ->and(TemplateLearningAttempt::count())->toBe(0)
        ->and(Project::count())->toBe(2);

    expect($fake->calls)->toHaveCount(2);
});

it('would be a disaster if a template that imports nothing were saved anyway', function () {
    /*
     * The gate, from the customer's side. A model that places the columns one cell out passes every
     * check about the record - they are all real cells on the right row - and extracts a column of
     * weights as descriptions, which matches nothing in the catalogue.
     *
     * Nothing may come of that. Not a live template, not an inactive one to be tidied up later: a row
     * in this table is what uploads are matched against, and a wrong one reads the columns beside the
     * ones it wants for every file the customer sends from then on.
     */
    seedMasterMaterials();
    fakeLearningCalls([
        ...correctAssemblyListReading(),
        //Unit Weight (kg), not Profile. Plausible strings, no steel
        'first_description_cell' => 'Z7',
    ], ['looks_like_materials_list' => false, 'verdict' => 'invalid', 'summary' => 'These are weights, not sections.']);

    Notification::fake();

    $user = customerWithNoTemplates();
    createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload());

    expect($user->business->templates()->count())->toBe(0);
});

it('tells the customer plainly when nothing in the sheet is something we sell, and bothers nobody', function () {
    /*
     * A list of nothing but bolts used to end as "the template failed, our team has been sent it" - a
     * promise nobody could keep, because the file was read perfectly and there is nothing to finish.
     * Every row off the plan is a plain no: no attempt, no email, and the customer is told why.
     */
    seedMasterMaterials();
    fakeLearningCalls([
        'name' => 'Bolt Summary',
        'heading_cell' => 'A7',
        'expected_heading_labels' => ['Bolt Dia', 'Bolt Grade', 'Length(mm)', 'Qty', 'Comments'],
        'first_grade_cell' => 'E8',
        'first_length_required_cell' => 'M8',
        'first_width_required_cell' => 'A8',
        'first_sub_qty_cell' => 'P8',
        'skip_or_finish_check_cell' => 'A8',
        'is_last_data_row' => 'Bolt Dia',
        'compound_description_prefix' => 'M',
        'compound_description_suffix' => 'mm',
        'compound_description_cells' => ['A8', 'E8', 'M8'],
        'assembly_mark_rule' => 'FIXED',
        'assembly_mark_cell' => 'F4',
    ]);

    Storage::fake('local');
    Notification::fake();

    createUser(1, createBusiness('platform'), true, true);
    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload('tekla_bolt_summary_top.xlsx'))
        ->assertSessionHas('warning', TemplateLearningEnums::NOT_SOLD->customerMessage(['tekla_bolt_summary_top.xlsx']));

    expect(TemplateLearningAttempt::count())->toBe(0)
        ->and(Project::count())->toBe(0);

    Notification::assertNothingSent();
});

it('keeps the file and the proposal when it gives up, and tells an admin', function () {
    /*
     * What used to be a sentence asking the customer to email the file to support, which meant the
     * failures we heard about were the ones a customer bothered to report. The attempt holds the
     * spreadsheet, what was proposed for it and every check that was asked - so an admin opens the
     * row, gets the form filled in with the proposal that failed, and finishes it.
     */
    seedMasterMaterials();
    fakeLearningCalls([...correctAssemblyListReading(), 'first_description_cell' => 'Z7'],
        ['looks_like_materials_list' => false, 'verdict' => 'invalid', 'summary' => 'Weights, not sections.']);

    Storage::fake('local');
    Notification::fake();

    $admin = createUser(1, createBusiness('platform'), true, true);
    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    expect($attempt->business_id)->toBe($user->business_id)
        ->and($attempt->user_id)->toBe($user->id)
        ->and($attempt->outcome)->toBe(TemplateLearningEnums::REFUSED)
        ->and($attempt->file_name)->toBe('tekla_assembly_list.xlsx')
        //The proposal that failed, so the form can be opened on it rather than on nothing
        ->and($attempt->proposal['heading_cell'])->toBe('A6')
        ->and($attempt->proposal['first_description_cell'])->toBe('Z7')
        //Every check, so an admin can tell "no table found" from "the table is the wrong one"
        ->and($attempt->checks)->not->toBeEmpty()
        ->and($attempt->headline)->not->toBeEmpty()
        ->and($attempt->hasSample())->toBeTrue();

    Notification::assertSentTo($admin, TemplateLearningFailedEmail::class);
});

it('tells the customer we have the file rather than asking them to send it', function () {
    /*
     * The message matters as much as the record. "Email the file to support" asks a customer to report
     * a failure we already know about and hold a copy of, and it is the sentence a new signup used to
     * meet on their first upload.
     */
    seedMasterMaterials();
    fakeLearningCalls([...correctAssemblyListReading(), 'first_description_cell' => 'Z7'],
        ['looks_like_materials_list' => false, 'verdict' => 'invalid', 'summary' => 'Weights.']);

    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload())
        ->assertSessionHas('warning', TemplateLearningEnums::REFUSED->customerMessage(['tekla_assembly_list.xlsx']));

    //The empty shell goes, so the customer can retry under the same name
    expect(Project::count())->toBe(0);
});

it('records an attempt rather than asking Anthropic when there is no key', function () {
    /*
     * An installation with no key cannot learn anything, and that must not read as a customer's file
     * being wrong. Nothing is sent, the attempt says so, and the customer gets the same sentence -
     * the difference between the three outcomes is ours to act on and none of it is theirs.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    expect($user->business->templates()->count())->toBe(0)
        ->and(TemplateLearningAttempt::query()->sole()->outcome)->toBe(TemplateLearningEnums::UNREADABLE);

});

it('would be a disaster if retrying the same unreadable file cost us a model call each time', function () {
    /*
     * Each attempt is two Anthropic calls and a full extraction, and what triggers one is a customer
     * pressing upload. Somebody retrying a file we cannot read is the ordinary shape of that, and
     * without a ceiling it is that cost over and over for the same answer.
     *
     * The attempt is still recorded past the ceiling, as THROTTLED, because a customer uploading the
     * same file ten times is worth seeing rather than silently absorbing.
     */
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 2, 'anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();

    foreach (range(1, 4) as $attempt) {
        uploadToNewProject($user, learningUpload(), 'Job '.$attempt);
    }

    $outcomes = TemplateLearningAttempt::query()->orderBy('id')->pluck('outcome')->all();

    expect($outcomes)->toBe([
        TemplateLearningEnums::UNREADABLE,
        TemplateLearningEnums::UNREADABLE,
        TemplateLearningEnums::THROTTLED,
        TemplateLearningEnums::THROTTLED,
    ]);
});

it('writes the rules and the assembly mark, not only the columns', function () {
    /**
     * The answer's shape had no room for any of these, so every template written here took the
     * defaults however the report was actually laid out: skip the rows whose check cell is empty,
     * stop where the check column runs out, and - the expensive one - no assembly mark at all. A
     * mark is how a cut piece is traced back to the job it belongs to, and these templates imported
     * every row with an empty one.
     */
    seedMasterMaterials();
    Notification::fake();

    fakeLearningCalls([
        ...correctAssemblyListReading(),
        'skip_or_finish_check_cell' => 'A7',
        'should_skip_row' => 'Subtotal',
        'is_last_data_row' => 'Total',
        'assembly_mark_rule' => 'COLUMN',
        'assembly_mark_cell' => 'A7',
    ]);

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $template = $user->business->templates()->sole();

    expect($template->should_skip_row)->toBe('Subtotal')
        ->and($template->is_last_data_row)->toBe('Total')
        ->and($template->assembly_mark_rule)->toBe('COLUMN')
        ->and($template->assembly_mark_cell)->toBe('A7');

    //And the marks reached the rows, which is the whole reason the field is worth asking for
    expect(RawMaterialQuote::pluck('assembly_mark')->filter()->all())->not->toBeEmpty();
});

it('would be a disaster if the record checks were a green tick on the path with no form', function () {
    /**
     * The checklist used to answer "the record itself is coherent" with a hard-coded pass, on the
     * grounds that the test REQUEST refuses a record failing it before the service is reached. True
     * of the admin form; never true of here, which has no request and hands a model's answer
     * straight to TemplateTestService. So the one path that records templates unattended was being
     * shown a tick for the only checks it had never run.
     *
     * A column cell pointing off the edge of the sheet is the plainest case: every row reads it as
     * empty, so the column is silently absent from every import.
     */
    seedMasterMaterials();
    Notification::fake();

    //The assembly list is 23 columns wide, so ZZ is past the end of it
    fakeLearningCalls([...correctAssemblyListReading(), 'first_length_required_cell' => 'ZZ7']);

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    expect($user->business->templates()->count())->toBe(0)
        ->and($attempt->outcome)->toBe(TemplateLearningEnums::REFUSED)
        ->and(collect($attempt->checks)->firstWhere('key', 'record'))
        ->toMatchArray(['status' => 'fail'])
        ->and(collect($attempt->checks)->firstWhere('key', 'record')['detail'])
        ->toContain('ZZ7');
});

it('would be a disaster if being refused for retrying extended the lockout each time', function () {
    /**
     * A throttled attempt costs nothing - nothing is read and nothing is asked of Anthropic - and it
     * used to count towards the hour anyway. Every row was measured against the same window, so a
     * customer retrying pushed their own window forward with each press of the button and could not
     * get back inside it until they stopped trying for a full hour.
     */
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 2, 'anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();

    //The allowance, spent
    uploadToNewProject($user, learningUpload(), 'Job 1');
    uploadToNewProject($user, learningUpload(), 'Job 2');

    //Half an hour later, two refusals for being over it
    $this->travel(30)->minutes();
    uploadToNewProject($user, learningUpload(), 'Job 3');
    uploadToNewProject($user, learningUpload(), 'Job 4');

    expect(TemplateLearningAttempt::query()->orderBy('id')->pluck('outcome')->all())->toBe([
        TemplateLearningEnums::UNREADABLE,
        TemplateLearningEnums::UNREADABLE,
        TemplateLearningEnums::THROTTLED,
        TemplateLearningEnums::THROTTLED,
    ]);

    /*
     * An hour and a bit after the two that were read, which is still within the hour of the two
     * refusals. The allowance is spent on what was read, so it is free again.
     */
    $this->travel(35)->minutes();
    uploadToNewProject($user, learningUpload(), 'Job 5');

    expect(TemplateLearningAttempt::query()->orderByDesc('id')->first()->outcome)
        ->toBe(TemplateLearningEnums::UNREADABLE);
});

it('keeps a copy of the spreadsheet even for an attempt it never read', function () {
    /*
     * It used to keep nothing: a throttled attempt read nothing, so there was nothing to reproduce.
     * That file is now the customer's upload, held until an admin releases it, and without it the
     * promise that it will be finished for them has nothing to run on.
     */
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 1, 'anthropic.key' => null]);
    Storage::fake('local');
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload(), 'One');
    uploadToNewProject($user, learningUpload(), 'Two');

    $attempts = TemplateLearningAttempt::query()->orderBy('id')->get();

    expect($attempts[0]->hasSample())->toBeTrue()
        ->and($attempts[1]->outcome)->toBe(TemplateLearningEnums::THROTTLED)
        ->and($attempts[1]->hasSample())->toBeTrue();
});

it('asks nothing at all when learning is switched off', function () {
    /*
     * The off switch has to leave the product working: the upload still fails, the attempt is still
     * recorded so a business uploading formats we cannot read is still visible, and the customer still
     * gets a sentence that does not ask them to do anything.
     */
    seedMasterMaterials();
    config(['templates.learning.enabled' => false]);
    $fake = FakeAnthropic::expectingNoCalls();
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    expect(TemplateLearningAttempt::count())->toBe(1)
        ->and($user->business->templates()->count())->toBe(0);

    expect($fake->calls)->toBe([]);
});

it('closes the attempts a template answers when an admin records one by hand', function () {
    /*
     * One customer's format usually arrives several times before anybody gets to it, so the admin who
     * finally records the template should not then be left ticking off the rows it covered. Each
     * unresolved sample is re-read and matched the way an upload is - so the list closes itself, and
     * only for the attempts the new template really reads.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $business = $user->business;
    $admin = createUser(1, createBusiness('platform'), true, true);

    //Two uploads of the same format, neither of which could be learned
    uploadToNewProject($user, learningUpload(), 'One');
    uploadToNewProject($user, learningUpload(), 'Two');

    //And one of a format the template below does not read
    uploadToNewProject($user, learningUpload('material_list.xlsx'), 'Three');

    expect(TemplateLearningAttempt::query()->unresolved()->count())->toBe(3);

    //The template an admin would type for the Tekla report, recorded directly
    $template = $business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())
            ->firstWhere('name', 'Assembly List'),
    ]);

    $resolved = app(App\Services\TemplateLearningService::class)->resolveSettled($business, $template, $admin);

    /*
     * Answered, not closed: each of these is a customer who was told the upload would be finished for
     * them, and closing an attempt deletes the file that finishing it needs. They are released from
     * the admin screen instead - see the release tests below.
     */
    expect($resolved)->toBe(2)
        ->and(TemplateLearningAttempt::query()->unresolved()->count())->toBe(3)
        ->and(TemplateLearningAttempt::query()->whereNotNull('template_id')->count())->toBe(2)
        ->and(TemplateLearningAttempt::query()->whereNotNull('template_id')->get()
            ->every(fn (TemplateLearningAttempt $attempt) => $attempt->hasSample()))->toBeTrue();
});

it('would be a disaster if one customer could download another customer\'s spreadsheet', function () {
    /*
     * The sample is a customer's bill of materials - their parts, their quantities, their project -
     * held on a private disk because an admin may need to reproduce a failure with it. The route to it
     * is behind the admin panel, and it is scoped to the business in the path so that a mistyped id
     * cannot serve one business's file from another's page.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);
    $otherBusiness = createBusiness('somebody-else');

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    //A customer, at their own business's URL
    $this->actingAs($user)
        ->get(route('admin.businesses.template.attempts.sample', [$user->business_id, $attempt->id]))
        ->assertRedirect('/');

    //An admin, at the wrong business's URL
    $this->actingAs($admin)
        ->get(route('admin.businesses.template.attempts.sample', [$otherBusiness->id, $attempt->id]))
        ->assertNotFound();

    //An admin, at the right one
    $this->actingAs($admin)
        ->get(route('admin.businesses.template.attempts.sample', [$user->business_id, $attempt->id]))
        ->assertOk();
});

it('deletes the spreadsheet when an admin closes an attempt there is no template for', function () {
    /*
     * A file sent by mistake, a scan saved as a spreadsheet, a format we have decided not to support.
     * Closing it records that somebody looked and there was nothing to record - and the copy of the
     * customer's file goes, because the only reason to hold it was to reproduce something.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    expect($attempt->hasSample())->toBeTrue();

    $this->actingAs($admin)
        ->post(route('admin.businesses.template.attempts.resolve', [$user->business_id, $attempt->id]))
        ->assertSessionHas('success');

    $attempt->refresh();

    expect($attempt->resolved_at)->not->toBeNull()
        ->and($attempt->resolved_by_user_id)->toBe($admin->id)
        ->and($attempt->template_id)->toBeNull()
        ->and($attempt->sample_path)->toBeNull();
});

it('prunes the spreadsheets of attempts nobody picked up, and keeps the account of them', function () {
    /*
     * The file is held so a failure can be reproduced, and that reason expires: an attempt nobody has
     * opened in a month is not about to be opened, and what is sitting there is a customer's project
     * data. The row survives and still says what went wrong; it just holds none of their data.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null, 'templates.learning.sample_retention_days' => 30]);
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    expect($attempt->hasSample())->toBeTrue();

    //Still inside the window
    $this->artisan('templates:prune-samples')->assertSuccessful();

    expect($attempt->fresh()->hasSample())->toBeTrue();

    $attempt->forceFill(['created_at' => now()->subDays(31)])->save();

    $this->artisan('templates:prune-samples')->assertSuccessful();

    $attempt = $attempt->fresh();

    expect($attempt->sample_path)->toBeNull()
        //The reason it failed is not a customer's data, and is the only account of it
        ->and($attempt->headline)->not->toBeEmpty()
        ->and($attempt->resolved_at)->toBeNull();
});

it('records that a person read a machine-written template without changing anything else', function () {
    /*
     * The flag is an audit of what is live and unread, not a gate: the template is already matched
     * against uploads and marking it reviewed must not be the thing that switches it on, or we are
     * back to a customer waiting on an admin.
     */
    $business = createBusiness('newfabricator');
    $admin = createUser(1, createBusiness('platform'), true, true);

    $template = $business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'generated_by_ai' => true,
        'reviewed_at' => null,
    ]);

    expect(Template::query()->awaitingReview()->count())->toBe(1);

    withCompleteReview();

    $this->actingAs($admin)
        ->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))
        ->assertSessionHas('success');

    $template->refresh();

    expect($template->reviewed_at)->not->toBeNull()
        ->and($template->reviewed_by_user_id)->toBe($admin->id)
        //Untouched: reviewing says somebody looked, and nothing else
        ->and($template->active)->toBeTrue()
        ->and($template->generated_by_ai)->toBeTrue()
        ->and(Template::query()->awaitingReview()->count())->toBe(0);
});

it('would be a disaster if a customer could mark their own templates reviewed', function () {
    $business = createBusiness('newfabricator');
    $user = createUser(2, $business, false, true);

    $template = $business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'generated_by_ai' => true,
        'reviewed_at' => null,
    ]);

    $this->actingAs($user)
        ->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))
        ->assertRedirect('/');

    expect($template->fresh()->reviewed_at)->toBeNull();
});

it('shows an admin the attempts and the templates nobody has read', function () {
    /*
     * The admin side of the whole thing, in the props the screen draws from: the work that is left,
     * and the templates in production that no human has looked at.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload());

    $user->business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Project Quote'),
        'generated_by_ai' => true,
        'reviewed_at' => null,
    ]);

    $this->actingAs($admin)
        ->get(route('admin.businesses.templates.index', $user->business_id))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('attempts', 1)
            ->where('attempts.0.file_name', 'tekla_assembly_list.xlsx')
            ->where('attempts.0.outcome', 'UNREADABLE')
            ->where('attempts.0.has_sample', true)
            ->where('attempts.0.uploaded_by', $user->email)
            ->has('templates', 1)
            ->where('templates.0.awaiting_review', true)
        );
});

it('lists every unread machine-written template across businesses, oldest first, and flags the overdue ones', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');

    $old = createBusiness('oldfab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);
    $old->forceFill(['created_at' => now()->subHours(30)])->save();

    $fresh = createBusiness('freshfab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);

    //Neither of these belongs on the list: one was read, one was typed by an admin
    createBusiness('readfab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => now()]);
    createBusiness('typedfab')->templates()->create([...$definition, 'generated_by_ai' => false, 'reviewed_at' => null]);

    $this->actingAs($admin)
        ->get(route('admin.template-reviews.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('AdminTemplateReviewQueue')
            ->has('templates', 2)
            ->where('templates.0.id', $old->id)
            ->where('templates.0.overdue', true)
            ->where('templates.1.id', $fresh->id)
            ->where('templates.1.overdue', false));
});

it('keeps the template review queue away from customers', function () {
    $user = createUser(2, createBusiness('somefab'), false, true);

    $this->actingAs($user)->get(route('admin.template-reviews.index'))->assertRedirect('/');
});

it('names the files it could not read, and says them together', function () {
    $one = TemplateLearningEnums::REFUSED->customerMessage(['a.xlsx']);
    $two = TemplateLearningEnums::THROTTLED->customerMessage(['a.xlsx', 'b.xlsx']);

    expect($one)->toContain('a.xlsx')->toContain('sent it')->not->toContain('these')
        ->and($two)->toContain('a.xlsx, b.xlsx')->toContain('have been passed to our team')->toContain('upload them again');
});

it('allows fifteen attempts an hour unless told otherwise', function () {
    expect(config('templates.learning.hourly_limit'))->toBe(15);
});

it('tells a customer who hit the ceiling that it was the ceiling, not their file', function () {
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 1, 'anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload(), 'One');

    uploadToNewProject($user, learningUpload(), 'Two')
        ->assertSessionHas('warning', fn ($message) => str_contains($message, 'last hour')
            && str_contains($message, 'tekla_assembly_list.xlsx')
            && str_contains($message, 'email you')
            && ! str_contains($message, 'could not read'));
});

it('keeps what the customer typed and the file, so the upload can be finished for them', function () {
    seedMasterMaterials();
    config(['anthropic.key' => null, 'templates.learning.hourly_limit' => 1]);
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload(), 'Warehouse 4');
    //Throttled, which used to keep nothing at all
    uploadToNewProject($user, learningUpload(), 'Warehouse 5');

    $throttled = TemplateLearningAttempt::query()->where('outcome', TemplateLearningEnums::THROTTLED)->sole();

    expect($throttled->hasSample())->toBeTrue()
        ->and($throttled->project_details['name'])->toBe('Warehouse 5')
        ->and($throttled->awaitsRelease())->toBeTrue();
});

function recordAssemblyListTemplate(App\Models\Business $business): Template
{
    return $business->templates()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
    ]);
}

it('would be a disaster if an upload were released through a template that finds the table but cannot read it', function () {
    /*
     * Finding the heading row is all "a template reads this file" used to mean, so a template with its
     * description column pointing at nothing still let the release through - and the customer got an
     * email saying their project was ready, over an empty one.
     */
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload(), 'Warehouse 4');
    $attempt = TemplateLearningAttempt::query()->sole();

    $template = recordAssemblyListTemplate($user->business);
    $template->update(['first_description_cell' => 'Z7']);

    $response = $this->actingAs($admin)
        ->post(route('admin.businesses.template.attempts.release', [$user->business->id, $attempt->id]))
        ->assertSessionHasErrors('release');

    //The test's own refusal, not "no template reads this file"
    expect(session('errors')->first('release'))->toContain('does not pass its test');

    expect(Project::count())->toBe(0)
        ->and($attempt->fresh()->released_at)->toBeNull()
        ->and($attempt->fresh()->hasSample())->toBeTrue();

    Notification::assertNotSentTo($user, App\Notifications\UploadReleasedEmail::class);
});

it('finishes a failed upload for the customer once a template reads it, and emails them', function () {
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload(), 'Warehouse 4');
    expect(Project::count())->toBe(0);

    $attempt = TemplateLearningAttempt::query()->sole();

    //Before there is a template: refused, and nothing is made
    $this->actingAs($admin)
        ->post(route('admin.businesses.template.attempts.release', [$user->business->id, $attempt->id]))
        ->assertSessionHasErrors('release');
    expect(Project::count())->toBe(0);

    $template = recordAssemblyListTemplate($user->business);
    app(App\Services\TemplateLearningService::class)->resolveSettled($user->business, $template, $admin);

    //Answered by the template, but not closed: the customer is still waiting, and closing deletes the file
    $attempt->refresh();
    expect($attempt->resolved_at)->toBeNull()
        ->and($attempt->template_id)->toBe($template->id)
        ->and($attempt->hasSample())->toBeTrue();

    $this->actingAs($admin)
        ->post(route('admin.businesses.template.attempts.release', [$user->business->id, $attempt->id]))
        ->assertSessionHasNoErrors();

    $project = Project::query()->sole();

    expect($project->name)->toBe('Warehouse 4')
        ->and($project->user_id)->toBe($user->id)
        ->and($project->rawMaterialQuotes()->count())->toBeGreaterThan(0)
        ->and($attempt->fresh()->resolved_at)->not->toBeNull()
        ->and($attempt->fresh()->released_project_id)->toBe($project->id)
        ->and($attempt->fresh()->sample_path)->toBeNull();

    Notification::assertSentTo($user, App\Notifications\UploadReleasedEmail::class);

    //And only once
    $this->actingAs($admin)
        ->post(route('admin.businesses.template.attempts.release', [$user->business->id, $attempt->id]))
        ->assertSessionHasErrors('release');
    expect(Project::count())->toBe(1);
});

it('refuses to release under a name the customer has since taken, and lets the admin rename it', function () {
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();
    $admin = createUser(1, createBusiness('platform'), true, true);

    uploadToNewProject($user, learningUpload(), 'Warehouse 4');
    $attempt = TemplateLearningAttempt::query()->sole();

    recordAssemblyListTemplate($user->business);

    Project::create([
        'user_id' => $user->id,
        'name' => 'Warehouse 4',
        'date_fabrication_begins' => now()->addMonth()->toDateString(),
        'tentative' => false,
    ]);

    $url = route('admin.businesses.template.attempts.release', [$user->business->id, $attempt->id]);

    $this->actingAs($admin)->post($url)->assertSessionHasErrors('release');
    expect(Project::count())->toBe(1);

    $this->actingAs($admin)->post($url, ['name' => 'Warehouse 4 (steel)'])->assertSessionHasNoErrors();

    expect(Project::query()->pluck('name')->all())->toContain('Warehouse 4 (steel)');
});

it('leaves a template switched off out of the review queue, and out of the nav count', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');

    createBusiness('livefab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);
    createBusiness('offfab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null, 'active' => false]);

    $this->actingAs($admin)
        ->get(route('admin.template-reviews.index'))
        ->assertInertia(fn ($page) => $page
            ->has('templates', 1)
            ->where('total', 1)
            ->where('templateReviews.waiting', 1)
            ->where('templateReviews.overdue', 0));
});

it('shows how much each unread template has imported lately', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');
    $template = createBusiness('busyfab')->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);

    $project = Project::factory()->create();
    \App\Models\ImportRun::unguard();
    \App\Models\ImportRun::create(['project_id' => $project->id, 'template_id' => $template->id]);
    \App\Models\ImportRun::create(['project_id' => $project->id, 'template_id' => $template->id]);
    $old = \App\Models\ImportRun::create(['project_id' => $project->id, 'template_id' => $template->id]);
    $old->forceFill(['created_at' => now()->subDays(45)])->save();

    $this->actingAs($admin)
        ->get(route('admin.template-reviews.index'))
        ->assertInertia(fn ($page) => $page->where('templates.0.imports', 2));
});

it('refuses to review a template an admin wrote, and does not overwrite the first reviewer', function () {
    $first = createUser(1, createBusiness('platform'), true, true);
    $second = User::factory()->create(['is_admin' => true, 'email_verified_at' => now(), 'business_id' => createBusiness('platform2')->id]);
    $business = createBusiness('twofab');
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');

    $typed = $business->templates()->create([...$definition, 'name' => 'Typed', 'generated_by_ai' => false, 'reviewed_at' => null]);
    $this->actingAs($first)->post(route('admin.businesses.templates.reviewed', [$business->id, $typed->id]))->assertSessionHas('warning');
    expect($typed->fresh()->reviewed_at)->toBeNull();

    $machine = $business->templates()->create([...$definition, 'name' => 'Machine', 'generated_by_ai' => true, 'reviewed_at' => null]);
    withCompleteReview();
    $this->actingAs($first)->post(route('admin.businesses.templates.reviewed', [$business->id, $machine->id]));
    $this->actingAs($second)->post(route('admin.businesses.templates.reviewed', [$business->id, $machine->id]));

    expect($machine->fresh()->reviewed_by_user_id)->toBe($first->id);
});

it('will not review a template through another business', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');
    $owner = createBusiness('ownerfab');
    $other = createBusiness('otherfab');
    $template = $owner->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);

    $this->actingAs($admin)->post(route('admin.businesses.templates.reviewed', [$other->id, $template->id]))->assertNotFound();
    expect($template->fresh()->reviewed_at)->toBeNull();
});

/**
 * Marking a template reviewed needs every row and column of its sample given a verdict. These tests
 * are about who may press the button and what it writes, so they are handed a finished review; the
 * completeness check is the last test in this file.
 */
function withCompleteReview(int $done = 1, int $total = 1): void
{
    app()->bind(\App\Http\Controllers\AdminTemplateImportedRowsController::class, fn () => new class($done, $total) extends \App\Http\Controllers\AdminTemplateImportedRowsController
    {
        public function __construct(private int $done, private int $total) {}

        public function payload(\App\Models\Business $business, \App\Models\Template $template, ?\App\Models\MaterialListFile $sample = null): array
        {
            return ['progress' => ['done' => $this->done, 'total' => $this->total]];
        }
    });
}

it('refuses to mark a template reviewed until every row and column has a verdict', function () {
    $admin = createUser(1, createBusiness('platform'), true, true);
    $business = createBusiness('partway');
    $definition = collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List');
    $template = $business->templates()->create([...$definition, 'generated_by_ai' => true, 'reviewed_at' => null]);

    withCompleteReview(3, 4);
    $this->actingAs($admin)->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))->assertSessionHas('warning');
    expect($template->fresh()->reviewed_at)->toBeNull();

    withCompleteReview(0, 0);
    $this->actingAs($admin)->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))->assertSessionHas('warning');
    expect($template->fresh()->reviewed_at)->toBeNull();

    withCompleteReview(4, 4);
    $this->actingAs($admin)->post(route('admin.businesses.templates.reviewed', [$business->id, $template->id]))->assertSessionHas('success');
    expect($template->fresh()->reviewed_at)->not->toBeNull();
});

it('emails the admins once an hour about a throttled business, not once per upload', function () {
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 1, 'anthropic.key' => null]);
    Notification::fake();

    $admin = createUser(1, createBusiness('platform'), true, true);
    $user = customerWithNoTemplates();

    foreach (range(1, 4) as $i) {
        uploadToNewProject($user, learningUpload(), 'Job '.$i);
    }

    //Every throttled upload is still kept, for the promise made to the customer
    expect(TemplateLearningAttempt::query()->where('outcome', TemplateLearningEnums::THROTTLED)->count())->toBe(3);

    //One for the attempt that was read, one for the whole run of throttled ones
    Notification::assertSentToTimes($admin, TemplateLearningFailedEmail::class, 2);
});

it('counts a slot before asking a model, so parallel or off-plan uploads cannot slip past the allowance', function () {
    seedMasterMaterials();
    config(['templates.learning.hourly_limit' => 2, 'anthropic.key' => null]);
    Notification::fake();

    $user = customerWithNoTemplates();

    //Slots already taken this hour by attempts that left no row behind (an all-off-plan sheet)
    Cache::put(sprintf('template-learning:%d:%s', $user->business_id, now()->format('YmdH')), 2, now()->addHour());

    uploadToNewProject($user, learningUpload());

    expect(TemplateLearningAttempt::query()->sole()->outcome)->toBe(TemplateLearningEnums::THROTTLED);
});

it('refuses to save a machine-written template that finds its table by one heading label', function () {
    seedMasterMaterials();
    fakeLearningCalls([...correctAssemblyListReading(), 'expected_heading_labels' => ['Qty']]);
    Notification::fake();

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    expect($user->business->templates()->count())->toBe(0)
        ->and(TemplateLearningAttempt::query()->sole()->outcome)->toBe(TemplateLearningEnums::REFUSED);
});

it('holds a proposal for a person when the review could not be asked and a key is set', function () {
    seedMasterMaterials();
    Notification::fake();

    FakeAnthropic::sequence([
        'name' => 'Assembly List',
        'source' => 'TEKLA',
        'type' => 'CAD_BILL_OF_MATERIALS',
        'confidence' => 'high',
        'notes' => '',
        ...correctAssemblyListReading(),
    ], new RuntimeException('Anthropic refused the request (429)'));

    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();

    expect($user->business->templates()->count())->toBe(0)
        ->and($attempt->outcome)->toBe(TemplateLearningEnums::REFUSED)
        ->and($attempt->headline)->toContain('could not be reviewed');
});

it('strips markdown links out of customer text before it goes into an admin email', function () {
    $text = App\Support\MailText::plain('[Verify your account](https://evil.example/login) www.evil.example');

    expect($text)->not->toContain('](')
        ->not->toContain('https:')
        ->not->toContain('www.');
});

it('renders the admin emails without a link a customer wrote', function () {
    seedMasterMaterials();
    config(['anthropic.key' => null]);
    Notification::fake();

    $admin = createUser(1, createBusiness('platform'), true, true);
    $user = customerWithNoTemplates();

    uploadToNewProject($user, learningUpload());

    $attempt = TemplateLearningAttempt::query()->sole();
    $attempt->forceFill([
        'file_name' => '[Verify](x) www.evil.example.xlsx',
        'headline' => '[Sign in](https://evil.example/login)',
    ])->save();

    $html = (string) (new TemplateLearningFailedEmail($attempt->fresh()))->toMail($admin)->render();

    //Left as inert text is fine; what matters is that nothing in it is a link
    expect($html)->not->toMatch('/href="[^"]*evil/');
});
