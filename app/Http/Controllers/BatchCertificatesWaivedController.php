<?php

namespace App\Http\Controllers;

use App\Formatters\SupplierFormatter;
use App\Models\Batch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class BatchCertificatesWaivedController extends Controller
{
    /**
     * The "No material certificates required" tick on one merchant's block of the order list.
     *
     * Only changes whether the note is printed under that merchant's list. Nothing is marked and no
     * certificate is required or refused anywhere else, so there is no gate beyond ownership.
     */
    public function __invoke(Request $request, Batch $batch): JsonResponse
    {
        Gate::authorize('owned', $batch);

        //A closed batch's order list is its record - the same line the certificate upload draws
        abort_if($batch->done, 403);

        $validated = $request->validate([
            'supplier_group' => ['required', 'string', 'max:100'],
            'waived' => ['required', 'boolean'],
        ]);

        //Only a merchant this business actually has, so the column cannot be filled with free text
        abort_if(
            $validated['waived']
                && ! array_key_exists($validated['supplier_group'], (new SupplierFormatter)->supplierGroups($request->user()->business)),
            422,
        );

        $groups = collect($batch->certificates_waived_groups ?? [])
            ->reject(fn ($group) => $group === $validated['supplier_group']);

        if ($validated['waived']) {
            $groups->push($validated['supplier_group']);
        }

        $batch->update(['certificates_waived_groups' => $groups->values()->all()]);

        return response()->json(['waived' => (bool) $validated['waived']]);
    }
}
