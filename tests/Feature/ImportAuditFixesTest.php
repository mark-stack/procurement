<?php

use App\Notifications\AdminUnfoundItems;
use App\Services\CsvService;
use App\Services\SheetNumber;
use App\Services\SheetReader;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

uses(RefreshDatabase::class);

function auditSpec(): array
{
    return [
        'label' => 'Probe', 'source' => 'TEKLA', 'type' => 'CAD_BILL_OF_MATERIALS',
        'ExpectedHeadingLabels' => ['Profile', 'Qty', 'Length'], 'OffsetFromHeaderToFirstDataRow' => 1,
        'skipOrFinishCheckRelativeOffset' => 0, 'ShouldSkipRow' => null, 'isLastDataRow' => null, 'compoundDescription' => null,
        'assemblyMarkRule' => ['NONE'], 'nominalUnits' => 'mm', 'DescriptionRelativeOffset' => 0, 'MaterialRelativeOffset' => null,
        'GradeRelativeOffset' => null, 'SurfaceRelativeOffset' => null, 'LengthRelativeOffset' => 2, 'WidthRelativeOffset' => null,
        'SubQtyRelativeOffset' => 1,
    ];
}

function importAudit(array $rows, $project = null)
{
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $project ??= createProject(createUser(2, $business, false, true));
    $csv = new CsvService;
    $csv->processTemplate($csv->detectedTables([['Profile', 'Qty', 'Length'], ...$rows], [auditSpec()]), $project);

    return $project->fresh();
}

it('reads a length in metres with three decimals as a decimal, not a thousands group', function (string $cell, float $value) {
    expect(SheetNumber::tryFrom($cell)->value)->toBe($value);
})->with([['6.100m', 6.1], ['1.250 m', 1.25], ['6,100m', 6.1], ['12,500mm', 12500.0], ['12,500', 12500.0]]);

it('reads scientific notation', function () {
    expect(SheetNumber::tryFrom('1e3')->value)->toBe(1000.0);
});

it('calls a cell with two figures in it ambiguous, and a real fraction not', function (string $cell, bool $ambiguous) {
    expect(SheetNumber::isAmbiguous($cell))->toBe($ambiguous);
})->with([['4+2', true], ['6000-6500', true], ['3 m 500', true], ['6000/6500', true], ['6000 x 200', true], ['1 1/2', false], ['3/4', false], ['9000mm', false], ['6000', false], ["3'-6\"", false]]);

it('refuses negative and ambiguous lines and says which row, without hiding them behind a good line of the same section', function () {
    seedMasterMaterials();

    $project = importAudit([
        ['310UB40', 2, 9000],
        ['310UB40', 2, -6000],
        ['310UB40', '4+2', 9000],
        ['310UB40', 1, '3 m 500'],
        ['310UB40', 1, 6000],
    ]);

    $items = $project->unimportedItems();

    expect($project->rawMaterialQuotes()->count())->toBe(2)
        ->and($project->rawMaterialQuotes()->min('length_required'))->toBeGreaterThan(0)
        ->and($items['couldNotBeRead'])->toContain('310UB40 (row 3)', '310UB40 (row 4)', '310UB40 (row 5)');
});

it('does not let a second table of the same import clear what the first listed', function () {
    seedMasterMaterials();

    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $project = createProject(createUser(2, $business, false, true));

    importAudit([['310UB40', 2, 9000], ['310UB40', 1, 'TBC']], $project);
    //A later list in the same import, with the same section imported fine
    $csv = new CsvService;
    $tables = $csv->detectedTables([['Profile', 'Qty', 'Length'], ['310UB40', 3, 4000]], [auditSpec()]);
    $csv->processTemplate($tables, $project->fresh());

    //A new CsvService is a new import, so the listing is cleared by the fixed re-upload, which is intended
    expect($project->fresh()->unimportedItems()['couldNotBeRead'])->toBe([]);

    //Within one import (one service, two tables) it stays
    $project2 = createProject(createUser(3, $business, false, true));
    $csv = new CsvService;
    foreach ([[['310UB40', 2, 9000], ['310UB40', 1, 'TBC']], [['310UB40', 3, 4000]]] as $rows) {
        $csv->processTemplate($csv->detectedTables([['Profile', 'Qty', 'Length'], ...$rows], [auditSpec()]), $project2->fresh());
    }

    expect($project2->fresh()->unimportedItems()['couldNotBeRead'])->toBe(['310UB40 (row 3)']);
});

it('does not order a line that says it is not wanted, and lists it', function () {
    seedMasterMaterials();

    $project = importAudit([['310UB40 (REJECTED - DO NOT ORDER)', 2, 9000], ['310UB40', 2, 9000]]);

    expect($project->rawMaterialQuotes()->count())->toBe(1)
        ->and($project->unimportedItems()['zeroQuantity'])->toHaveCount(1);
});

it('does not read one section out of a cell that names two', function () {
    seedMasterMaterials();

    $project = importAudit([['310UB40 and 250PFC', 2, 9000], ['250PFC', 2, 6000]]);

    expect($project->rawMaterialQuotes()->count())->toBe(1)
        ->and($project->unimportedItems()['couldNotBeRead'])->toHaveCount(1);
});

it('reads a spreadsheet by what it is, not by what it is called', function (string $writer, string $name) {
    $sheet = new Spreadsheet;
    $sheet->getActiveSheet()->fromArray([['Profile', 'Qty', 'Length'], ['310UB40', 2, 9000]]);
    $path = tempnam(sys_get_temp_dir(), 'x');
    IOFactory::createWriter($sheet, $writer)->save($path);

    expect(SheetReader::firstSheet(new UploadedFile($path, $name, null, null, true)))->toHaveCount(2);
})->with([['Xls', 'a.xlsx'], ['Xlsx', 'a.xls'], ['Xlsx', 'a']]);

it('puts a customer\'s cells in the admin mail as text, not as a link', function () {
    $mail = (new AdminUnfoundItems('The following items were not found: 999UB999 [Verify](http://evil.example)'))->toMail(new stdClass);

    expect($mail->introLines[0])->toStartWith('`')->toEndWith('`');
});
