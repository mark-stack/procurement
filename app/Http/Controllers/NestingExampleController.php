<?php

namespace App\Http\Controllers;

use App\Formatters\NestingFormatter;
use App\Models\Business;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class NestingExampleController extends Controller
{
    /**
     * How long the drawn example is kept. The sample business only changes when somebody re-seeds,
     * so a few minutes costs nothing and takes the nest off the public request path.
     */
    public const CACHE_KEY = 'try-nesting.sample';

    public const CACHE_SECONDS = 600;

    /**
     * Checks that are a measure of how good the example is rather than whether the arithmetic holds.
     *
     * "Using more old stock than scraping" depends on how much offcut inventory the sample happens to
     * own, so it can go red on a nest that is perfectly correct, and this page exists to show the
     * integrity checks passing. It is still shown on the nesting screen a customer works in.
     */
    private const HEURISTIC_CHECKS = ['scrap_ratio'];

    /**
     * Handle the incoming request.
     */
    public function __invoke(Request $request): Response
    {
        /*
         * A thousand-combination search is not something to run for every anonymous hit on a public
         * page, and the answer is the same every time. A missing sample business is cached too (as
         * null) so a database without one is not asked on every request either.
         */
        $sampleData = Cache::remember(self::CACHE_KEY, self::CACHE_SECONDS, fn () => $this->sampleData());

        return Inertia::render('TryNesting', [
            "sampleNestingData" => $sampleData
        ]);
    }

    /**
     * The example as plain arrays, so it can sit in any cache store: the resource collection is
     * resolved here rather than left as an object that serialises without its "data" wrapper.
     */
    private function sampleData(): ?array
    {
        $sampleBusiness = Business::query()
            ->where('name', "SAMPLE")
            ->where('domain', 'sample.com')
            ->first();

        /*
         * The sample business comes from DatabaseSeeder, so it is a row that can simply not be there
         * - a database seeded before it was added, or one where somebody renamed it. nestingViewData
         * takes a Business and not a null, and this is the marketing page the landing page sends a
         * signed-out visitor to, so it answers with nothing rather than a 500. TryNesting.vue draws
         * an empty state for null.
         */
        if (! $sampleBusiness) {
            return null;
        }

        $data = (new NestingFormatter())->nestingViewData('SUGGESTED', $sampleBusiness, null);

        $data['projectsReadyForBatching'] = ['data' => $data['projectsReadyForBatching']->resolve()];
        $data['checks'] = array_values(array_diff_key($data['checks'] ?? [], array_flip(self::HEURISTIC_CHECKS)));

        return $data;
    }
}
