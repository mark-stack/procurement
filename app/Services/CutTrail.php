<?php

namespace App\Services;

use App\Enums\NestingEnums;
use App\Exceptions\CutTrailIncompleteException;
use App\Models\Bar;
use App\Models\Batch;
use App\Models\Cut;
use App\Models\Offcut;
use App\Models\Piece;
use Illuminate\Support\Collection;

/**
 * What the cuts table says about a batch, and whether it can be believed.
 *
 * Three jobs: check at save time that every planned part got a row (reconcile), say how far a batch's
 * trail can be relied on (status), and answer "which steel, and which paperwork, is this part" one
 * part at a time (partTrail).
 *
 * The precision of an answer is stated, never implied. 'heat' means a recorded heat number, 'order'
 * means the order that bought the bar - so the certificates on that order, which may cover several
 * heats - and 'none' means the trail stops, with the reason in 'gap'.
 */
class CutTrail
{
    public const NOT_APPLICABLE = 'not_applicable';

    public const NOT_RECORDED = 'not_recorded';

    public const PARTIAL = 'partial';

    public const COMPLETE = 'complete';

    /**
     * Parts expected per piece row: its whole quantity, for the materials that are cut from bars.
     * Bundle and area materials are bought by the pack or the sheet and never get cut rows.
     *
     * @return array<int, int> piece id => parts
     */
    public function expected(Batch $batch): array
    {
        $expected = [];

        $pieces = Piece::query()
            ->where('batch_id', $batch->id)
            ->where('nesting_algo', NestingEnums::METERAGE->value)
            ->get(['id', 'actual_qty']);

        foreach ($pieces as $piece) {
            $quantity = $piece->actual_qty;
            $expected[$piece->id] = ($quantity === null || trim((string) $quantity) === '')
                ? 1
                : max(0, (int) ceil((float) $quantity));
        }

        return $expected;
    }

    /**
     * Pieces whose recorded cuts differ from what they should have.
     *
     * Parts the nest could not place (tooLong) legitimately have no cut, so they are taken off what is
     * expected. A batch with those is refused at StartQuoting anyway.
     *
     * @return array<int, array{expected: int, recorded: int}> piece id => the two counts
     */
    public function discrepancies(Batch $batch): array
    {
        $expected = $this->expected($batch);

        foreach ($this->unplacedByPiece($batch) as $pieceId => $count) {
            if (isset($expected[$pieceId])) {
                $expected[$pieceId] = max(0, $expected[$pieceId] - $count);
            }
        }

        $recorded = Cut::query()
            ->where('batch_id', $batch->id)
            ->selectRaw('piece_id, count(*) as total')
            ->groupBy('piece_id')
            ->pluck('total', 'piece_id');

        $problems = [];

        foreach ($expected + $recorded->all() as $pieceId => $unused) {
            $want = $expected[$pieceId] ?? 0;
            $have = (int) ($recorded[$pieceId] ?? 0);

            if ($want !== $have) {
                $problems[$pieceId] = ['expected' => $want, 'recorded' => $have];
            }
        }

        return $problems;
    }

    /**
     * Refuse a nest whose trail has holes. Called by the action that writes it, inside its transaction.
     */
    public function reconcile(Batch $batch): void
    {
        $problems = $this->discrepancies($batch);

        if ($problems === []) {
            return;
        }

        $detail = collect($problems)
            ->map(fn (array $counts, int|string $pieceId) => 'piece '.$pieceId.': '.$counts['recorded'].' of '.$counts['expected'])
            ->implode(', ');

        throw new CutTrailIncompleteException(
            'The saved nest does not account for every part it planned ('.$detail.'), so nothing was locked.'
            .' Press again; if it repeats, the nest has a part with no piece id.'
        );
    }

    /**
     * How far this batch's trail can be relied on.
     */
    public function status(Batch $batch): string
    {
        $expected = array_sum($this->expected($batch));

        if ($expected === 0) {
            return self::NOT_APPLICABLE;
        }

        $recorded = Cut::query()->where('batch_id', $batch->id)->count();

        if ($recorded === 0) {
            //Nested before cuts were recorded (2026-10-01) - not the same as "nothing was cut"
            return self::NOT_RECORDED;
        }

        return $this->discrepancies($batch) === [] ? self::COMPLETE : self::PARTIAL;
    }

    /**
     * One row per cut, with the steel and paperwork it traces to.
     *
     * @return list<array<string, mixed>>
     */
    public function partTrail(Batch $batch): array
    {
        $cuts = Cut::query()
            ->where('batch_id', $batch->id)
            ->with(['piece:id,product_derived_label,product_category,project_id', 'bar', 'offcut'])
            ->orderBy('piece_id')
            ->orderBy('id')
            ->get();

        if ($cuts->isEmpty()) {
            return [];
        }

        //Offcut ancestry for the whole set at once, then every bar any of it points at
        /** @var Collection<int, Offcut> $offcuts */
        $offcuts = $cuts->pluck('offcut')->filter()->unique('id')->values();
        Offcut::loadAncestry($offcuts);

        $barIds = $cuts->pluck('bar_id')->filter()->all();
        foreach ($offcuts as $offcut) {
            $barIds[] = $offcut->bar_id;
            foreach ($offcut->ancestors() as $ancestor) {
                $barIds[] = $ancestor->bar_id;
            }
        }

        $bars = Bar::query()
            ->whereIn('id', array_values(array_unique(array_filter($barIds))))
            ->with(['order.quote:id,supplier_category', 'order.materialCertificates'])
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($cuts as $cut) {
            $origin = $this->originBar($cut, $bars);
            $gap = null;
            $order = null;

            if ($origin === null) {
                $gap = $cut->offcut_id !== null
                    ? 'The bar this offcut was originally cut from is not on record.'
                    : 'The bar this was cut from is not on record.';
            } elseif ($origin->order === null) {
                $gap = 'The bar has not been attached to an order, so no certificates can be named.';
            } else {
                $order = $origin->order;
            }

            $heat = $origin?->hasHeatNumber() ? $origin->heat_number : null;

            $rows[] = [
                'cut_id' => $cut->id,
                'piece_id' => $cut->piece_id,
                'part' => $cut->piece?->product_derived_label ?? $cut->piece?->product_category,
                'length' => $cut->length,
                'source' => $cut->offcut_id !== null ? 'offcut' : 'new_stock',
                'offcut_mark' => $cut->offcut?->unique_mark,
                'generations_back' => $cut->offcut?->ancestors()->count(),
                'bar_id' => $origin?->id,
                'order_id' => $order?->id,
                'heat_number' => $heat,
                'precision' => $heat !== null ? 'heat' : ($order !== null ? 'order' : 'none'),
                'certificate_numbers' => $order?->material_cert_numbers,
                'certificate_files' => $order === null ? [] : $order->materialCertificates
                    ->map(fn ($certificate) => ['id' => $certificate->id, 'filename' => $certificate->original_filename])
                    ->values()->all(),
                'gap' => $gap,
                'moved_from_plan' => $cut->deviated_at !== null,
                'deviation_reason' => $cut->deviation_reason,
            ];
        }

        return $rows;
    }

    /**
     * @param  Collection<int|string, Bar>  $bars
     */
    private function originBar(Cut $cut, Collection $bars): ?Bar
    {
        if ($cut->bar_id !== null) {
            return $bars->get($cut->bar_id);
        }

        $offcut = $cut->offcut;

        if ($offcut === null) {
            return null;
        }

        if ($offcut->bar_id !== null && $bars->has($offcut->bar_id)) {
            return $bars->get($offcut->bar_id);
        }

        foreach ($offcut->ancestors() as $ancestor) {
            if ($ancestor->bar_id !== null && $bars->has($ancestor->bar_id)) {
                return $bars->get($ancestor->bar_id);
            }
        }

        return null;
    }

    /**
     * @return array<int, int> piece id => parts the nest could not place
     */
    private function unplacedByPiece(Batch $batch): array
    {
        $counts = [];

        foreach ($batch->nested_state[NestingEnums::METERAGE->value] ?? [] as $product) {
            foreach ($product->nested['tooLong'] ?? [] as $cut) {
                if (isset($cut['piece_id'])) {
                    $counts[(int) $cut['piece_id']] = ($counts[(int) $cut['piece_id']] ?? 0) + 1;
                }
            }
        }

        return $counts;
    }
}
