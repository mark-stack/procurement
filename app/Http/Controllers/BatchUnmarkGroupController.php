<?php

namespace App\Http\Controllers;

use App\Formatters\SupplierFormatter;
use App\Models\Batch;
use App\PrerequisiteConditions\PrerequisiteConditions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Takes back a "Mark as quoted" or "Mark as ordered" made on one merchant's block.
 *
 * Those two marks are only a merchant's name in a list on the batch - nothing is sent, written or
 * measured - so they can be reversed exactly, which is what lets the order list stop asking "are you
 * sure" before it records one. Delivered is deliberately not here: it writes the batch's delivery
 * measurement, which is retained, so a mark that could be withdrawn would leave a record behind it.
 */
class BatchUnmarkGroupController extends Controller
{
    private const array COLUMNS = [
        'quoted' => 'quoted_supplier_groups',
        'ordered' => 'ordered_supplier_groups',
    ];

    public function __invoke(Request $request, Batch $batch): RedirectResponse
    {
        Gate::authorize('owned', $batch);

        $user = $request->user();

        $validated = $request->validate([
            'supplier_group' => ['required', 'string', 'max:191'],
            'step' => ['required', 'string', 'in:quoted,ordered'],
        ]);

        $group = $validated['supplier_group'];
        $column = self::COLUMNS[$validated['step']];

        $allowed = $validated['step'] === 'ordered'
            ? (new PrerequisiteConditions)->markBatchGroupOrdered($user, $batch)
            : (new PrerequisiteConditions)->markBatchGroupQuoted($user, $batch);

        abort_if(! $allowed, 403);

        abort_unless(
            array_key_exists($group, (new SupplierFormatter)->supplierGroups($user->business)),
            422,
        );

        //Bought and then delivered is one story: the steel in the rack was bought
        abort_if(
            $validated['step'] === 'ordered' && in_array($group, $batch->delivered_supplier_groups ?? [], true),
            403,
        );

        //Under a lock: a JSON list read and written back loses a colleague's concurrent mark
        DB::transaction(function () use ($batch, $column, $group): void {
            $locked = Batch::query()->whereKey($batch->id)->lockForUpdate()->firstOrFail();

            $marked = $locked->{$column} ?? [];

            abort_unless(in_array($group, $marked, true), 422);

            $locked->update([$column => array_values(array_diff($marked, [$group]))]);
        });

        return back();
    }
}
