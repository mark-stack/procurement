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
        ->and($read['tooLarge'][0])->toContain('4 rows')->toContain('limit is 2');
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
