<?php

use App\Services\DataClassificationService;

/**
 * The sizes read out of the less usual ways a section is written. The golden fixture only pins the
 * category; these pin what the row will be matched on.
 */
dataset('written sizes', [
    '310-UB-40' => ['310-UB-40', ['height' => 310.0, 'kg_per_m' => 40.0]],
    '200-UC-46' => ['200-UC-46', ['height' => 200.0, 'kg_per_m' => 46.0]],
    'C 200x75' => ['C 200x75', ['height' => 200.0]],
    '100x50x3 tube' => ['100x50x3 tube', ['height' => 100.0, 'width' => 50.0, 'wall' => 3.0]],
    '100 x 50 RHS x 3' => ['100 x 50 RHS x 3', ['height' => 100.0, 'width' => 50.0, 'wall' => 3.0]],
    '150x100 RHS 6000 keeps its length out' => ['150x100 RHS 6000', ['height' => 150.0, 'width' => null, 'wall' => null]],
    '100 SQ x 6' => ['100 SQ x 6', ['height' => 100.0, 'width' => 100.0, 'wall' => 6.0]],
    'Square tube 100x100x6' => ['Square tube 100x100x6', ['height' => 100.0, 'width' => 100.0, 'wall' => 6.0]],
    'Pipe 114.3x3.6' => ['Pipe 114.3x3.6', ['width' => 114.3, 'wall' => 3.6]],
    'CHS-114.3x3.6' => ['CHS-114.3x3.6', ['width' => 114.3, 'wall' => 3.6]],
    '100 NB Medium pipe' => ['100 NB Medium pipe', ['width' => 100.0]],
    '4" CHS is a 100 bore' => ['4" CHS', ['width' => 100.0]],
    '75EA6' => ['75EA6', ['height' => 75.0, 'width' => 75.0, 'wall' => 6.0]],
    '75x75x6 angle' => ['75x75x6 angle', ['height' => 75.0, 'width' => 75.0, 'wall' => 6.0]],
    '125x75UA8' => ['125x75UA8', ['height' => 125.0, 'width' => 75.0, 'wall' => 8.0]],
    'PLT10x200x300' => ['PLT10x200x300', ['height' => 10.0]],
    '200x300x10 PL' => ['200x300x10 PL', ['height' => 10.0]],
    'flat, width first and trailing' => ['50x6 FB', ['height' => 6.0, 'width' => 50.0]],
    'flat, with a length' => ['50x6x6000 FB', ['height' => 6.0, 'width' => 50.0]],
    'flat, hyphenated' => ['FB-50x6', ['height' => 6.0, 'width' => 50.0]],
    'flat, the bar word spelled out' => ['100x10 flatbar', ['height' => 10.0, 'width' => 100.0]],
    'flat, the old FLAT form was read upside down' => ['50x6 FLAT', ['height' => 6.0, 'width' => 50.0]],
    '20 RB' => ['20 RB', ['width' => 20.0]],
    'RB-20' => ['RB-20', ['width' => 20.0]],
    'Solid bar 20' => ['Solid bar 20', ['width' => 20.0]],
]);

it('reads the size out of the less usual notations', function (string $descriptor, array $expected) {
    $spec = (new DataClassificationService)->readSpecFromText($descriptor);

    expect($spec)->not->toBeNull();

    foreach ($expected as $key => $value) {
        expect($spec[$key])->toBe($value, "$descriptor: $key");
    }
})->with('written sizes');
