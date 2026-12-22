<?php

/*
 * Descriptors as detailers write them, against the category a steel buyer would say they are.
 *
 * "expected" is what the classifier must keep getting right: a change that loses one of these has
 * made the importer worse at something it was doing. "gaps" is what it does not yet get right, as
 * descriptor => the category it should be. The gaps are asserted too, the other way round - see
 * GoldenDescriptorsTest - so fixing one fails the test until the line moves to "expected", which
 * is how the list stays an account of what is true rather than of what was true once.
 *
 * Lines that are not materials map to null in "expected": a heading read as steel is as much a
 * regression as a section read as a heading.
 */
return [
    'expected' => [
        '310UB40' => 'UB', '310 UB 40.4' => 'UB', 'UB 310x165x40' => 'UB', '310x165 UB 40' => 'UB',
        '610UB125' => 'UB', 'WB 610UB125' => 'UB', '150 UB 14' => 'UB', 'UB150x14' => 'UB',
        '250UC89' => 'UC', '254x254x89 UC' => 'UC',
        '200 PFC' => 'PFC', '200x75 PFC' => 'PFC', '250PFC' => 'PFC',
        '100x50x3 RHS' => 'RHS', 'RHS 100x50x3.0' => 'RHS',
        '100x100x6 SHS' => 'SHS', 'SHS100x100x6' => 'SHS', '200x200x10 SHS' => 'SHS',
        '114.3x3.6 CHS' => 'CHS', 'CHS 168.3x4.8' => 'CHS',
        'Angle 75x75x6' => 'EA', 'Angle 100x75x8' => 'UA', 'Channel 380x100' => 'PFC', 'Channel 75x40x2.5' => null,
        '10 THK PL' => 'PLATE', '10mm THK PLATE' => 'PLATE', 'RB20' => 'ROUND', 'RB 16' => 'ROUND', 'RB1' => null,
        '90x90x6 EA' => 'EA', 'EA 90x90x6' => 'EA', '125x75x8 UA' => 'UA',
        'PL 20x1220' => 'PLATE', '20mm PLATE' => 'PLATE', '20PL' => 'PLATE',
        'M16 x 80 Hex Bolt' => 'HEX_BOLT', 'M20 nut' => 'NUT',
        'Flat bar 50x6' => 'FLAT', 'FB 50x6' => 'FLAT', '50x6 FLAT' => 'FLAT',
        'Round bar 20' => 'ROUND',
        //Not steel
        'Total' => null, 'Subtotal 12' => null, 'Assembly A1' => null, 'Page 1 of 3' => null, 'Notes:' => null,
    ],

    'gaps' => [
        //Left as a gap on purpose: TFB is a taper flange beam to many AU merchants, a flat bar to others, and a guess is steel of the wrong kind
        'TFB 150x10' => 'FLAT',
        //Read as a hex bolt, the long-standing default for a fastener with no category of its own
        'M12 washer' => 'WASHER',
    ],
];
