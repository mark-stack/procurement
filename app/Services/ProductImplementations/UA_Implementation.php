<?php

namespace App\Services\ProductImplementations;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SupplierGroupEnums;

class UA_Implementation extends ProductBaseImplementation
{
    public function __construct() {}

    public function productEnum(): ProductEnums
    {
        return ProductEnums::UA;
    }

    public function config(): array
    {
        return [
            'productCategory' => $this->productEnum()->value,
            'isFastener' => false,
            'negativeKeywords' => [
                //
            ],
            /*
             * As in EA_Implementation: the token needs a word boundary and the form needs a
             * dimension group, so that a token buried in a longer word and a bare quantity
             * are both left alone.
             */
            'productRegex' => [
                "\bUA\s?\d+(\.\d+)?\s*[x*]\s*\d+",                                          //UA150*100*10
                "\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?\s*(mm)?\s*UA\b",     //150x100x10 UA
                "\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?\s*(mm)?\s*UA\b",                          //150 x 100mm UA
                "unequal+\s+angle",
                "\bangle\s+(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]\s*\d",   //"Angle 100x75x8"
                /*
                 * The AISC and Advance Steel angle, which write equal and unequal legs the
                 * same way. The negative lookahead claims only the unequal case - the second
                 * leg must NOT repeat the first - leaving the equal case to the backreference
                 * in EA_Implementation.
                 */
                "\bL\s?(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]",    //L150X100X10, L6X4X1/2
                "\bA\s?(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]",    //A150x100x10
                //The word or the letter written AFTER the legs, unequal ones only: "125x75x8 angle", "125x75x8 L"
                "(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]\s*\d+(?:\.\d+)?\s*(mm)?\s*(angle|L\b(?!\s*=))",
                //Legs either side of the token and the thickness after it: 125x75UA8
                "\d+(\.\d+)?\s*[x*]\s*\d+(\.\d+)?\s*UA\s?\d",
            ],
            'nominalLengthRegex' => [

            ],
            'nominalWidthRegex' => [
                //uses special rule
            ],
            'nominalHeightRegex' => [
                //uses special rule
            ],
            'wallRegex' => [
                //uses special rule
            ],
            'weightRegex' => [

            ],
            'measurementUnit' => MeasurementUnitEnums::MILLIMETERS,
            'defaultMaterial' => MaterialEnums::PLAIN_CARBON_STEEL,
            //"defaultGrade" => GradeEnums::GR300,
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
            'height_placeholder' => 'Height (mm)',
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
        return $nominal_height.'x'.$nominal_width.'x'.$wall.' UA';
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

        //todo
        return [
            'mandatory' => [
                'product_category',
                'material',
                'grade',
                'surface',
                'nominal_units',
                'nominal_width',
                'nominal_height',
                'wall',
            ],
            'exclude' => [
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
