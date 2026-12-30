<?php

use App\Formatters\NestingFormatter;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/**
 * Offcut selection
 */
it('would be a disaster if a stub was left on the rack to nibble a full length instead', function () {
    /**
     * A 700mm cut on light steel, with a 1,500mm stub and a 12,000mm offcut on the shelf.
     *
     * Taking the 12,000mm destroys nothing and gives 11,300mm straight back, which is a perfect yield
     * figure and the wrong answer: the rack still holds two pieces, one of them a stub no closer to ever
     * being used, and a full length has been cut into. Taking the stub bins 800mm - 4.6kg on a light
     * section - and retires it for good, leaving the 12,000mm whole.
     *
     * This is the trade the cost model exists to make, and it is why the rack carries a price. See
     * the heavy-section case below, which goes the other way on the same numbers.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[700, 1]]),
        [6000],
        [nestingOffcut(1, 1500), nestingOffcut(2, 12000)],
        [1 => 'A'],
        $business,
        nestingSection(5.7),
    );

    $oldStock = $result['totals']['oldStock'];

    //The stub went, and nothing was bought to avoid it
    expect($oldStock['total'])->toBe(1500)
        ->and($oldStock['used'])->toBe(700)
        ->and($oldStock['scrap'])->toBe(800)
        ->and($oldStock['reusable'])->toBe(0)
        ->and($result['totals']['newStock']['total'])->toBe(0);
});

it('would be a disaster if a stub was burned on heavy steel to save a rack slot', function () {
    /**
     * The case above on a heavy section. 800mm of 500UB is 72kg in the skip, which no rack slot is
     * worth, so the long length is the one to cut and the stub stays where it is.
     *
     * Same settings, opposite answer. Material scales with kg/m while the handling costs are a fixed
     * number of kilograms, so the weight of the section is what decides it.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[700, 1]]),
        [6000],
        [nestingOffcut(1, 1500), nestingOffcut(2, 12000)],
        [1 => 'A'],
        $business,
        nestingSection(90.0),
    );

    $oldStock = $result['totals']['oldStock'];

    expect($oldStock['total'])->toBe(12000)
        ->and($oldStock['used'])->toBe(700)
        ->and($oldStock['scrap'])->toBe(0)
        ->and($oldStock['reusable'])->toBe(11300);
});

it('would be a disaster if the order offcuts came back in changed the nest', function () {
    /**
     * Nothing orders the offcut inventory query for us, and nesting runs twice for the same pieces -
     * once for the suggestion and once when the batch is saved. Both runs have to agree.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();
    $cuts = nestingCuts([[700, 1], [2400, 2]]);

    $inventory = [nestingOffcut(1, 1500), nestingOffcut(2, 12000), nestingOffcut(3, 2600)];

    $first = $formatter->meterageAlgorithm($cuts, [6000], $inventory, [1 => 'A'], $business);
    $second = $formatter->meterageAlgorithm($cuts, [6000], array_reverse($inventory), [1 => 'A'], $business);

    expect($second)->toEqual($first);
});

it('would be a disaster if an offcut was spent on a cut a smaller one covered', function () {
    /**
     * Both offcuts leave a reusable offcut, so neither destroys anything - and then the shorter one is
     * the one to cut, keeping the long piece whole for a job that needs it.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[500, 1]]),
        [6000],
        [nestingOffcut(1, 9000), nestingOffcut(2, 2000)],
        [1 => 'A'],
        $business,
        //Heavy enough that the business's threshold, not the cost of racking it, is what banks a leftover
        nestingSection(90.0),
    );

    expect($result['totals']['oldStock']['total'])->toBe(2000);
});

it('would be a disaster if an offcut was cut up when a bar being bought had the room for free', function () {
    /**
     * A 5,000mm and a 900mm cut, a 12,000mm bar to buy and an 1,800mm offcut on the shelf.
     *
     * The offcut pass used to run once, before the packing, and took every cut it could fit - so the
     * 900 came off the 1,800mm offcut and the 900mm left over was binned, while the 12,000mm bar that
     * was being bought anyway sat with 7,000mm spare. Same purchase either way, 900mm destroyed for
     * nothing.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();

    /*
     * Costed on a heavy section on purpose. The 900mm destroyed is 81kg, about $162 of steel, so no
     * amount of rack tidying or a shorter trip to the saw pays for it and the principle holds outright.
     *
     * On light steel the same comparison is far closer, because consuming the 1,800mm offcut outright
     * leaves ONE piece on the rack where using the bar alone leaves two - the 1,800mm plus the bar's own
     * offcut. Which way that lands is decided by the rack and retrieval times, so the light-section version
     * of this case is a setting, not an invariant, and is not asserted here.
     */
    $result = $formatter->meterageAlgorithm(
        nestingCuts([[5000, 1], [900, 1]]),
        [12000],
        [nestingOffcut(1, 1800)],
        [1 => 'A'],
        $business,
        nestingSection(90.0),
    );

    $totals = $result['totals'];

    //Both cuts came out of the one bar, and the offcut was left on the shelf whole
    expect($totals['newStock']['total'])->toBe(12000)
        ->and($totals['oldStock']['total'])->toBe(0)
        ->and($totals['newStock']['scrap'] + $totals['oldStock']['scrap'])->toBe(0);

    /*
     * 5,900mm of the 12,000mm bar left as pieces. The 6,100mm banked off the end is steel the business
     * paid for that is not in the structure, so it is charged here - see materialConsumed().
     */
    expect($formatter->efficiency($totals))->toBe(49.2);

    /*
     * The same nest on the other question, and the two must not be allowed to collapse back into one.
     * Nothing was scrapped and the kerf is zero, so NOTHING was destroyed - 100%, against 49.2% for
     * what the job cost to make. This nest is the whole reason both figures exist: for a while one
     * method served both names, so the Proof page printed this 49.2% under the heading "Not destroyed".
     */
    expect($formatter->shareNotDestroyed($totals))->toBe(100.0)
        ->and($result['efficiency'])->toBe(49.2)
        ->and($result['effectiveEfficiency'])->toBe(100.0);
});

it('would be a disaster if the offcut nesting was not searched along with the packing', function () {
    /**
     * 3,300 + 2,800 + 1,200 against a 4,700mm and a 4,400mm offcut, buying nothing.
     *
     * Taking each cut greedily puts 3,300 in the 4,400 (the shorter one that still leaves a reusable
     * offcut), then 2,800 in the 4,700, and the 1,200 into the 1,900mm left of it - binning 700mm. Paired
     * the other way, 3,300 + 1,200 in the 4,700 and 2,800 in the 4,400, only 200mm is destroyed. The
     * offcut pass has to be inside the iterated search to see it.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[3300, 1], [2800, 1], [1200, 1]]),
        [6000, 12000],
        [nestingOffcut(1, 4700), nestingOffcut(2, 4400)],
        [1 => 'A'],
        $business,
        nestingSection(90.0),
    );

    $totals = $result['totals'];

    expect($totals['newStock']['total'])->toBe(0)
        ->and($totals['oldStock']['scrap'] + $totals['newStock']['scrap'])->toBe(200);
});

it('would be a disaster if a cut was left unmade because making it destroyed anything', function () {
    /**
     * An 8,000mm cut, 6,000mm the longest stock there is to buy, and an 8,200mm offcut on the shelf.
     * The offcut is the only thing that can hold it, and doing so bins the 200mm left over.
     *
     * Once the search could decline the shelf for a cut, declining looked free next to placing it: no
     * purchase either way and nothing destroyed, so the nest that simply did not make the piece scored
     * best. A cut nothing can hold is not a cheaper nest, so it has to outrank every millimetre.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[8000, 1]]),
        [6000],
        [nestingOffcut(1, 8200)],
        [1 => 'A'],
        $business,
    );

    expect($result['tooLong'])->toBeEmpty()
        ->and($result['totals']['oldStock']['used'])->toBe(8000)
        ->and($result['totals']['oldStock']['scrap'])->toBe(200)
        ->and($result['totals']['newStock']['total'])->toBe(0);
});

it('would be a disaster if two offcuts of the same length nested differently by their order', function () {
    /**
     * Nothing orders the offcut inventory query, and the tie between two offcuts of the same length
     * used to be settled by whichever the database returned first - so the nest could name a different
     * bar in the yard on the run that saves the batch than on the one the user approved.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();
    $cuts = nestingCuts([[2500, 2]]);

    $inventory = [nestingOffcut(1, 3000), nestingOffcut(2, 3000), nestingOffcut(3, 5000)];

    $first = $formatter->meterageAlgorithm($cuts, [6000], $inventory, [1 => 'A'], $business);
    $second = $formatter->meterageAlgorithm($cuts, [6000], array_reverse($inventory), [1 => 'A'], $business);

    expect($second)->toEqual($first);
});

/**
 * Efficiency
 */
it('would be a disaster if using an offcut you already own scored worse than buying new', function () {
    /**
     * One 4,800mm cut. Buying a 6,000mm bar leaves 1,200mm; cutting it from an 11,000mm offcut already
     * in the yard leaves 6,200mm. Both offcuts are banked as offcuts, so neither nest destroys a
     * millimetre - and counting the whole offcut as "purchased material" reported 43.6% against 80.0%,
     * failing the 70% check for reusing your own steel.
     *
     * Reuse now scores the better of the two outright, because the offcut is charged only for the
     * 4,800mm it gave up while the bought bar is charged for all 6,000mm of itself.
     *
     * The cut is 4,800mm rather than the 5,000mm it once was so the bought bar's leftover is 1,200mm: a
     * leftover has to clear what it costs to rack as well as the scrap threshold, and 1,000mm of anything
     * is binned. Heavy section for the same reason.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();
    $cuts = nestingCuts([[4800, 1]]);

    $withOffcut = $formatter->meterageAlgorithm($cuts, [6000, 9000, 12000], [nestingOffcut(1, 11000)], [1 => 'A'], $business, nestingSection(90.0));
    $without = $formatter->meterageAlgorithm($cuts, [6000, 9000, 12000], [], [1 => 'A'], $business, nestingSection(90.0));

    $statsWith = $formatter->usageStats(['METERAGE' => [(object) ['nested' => $withOffcut]]]);
    $statsWithout = $formatter->usageStats(['METERAGE' => [(object) ['nested' => $without]]]);

    //Neither nest destroys a millimetre
    expect($statsWith['METERAGE']['effectiveEfficiency'])->toBe(100.0)
        ->and($statsWithout['METERAGE']['effectiveEfficiency'])->toBe(100.0);

    /*
     * And the headline figure now says so too. The offcut is charged for the 4,800mm it gave up, not
     * for all 11,000mm of itself, so reuse scores the better of the two outright rather than reading
     * 43.6% against 80.0% for buying new.
     */
    expect($statsWith['METERAGE']['efficiency'])->toBe(100.0)
        ->and($statsWithout['METERAGE']['efficiency'])->toBe(80.0)
        ->and($statsWith['METERAGE']['efficiency'])->toBeGreaterThan($statsWithout['METERAGE']['efficiency']);

    //Nothing was bought for the offcut nest, and the offcut is reported apart from purchases
    expect($statsWith['METERAGE']['totalPurchasedMaterial'])->toBe(0)
        ->and($statsWith['METERAGE']['totalOffcutMaterial'])->toBe(11000)
        ->and($statsWithout['METERAGE']['totalPurchasedMaterial'])->toBe(6000)
        ->and($statsWithout['METERAGE']['totalOffcutMaterial'])->toBe(0);
});

it('would be a disaster if scrapped steel did not show up in the efficiency figure', function () {
    //Two 4,100mm cuts in a 9,000mm bar leave 800mm, under the threshold, so it is destroyed
    $business = nestingBusiness();
    $formatter = new NestingFormatter();

    $nested = $formatter->meterageAlgorithm(nestingCuts([[4100, 2]]), [9000], [], [1 => 'A'], $business);
    $stats = $formatter->usageStats(['METERAGE' => [(object) ['nested' => $nested]]]);

    //8,200 of 9,000 became pieces and 800 was binned
    expect($stats['METERAGE']['totalScrap'])->toBe(800)
        ->and($stats['METERAGE']['efficiency'])->toBe(91.1)
        ->and($stats['METERAGE']['effectiveEfficiency'])->toBe(91.1);
});

it('would be a disaster if a bar with a metre still on the rack was reported as 100%', function () {
    /*
     * Two 3,600mm cuts in a 9,000mm bar leave 1,800mm, over the scrap threshold, so it is banked for
     * reuse rather than binned. Nothing is destroyed - which is why the not-destroyed figure says 100%
     * - but only 80% of the steel bought was consumed by the job, and that is what the screens report.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();

    $nested = $formatter->meterageAlgorithm(nestingCuts([[3600, 2]]), [9000], [], [1 => 'A'], $business);
    $stats = $formatter->usageStats(['METERAGE' => [(object) ['nested' => $nested]]]);

    expect($stats['METERAGE']['totalScrap'])->toBe(0)
        ->and($stats['METERAGE']['totalReusable'])->toBe(1800)
        ->and($stats['METERAGE']['efficiency'])->toBe(80.0)
        ->and($stats['METERAGE']['effectiveEfficiency'])->toBe(100.0);
});

/**
 * Packing
 */
it('would be a disaster if two useless stubs were banked to avoid scrapping anything', function () {
    /**
     * 4,300 + 4,300 and 3,700 + 3,700 into two 9,000mm bars leaves 400mm (scrap) and 1,600mm.
     * Pairing 4,300 + 3,700 twice buys exactly the same two bars and destroys nothing at all - but it
     * leaves two 1,000mm offcuts, which is the scrap threshold exactly.
     *
     * Destroying nothing is the worse plan. A 1,000mm offcut sits right at the bottom of the retention
     * curve and is worth nothing as inventory, so racking it pays marking, storing and a later fetch for
     * a piece nobody will reach for, to avoid 400mm in the skip. One 1,600mm offcut is worth having; two
     * 1,000mm stubs are the yield figure flattering itself.
     *
     * Costed on 530UB82: a leftover has to be worth its eventual retrieval as well as its marking, which
     * puts the line for a lighter section above 1,600mm.
     *
     * There is one purchasable length here on purpose. Random runs used to vary only which stock length
     * opened a new bar, so with nothing to vary every iteration packed the cuts the same way and the
     * search could never improve on its own first attempt.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[4300, 2], [3700, 2]]),
        [9000],
        [],
        [1 => 'A'],
        $business,
        nestingSection(82.0),
    );

    $newStock = $result['totals']['newStock'];

    //Same two bars either way; this is the pairing that banks one useful offcut instead of two stubs
    expect($newStock['total'])->toBe(18000)
        ->and($newStock['scrap'])->toBe(400)
        ->and($newStock['reusable'])->toBe(1600);
});

it('would be a disaster if the nest never tried one stock length throughout', function () {
    /**
     * Twelve 4,000mm cuts, with 6,000mm and 12,000mm stock. Three fit a 12,000mm bar exactly, so four
     * bars cover the lot with nothing left over - 48,000mm.
     *
     * The search draws each bar's length on its own, so the chance of it landing on 12,000mm four times
     * running is slim, and the only deterministic run opened the shortest bar that held the cut in hand:
     * twelve 6,000mm bars, 72,000mm bought and 24,000mm of offcut. Packing every bar to one length has to
     * be a candidate in its own right.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[4000, 12]]),
        [6000, 12000],
        [],
        [1 => 'A'],
        $business,
    );

    $newStock = $result['totals']['newStock'];

    expect($newStock['total'])->toBe(48000)
        ->and($newStock['used'])->toBe(48000)
        ->and($newStock['unused'])->toBe(0);
});

it('would be a disaster if a bar was bought longer than what ended up in it needed', function () {
    /**
     * A bar's length was chosen when it was opened, off the first cut that went into it, and nothing
     * revisited it once the rest of the nest was known - so a 12,000mm bar opened for one 4,000mm cut
     * stayed 12,000mm even when nothing else joined it.
     *
     * The invariant: every bar in the finished nest is the shortest purchasable length that holds what
     * is in it.
     */
    $business = nestingBusiness();
    $stockLengths = [6000, 9000, 12000];

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[5800, 3], [4200, 2], [2600, 4], [1300, 3]]),
        $stockLengths,
        [],
        [1 => 'A'],
        $business,
    );

    foreach ($result['utilisedBars'] as $bar) {
        $consumed = $bar['result']['kerf'] + array_sum(array_column($bar['result']['pieces'], 'cutLength'));

        $shortestThatHolds = null;
        foreach ($stockLengths as $stockLength) {
            if ($stockLength >= $consumed) {
                $shortestThatHolds = $stockLength;
                break;
            }
        }

        expect($bar['result']['bar_length'])->toBe(
            $shortestThatHolds,
            "a {$bar['result']['bar_length']}mm bar holds only {$consumed}mm of cuts",
        );
    }
});

it('would be a disaster if buying more steel was called an improvement', function () {
    /**
     * 2x 7,000 and 7x 1,700 come to 25,900mm. Three 9,000mm bars cover it for 27,000mm with 800mm of
     * scrap; avoiding that scrap costs a fourth bar. Purchase is the line the business actually pays,
     * so it decides first and scrap only settles ties.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[7000, 2], [1700, 7]]),
        [9000, 12000],
        [],
        [1 => 'A'],
        $business,
    );

    expect($result['totals']['newStock']['total'])->toBe(27000);
});

/**
 * Fractional lengths
 */
it('would be a disaster if half a millimetre was quietly cut off every piece', function () {
    /**
     * A piece length is a string fed from a float, so "2999.5" is real data. Truncating it packed four
     * of them into a 12,000mm bar as if they were 2,999mm, and every piece came out short.
     */
    $business = nestingBusiness();

    $result = (new NestingFormatter())->meterageAlgorithm(
        [
            ['project' => 1, 'piece_id' => 1, 'length' => '2999.5'],
            ['project' => 1, 'piece_id' => 2, 'length' => '2999.5'],
            ['project' => 1, 'piece_id' => 3, 'length' => '2999.5'],
            ['project' => 1, 'piece_id' => 4, 'length' => '2999.5'],
        ],
        [12000],
        [],
        [1 => 'A'],
        $business,
    );

    //Rounded up, never down: 4x 3,000 is exactly a 12,000mm bar
    $cuts = [];
    foreach ($result['utilisedBars'] as $bar) {
        for ($i = 1; $i <= $bar['count']; $i++) {
            foreach ($bar['result']['pieces'] as $piece) {
                $cuts[] = $piece['cutLength'];
            }
        }
    }

    expect($cuts)->toBe([3000, 3000, 3000, 3000])
        ->and($result['totals']['newStock']['total'])->toBe(12000)
        ->and($result['totals']['newStock']['unused'])->toBe(0);
});

/**
 * Saw kerf
 */
it('would be a disaster if the nest left no room for the saw blade', function () {
    /**
     * 4x 3,000mm reads as a perfect fit in a 12,000mm bar, but every cut costs a blade width. With a
     * 3mm kerf the fourth piece does not come out of that bar.
     */
    $business = nestingBusiness(1000, 3);

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[3000, 4]]),
        [12000],
        [],
        [1 => 'A'],
        $business,
    );

    $newStock = $result['totals']['newStock'];

    //Three cuts and their kerf fit a 12,000mm bar; the fourth opens another
    expect($newStock['total'])->toBe(24000)
        ->and($newStock['used'])->toBe(12000)
        ->and($newStock['kerf'])->toBe(12);

    //Every bar still balances: bar_length = cuts + kerf + offcut
    foreach ($result['utilisedBars'] as $bar) {
        $cuts = array_sum(array_column($bar['result']['pieces'], 'cutLength'));

        expect($cuts + $bar['result']['kerf'] + $bar['result']['unused'])
            ->toBe($bar['result']['bar_length']);
    }
});

it('would be a disaster if a kerf of zero changed the nest at all', function () {
    //The default, and what every existing nest was approved against
    $business = nestingBusiness(1000, 0);

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[3000, 4]]),
        [12000],
        [],
        [1 => 'A'],
        $business,
    );

    expect($result['totals']['newStock']['total'])->toBe(12000)
        ->and($result['totals']['newStock']['kerf'])->toBe(0)
        ->and($result['totals']['newStock']['unused'])->toBe(0);
});

/**
 * Checks
 */
it('would be a disaster if the nesting checks failed on a correct nest', function () {
    $business = nestingBusiness();
    $formatter = new NestingFormatter();

    //A fractional length, an offcut that leaves a reusable remainder, and a bar consumed exactly
    $nested = $formatter->meterageAlgorithm(
        [
            ['project' => 1, 'piece_id' => 1, 'length' => '2999.5'],
            ['project' => 1, 'piece_id' => 2, 'length' => '3000'],
            ['project' => 1, 'piece_id' => 3, 'length' => '6000'],
            ['project' => 1, 'piece_id' => 4, 'length' => '4000'],
        ],
        [6000, 9000, 12000],
        [nestingOffcut(1, 11000)],
        [1 => 'A'],
        $business,
    );

    $product = (object) [
        'product_category' => 'PFC',
        'purchasableLengths' => [6000, 9000, 12000],
        'pieces' => [
            ['length' => '2999.5', 'quantity' => 1],
            ['length' => '3000', 'quantity' => 1],
            ['length' => '6000', 'quantity' => 1],
            ['length' => '4000', 'quantity' => 1],
        ],
        'nested' => $nested,
    ];

    $piecesNested = ['METERAGE' => [$product]];
    $checks = $formatter->checks($piecesNested, $formatter->usageStats($piecesNested), $business);

    /*
     * offcuts_qty is left out: it re-reads the offcut inventory out of the database, and the offcut
     * nested here is a fixture rather than a row that a delivered order made available.
     */
    unset($checks['offcuts_qty']);

    foreach ($checks as $key => $check) {
        expect($check['result'])->toBeTrue("check '{$key}' ({$check['description']}) failed");
    }
});

it('would be a disaster if a bar packed past its own length passed the checks', function () {
    /**
     * Check 7 only ever looked at the offcut bars, so an overfilled bar of new stock - the thing the
     * algorithm actually builds - went unreported.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();

    $nested = $formatter->meterageAlgorithm(nestingCuts([[4000, 2]]), [9000], [], [1 => 'A'], $business);

    //Overfill one bar by hand
    $nested['utilisedBars'][0]['result']['pieces'][] = [
        'cutLength' => 8000,
        'projectId' => 1,
        'letter' => 'A',
    ];

    $product = (object) [
        'product_category' => 'PFC',
        'purchasableLengths' => [9000],
        'pieces' => [['length' => '4000', 'quantity' => 2]],
        'nested' => $nested,
    ];

    $piecesNested = ['METERAGE' => [$product]];
    $checks = $formatter->checks($piecesNested, $formatter->usageStats($piecesNested), $business);

    expect($checks['cuts_within_bar']['result'])->toBeFalse();
});

/**
 * Bundle
 */
it('would be a disaster if bundle nesting bought more packs than it had to', function () {
    //110 off from packs of 100 and 60: two 60s cover it for 120, a 100 and a 60 costs 160
    $result = (new NestingFormatter())->bundleAlgorithm(110, [100, 60]);

    expect($result['totalBought'])->toBe(120)
        ->and($result['boxes'])->toBe([100 => 0, 60 => 2]);
});

it('would be a disaster if bundle nesting reached exactly when it could', function () {
    $result = (new NestingFormatter())->bundleAlgorithm(130, [100, 30]);

    expect($result['totalBought'])->toBe(130)
        ->and($result['efficiency'])->toEqual(100);
});

it('would be a disaster if a repeated pack size made bundle nesting order nothing', function () {
    /**
     * Pack counts are keyed by size, so a size appearing twice overwrote its own count with a later
     * zero - and the caller was told to buy nothing, or less than was asked for.
     */
    expect((new NestingFormatter())->bundleAlgorithm(50, [100, 25, 25])['totalBought'])->toBe(50);
    expect((new NestingFormatter())->bundleAlgorithm(7, [5, 5])['totalBought'])->toBe(10);
});

it('would be a disaster if bundle nesting ever bought less than was asked for', function () {
    $formatter = new NestingFormatter();

    foreach ([[7, [5]], [1, [100]], [101, [100, 60]], [59, [60, 100]], [250, [100, 25]]] as [$qty, $packs]) {
        expect($formatter->bundleAlgorithm($qty, $packs)['totalBought'])
            ->toBeGreaterThanOrEqual($qty, "qty {$qty} from packs ".implode(',', $packs));
    }
});

/**
 * Purchasable stock
 */
it("would be a disaster if a nest was built on another business's stock lengths", function () {
    $business = nestingBusiness();
    $otherBusiness = nestingBusiness();

    $spec = [
        'product_category' => 'PFC',
        'material' => 'PLAIN CARBON STEEL',
        'grade' => 'GR300',
        'surface' => 'NONE',
        'nominal_height' => '200',
    ];

    $columns = ['description' => '200PFC', 'nesting_algo' => 'METERAGE'];

    //Shared by everyone
    Product::create($spec + $columns + ['nominal_length' => '9000', 'business_id' => null, 'deprecated' => false]);
    //Private to someone else
    Product::create($spec + $columns + ['nominal_length' => '10500', 'business_id' => $otherBusiness->id, 'deprecated' => false]);
    //Retired
    Product::create($spec + $columns + ['nominal_length' => '11000', 'business_id' => null, 'deprecated' => true]);

    $lengths = (new NestingFormatter())->getPurchasableVariations($spec, 'METERAGE', $business);

    expect($lengths)->toBe([9000]);
});

/**
 * Not worth racking
 */
it('would be a disaster if a leftover that costs more to rack than it is worth was racked anyway', function () {
    /**
     * 10,500mm out of a 12,000mm bar leaves 1,500mm. On 50x50x3 angle (2.31kg/m) that is $6.93 of steel
     * that would be worth $0.89 on the rack, for $5.89 of labour to mark, shift and later fetch it: over the
     * business's 1,000mm threshold, and still not worth keeping. It goes in the bin.
     *
     * The same 1,500mm of 530UB82 is worth $31.47 for $7.88 of labour, so it is racked. Same length,
     * opposite verdicts - which is the whole reason the line is per section.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();
    $cuts = nestingCuts([[10500, 1]]);

    $angle = $formatter->meterageAlgorithm($cuts, [12000], [], [1 => 'A'], $business, nestingSection(2.31));
    $beam = $formatter->meterageAlgorithm($cuts, [12000], [], [1 => 'A'], $business, nestingSection(82.0));

    expect($angle['totals']['newStock']['scrap'])->toBe(1500)
        ->and($angle['totals']['newStock']['reusable'])->toBe(0)
        ->and($angle['utilisedBars'][0]['result']['scrap_threshold_mm'])->toBe(4090)
        ->and($beam['totals']['newStock']['scrap'])->toBe(0)
        ->and($beam['totals']['newStock']['reusable'])->toBe(1500);
});

it('would be a disaster if the economics could rack a leftover the business said to bin', function () {
    /**
     * The business's threshold is the minimum. A 530UB82 leftover of 1,500mm is worth racking on the
     * economics alone, but a business that bins anything under 2,000mm has said it does not want one.
     */
    $business = nestingBusiness(2000);

    $result = (new NestingFormatter())->meterageAlgorithm(
        nestingCuts([[10500, 1]]),
        [12000],
        [],
        [1 => 'A'],
        $business,
        nestingSection(82.0),
    );

    expect($result['totals']['newStock']['scrap'])->toBe(1500)
        ->and($result['totals']['newStock']['reusable'])->toBe(0)
        ->and($result['utilisedBars'][0]['result']['scrap_threshold_mm'])->toBeGreaterThanOrEqual(2000);
});

it('would be a disaster if a leftover of an offcut was racked when it was not worth keeping', function () {
    /**
     * The same rule for a leftover off a piece already on the rack: 2,000mm of angle cut from a 3,500mm
     * offcut leaves 1,500mm, which is binned, while the same nest on a beam banks it.
     */
    $business = nestingBusiness();
    $formatter = new NestingFormatter();
    $cuts = nestingCuts([[2000, 1]]);

    $angle = $formatter->meterageAlgorithm($cuts, [12000], [nestingOffcut(1, 3500)], [1 => 'A'], $business, nestingSection(2.31));
    $beam = $formatter->meterageAlgorithm($cuts, [12000], [nestingOffcut(1, 3500)], [1 => 'A'], $business, nestingSection(82.0));

    $angleBar = $angle['bestResultOffcuts']['utilisedOffcutBars'][0];
    $beamBar = $beam['bestResultOffcuts']['utilisedOffcutBars'][0];

    expect($angleBar['offcutFromOffcut']['reusableLength'])->toBe(0)
        ->and($angleBar['scrap']['scrapLength'])->toBe(1500)
        ->and($beamBar['offcutFromOffcut']['reusableLength'])->toBe(1500)
        ->and($beamBar['scrap']['scrapLength'])->toBe(0);
});
