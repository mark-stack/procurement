<?php

namespace App\Http\Controllers;

use App\Models\Product;
use App\Services\CatalogueProposer;
use Illuminate\Support\Facades\Cache;
use App\Services\ProductUsage;
use App\Services\StandardSectionCheck;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every catalogue row a customer's upload added that nobody has read yet, one line per size.
 *
 * The rows are live while they wait: the upload that asked for them has already imported against
 * them, and so may every other business since. That is why this is a list to work through rather
 * than a gate, and why it is ordered oldest first - the longer a row sits, the more of what was
 * nested and costed used a mass nobody has looked at. Nothing here changes what the importer does;
 * see AdminCatalogueProposalController for what a decision writes.
 *
 * A size is several rows (one per stock length) that were added together and will be judged
 * together, so they are shown as one line and acted on as one.
 */
class AdminCatalogueReviewQueueController extends Controller
{
    /** Hours a row may sit unread before the screen says so, as on the template queue */
    public const OVERDUE_AFTER_HOURS = 24;

    /** Rows loaded at once; the oldest come first, so what is cut off is the newest and the page says so */
    public const ROW_LIMIT = 500;

    public function __invoke(): Response
    {
        $waiting = Product::query()->platformCreated()->awaitingReview()->count();

        $products = Product::query()
            ->platformCreated()
            ->awaitingReview()
            ->oldest('proposed_at')
            ->oldest('id')
            ->limit(self::ROW_LIMIT)
            ->get();

        //What already depends on these rows: retiring one does not undo any of it
        $usage = (new ProductUsage)->forMany($products);
        $check = new StandardSectionCheck;

        $sizes = $products
            ->groupBy(fn (Product $product) => implode('|', [
                $product->proposed_from_project_id,
                $product->product_category,
                $product->material,
                $product->grade,
                $product->surface,
                $product->nominal_width,
                $product->precise_width,
                $product->nominal_height,
                $product->wall,
            ]))
            ->map(function ($rows) use ($usage, $check) {
                /** @var Product $first */
                $first = $rows->first();
                $reference = $check->referenceMass($first);
                $tolerance = StandardSectionCheck::REVIEW_TOLERANCE[$first->product_category] ?? null;
                $deviation = $reference && $first->kg_per_m !== null ? ((float) $first->kg_per_m - $reference) / $reference : null;

                return [
                    'ids' => $rows->pluck('id')->all(),
                    //The length is the only thing that differs inside a size
                    'description' => trim((string) preg_replace('/\s+\d+(\.\d+)?m\b/', '', (string) $first->description)),
                    'lengths' => $rows->pluck('nominal_length')->map(fn ($length) => (int) $length)->sort()->values()->all(),
                    'category' => $first->product_category,
                    'material' => $first->material,
                    'grade' => $first->grade,
                    'surface' => $first->surface,
                    'kg_per_m' => $first->kg_per_m,
                    'provenance' => $first->baseline_supplier,
                    //The section's own cross-section, to hold the stored mass against (approximate for an angle)
                    'reference_kg_per_m' => $reference,
                    'deviation' => $deviation === null ? null : round($deviation * 100, 1),
                    'mass_suspect' => $deviation !== null && $tolerance !== null && abs($deviation) > $tolerance,
                    //Recorded work already using these rows, summed over every count the usage report holds
                    'used_by' => $rows->sum(fn (Product $row) => array_sum(array_map('intval', $usage[$row->id]['counts'] ?? []))),
                    'masses' => $rows->mapWithKeys(fn (Product $row) => [$row->id => $row->kg_per_m])->all(),
                    //Retired by hand on the materials screen while still unread: nothing left to approve
                    'retired' => (bool) $first->deprecated,
                    'project_id' => $first->proposed_from_project_id,
                    'proposed_at' => $first->proposed_at?->toIso8601String(),
                    'overdue' => $first->proposed_at?->lte(now()->subHours(self::OVERDUE_AFTER_HOURS)) ?? false,
                ];
            })
            ->values()
            ->all();

        return Inertia::render('AdminCatalogueReviewQueue', [
            'overdueAfterHours' => self::OVERDUE_AFTER_HOURS,
            'sizes' => $sizes,
            //Rows past the limit, not shown until the ones above are decided
            'notShown' => max(0, $waiting - $products->count()),
            //Sizes the proposer was asked for and declined, so a refusal is not visible only in a log
            'refused' => Cache::get(CatalogueProposer::REFUSALS_KEY, []),
        ]);
    }
}
