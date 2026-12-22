<?php

use App\Services\DataClassificationService;

/**
 * The classifier's recall on descriptors with a known right answer. See tests/Fixtures/golden_descriptors.php.
 */
function classifiedAs(string $descriptor): ?string
{
    $config = (new DataClassificationService)->findProductConfigFromText($descriptor);

    if ($config === null) {
        return null;
    }

    $category = $config['productCategory'];

    return $category instanceof BackedEnum ? $category->value : (string) $category;
}

it('would be a disaster if the classifier stopped reading a descriptor it used to read', function () {
    $golden = require __DIR__.'/../Fixtures/golden_descriptors.php';

    $wrong = [];

    foreach ($golden['expected'] as $descriptor => $category) {
        $got = classifiedAs((string) $descriptor);

        if ($got !== $category) {
            $wrong[] = sprintf('%s: wanted %s, got %s', $descriptor, $category ?? 'nothing', $got ?? 'nothing');
        }
    }

    expect($wrong)->toBe([]);
});

it('keeps the list of known gaps honest: one that is fixed has to move to the expected list', function () {
    $golden = require __DIR__.'/../Fixtures/golden_descriptors.php';

    $fixed = [];

    foreach ($golden['gaps'] as $descriptor => $category) {
        if (classifiedAs((string) $descriptor) === $category) {
            $fixed[] = $descriptor;
        }
    }

    expect($fixed)->toBe([]);
});
