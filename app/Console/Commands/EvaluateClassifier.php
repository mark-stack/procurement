<?php

namespace App\Console\Commands;

use App\Services\DataClassificationService;
use BackedEnum;
use Illuminate\Console\Command;

/**
 * Prints how well the classifier reads the golden descriptors: the measurement a change to it is
 * judged against. Add a descriptor to tests/Fixtures/golden_descriptors.php whenever a real sheet
 * contains one it got wrong.
 */
class EvaluateClassifier extends Command
{
    protected $signature = 'importer:eval';

    protected $description = 'Report the classifier\'s hit rate on the golden descriptor set';

    public function handle(DataClassificationService $classifier): int
    {
        $golden = require base_path('tests/Fixtures/golden_descriptors.php');

        $read = function (string $descriptor) use ($classifier): ?string {
            $category = $classifier->findProductConfigFromText($descriptor)['productCategory'] ?? null;

            return $category instanceof BackedEnum ? $category->value : $category;
        };

        $hits = 0;
        $rows = [];

        foreach ([...$golden['expected'], ...$golden['gaps']] as $descriptor => $wanted) {
            $got = $read((string) $descriptor);
            $hit = $got === $wanted;
            $hits += $hit ? 1 : 0;

            if (! $hit) {
                $rows[] = [$descriptor, $wanted ?? 'nothing', $got ?? 'nothing'];
            }
        }

        $total = count($golden['expected']) + count($golden['gaps']);

        $this->info(sprintf('%d of %d descriptors read as a buyer would (%.0f%%)', $hits, $total, 100 * $hits / $total));

        if ($rows !== []) {
            $this->table(['Descriptor', 'Wanted', 'Got'], $rows);
        }

        return self::SUCCESS;
    }
}
