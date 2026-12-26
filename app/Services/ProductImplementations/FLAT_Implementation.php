<?php

namespace App\Services\ProductImplementations;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SupplierGroupEnums;

class FLAT_Implementation extends ProductBaseImplementation
{
    public function __construct() {}

    public function productEnum(): ProductEnums
    {
        return ProductEnums::FLAT;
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
                "FL(\d+)",                      //"FL8*75"
                "(\d+)x(\d+)+\s+flatbar",       //"100x10 flatbar"
                "(\d+)x(\d+)mm+\s+flat+\sbar",  //"100x10mm flat bar"
                "(\d+)x(\d+)mm+\s+flatbar",     //"100x10mm flatbar"
                "(\d+)FL\b",                    //"10FL x 75mm"
                "(\d+)FLx",                     //"10FLx75"
                "(\d+)x(\d+)FL",                //"10x75FL"
                "(\d+)x(\d+)+\sFL",             //"10x75 FL"
                "(\d+)mm+\s+flatbar",           //"10mm flatbar x 75mm"
                "FLAT(\d+)x(\d+)",              //"FLAT10x75"
                "FLAT+\s(\d+)x(\d+)",           //"FLAT 10x75"
                /*
                 * The flat bar SDS2 and the UK merchants write, plus the long-hand AU form.
                 * Note the two conventions disagree on which number comes first: "FL8*75" is
                 * 8 thick by 75 wide, and "FB100x10" is 100 wide by 10 thick. The dimension
                 * patterns below name the number they want rather than relying on position.
                 */
                "\bFB\s?\d+(\.\d+)?\s*[x*]\s*\d+",              //"FB100x10"
                "\bBAR\s?\d+(\.\d+)?\s*[x*]\s*\d+",             //"BAR100X10"
                "\bFLT\s?\d+(\.\d+)?\s*[x*]\s*\d+",             //"FLT10x100"
                "\d+\s*[x*]\s*\d+\s*(mm)?\s*flat+\s*bar\b",     //"10 x 100 FLAT BAR"
                "\bFB-\d+(\.\d+)?\s*[x*]\s*\d+",                //"FB-50x6"
                /*
                 * The size first and the token after it: "50x6 FB", "50 x 6 FB", "50*6 FB", "50x6 BAR",
                 * "50x6 MS Flat", "50mm x 6mm flat bar". A third figure is a length and is allowed. Equal figures are a square bar, which has no category and stays unread.
                 * The lookbehinds stop it starting in the middle of a longer group. Which number is the
                 * width is settled by DataClassificationService::findFlatBarSize(), not by position.
                 */
                "(?<![\d.x*])(?<![x*]\s)(?<![x*]\s\s)(\d+(?:\.\d+)?)\s*(mm)?\s*[x*]\s*(?!\\1(?![\d.]))\d+(\.\d+)?\s*(mm)?(\s*[x*]\s*\d+(\.\d+)?\s*(mm)?)?\s*(MS\s+|mild\s+steel\s+)?(FB|FL|flat\s?bar|flat|bar)\b",
            ],
            'nominalLengthRegex' => [

            ],
            'nominalWidthRegex' => [
                "\*(\d+)",      //*75     "FL8*75"
                "x(\d+)",       //x75     "FL8x75"
                "x(\d+)mm",     //x75mm   "FL8x75mm"
                "x(\d+)+\smm",  //x75 mm  "FL8x75 mm"
                "x+\s(\d+)mm",  //x 75mm  "FL8 x 75mm"
                //Width-first conventions: the width is the number against the token
                "\bFB\s?(\d+(?:\.\d+)?)",   //100               "FB100x10"
                "\bBAR\s?(\d+(?:\.\d+)?)",  //100               "BAR100X10"
                //Thickness-first conventions: the width is the number after the separator
                "\bFLT\s?\d+(?:\.\d+)?\s*[x*]\s*(?<num>\d+(?:\.\d+)?)",         //100   "FLT10x100"
                "\d+\s*[x*]\s*(?<num>\d+(?:\.\d+)?)\s*(mm)?\s*flat+\s*bar\b",   //100   "10 x 100 FLAT BAR"
            ],
            'nominalHeightRegex' => [
                "FL(\d+)",              //FL8               "FL8*75"
                "(\d+)FL\b",            //10FL              "10FL x 75mm"
                "(\d+)mm+\s+flatbar",   //10mm flatbar      "10mm flatbar x 75mm"
                "(\d+)FLx",             //10FLx             "10FLx75"
                //Width-first conventions: the thickness is the number after the separator
                "\bFB\s?\d+(?:\.\d+)?\s*[x*]\s*(?<num>\d+(?:\.\d+)?)",      //10    "FB100x10"
                "\bBAR\s?\d+(?:\.\d+)?\s*[x*]\s*(?<num>\d+(?:\.\d+)?)",     //10    "BAR100X10"
                //Thickness-first conventions: the thickness leads
                "\bFLT\s?(\d+(?:\.\d+)?)",                                  //10    "FLT10x100"
                "(\d+)\s*[x*]\s*\d+\s*(mm)?\s*flat+\s*bar\b",               //10    "10 x 100 FLAT BAR"
            ],
            'wallRegex' => [

            ],
            'weightRegex' => [

            ],
            'measurementUnit' => MeasurementUnitEnums::MILLIMETERS,
            'defaultMaterial' => MaterialEnums::PLAIN_CARBON_STEEL,
            //"defaultGrade" => GradeEnums::NONE, //todo
            'supplierGroup' => SupplierGroupEnums::STEEL_MERCHANT,
            "algorithm" => NestingEnums::METERAGE,
        ];
    }

    public function getNominalSizeData(): array
    {
        return [
            'length' => false,
            'width' => true,
            'height' => true,
            'length_placeholder' => '',
            'width_placeholder' => 'Width (mm)',
            'height_placeholder' => 'Thickness (mm)',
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
        return $nominal_width.'x'.$nominal_height.'mm FLAT BAR';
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
                'nominal_height',
            ],
            'exclude' => [
                'wall',
                'kg_per_m',
                'precise_length',
                'precise_height',
                'precise_width',
            ],
            'purchasableVariations' => [
                'nominal_length',
            ],
        ];
    }
}
