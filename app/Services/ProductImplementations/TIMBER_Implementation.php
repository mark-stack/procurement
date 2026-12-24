<?php

namespace App\Services\ProductImplementations;

use App\Enums\MaterialEnums;
use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Enums\ProductEnums;
use App\Enums\SupplierGroupEnums;

/**
 * Timber is IDENTIFIED but not IN SCOPE. There are no catalogue rows for it (they went on
 * 2026-10-08), and its supplier group is outside every plan, so an import lists a "90x63 LVL" row
 * as outside the plan instead of as unrecognised. Nothing here is ever nested, priced or ordered.
 */
class TIMBER_Implementation extends ProductBaseImplementation
{
    public function __construct() {}

    public function productEnum(): ProductEnums
    {
        return ProductEnums::TIMBER;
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
                "\bLVL\b",              //LVL 90X63, 90X63 LVL 7 meters, LVL E13
                "\bLVL(\d+)",           //LVL90x63
                "\bTimber\b",           //Timber 90x45
                "\bGlulam\b",           //Glulam beam
                "\bLaminated\s+Veneer\b",
            ],
            'nominalLengthRegex' => [],
            'nominalWidthRegex' => [],
            'nominalHeightRegex' => [],
            'wallRegex' => [],
            'weightRegex' => [],
            'measurementUnit' => MeasurementUnitEnums::MILLIMETERS,
            'defaultMaterial' => MaterialEnums::MIXED,
            'supplierGroup' => SupplierGroupEnums::TIMBER_MERCHANT,
            'algorithm' => NestingEnums::METERAGE,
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
            'height_placeholder' => 'Depth (mm)',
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
        return $nominal_width.'x'.$nominal_height.' TIMBER';
    }

    public function generalProductDefinition(): array
    {
        return [
            'mandatory' => ['product_category', 'material', 'grade', 'surface', 'nominal_units', 'nominal_width', 'nominal_height'],
            'exclude' => ['wall', 'kg_per_m', 'precise_length', 'precise_height', 'precise_width'],
            'purchasableVariations' => ['nominal_length'],
        ];
    }
}
