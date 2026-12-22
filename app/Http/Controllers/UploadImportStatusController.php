<?php

namespace App\Http\Controllers;

use App\Models\UploadImport;
use Illuminate\Http\JsonResponse;

/**
 * What came of an upload, for the page that is waiting on one.
 *
 * Only the person who uploaded it may ask: the answer names the project and carries the sentence the
 * customer would have been shown, and neither is a colleague's to read over their shoulder.
 */
class UploadImportStatusController extends Controller
{
    public function __invoke(UploadImport $uploadImport): JsonResponse
    {
        abort_unless($uploadImport->user_id === auth()->id(), 403);

        if (! $uploadImport->isFinished()) {
            return response()->json([
                'status' => $uploadImport->status,
                'stage' => $uploadImport->stage,
                'detail' => $uploadImport->detail,
            ]);
        }

        return response()->json([
            'status' => $uploadImport->status,
            'succeeded' => (bool) $uploadImport->succeeded,
            'message' => $uploadImport->message,
            //The same fields the flash carried, so the page can hand it to the modal as it always did
            'project' => $uploadImport->succeeded ? $uploadImport->project?->only(['id', 'name']) : null,
        ]);
    }
}
