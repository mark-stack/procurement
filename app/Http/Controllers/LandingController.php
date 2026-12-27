<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\NestingCostModel;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class LandingController extends Controller
{
    /*
     * The landing page used to run a nest to draw itself.
     *
     * It looked up the SAMPLE business and called NestingFormatter::nestingViewData() on every hit, so
     * that the "Example nesting 200PFC across 2 projects" section could show the real algorithm
     * working. That section has gone; the same example is NestingExampleController's whole job, at
     * /try-nesting, where it is drawn for somebody who asked to see it rather than for everybody who
     * found the front page. A thousand-combination search is not page furniture.
     */
    public function __invoke(Request $request): Response
    {
        return Inertia::render('Welcome', [
            /*
             * The trial length the app will actually grant, rather than a figure typed into the
             * page. These have to agree: the button here is a promise, and App\Models\Business is
             * what keeps it.
             */
            "trialDays" => (int) config('billing.trial_days'),
            'keepVsBuy' => $this->keepVsBuy(),
        ]);
    }

    /**
     * The curve the economics section draws: what a remnant is worth against what it costs to keep,
     * on an empty rack and on a crowded one.
     *
     * Taken off the cost model on the platform's default figures rather than typed into the page, so
     * the picture cannot disagree with the nest. A 20 kg/m section stands in for ordinary structural
     * steel; the shape is the same for any section and only the dollar scale moves.
     *
     * @return array<string, mixed>
     */
    private function keepVsBuy(): array
    {
        $business = new Business();
        $reference = 12000;
        $crowded = 500;

        $empty = new NestingCostModel($business, 20.0, $reference);
        $full = new NestingCostModel($business, 20.0, $reference, null, $crowded);

        $points = [];
        for ($length = 1000; $length <= $reference; $length += 250) {
            $points[] = [
                'length' => $length,
                'worth' => round($empty->mmToCost($empty->inventoryValueMm($length)), 2),
                'keep' => round($empty->minutesToCost($empty->offcutRackMinutes($length)), 2),
                'keepCrowded' => round($full->minutesToCost($full->offcutRackMinutes($length)), 2),
            ];
        }

        return [
            'points' => $points,
            'breakEven' => $empty->worthRackingFromMm(),
            'breakEvenCrowded' => $full->worthRackingFromMm(),
            'crowded' => $crowded,
            'comfortable' => (int) $business->offcut_rack_comfortable_count,
        ];
    }
}
