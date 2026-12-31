<?php

namespace App\Http\Controllers;

use App\Models\WorkshopStock;
use App\Services\WorkshopStockFilter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The sections and lengths this business holds on its own shelves, kept on /profile.
 *
 * Like the other business settings, any member may change them and the business is always the
 * signed-in user's own - no business id is read from the request.
 */
class WorkshopStockController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $business = $request->user()->business;

        abort_if($business === null, 403);

        $options = WorkshopStockFilter::options($business);

        $data = $request->validate([
            'section' => ['required', 'string', Rule::in(array_keys($options))],
            'length_mm' => ['required', 'integer'],
        ]);

        //Only a length the catalogue sells for that section - the only kind an order line can carry
        if (! in_array((int) $data['length_mm'], $options[$data['section']], true)) {
            return back()->withErrors(['length_mm' => 'That length is not sold for '.$data['section'].'.']);
        }

        WorkshopStock::query()->firstOrCreate([
            'business_id' => $business->getKey(),
            'section' => $data['section'],
            'length_mm' => (int) $data['length_mm'],
        ]);

        return back();
    }

    public function destroy(Request $request, WorkshopStock $workshopStock): RedirectResponse
    {
        $business = $request->user()->business;

        abort_if($business === null || $workshopStock->business_id !== $business->getKey(), 404);

        $workshopStock->delete();

        return back();
    }
}
