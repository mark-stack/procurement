<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use App\Models\TemplateRowReview;
use App\Services\TemplateAutoReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Has Anthropic give a verdict on every row and column of a template's sample that has none yet, and
 * redo the ones it gave before. It never touches a verdict a person gave, and "Mark reviewed" stays a person's button.
 */
class AdminTemplateAutoReviewController extends Controller
{
    public function __invoke(Request $request, Business $business, Template $template, TemplateAutoReview $auto): JsonResponse
    {
        //Up to six model calls in a row, each of which can take a while: well past the default 30 seconds
        set_time_limit(TemplateAutoReview::MAX_CHUNKS * 120);

        $payload = app(AdminTemplateImportedRowsController::class)->payload($business, $template);

        if ($payload['file'] === null) {
            return response()->json(['ok' => false, 'error' => 'No sample to review: the source spreadsheet is not kept.'], 422);
        }

        $result = $auto->review($payload);

        foreach ($result['verdicts'] as $verdict) {
            $keys = ['template_id' => $template->id, 'sheet_row' => $verdict['sheet_row'], 'column_index' => $verdict['column_index']];
            $existing = TemplateRowReview::where($keys)->first();

            //A verdict a person gave, even while the model was thinking, stays; the auto review's own is replaced
            if ($existing !== null && ! $existing->by_ai) {
                continue;
            }

            TemplateRowReview::updateOrCreate($keys, [
                'verdict' => $verdict['verdict'],
                'comment' => $verdict['comment'],
                'description' => $verdict['description'],
                'matched_label' => $verdict['matched_label'],
                'reviewed_by' => $request->user()?->id,
                'by_ai' => true,
            ]);
        }

        return response()->json([
            'ok' => $result['error'] === null,
            'reviewed' => $result['asked'],
            'remaining' => $result['remaining'],
            'error' => $result['error'],
        ]);
    }
}
