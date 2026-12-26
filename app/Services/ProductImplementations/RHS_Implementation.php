<?php

namespace App\Services\ProductImplementations;

use App\Enums\GradeEnums;
use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SupplierGroupEnums;

class RHS_Implementation extends ProductBaseImplementation
{
    public function __construct() {}

    public function productEnum(): ProductEnums
    {
        return ProductEnums::RHS;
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
             * The hollow structural section SDS2 exports, and the older tube designation,
             * both of which cover square and rectangular tube in one token. The backreference
             * in SHS_Implementation claims the square case; the negative lookahead here
             * requires the two faces to differ, so only rectangular tube lands on RHS.
             */
            'productRegex' => [
                "\bRHS",    //75x50x2.5 RHS
                "(\d+)RHS", //75x50x2.5RHS
                "\s+RHS",   //75 x 50 x 2.5 RHS   75 x 50 x 2.5mm RHS
                "RHS(\d+)", //RHS75*50*2.5
                "RHS\b",    //RHS 75*50*2.5
                "\bHSS\s?(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]",  //HSS6X4X1/4
                "\bTS\s?(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]",   //TS8X4X1/4
                "rectangular+\s+hollow+\s+section",
                //Tube, by the same rule as HSS above: the faces must differ, or it is square
                "\brect(angular)?\.?\s+(hollow\s+)?(tube|tubing)\b",                                                    //Rect tube 100x50x3
                "(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\1\s*[x*])\d+(?:\.\d+)?\s*[x*]\s*\d+(?:\.\d+)?\s*(mm)?\s*(tube|tubing)\b",   //100x50x3 tube
                "\b(tube|tubing)\s+(\d+(?:\.\d+)?)\s*[x*]\s*(?!\\2\s*[x*])\d+(?:\.\d+)?\s*[x*]\s*\d",                   //Tube 100x50x3
            ],
            'nominalLengthRegex' => [

            ],
            'nominalWidthRegex' => [
                //special formula
            ],
            'nominalHeightRegex' => [
                //special formula
            ],
            'wallRegex' => [
                //special formula
            ],
            'weightRegex' => [

            ],
            'measurementUnit' => MeasurementUnitEnums::MILLIMETERS,
            'defaultMaterial' => MaterialEnums::PLAIN_CARBON_STEEL,
            //"defaultGrade" => GradeEnums::GR350,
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
        //Name the coating, painted included: left unmarked, the default read as 'no information' beside a
        //galvanised (DuraGal) item of the same size in the clarification list.
        $coating = trim((string) $actualSurface);
        $coating = $coating === '' ? '' : ' '.$coating;

        return $nominal_height.'x'.$nominal_width.'x'.$wall.' RHS'.$coating;
    }

    public function generalProductDefinition(): array
    {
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
