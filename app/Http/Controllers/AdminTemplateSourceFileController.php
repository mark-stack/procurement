<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The spreadsheet a template was first used on, handed to an admin reviewing it.
 *
 * A template does not keep the file that wrote it, but every import records which template read it,
 * so the earliest import is the upload that produced it. The file is on the private disk, so this is
 * the way to it for an admin; the customer-facing download is owned-project only.
 */
class AdminTemplateSourceFileController extends Controller
{
    public function __invoke(Business $business, Template $template): StreamedResponse
    {
        $file = TemplateController::sourceFileFor($template);

        abort_if($file === null, 404);

        return $file->disk()->download($file->path, $file->original_filename);
    }
}
