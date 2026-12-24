<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use App\Models\TemplateRowReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Record, or with a null verdict clear, an admin's call on one imported row of a template's sample.
 */
class AdminTemplateRowReviewController extends Controller
{
    public function __invoke(Request $request, Business $business, Template $template): JsonResponse
    {
        $data = $request->validate([
            'sheet_row' => ['required', 'integer', 'min:1'],
            //A column of the heading row; left out, the verdict is on the whole row
            'column_index' => ['nullable', 'integer', 'min:0', 'max:500'],
            //A skipped row has two verdicts: was it right to skip, and is what it reads as right
            'check' => ['nullable', 'in:skip,match'],
            'verdict' => ['nullable', 'in:'.TemplateRowReview::CORRECT.','.TemplateRowReview::INCORRECT],
            'description' => ['nullable', 'string', 'max:2000'],
            'matched_label' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $column = match ($data['check'] ?? null) {
            'skip' => -2,
            'match' => -3,
            default => $data['column_index'] ?? -1,
        };

        if ($data['verdict'] === null) {
            TemplateRowReview::where('template_id', $template->id)->where('sheet_row', $data['sheet_row'])->where('column_index', $column)->delete();

            return response()->json(['ok' => true]);
        }

        $attributes = [
            'verdict' => $data['verdict'],
            'description' => $data['description'] ?? null,
            'matched_label' => $data['matched_label'] ?? null,
            'reviewed_by' => $request->user()?->id,
            //A person's click confirms or overrules whatever the auto review said
            'by_ai' => false,
        ];

        //A comment explains an incorrect verdict: it goes when the verdict stops being one, and is left alone by a click that does not send one
        if ($data['verdict'] !== TemplateRowReview::INCORRECT) {
            $attributes['comment'] = null;
        } elseif ($request->exists('comment')) {
            $attributes['comment'] = $data['comment'];
        }

        TemplateRowReview::updateOrCreate(
            ['template_id' => $template->id, 'sheet_row' => $data['sheet_row'], 'column_index' => $column],
            $attributes,
        );

        return response()->json(['ok' => true]);
    }
}
