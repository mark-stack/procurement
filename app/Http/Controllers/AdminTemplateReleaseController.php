<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use App\Services\TemplateRelease;
use Illuminate\Http\RedirectResponse;
use RuntimeException;

/**
 * Releases a verified template's fixes: re-reads the customers' lists, lifts the hold on closing a
 * batch and emails what changed. See TemplateRelease.
 */
class AdminTemplateReleaseController extends Controller
{
    public function __invoke(Business $business, Template $template, TemplateRelease $release): RedirectResponse
    {
        set_time_limit(600);

        try {
            $result = $release->release($template, auth()->user());
        } catch (RuntimeException $e) {
            return back()->with('warning', $e->getMessage());
        }

        return back()->with('success', sprintf(
            'Released "%s": %d list%s re-read, %d left as they were, %d customer%s emailed.',
            $template->name, $result['files'], $result['files'] === 1 ? '' : 's', $result['skipped'], $result['emailed'], $result['emailed'] === 1 ? '' : 's',
        ));
    }
}
