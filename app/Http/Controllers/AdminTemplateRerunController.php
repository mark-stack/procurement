<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use App\Services\TemplateAutoReview;
use App\Services\TemplateReverification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;

/**
 * Re-runs a template's sample against the current code and records the round. See TemplateReverification.
 */
class AdminTemplateRerunController extends Controller
{
    public function __invoke(Request $request, Business $business, Template $template, TemplateReverification $reverification): JsonResponse
    {
        set_time_limit(TemplateAutoReview::MAX_CHUNKS * 120);

        try {
            $round = $reverification->run($template, $request->user());
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['ok' => false, 'error' => 'The re-run failed: '.$e->getMessage()], 500);
        }

        return response()->json([
            'ok' => $round->error === null,
            'round' => $round->number,
            'units' => $round->units,
            'correct' => $round->correct,
            'incorrect' => $round->incorrect,
            'unjudged' => $round->unjudged,
            'clean' => $round->passed(),
            'error' => $round->error,
        ]);
    }
}
