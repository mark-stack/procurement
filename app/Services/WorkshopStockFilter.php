<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Product;
use App\Models\WorkshopStock;

/**
 * Takes the lengths a business holds itself off the list of steel to buy.
 *
 * Applied to the order list only - never to the nest. The nest's totals feed the cost, the yield and
 * the batching saving, and all three are about how much steel the work takes, not where it comes from.
 */
class WorkshopStockFilter
{
    /** @var array<string, true> */
    private array $held = [];

    public function __construct(?Business $business)
    {
        if ($business === null) {
            return;
        }

        foreach (WorkshopStock::query()->where('business_id', $business->getKey())->get() as $row) {
            $this->held[$this->key($row->section, (int) $row->length_mm)] = true;
        }
    }

    public function holds(string $section, int $lengthMm): bool
    {
        return isset($this->held[$this->key($section, $lengthMm)]);
    }

    /**
     * Splits a piece's order list into what is still to be bought and what the workshop covers.
     *
     * @param  array<int, array{count: int, result: int|float}>  $orderList
     * @return array{buy: array<int, array<string, mixed>>, workshop: array<int, array<string, mixed>>}
     */
    public function split(string $section, array $orderList): array
    {
        $buy = [];
        $workshop = [];

        foreach ($orderList as $line) {
            if ($this->holds($section, (int) round((float) ($line['result'] ?? 0)))) {
                $workshop[] = $line;
            } else {
                $buy[] = $line;
            }
        }

        return ['buy' => $buy, 'workshop' => $workshop];
    }

    /**
     * Every section and length this business could say it holds: the metre-bought catalogue, by the
     * label the nest will print for it. The lengths are the ones merchants sell, which is the only
     * kind of length an order line ever carries.
     *
     * @return array<string, array<int, int>> section label => lengths in mm, ascending
     */
    public static function options(Business $business): array
    {
        $productService = new ProductService;
        $options = [];

        $products = Product::query()
            ->availableForBusiness($business)
            ->where('nesting_algo', 'METERAGE')
            ->whereNotNull('nominal_length')
            ->get();

        foreach ($products as $product) {
            //The same fields the nest keys a section on - everything but the length
            $definition = $productService->generalProductDefinition($product->product_category);
            $spec = [];
            foreach ($definition['mandatory'] as $field) {
                $spec[$field] = $product->{$field};
            }

            $label = WorkshopStock::normalise($productService->getDerivedProductLabel($spec));
            $options[$label][(int) $product->nominal_length] = (int) $product->nominal_length;
        }

        ksort($options, SORT_NATURAL);

        return array_map(function (array $lengths): array {
            sort($lengths);

            return array_values($lengths);
        }, $options);
    }

    private function key(string $section, int $lengthMm): string
    {
        return WorkshopStock::normalise($section).'|'.$lengthMm;
    }
}
