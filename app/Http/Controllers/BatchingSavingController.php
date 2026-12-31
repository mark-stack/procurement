<?php

namespace App\Http\Controllers;

use App\Formatters\NestingFormatter;
use App\Models\Batch;
use App\Sandbox\Sandbox;
use App\Services\BatchingSaving;
use App\Services\NestingSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class BatchingSavingController extends Controller
{
    /**
     * What batching a card's projects together saved against nesting them one at a time.
     *
     * Asked per card, after the page has drawn, because it runs the nesting algorithm once per project
     * and once for the lot - the same weight as the open card's usage, times the project count. The
     * answer is cached against the pieces it was built from and the settings in force, so a card is
     * only ever worked out again when its steel, or the Steel price, changed.
     *
     * `batch` is a batch id, or absent for the open batch (what is waiting and not yet on one).
     *
     * A forecast, like DownloadUsageController: nothing here is retained, and it is allowed to move
     * with the price book.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $business = auth()->user()->business;
        $formatter = new NestingFormatter;

        if ($request->filled('batch')) {
            $batch = Batch::query()
                ->whereKey((int) $request->query('batch'))
                ->whereIn('user_id', $business->users()->select('id'))
                ->firstOrFail();

            $pieces = $batch->pieces()->with('project')->orderBy('id')->get();

            //A batch nested before this was recorded (or whose after-response write failed) is filled in now
            (new \App\Services\BatchMeasurements)->recordBatchingSaving($batch, $business);
        } else {
            $pieces = $formatter->piecesReadyForBatching($business);
        }

        $fingerprint = $pieces
            ->map(fn ($piece) => $piece->id.':'.$piece->project_id.':'.$piece->updated_at?->getTimestamp())
            ->implode('|');

        $saving = Cache::remember(
            'batching-saving:'.$business->id.':'.(Sandbox::ownerId() ?? 'live').':'
                .md5($fingerprint.'#'.json_encode(NestingSettings::inForce($business))),
            now()->addMinutes(30),
            fn () => ['saving' => (new BatchingSaving)->forPieces($pieces, $business)],
        );

        return response()->json($saving);
    }
}
