<?php

namespace App\Http\Controllers;

use App\Models\Bar;
use App\Models\Cut;
use App\Models\Offcut;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Say that a part came off different steel from the one the nest planned.
 */
class CutDeviationController extends Controller
{
    public function __invoke(Request $request, Cut $cut): RedirectResponse
    {
        $batch = $cut->batch;

        Gate::authorize('owned', $batch);

        $validated = $request->validate([
            'bar_id' => ['nullable', 'integer', 'required_without:offcut_id', 'prohibits:offcut_id'],
            'offcut_id' => ['nullable', 'integer', 'required_without:bar_id', 'prohibits:bar_id'],
            'reason' => ['required', 'string', 'min:5', 'max:250'],
        ]);

        $businessId = $request->user()->business_id;

        /*
         * Only steel this business owns: a bar through the batch that cut it, an offcut through its own
         * business column. An id in a request body is not a claim to own it.
         */
        $bar = null;
        $offcut = null;

        if (isset($validated['bar_id'])) {
            $bar = Bar::query()
                ->whereKey($validated['bar_id'])
                ->whereHas('batch.user', fn ($query) => $query->where('business_id', $businessId))
                ->firstOrFail();
        } else {
            $offcut = Offcut::query()
                ->whereKey($validated['offcut_id'])
                ->where('business_id', $businessId)
                ->whereNull('removed_at')
                ->firstOrFail();
        }

        try {
            $cut->deviate($request->user(), $bar, $offcut, $validated['reason']);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages(['offcut_id' => $e->getMessage()]);
        }

        return back();
    }
}
