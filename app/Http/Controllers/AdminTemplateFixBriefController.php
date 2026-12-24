<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use App\Services\TemplateFixBrief;
use Illuminate\Http\Response;

/**
 * The template's failing review verdicts as a markdown brief to paste into Claude Code. Read-only.
 */
class AdminTemplateFixBriefController extends Controller
{
    public function __invoke(Business $business, Template $template, TemplateFixBrief $brief): Response
    {
        $payload = app(AdminTemplateImportedRowsController::class)->payload($business, $template);

        return response($brief->build($template, $payload), 200, ['Content-Type' => 'text/markdown; charset=UTF-8']);
    }
}
