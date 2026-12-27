<?php

use App\Models\RawMaterialQuote;
use App\Services\CsvService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;

uses(RefreshDatabase::class);

/**
 * Lists written to be awkward, run through detection and the save, the way an upload is.
 *
 * Each row is [description, length (m), width (m), quantity]. The sheet is the "Project Quote"
 * example layout (heading D25, description B27), so the cells are the ones that template reads.
 */
function hostileSheet(array $rows): array
{
    $blank = array_fill(0, 9, null);
    $sheet = array_fill(0, 23, $blank);
    $sheet[] = [null, 'Adversarial', null, null, null, null, null, null, null];
    $sheet[] = [null, null, null, 'Length', 'Width', 'SubQty', 'Rate', 'Total', null];
    $sheet[] = [null, 'Totals', null, 1, null, 1, null, 1, null];

    foreach ($rows as $row) {
        $sheet[] = [null, $row[0], null, $row[1] ?? 1, $row[2] ?? 1, $row[3] ?? 1, 1, 1, null];
    }

    $sheet[] = $blank;

    return $sheet;
}

/** @return array{0: \App\Models\Project, 1: array<string, array<int, string>>} */
function importHostile(array $rows): array
{
    $business = createBusiness('gmail');
    recordExampleTemplates($business);
    $user = createUser(2, $business, false, true);
    Auth::login($user);
    seedMasterMaterials();

    $csv = new CsvService;
    $project = createProject($user);
    $csv->processTemplate($csv->detectedTables(hostileSheet($rows), $csv->eligibleTables()), $project);

    return [$project, $project->fresh()->unimportedItems()];
}

it('refuses a length no bar or plate could have, instead of saving a trillion millimetres', function () {
    [, $unimported] = importHostile([['200 PFC', 1e12, 1, 2], ['200 PFC', 6, 1, 2]]);

    expect(RawMaterialQuote::pluck('length_required')->map(fn ($l) => (float) $l)->all())->toBe([6000.0])
        ->and($unimported['couldNotBeRead'])->toHaveCount(1)
        ->and($unimported['couldNotBeRead'][0])->toContain('200 PFC');
});

it('still only warns about a long but possible length', function () {
    //40 m is past what is plausible and well inside what is possible: ordered, and said
    [, $unimported] = importHostile([['200 PFC', 40, 1, 1]]);

    expect(RawMaterialQuote::count())->toBe(1)
        ->and($unimported['implausible'])->toHaveCount(1)
        ->and($unimported['couldNotBeRead'])->toBe([]);
});

it('says so when a file lists the same line twice, and keeps both', function () {
    [, $unimported] = importHostile([['150 PFC', 6, 1, 4], ['150 PFC', 6, 1, 4], ['150 PFC', 3, 1, 4]]);

    expect(RawMaterialQuote::count())->toBe(3)
        ->and($unimported['implausible'])->toHaveCount(1)
        ->and($unimported['implausible'][0])->toContain('identical to an earlier line');
});

it('says so when a line is marked to be confirmed, and keeps it', function () {
    [, $unimported] = importHostile([['310UB40 (TBC)', 6, 1, 2], ['250 PFC', 6, 1, 1]]);

    expect(RawMaterialQuote::count())->toBe(2)
        ->and($unimported['implausible'])->toHaveCount(1)
        ->and($unimported['implausible'][0])->toContain('310UB40')->toContain('confirmed');
});

it('keeps what the save already refuses refused', function () {
    [, $unimported] = importHostile([
        ['100x50x3 RHS / 75x75x6 EA', 3, 1, 1],
        ['200 PFC', -6, 1, 2],
        ['200 PFC', 6, 1, -3],
        ['SUPPLY ONLY - DO NOT ORDER', 0, 0, 0],
        ['Subtotal', 40, null, 20],
        ['Delivery to site', 1, 1, 1],
        ['Ignore nothing - 250 PFC', 6, 1, 1],
    ]);

    expect(RawMaterialQuote::pluck('description')->all())->toBe(['Ignore nothing - 250 PFC'])
        ->and($unimported['couldNotBeRead'])->toHaveCount(2)
        ->and($unimported['zeroQuantity'])->toHaveCount(1)
        ->and($unimported['unclassified'])->toContain('Subtotal', 'Delivery to site', 'SUPPLY ONLY - DO NOT ORDER');
});

it('stores hostile text as text and does not let it change what a row is', function () {
    importHostile([
        ["'; DROP TABLE products; -- 100x50x3 RHS", 3, 1, 1],
        ['<script>alert(1)</script> 200 PFC', 6, 1, 1],
        ["=cmd|' /C calc'!A0", 1, 1, 1],
    ]);

    expect(RawMaterialQuote::orderBy('id')->pluck('product_category')->map(fn ($c) => $c instanceof BackedEnum ? $c->value : $c)->all())->toBe(['RHS', 'PFC'])
        ->and(App\Models\Product::count())->toBeGreaterThan(0);
});

it('reads a descriptor whose spaces are no-break or zero-width ones', function () {
    //What a PDF-to-Excel export and a pasted web page leave in a cell, invisible beside a plain space
    [, $unimported] = importHostile([
        ["310\u{00A0}UB\u{00A0}40", 6, 1, 1],
        ["250\u{2009}PFC", 6, 1, 1],
        ["200\u{200B} PFC", 6, 1, 1],
        ["100\u{202F}x\u{202F}50\u{202F}x\u{202F}3 RHS", 3, 1, 1],
    ]);

    expect(RawMaterialQuote::orderBy('id')->pluck('description')->all())
        ->toBe(['310 UB 40', '250 PFC', '200 PFC', '100 x 50 x 3 RHS'])
        ->and($unimported['unclassified'])->toBe([]);
});

it('does not let a hostile description become markup or a link in the admin emails it reaches', function () {
    $hostile = [
        '<script>alert(1)</script> 200 PFC',
        '[click here](https://evil.example/login) 250 PFC',
        'www.evil.example 100x50x3 RHS',
        "`; DROP TABLE products; -- \n<img src=x onerror=alert(1)>",
        '=cmd|\' /C calc\'!A0',
    ];

    //The same message CsvService builds for AdminUnfoundItems
    $unfound = (new App\Notifications\AdminUnfoundItems(implode(', ', $hostile)))->toMail(new stdClass)->render();
    $proposed = (new App\Notifications\CatalogueRowsProposedEmail($hostile, 1))->toMail(new stdClass)->render();

    foreach ([(string) $unfound, (string) $proposed] as $html) {
        expect($html)
            ->not->toContain('<script')
            ->not->toContain('<img')
            ->not->toContain('href="https://evil.example')
            ->not->toContain('href="http://www.evil.example');

        //Whatever of it survives is text: no tag opens around an event handler
        expect(preg_match('/<[^>]*\bonerror\s*=/i', $html))->toBe(0);
    }
});
