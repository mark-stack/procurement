<?php

use App\Models\ImportRun;
use App\Services\CsvService;
use App\Services\DataClassificationService;
use App\Services\SheetReader;
use App\Services\SheetTooLargeException;
use App\Services\UnclassifiedLineRescue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\Support\FakeAnthropic;

uses(RefreshDatabase::class);

/**
 * A three-column template spec: Profile, Qty, Length, in the shape Template::detectionSpec() hands over.
 *
 * @return array<string, mixed>
 */
function robustSpec(array $overrides = []): array
{
    return array_merge([
        'label' => 'Probe', 'source' => 'TEKLA', 'type' => 'CAD_BILL_OF_MATERIALS',
        'ExpectedHeadingLabels' => ['Profile', 'Qty', 'Length'],
        'OffsetFromHeaderToFirstDataRow' => 1,
        'skipOrFinishCheckRelativeOffset' => 0,
        'ShouldSkipRow' => null, 'isLastDataRow' => null, 'compoundDescription' => null,
        'assemblyMarkRule' => ['NONE'], 'nominalUnits' => 'mm',
        'DescriptionRelativeOffset' => 0, 'MaterialRelativeOffset' => null, 'GradeRelativeOffset' => null,
        'SurfaceRelativeOffset' => null, 'LengthRelativeOffset' => 2, 'WidthRelativeOffset' => null,
        'SubQtyRelativeOffset' => 1,
    ], $overrides);
}

/**
 * A workbook on disk, one sheet per entry, each a list of rows.
 *
 * @param  list<list<list<mixed>>>  $sheets
 */
function workbook(array $sheets): string
{
    $spreadsheet = new Spreadsheet;

    foreach ($sheets as $i => $rows) {
        $sheet = $i === 0 ? $spreadsheet->getActiveSheet() : $spreadsheet->createSheet();
        $sheet->fromArray($rows, null, 'A1');
    }

    $path = tempnam(sys_get_temp_dir(), 'bom').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

it('reads only the first sheet, and drops the blank rows a sheet leaves below its last cell', function () {
    $path = workbook([
        [['Profile', 'Qty', 'Length'], ['310UB40', 2, 9000], [null, null, null], [null, null, null]],
        [['Second', 'sheet']],
    ]);

    $rows = SheetReader::firstSheet($path);

    expect($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('310UB40');
});

it('would be a disaster if a sheet of any size was read in full instead of refused', function () {
    config(['templates.import.max_rows' => 3]);

    $path = workbook([[['Profile'], ['a'], ['b'], ['c'], ['d']]]);

    expect(fn () => SheetReader::firstSheet($path))->toThrow(SheetTooLargeException::class);

    //0 turns the ceiling off
    config(['templates.import.max_rows' => 0]);
    expect(SheetReader::firstSheet($path))->toHaveCount(5);
});

it('would be a disaster if a sheet over the row limit was reported as a corrupt file', function () {
    config(['templates.import.max_rows' => 2]);

    $file = new UploadedFile(workbook([[['Profile'], ['a'], ['b'], ['c']]]), 'big.xlsx', null, null, true);

    $read = (new App\Services\TemplateService)->readFiles([$file]);

    expect($read['unreadable'])->toBe(['big.xlsx'])
        ->and($read['tooLarge'][0])->toContain('more than 2 rows')->toContain('limit is 2');
});

it('would be a disaster if a row with a length and no description vanished without a word', function () {
    $tables = (new CsvService)->detectedTables([
        ['Profile', 'Qty', 'Length'],
        ['310UB40', '2', '9000'],
        [null, '3', '6000'],
        ['250PFC', '1', '4000'],
    ], [robustSpec()]);

    expect(collect($tables[0]['data'])->pluck('description')->all())->toBe(['310UB40', '250PFC'])
        ->and($tables[0]['no_description'])->toBe(['row 3 (length 6000)']);
});

it('records what an import did, line by line, and says where the lines it dropped went', function () {
    seedMasterMaterials();
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);
    Auth::login($user);
    $project = createProject($user);

    $tables = (new CsvService)->detectedTables([
        ['Profile', 'Qty', 'Length'],
        ['310UB40', '2', '9000'],
        ['Mystery widget 7', '1', '3000'],
    ], [robustSpec(['id' => 11])]);

    (new CsvService)->processTemplate($tables, $project);

    $run = ImportRun::query()->sole();

    expect($run->template_id)->toBe(11)
        ->and($run->rows_seen)->toBe(2)
        ->and($run->rows_imported)->toBe(1)
        ->and($run->rows_unclassified)->toBe(1)
        ->and($project->fresh()->unimportedItems()['unclassified'])->toBe(['Mystery widget 7']);
});

it('notices a template that has started keeping far less of its files', function () {
    $business = createBusiness('gmail');
    $project = createProject(createUser(2, $business, false, true));

    $make = fn (int $seen, int $imported) => ImportRun::create([
        'project_id' => $project->id, 'template_id' => 5, 'rows_seen' => $seen, 'rows_imported' => $imported,
    ]);

    foreach ([[20, 20], [30, 29], [10, 10]] as [$seen, $imported]) {
        $make($seen, $imported);
    }

    expect($make(20, 19)->hasDrifted())->toBeFalse()
        //A column inserted: it still detects, and now it reads one row in five
        ->and($make(20, 4)->hasDrifted())->toBeTrue()
        //Too small to judge
        ->and($make(3, 0)->hasDrifted())->toBeFalse();
});

it('would be a disaster if a template with no history was judged against nothing', function () {
    $business = createBusiness('gmail');
    $project = createProject(createUser(2, $business, false, true));

    $run = ImportRun::create(['project_id' => $project->id, 'template_id' => 9, 'rows_seen' => 20, 'rows_imported' => 1]);

    expect($run->hasDrifted())->toBeFalse();
});

it('suggests a reading for a dropped line only if the classifier and the catalogue agree with it', function () {
    seedMasterMaterials();
    $user = createUser(2, createBusiness('gmail'), false, true);
    $project = createProject($user);
    $project->recordUnimportedItems([], [], [], ['Tekla beam 310 x 40', 'Notes', 'Nonsense section'], []);

    $fake = FakeAnthropic::always(['lines' => [
        ['line' => 'Tekla beam 310 x 40', 'is_steel_material' => true, 'normalised_descriptor' => '310UB40'],
        ['line' => 'Notes', 'is_steel_material' => false, 'normalised_descriptor' => null],
        //The model offers a reading the classifier cannot place, so it is not offered on
        ['line' => 'Nonsense section', 'is_steel_material' => true, 'normalised_descriptor' => 'zzz qqq'],
        //And a line it was never given is not a line it can add
        ['line' => 'Invented line', 'is_steel_material' => true, 'normalised_descriptor' => '250PFC'],
    ]]);

    $count = app(UnclassifiedLineRescue::class)->suggestFor($project);

    expect($count)->toBe(1)
        ->and($project->fresh()->unimportedItems()['suggested'])->toBe(['Tekla beam 310 x 40 → 310UB40'])
        //Nothing was imported on the model's say-so
        ->and($project->rawMaterialQuotes()->count())->toBe(0)
        ->and($fake->calls)->toHaveCount(1);

    //A line that already has a suggestion is not sent again
    app(UnclassifiedLineRescue::class)->suggestFor($project->fresh());
    expect($fake->calls)->toHaveCount(2)
        ->and($fake->calls[1]['input'])->not->toContain('Tekla beam');
});

it('would be a disaster if a model being down changed what an import left behind', function () {
    $user = createUser(2, createBusiness('gmail'), false, true);
    $project = createProject($user);
    $project->recordUnimportedItems([], [], [], ['A line'], []);

    FakeAnthropic::always(new RuntimeException('Anthropic refused the request (429): busy'));

    expect(app(UnclassifiedLineRescue::class)->suggestFor($project))->toBe(0)
        ->and($project->fresh()->unimportedItems()['unclassified'])->toBe(['A line']);
});

it('says nothing to a model when there is no key, or the switch is off', function () {
    $user = createUser(2, createBusiness('gmail'), false, true);
    $project = createProject($user);
    $project->recordUnimportedItems([], [], [], ['A line'], []);

    $fake = FakeAnthropic::always(['lines' => []]);
    config(['anthropic.rescue.enabled' => false]);

    expect(app(UnclassifiedLineRescue::class)->suggestFor($project))->toBe(0)
        ->and($fake->calls)->toBe([]);
});

it('answers the same for a description however many times it is asked', function () {
    DataClassificationService::flushMemo();
    $classifier = new DataClassificationService;

    $first = $classifier->findProductConfigFromText('310UB40');

    expect((new DataClassificationService)->findProductConfigFromText('310UB40'))->toBe($first)
        ->and($classifier->findProductConfigFromText('   '))->toBeNull();
});

it('would be a disaster if the same file uploaded twice asked for the steel twice', function () {
    seedMasterMaterials();
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);
    $project = createProject($user);

    $upload = fn () => new UploadedFile(base_path('public/examples/material_list.xlsx'), 'material_list.xlsx', null, null, true);

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => $upload()])
        ->assertSessionHasNoErrors();
    $rows = $project->rawMaterialQuotes()->count();

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => $upload()])
        ->assertSessionHas('warning');

    expect($rows)->toBeGreaterThan(0)
        ->and($project->rawMaterialQuotes()->count())->toBe($rows)
        ->and($project->materialListFiles()->count())->toBe(1);
});

/*
 * The table-end reader
 */

/** Eight blank rows is past the end-of-table lookahead: the table ends after two rows and two more sit below. */
function gappedSheet(): array
{
    $blank = [null, null, null];

    return [
        ['Profile', 'Qty', 'Length'],
        ['310UB40', '2', '9000'],
        ['250PFC', '3', '6000'],
        $blank, $blank, $blank, $blank, $blank, $blank, $blank, $blank,
        ['150UB14', '4', '4000'],
        ['200UB25', '5', '3000'],
    ];
}

it('reads a table on past a gap when the model says it carries on and the classifier agrees', function () {
    $sheet = gappedSheet();
    $tables = (new CsvService)->detectedTables($sheet, [robustSpec()]);

    $fake = FakeAnthropic::always(['table_continues' => true, 'resume_row' => 12, 'reason' => 'A page break.']);

    $tables = (new App\Services\TableEndReader)->extend($tables, $sheet);

    expect(collect($tables[0]['data'])->pluck('description')->all())->toBe(['310UB40', '250PFC', '150UB14', '200UB25'])
        ->and($tables[0]['possibly_missed'])->toBe([])
        ->and($tables[0]['extended'])->toHaveCount(1)
        ->and($tables[0]['extended'][0])->toContain('2 line(s) from row 12')
        //The model was shown the rows, by the sheet's own numbers, and only asked about the gap
        ->and($fake->calls)->toHaveCount(1)
        ->and($fake->calls[0]['input'])->toContain('R12: A="150UB14"');
});

it('would be a disaster if a model could resume a table at a row that is not a material', function () {
    $sheet = gappedSheet();
    $sheet[11][0] = 'Subtotal';
    $tables = (new CsvService)->detectedTables($sheet, [robustSpec()]);

    //Row 12 is now a heading, and row 99 is not in the sheet: neither is a place the table can carry on
    foreach ([12, 99, 2, null] as $row) {
        FakeAnthropic::always(['table_continues' => true, 'resume_row' => $row, 'reason' => 'x']);

        $out = (new App\Services\TableEndReader)->extend($tables, $sheet);

        expect(collect($out[0]['data'])->pluck('description')->all())->toBe(['310UB40', '250PFC']);
    }
});

it('leaves a table as the rule left it when the model says it does not carry on or cannot be asked', function () {
    $sheet = gappedSheet();
    $tables = (new CsvService)->detectedTables($sheet, [robustSpec()]);

    FakeAnthropic::always(['table_continues' => false, 'resume_row' => null, 'reason' => 'A footer.']);
    expect((new App\Services\TableEndReader)->extend($tables, $sheet))->toBe($tables);

    FakeAnthropic::always(new RuntimeException('Anthropic could not be reached'));
    expect((new App\Services\TableEndReader)->extend($tables, $sheet))->toBe($tables);

    config(['anthropic.table_end.enabled' => false]);
    $fake = FakeAnthropic::always(['table_continues' => true, 'resume_row' => 12, 'reason' => 'x']);
    (new App\Services\TableEndReader)->extend($tables, $sheet);
    expect($fake->calls)->toBe([]);
});

it('costs nothing when the table ended where it should', function () {
    $sheet = [['Profile', 'Qty', 'Length'], ['310UB40', '2', '9000'], ['250PFC', '3', '6000'], [null, null, null], ['End of report', null, null]];
    $tables = (new CsvService)->detectedTables($sheet, [robustSpec()]);

    $fake = FakeAnthropic::always(['table_continues' => true, 'resume_row' => 5, 'reason' => 'x']);

    (new App\Services\TableEndReader)->extend($tables, $sheet);

    expect($fake->calls)->toBe([]);
});

/*
 * The background import
 */

function importer(): array
{
    seedMasterMaterials();
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);

    return [$user, fn () => new UploadedFile(base_path('public/examples/material_list.xlsx'), 'material_list.xlsx', null, null, true)];
}

it('accepts an upload and answers at once when a worker has not picked it up yet', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();
    $project = createProject($user);

    $response = $this->actingAs($user)->from('/nesting')
        ->post(route('projects.products.store', $project->id), ['excel' => $upload()]);

    $import = App\Models\UploadImport::query()->sole();

    $response->assertSessionHas('upload', $import->id);

    expect($import->status)->toBe('queued')
        ->and($project->rawMaterialQuotes()->count())->toBe(0)
        //Kept for the worker, since the request's own temp file goes with the request
        ->and(Illuminate\Support\Facades\Storage::disk('local')->exists($import->files[0]['path']))->toBeTrue();

    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\ProcessUploadImport::class);
});

it('imports when the worker runs, tells the page, and tidies up after itself', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();
    $project = createProject($user);

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => $upload()]);
    $import = App\Models\UploadImport::query()->sole();

    $this->getJson(route('uploads.show', $import->id))->assertOk()->assertExactJson(['status' => 'queued', 'stage' => null, 'detail' => null]);

    (new App\Jobs\ProcessUploadImport($import->id))->handle(app(App\Services\UploadImporter::class));

    $this->getJson(route('uploads.show', $import->id))->assertOk()
        ->assertJsonPath('status', 'finished')
        ->assertJsonPath('succeeded', true)
        ->assertJsonPath('project.id', $project->id);

    expect($project->rawMaterialQuotes()->count())->toBeGreaterThan(0)
        ->and(Illuminate\Support\Facades\Storage::disk('local')->exists($import->files[0]['path']))->toBeFalse();
});

it('would be a disaster if a new project, imported by a worker nobody is signed in to, ignored the business\'s own templates', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();

    $this->actingAs($user)->from('/dashboard')->post(route('projects.store'), [
        'name' => 'Worker project',
        'reference' => null,
        'date_materials_required' => null,
        'date_fabrication_begins' => now()->addMonth()->toDateString(),
        'tentative' => false,
        'excel' => [$upload()],
    ]);

    $import = App\Models\UploadImport::query()->sole();

    //A queue worker has no session: whose templates to read with has to come from the project, not the guard
    Illuminate\Support\Facades\Auth::forgetGuards();
    $this->app['auth']->shouldUse('web');
    expect(auth()->user())->toBeNull();

    $learned = Mockery::mock(App\Services\TemplateLearningService::class);
    $learned->shouldNotReceive('learn');
    $this->app->instance(App\Services\TemplateLearningService::class, $learned);

    (new App\Jobs\ProcessUploadImport($import->id))->handle(app(App\Services\UploadImporter::class));

    expect($import->fresh()->succeeded)->toBeTrue()
        ->and(App\Models\Project::query()->where('name', 'Worker project')->sole()->rawMaterialQuotes()->count())->toBeGreaterThan(0);
});

it('would be a disaster if anyone but the uploader could read what an upload came to', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();
    $project = createProject($user);
    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => $upload()]);
    $import = App\Models\UploadImport::query()->sole();

    $stranger = createUser(3, createBusiness('other'), false, true);

    $this->actingAs($stranger)->getJson(route('uploads.show', $import->id))->assertForbidden();
});

it('would be a disaster if a worker that died left the customer watching a spinner forever', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();

    $this->actingAs($user)->from('/dashboard')->post(route('projects.store'), [
        'name' => 'Tower B',
        'date_fabrication_begins' => now()->addMonth()->toDateString(),
        'tentative' => false,
        'excel' => [$upload()],
    ])->assertSessionHas('upload');

    $import = App\Models\UploadImport::query()->sole();
    expect(App\Models\Project::where('name', 'Tower B')->exists())->toBeTrue();

    //The worker is killed: handle() never ran, and failed() is all that does
    (new App\Jobs\ProcessUploadImport($import->id))->failed(new RuntimeException('killed'));

    $import->refresh();

    expect($import->status)->toBe('finished')
        ->and($import->succeeded)->toBeFalse()
        ->and($import->message)->toContain('Something went wrong')
        //The name is free to try again, as it is for any new project that imports nothing
        ->and(App\Models\Project::where('name', 'Tower B')->exists())->toBeFalse();
});

/*
 * Failures that must not strand a customer, and notices that must not be silent
 */

it('would be a disaster if the stuck-upload sweeper left an empty project holding its name', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();

    $this->actingAs($user)->from('/dashboard')->post(route('projects.store'), [
        'name' => 'Tower C',
        'date_fabrication_begins' => now()->addMonth()->toDateString(),
        'tentative' => false,
        'excel' => [$upload()],
    ])->assertSessionHas('upload');

    $import = App\Models\UploadImport::query()->sole();
    $import->forceFill(['created_at' => now()->subMinutes(30)])->save();

    $this->artisan('uploads:fail-stuck')->assertSuccessful();

    expect($import->refresh()->status)->toBe('finished')
        ->and(App\Models\Project::where('name', 'Tower C')->exists())->toBeFalse();
});

it('does not close an import that started recently just because it waited in the queue', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();
    $project = createProject($user);

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => $upload()]);
    $import = App\Models\UploadImport::query()->sole();
    $import->forceFill(['status' => 'running', 'started_at' => now()->subMinutes(2), 'created_at' => now()->subMinutes(40)])->save();

    $this->artisan('uploads:fail-stuck')->assertSuccessful();

    expect($import->refresh()->status)->toBe('running');
});

it('tells the customer a partly imported project is partly imported, and keeps it', function () {
    Illuminate\Support\Facades\Queue::fake();
    [$user, $upload] = importer();

    $this->actingAs($user)->from('/dashboard')->post(route('projects.store'), [
        'name' => 'Tower D',
        'date_fabrication_begins' => now()->addMonth()->toDateString(),
        'tentative' => false,
        'excel' => [$upload()],
    ]);

    $import = App\Models\UploadImport::query()->sole();
    createRawMaterialQuote200Pfc($import->project, App\Enums\MaterialEnums::PLAIN_CARBON_STEEL, App\Enums\GradeEnums::NONE, 6000);

    (new App\Jobs\ProcessUploadImport($import->id))->failed(new RuntimeException('killed'));

    expect($import->refresh()->message)->toContain('Part of that upload was imported')
        ->and(App\Models\Project::where('name', 'Tower D')->exists())->toBeTrue();
});

it('says so when a re-saved copy of a list is uploaded onto the same project', function () {
    seedMasterMaterials();
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);
    $project = createProject($user);
    $path = base_path('public/examples/material_list.xlsx');

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => new UploadedFile($path, 'material_list.xlsx', null, null, true)]);
    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => new UploadedFile(distinctCopyOf($path, 'again'), 'resaved.xlsx', null, null, true)]);

    expect(implode(' ', $project->refresh()->unimportedItems()['extended']))->toContain('identical to lines already on this project');
});

it('says so when a workbook has more sheets than the one that was read', function () {
    seedMasterMaterials();
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);
    $project = createProject($user);

    $spreadsheet = Illuminate\Support\Facades\Cache::remember('x', 0, fn () => null);
    $book = PhpOffice\PhpSpreadsheet\IOFactory::load(base_path('public/examples/material_list.xlsx'));
    $book->createSheet()->setTitle('Level 2')->fromArray([['Profile'], ['310UB40']], null, 'A1');
    $path = tempnam(sys_get_temp_dir(), 'bom').'.xlsx';
    (new Xlsx($book))->save($path);

    $this->actingAs($user)->from('/nesting')->post(route('projects.products.store', $project->id), ['excel' => new UploadedFile($path, 'two-sheets.xlsx', null, null, true)]);

    expect(implode(' ', $project->refresh()->unimportedItems()['extended']))->toContain('Level 2');
});

it('checks the queue is being worked', function () {
    config(['queue.default' => 'database']);
    [$user, $upload] = importer();
    $project = createProject($user);

    App\Models\UploadImport::create(['user_id' => $user->id, 'project_id' => $project->id, 'kind' => 'add_materials', 'files' => []])
        ->forceFill(['created_at' => now()->subMinutes(30)])->save();

    $this->artisan('imports:check')->assertFailed();
});

it('would be a disaster if a sheet wider than the column ceiling was read, or silently cut short', function () {
    config(['templates.import.max_columns' => 3]);

    $path = workbook([[['a', 'b', 'c', 'd', 'e'], ['1', '2', '3', '4', '5']]]);

    expect(fn () => SheetReader::firstSheet($path))->toThrow(SheetTooLargeException::class);

    //Wide but empty past the ceiling is only formatting
    expect(SheetReader::firstSheet(workbook([[['a', 'b', 'c'], ['1', '2', '3']]])))->toHaveCount(2);
});

it('would be a disaster if a workbook that unzips to far more than it weighs was loaded', function () {
    config(['templates.import.max_uncompressed_mb' => 1]);

    $rows = [['Profile']];
    for ($i = 0; $i < 4000; $i++) {
        $rows[] = [$i.str_repeat('x', 500)];
    }

    $path = workbook([$rows]);

    expect(filesize($path))->toBeLessThan(1024 * 1024)
        ->and(fn () => SheetReader::firstSheet($path))->toThrow(SheetTooLargeException::class, 'expands to');
});
