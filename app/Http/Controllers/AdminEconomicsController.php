<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Services\NestingCostModel;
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
     * Three lists because there are two different remnant decisions made with the same money, on top of the
     * whole-nest score the search minimises: is this leftover worth putting on the rack at all (scrap or
     * store), and where should the next cut come from (use).
     *
     * 'sign' is 'cost', 'credit' or 'none' (a rule or context, not a term in the sum) - what the factor does to a plan or a remnant, not whether it costs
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
            'scale' => $this->scale($business, (int) ($settings['offcut_rack_comfortable_count']['value'] ?? 0)),
            'binLine' => $this->binLine($business, (int) ($settings['offcut_rack_comfortable_count']['value'] ?? 0)),
            'sections' => [
                [
                    'key' => 'nesting',
                    'title' => 'Nesting economics',
                    'intro' => 'What the nest adds up for every candidate plan. The lowest total wins. Every labour figure is minutes, turned into dollars at the labour rate.',
                    'factors' => $resolve($this->nestingFactors()),
                ],
                [
                    'key' => 'scrap-or-store',
                    'title' => 'Decision to scrap or store',
                    'intro' => 'A leftover has just been made. Does it go on the rack or in the bin? The answer is a length per section and rack state: the shortest leftover whose steel is worth more than the labour of keeping it.',
                    'groupTitles' => ['formula' => 'Scrap threshold formula', 'rules' => 'Rules', 'context' => 'Also in play'],
                    'factors' => $resolve($this->scrapOrStoreFactors()),
                ],
                [
                    'key' => 'use',
                    'title' => 'Decision to use',
                    'intro' => 'A cut needs making. Is it cheaper from a remnant on the rack, from a different remnant, or from a new bar? Every candidate plan is scored with these, and the lowest total wins. What is left over is judged by the scrap or store line.',
                    'groupTitles' => ['formula' => 'Cost of using a remnant', 'rules' => 'Rules', 'context' => 'Also in play'],
                    'factors' => $resolve($this->useFactors()),
                ],
            ],
        ]);
    }

    /**
     * One section weighed length by length, for the scales on the scrap-or-store tab.
     *
     * Left pan is the keeping value (steel value at the steel price, times the share a remnant of that
     * length keeps, less what the bin would pay), right pan the cost to keep (storing and
     * retrieving, times crowding). Every figure comes off NestingCostModel, the same one the nest uses, so
     * the scale cannot disagree with the line in the table below it. Lengths are in 100mm steps; the page's
     * slider moves between them.
     *
     * @return array<string, mixed>
     */
    private function scale(Business $business, int $comfortable): array
    {
        $section = '150PFC';
        $kgPerM = AdminNestingAlgorithmController::SECTIONS[$section];

        $racks = [
            ['label' => 'Empty rack', 'count' => 0],
            ['label' => 'Comfortable ('.$comfortable.')', 'count' => $comfortable],
            ['label' => 'Crowded ('.($comfortable * 3).')', 'count' => $comfortable * 3],
        ];

        foreach ($racks as &$rack) {
            $model = new NestingCostModel($business, $kgPerM, AdminNestingAlgorithmController::REFERENCE_LENGTH_MM, null, $rack['count']);
            $rack['line'] = $model->effectiveScrapThresholdMm();
            $rack['points'] = [];

            for ($length = 1000; $length <= 10000; $length += 100) {
                $steel = $model->mmToCost($length);
                $kept = $model->mmToCost($model->inventoryValueMm($length));
                $parts = $model->offcutRackCostParts($length);

                $rack['points'][] = [
                    'length' => $length,
                    'kg' => round($model->mmToKg($length), 1),
                    'steel' => round($steel, 2),
                    'share' => round($model->retention($length), 4),
                    'kept' => round($kept, 2),
                    'payout' => round($model->scrapIncome($length), 2),
                    'storing' => round($parts['storing'], 2),
                    'retrieving' => round($parts['retrieving'], 2),
                ];
            }
        }
        unset($rack);

        return ['section' => $section, 'kgPerM' => $kgPerM, 'racks' => $racks];
    }

    /**
     * The "shortest leftover worth racking" line, worked out for real sections at three rack states.
     *
     * The line is the first length at which the steel a remnant keeps is worth more than the labour of
     * keeping it, so it moves with the section (heavier steel is worth more per metre but takes longer to
     * shift) and with the rack (every piece costs more to deal with the more of them there are). Computed
     * by the same NestingCostModel the nest uses, so the table cannot drift from what nesting does.
     *
     * 'line' is what a nest actually applies: the business minimum if the economics land below it.
     * 'value' and 'cost' are the two sides of the comparison at the economic line, in dollars.
     *
     * @return array{racks: array<int, array{label: string, count: int}>, rows: array<int, array<string, mixed>>}
     */
    private function binLine(Business $business, int $comfortable): array
    {
        $racks = [
            ['label' => 'Empty rack', 'count' => 0],
            ['label' => 'Comfortable ('.$comfortable.')', 'count' => $comfortable],
            ['label' => 'Crowded ('.($comfortable * 3).')', 'count' => $comfortable * 3],
        ];

        $rows = [];

        foreach (AdminNestingAlgorithmController::SECTIONS as $name => $kgPerM) {
            $cells = [];

            foreach ($racks as $rack) {
                $model = new NestingCostModel($business, $kgPerM, AdminNestingAlgorithmController::REFERENCE_LENGTH_MM, null, $rack['count']);
                $economic = $model->worthRackingFromMm();

                $cells[] = [
                    'economic' => $economic,
                    'line' => $model->effectiveScrapThresholdMm(),
                    'never' => $economic === null,
                    'value' => $economic === null ? null : round($model->mmToCost($model->inventoryValueMm($economic)) - $model->scrapIncome($economic), 2),
                    'cost' => $economic === null ? null : round($model->minutesToCost($model->offcutRackMinutes($economic)), 2),
                ];
            }

            $rows[] = ['section' => $name, 'kgPerM' => $kgPerM, 'cells' => $cells];
        }

        return ['racks' => $racks, 'rows' => $rows];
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
                'body' => 'Each bar bought, as kilograms through the section\'s mass per metre, then dollars at the steel price. The only line the business pays money out on. Scaled by the purchase weight.',
                'settings' => ['material_cost_per_tonne', 'purchase_cost_weight', 'default_kg_per_m'],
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
                'body' => 'The flat charge for the truck turning up with whatever is on it, whatever its weight. Charged once to a nest that buys anything. There is no per-tonne freight: a truck costs the same whatever is on it.',
                'settings' => ['delivery_cost_per_order'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Steel destroyed',
                'body' => 'Any leftover that goes in the bin, wherever it came from. A millimetre in the skip costs the same whether it came off a new bar or a stub that sat on the rack for two years.',
                'settings' => ['material_cost_per_tonne'],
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
                'body' => 'Shifting it out of the way on every future job, and fetching it again when it is finally used or scrapped. Charged when a leftover goes on the rack; a leftover that is binned never incurs it.',
                'settings' => ['offcut_store_minutes_per_tonne', 'offcut_draw_base_minutes', 'move_minutes_per_tonne', 'offcut_rack_comfortable_count'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Retiring a stub for good',
                'body' => 'Using a piece up outright retires its mark, and the storing and retrieval it would have cost is credited back. The fetch of the piece actually drawn was already paid for when it was racked, so drawing one adds no retrieval of its own.',
                'settings' => ['offcut_store_minutes_per_tonne', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Fetching an offcut',
                'body' => 'Finding it in the rack, reading its mark and getting it to the saw. Grows with the weight of the piece and with how crowded the rack is. Counted as part of racking it in the first place and credited back when it is drawn, so using a piece off the rack adds no fetch of its own.',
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
                'body' => 'Steel price, delivery fee, scrap recovery and fallback mass can each be set per merchant, and a section is costed on its own merchant\'s figures. Timber is not priced as steel.',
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
     * Decision 1: is a new leftover worth racking at all? What goes into the line (see binLine()) and what limits it.
     *
     * @return array<int, array{sign: string, group: string, title: string, body: string, settings: array<int, string>}>
     */
    private function scrapOrStoreFactors(): array
    {
        return [
            [
                'sign' => 'credit',
                'title' => 'Steel value',
                'body' => 'Retained value is priced at the steel price, so a heavy section\'s remnant is worth far more per metre than a light one\'s.',
                'group' => 'formula',
                'settings' => ['material_cost_per_tonne', 'default_kg_per_m'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Length utility factor',
                'body' => 'A share of its steel value that rises with length: nothing under the scrap threshold, steeply just above it, flattening at the cap for a full stock length. A remnant is deferred value that has to be found, verified and trusted again, not steel in a bar.',
                'group' => 'formula',
                'settings' => ['offcut_retention_cap', 'scrap_threshold_mm'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Less the scrap payout',
                'body' => 'Part of the keeping value, not the cost to keep: what the merchant would pay for the same steel if it were binned. It is taken off the steel value kept, so a remnant has to be worth more than the bin would pay for it. Crowding does not multiply it.',
                'group' => 'formula',
                'settings' => ['scrap_recovery_rate'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Storing it (additional to scrapping)',
                'body' => 'Lifting it onto the rack and shifting it out of the way again as other pieces go in and out. Only the effort beyond scrapping it: scrapping a heavy piece still needs the crane, just with less care about where it lands, so this is a lower per-tonne rate than a full move. Negligible for a stub of angle, still real for beam.',
                'group' => 'formula',
                'settings' => ['offcut_store_minutes_per_tonne', 'labour_rate_per_hour'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Current rack state',
                'body' => 'Every piece is harder to deal with the more there are: one more among 500 costs every future search. The labour of storing and retrieving a piece is multiplied by this, which is 1.0 on an empty rack and 2.0 at the comfortable count.',
                'group' => 'formula',
                'settings' => ['offcut_rack_comfortable_count'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Retrieving it',
                'body' => 'Every piece that goes on the rack comes off it again, to be used or scrapped once it is old, so the fetch is a cost of keeping it: finding it, reading its mark and getting it to the saw. Scales with its weight. Paid when the piece is racked and credited back when it is drawn, so a piece that gets used never pays it twice.',
                'group' => 'formula',
                'settings' => ['offcut_draw_base_minutes', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'none',
                'title' => 'The business minimum',
                'body' => 'Nothing shorter than the scrap threshold is ever racked, whatever the economics say. It can only raise the line a section is judged against, never lower it.',
                'group' => 'rules',
                'settings' => ['scrap_threshold_mm'],
            ],
        ];
    }

    /**
     * Decision 2: where does the next cut come from? The terms the nest scores a plan with when it draws on a remnant, NestingCostModel::openOffcutCost().
     *
     * @return array<int, array{sign: string, group: string, title: string, body: string, settings: array<int, string>}>
     */
    private function useFactors(): array
    {
        return [
            [
                'sign' => 'cost',
                'title' => 'Remnant value given up',
                'body' => 'Drawing a piece off the rack spends what it was worth: its steel value times its length utility factor. Cutting 500mm off a 2,000mm stub gives up very little; the same 500mm off a 9,000mm length gives up a great deal. The amount is netted against what is left over.',
                'group' => 'formula',
                'settings' => ['offcut_retention_cap', 'scrap_threshold_mm', 'material_cost_per_tonne'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Time on the rack',
                'body' => 'A remnant loses half its value for each half-life it sits there, in whole 30-day blocks, so an old stub gives up less when it is used. One that has been marked, shifted and looked past for a year is not going to be used now.',
                'group' => 'formula',
                'settings' => ['offcut_age_half_life_days'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Value of what is left',
                'body' => 'If the leftover is long enough to be racked, its value is credited to the plan. Leaving a long, useful length behind can beat binning it.',
                'group' => 'formula',
                'settings' => ['offcut_retention_cap'],
            ],
            [
                'sign' => 'cost',
                'title' => 'Racking what is left',
                'body' => 'The storing and eventual retrieval of a leftover that goes on the rack, less the same for the piece it was cut from. A leftover off a rack piece costs only the change; one off a new bar is one more piece to look after.',
                'group' => 'formula',
                'settings' => ['offcut_store_minutes_per_tonne', 'offcut_draw_base_minutes', 'move_minutes_per_tonne'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Retiring a stub',
                'body' => 'Consuming a stub outright retires its mark, and the storing and retrieval it would have cost is credited back. The fetch of the piece drawn was already paid for when it was racked, so drawing one adds no retrieval of its own. It is also why a leftover off a rack piece only costs the change in rack labour.',
                'group' => 'formula',
                'settings' => ['offcut_store_minutes_per_tonne', 'offcut_draw_base_minutes'],
            ],
            [
                'sign' => 'credit',
                'title' => 'Scrap payout',
                'body' => 'If the leftover is binned, the merchant buys back a share of the steel, so binning costs a fraction of the steel and not all of it. The saw kerf gets nothing back.',
                'group' => 'formula',
                'settings' => ['scrap_recovery_rate'],
            ],
            [
                'sign' => 'none',
                'title' => 'What is left follows the line',
                'body' => 'Whether a leftover is racked or binned is decided by the scrap or store line for its section and rack state, so changing that line changes which plans win here.',
                'group' => 'rules',
                'settings' => ['scrap_threshold_mm'],
            ],
            [
                'sign' => 'none',
                'title' => 'The nest must never buy steel to bank it',
                'body' => 'The cap and the purchase weight are held apart on purpose: if a remnant\'s marginal value reached the cost of buying, the nest would order a long bar just to rack the end of it.',
                'group' => 'rules',
                'settings' => ['offcut_retention_cap', 'purchase_cost_weight'],
            ],
        ];
    }
}
