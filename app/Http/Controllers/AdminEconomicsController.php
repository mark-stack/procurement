<?php

namespace App\Http\Controllers;

use App\Models\Business;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminEconomicsController extends Controller
{
    /**
     * Every economic factor the nest weighs, as two plain lists.
     *
     * The companion to the nesting algorithm page. That one explains the curve and lets the dials be
     * turned; this one is the checklist - what counts for or against a plan, and what counts for or
     * against keeping a remnant - with the setting each factor is priced by, read live from the business
     * being viewed. The wording lives here and the figures do not: a factor names its settings by key and
     * the value, label and unit come from AdminNestingAlgorithmController::settings(), so a retuned
     * coefficient moves here with it.
     *
     * Two lists because they are two different decisions made with the same money. The first scores a
     * whole nest, which is what the search minimises. The second is the narrower question inside it:
     * is this one leftover worth putting on the rack at all?
     *
     * 'sign' is 'cost' or 'credit' - what the factor does to a plan or a remnant, not whether it costs
     * money out of pocket. Nothing here is computed, so adding a factor to the cost model means adding a
     * line here by hand; the test only guards that every setting named below exists.
     */
    public function __invoke(Request $request, AdminNestingAlgorithmController $algorithm, ?Business $business = null): Response
    {
        if (! $business instanceof Business) {
            $ownBusiness = $request->user()?->business;

            $business = $ownBusiness instanceof Business ? $ownBusiness : new Business();
        }

        $settings = collect($algorithm->settings($business))->keyBy('key');

        $resolve = function (array $factors) use ($settings): array {
            return array_map(function (array $factor) use ($settings) {
                $factor['settings'] = array_values(array_filter(array_map(
                    fn (string $key) => $settings->has($key) ? [
                        'key' => $key,
                        'label' => $settings[$key]['label'],
                        'value' => $settings[$key]['value'],
                        'unit' => $settings[$key]['unit'],
                    ] : null,
                    $factor['settings'],
                )));

                return $factor;
            }, $factors);
        };

        return Inertia::render('AdminEconomics', [
            'business' => [
                'id' => $business->id,
                'name' => $business->name,
                'isUnsaved' => ! $business->exists,
            ],
            //What a minute costs, so a duration can be shown beside the money it turns into
            'labourRate' => (float) ($settings['labour_rate_per_hour']['value'] ?? 0),
            'sections' => [
                [
                    'key' => 'nesting',
                    'title' => 'Nesting economics',
                    'intro' => 'What the nest adds up for every candidate plan. The lowest total wins. Every labour figure is minutes, turned into dollars at the labour rate.',
                    'factors' => $resolve($this->nestingFactors()),
                ],
                [
                    'key' => 'remnants',
                    'title' => 'Remnant storage economics',
                    'intro' => 'What decides whether a leftover goes on the rack or in the bin, and what a piece costs while it sits there.',
                    'factors' => $resolve($this->remnantFactors()),
                ],
            ],
        ]);
    }

    /**
     * @return array<int, array{sign: string, title: string, body: string, settings: array<int, string>}>
     */
    private function nestingFactors(): array
    {
        return [
            [
                'sign' => 'cost',
                'title' => 'Steel cost',
                'body' => 'Each bar bought, as kilograms through the section\'s mass per metre, then dollars at the steel price plus freight by weight. The only line the business pays money out on. Scaled by the purchase weight.',
                'settings' => ['material_cost_per_tonne', 'delivery_cost_per_tonne', 'purchase_cost_weight', 'default_kg_per_m'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Order administration',
                'body' => 'The paperwork for an order: getting a price, placing it and checking the invoice against what turned up. Charged once to a nest that buys anything, however little, so buying 300mm of steel to save a walk to the rack is never free.',
                'settings' => ['order_admin_minutes'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Delivery fee',
                'body' => 'The flat charge for the truck turning up with whatever is on it, whatever its weight. Charged once to a nest that buys anything, on top of freight by weight, which is part of the steel price above.',
                'settings' => ['delivery_cost_per_order'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Steel destroyed',
                'body' => 'Any leftover that goes in the bin, wherever it came from. A millimetre in the skip costs the same whether it came off a new bar or a stub that sat on the rack for two years.',
                'settings' => ['material_cost_per_tonne', 'delivery_cost_per_tonne'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Scrap recovered',
                'body' => 'The merchant weighs the binned steel in, so a share of its price comes back. Binning costs about seven eighths of the steel at the default, not all of it.',
                'settings' => ['scrap_recovery_rate'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Saw kerf',
                'body' => 'Steel turned to swarf by the blade on every cut. Costed as material with no scrap credit, because nobody buys back swarf mixed with coolant.',
                'settings' => ['kerf_mm'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Offcut value given up',
                'body' => 'Drawing a length off the rack spends what it was worth. Cutting 500mm off a 2,000mm stub gives up very little; the same 500mm off a 9,000mm length gives up a great deal.',
                'settings' => ['offcut_retention_cap', 'scrap_threshold_mm'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Offcut value banked',
                'body' => 'What a new leftover is worth on the rack, credited to the plan, but only when it is long enough to be racked at all. Leaving a long, useful length behind can beat binning it.',
                'settings' => ['offcut_retention_cap', 'scrap_threshold_mm'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Racking a new leftover',
                'body' => 'Marking it, recording it and shifting it out of the way on every future job. Charged when a leftover goes on the rack; a leftover that is binned never incurs it.',
                'settings' => ['offcut_rack_base_minutes', 'move_minutes_per_tonne', 'offcut_rack_comfortable_count'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Retiring a stub for good',
                'body' => 'Using a piece up outright retires its mark, so the rack labour it would have cost on every future job is credited back.',
                'settings' => ['offcut_rack_base_minutes', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Fetching an offcut',
                'body' => 'Finding it in the rack, reading its mark and getting it to the saw. Grows with the weight of the piece and with how crowded the rack is.',
                'settings' => ['offcut_draw_base_minutes', 'move_minutes_per_tonne', 'offcut_rack_comfortable_count'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Receiving a bought bar',
                'body' => 'Off the truck, checked against the docket and onto the rack. Per bar, which is also what stops a nest reaching for a second short bar instead of one longer one.',
                'settings' => ['receive_base_minutes', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Handling a bought bar',
                'body' => 'A separate job from receiving: off the lift and over to the saw. A 6m angle is carried; a 12m 500UB is a crane, slings and a second person.',
                'settings' => ['bar_handling_base_minutes', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Every saw cut',
                'body' => 'A base time plus time that scales with mass per metre, which stands in for how much section the blade has to get through. A cut is a cut whatever the length of the piece.',
                'settings' => ['cut_base_minutes', 'cut_minutes_per_kg_per_m'],
            ],
            [
                'sign' => 'cost',
                'title' => 'A cut nobody can make',
                'body' => 'A plan that leaves a required cut unmade is charged so heavily that no saving elsewhere can beat one that makes every cut.',
                'settings' => [],
            ],
            [
                'sign' => 'cost',
                'title' => 'Which merchant the section comes from',
                'body' => 'Steel price, freight, scrap recovery and fallback mass can each be set per merchant, and a section is costed on its own merchant\'s figures. Timber is not priced as steel.',
                'settings' => [],
            ],
            [
                'sign' => 'cost',
                'title' => 'The labour rate behind every minute',
                'body' => 'Every handling and cutting figure above is a duration. This turns each into dollars so it can be weighed against steel.',
                'settings' => ['labour_rate_per_hour'],
            ],
        ];
    }

    /**
     * @return array<int, array{sign: string, title: string, body: string, settings: array<int, string>}>
     */
    private function remnantFactors(): array
    {
        return [
            [
                'sign' => 'credit',
                'title' => 'What a remnant retains',
                'body' => 'A share of its steel value that rises with length: nothing under the scrap threshold, steeply just above it, flattening at the cap for a full stock length. A remnant is deferred value that has to be found, verified and trusted again, not steel in a bar.',
                'settings' => ['offcut_retention_cap', 'scrap_threshold_mm'],
            ],
            [
                'sign' => 'credit',
                'title' => 'The steel it is made of',
                'body' => 'Retained value is priced at the landed steel price, so a heavy section\'s remnant is worth far more per metre than a light one\'s. Freight raises it without raising the cost of keeping it.',
                'settings' => ['material_cost_per_tonne', 'delivery_cost_per_tonne', 'default_kg_per_m'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Marking and recording it',
                'body' => 'A flat time for every piece that goes on the rack, whatever it weighs: a mark, a record and a place on the shelf.',
                'settings' => ['offcut_rack_base_minutes'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Moving it',
                'body' => 'Shifting it out of the way and back, on every future job, scales with its weight. Negligible for a stub of angle, a crane lift for beam.',
                'settings' => ['move_minutes_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'A crowded rack',
                'body' => 'Every piece is harder to deal with the more there are: one more among 500 costs every future search. The labour of keeping and fetching is multiplied by this, which is 1.0 on an empty rack and 2.0 at the comfortable count.',
                'settings' => ['offcut_rack_comfortable_count'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Time on the rack',
                'body' => 'A remnant loses half its value for each half-life it sits there, in whole 30-day blocks. A stub that has been marked, shifted and looked past for a year is not going to be used now.',
                'settings' => ['offcut_age_half_life_days'],
            ],
            [
                'sign' => 'credit',
                'title' => 'What the bin pays instead',
                'body' => 'The alternative to racking: the merchant buys back a share of the binned steel. This is why binning a bad remnant is a cheap way out, and why a remnant must beat it to be kept.',
                'settings' => ['scrap_recovery_rate'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Where it pays for its keep',
                'body' => 'The shortest length of a section at which retained value overtakes the labour of keeping it: past two metres for light angle, barely past the threshold for heavy beam. A nest bins any new leftover shorter than this.',
                'settings' => ['labour_rate_per_hour'],
            ],
            [
                'sign' => 'cost',
                'title' => 'The business minimum',
                'body' => 'Nothing shorter than the scrap threshold is ever racked, whatever the economics say. It can only raise the line a section is judged against, never lower it.',
                'settings' => ['scrap_threshold_mm'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Freight lowers the line',
                'body' => 'Paying to have steel delivered makes every remnant of it worth more against an unchanged handling cost, so fewer pieces fall below the line.',
                'settings' => ['delivery_cost_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'The nest must never buy steel to bank it',
                'body' => 'The cap and the purchase weight are held apart on purpose: if a remnant\'s marginal value reached the cost of buying, the nest would order a long bar just to rack the end of it.',
                'settings' => ['offcut_retention_cap', 'purchase_cost_weight'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Retiring a stub',
                'body' => 'Consuming a stub outright retires its mark, and the rack labour it would have cost on every future job is credited back. It is also why a leftover off a rack piece only costs the change in rack labour.',
                'settings' => ['offcut_rack_base_minutes'],
            ],
            [
                'sign' => 'cost',
                'title' => 'The shelf life',
                'body' => 'A remnant that has sat for the shelf life and is also under its section\'s line is offered for scrapping. Nothing is removed automatically; a person decides, and the flag can be reversed.',
                'settings' => [],
            ],
        ];
    }
}
