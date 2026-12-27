<?php

namespace App\Services\ProductImplementations;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SupplierGroupEnums;

class CHS_Implementation extends ProductBaseImplementation
{
    public function __construct() {}

    public function productEnum(): ProductEnums
    {
        return ProductEnums::CHS;
    }

    public function config(): array
    {
        return [
            'productCategory' => $this->productEnum()->value,
            'isFastener' => false,
            'negativeKeywords' => [
                //
            ],
            'productRegex' => [
                "(\d+(\.\d+)?)CHS",         //38CHS or 37.6CHS
                "CHS+\d+(\.\d+)?",          //CHS38 or CSH37.6
                "(\d+(\.\d+)?)+\s+CHS",     //38 CHS or 37.6 CHS
                "CHS+\s+(\d+(\.\d+)?)",     //CHS 38 or CHS 37.6
                "(\d+(\.\d+)?)nb",          //38nb  or 37.6nb
                "(\d+(\.\d+)?)n.b",         //38n.b or 37.6n.b
                "(\d+(\.\d+)?)+\s+n.b",     //38 n.b or 37.6 n.b
                /*
                 * The round hollow section and the pipe SDS2 exports. A round HSS carries an
                 * outside diameter and a wall, both in inches, which DataClassificationService
                 * converts. A pipe carries a nominal pipe size and a schedule letter - the
                 * size converts to the nb this catalogue is indexed on, but the SCHEDULE is
                 * not read, so a pipe resolves a diameter and no wall.
                 */
                "\bHSS\s?\d+(\.\d+)?\s?[x*]\s?\d+(\.\d+)?(?!\s?[x*])",    //HSS6.625X0.280 - two numbers, not three
                "\bPIPE\s?\d+(\.\d+)?\s?(STD|XS|XXS|SCH)",  //PIPE6STD
                /*
                 * The words a buyer uses for the same section. "tube" and "pipe" are only read against
                 * a diameter-and-wall pair - two numbers, never three, because three is a square or
                 * rectangular tube and those categories claim it.
                 */
                "(\d+(\.\d+)?)\s*nb\b",                                 //100 NB Medium pipe
                "circular+\s+hollow+\s+section",                        //114.3x3.6 Circular Hollow Section
                "\bround\s+(tube|tubing|pipe)\b",                       //Round tube 88.9x3.2
                "\bCHS-\d",                                             //CHS-114.3x3.6
                "\b(pipe|tube|tubing)\s+\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?(?![\d.]|\s*[x*]\s*\d)",   //Pipe 114.3x3.6
                "(?<![\d.x*])(?<![x*]\s)(?<![x*]\s\s)\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?\s*(mm)?\s*(pipe|tube|tubing)\b",   //114.3x3.6 pipe
                //An American nominal pipe size, written in inches: 4" CHS, 4in schedule 40 pipe
                '\d+(\.\d+)?(\s*[-\s]\s*\d+\s*\/\s*\d+)?\s*("|in\b|inch\b)\s*(sch(edule)?\s*\d+\s*)?(CHS|pipe)\b',
            ],
            'nominalLengthRegex' => [

            ],
            'nominalWidthRegex' => [
                "(\d+(\.\d+)?)CHS",         //38CHS or 37.6CHS
                "CHS+\d+(\.\d+)?",          //CHS38 or CSH37.6
                "(\d+(\.\d+)?)+\s+CHS",     //38 CHS or 37.6 CHS
                "CHS+\s+(\d+(\.\d+)?)",     //CHS 38 or CHS 37.6
                "(\d+(\.\d+)?)nb",          //38nb  or 37.6nb
                "(\d+(\.\d+)?)n.b",         //38n.b or 37.6n.b
                "(\d+(\.\d+)?)+\s+n.b",     //38 n.b or 37.6 n.b
                /*
                 * The trailing form carrying a diameter AND a wall. "(\d+)+\s+CHS" above
                 * reads whatever number sits against the token, which in "219.1x8.2 CHS" is
                 * the WALL - an 8.2mm pipe. Last pattern wins, so this settles it.
                 */
                "(?<num>\d+(\.\d+)?)\s*[x*]\s*\d+(\.\d+)?\s*(mm)?\s*CHS\b",   //219.1x8.2 CHS
                "(?<num>\d+(\.\d+)?)\s*nb\b",               //100 NB
                //The same diameter-and-wall pair under the other names, and leading the token
                "(?<![\d.x*])(?<![x*]\s)(?<![x*]\s\s)(?<num>\d+(\.\d+)?)\s*[x*]\s*\d+(\.\d+)?\s*(mm)?\s*(pipe|tube|tubing|circular\s+hollow\s+section)\b",   //114.3x3.6 pipe
                "\b(CHS|pipe|tube|tubing)[-\s]+(?<num>\d+(\.\d+)?)\s*[x*]\s*\d",                                    //CHS-114.3x3.6, Pipe 114.3x3.6
            ],
            'nominalHeightRegex' => [

            ],
            'wallRegex' => [
                "\*(\d+(\.\d+)?)",  //*6.0     CHS193.7*6.0
                "(\d+(\.\d+)?)THK", //6.0THK   CHS193 x 6.0THK
                "x(\d+(\.\d+)?)",  //x6.4     CHS 200nb (Ø219.1x6.4) 12m
            ],
            'weightRegex' => [

            ],
            'measurementUnit' => MeasurementUnitEnums::MILLIMETERS,
            'defaultMaterial' => MaterialEnums::PLAIN_CARBON_STEEL,
            //"defaultGrade" => GradeEnums::NONE, //todo
            'supplierGroup' => SupplierGroupEnums::STEEL_MERCHANT, //todo
            "algorithm" => NestingEnums::METERAGE,
        ];
    }

    public function getNominalSizeData(): array
    {
        return [
            'length' => false,
            'width' => true,
            'height' => false,
            'length_placeholder' => '',
            'width_placeholder' => 'Diameter (nominal)',
            'height_placeholder' => '',
        ];
    }

    public function formatLabel(
        string $productCategory,
        ?float $nominal_length,
        ?float $precise_length,
        ?float $nominal_width,
        ?float $precise_width,
        ?float $nominal_height,
        ?float $precise_height,
        ?string $actualGrade,
        ?string $actualSurface,
        ?float $wall,
        ?float $kg_per_m,
        ?string $material,
    ): string {
        /*
         * 20nb (Ø33.7x3.2)
         */

        $nominalDiameter = $nominal_width;
        $actualDiameter = $precise_width;
        $blackSurface = ['NONE', '', ' '];
        $surface = in_array($actualSurface, $blackSurface) ? ' BLACK' : $actualSurface;

        return 'CHS '.$nominalDiameter.'nb (Ø'.$actualDiameter.'x'.$wall.') '.$actualGrade.$surface;
    }

    public function generalProductDefinition(): array
    {
        //        'product_category',
        //        'material',
        //        'grade',
        //        'surface',
        //        'nominal_units',
        //        "nominal_length",
        //        "precise_length",
        //        "nominal_width",
        //        "precise_width",
        //        'nominal_height',
        //        "precise_height",
        //        "wall",
        //        "kg_per_m"

        return [
            'mandatory' => [
                'product_category',
                'material',
                'grade',
                'surface',
                'nominal_units',
                'nominal_width',
                'precise_width',
                'wall',
            ],
            'exclude' => [
                'nominal_height',
                'precise_length',
                'precise_height',
                'kg_per_m',
            ],
            'purchasableVariations' => [
                'nominal_length',
            ],
        ];
    }
}
