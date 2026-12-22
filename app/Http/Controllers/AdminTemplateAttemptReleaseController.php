<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\TemplateLearningAttempt;
use App\Services\TemplateAttemptReleaser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * Finish a customer's failed upload now that a template reads it: create the project they asked
 * for, import the file as them, and email them. See TemplateAttemptReleaser.
 */
class AdminTemplateAttemptReleaseController extends Controller
{
    public function __invoke(Request $request, Business $business, TemplateLearningAttempt $attempt, TemplateAttemptReleaser $releaser): RedirectResponse
    {
        abort_unless($attempt->business_id === $business->id, 404);

        $validated = $request->validate(['name' => 'nullable|string|max:255']);

        try {
            $project = $releaser->release($attempt, $request->user(), $validated['name'] ?? null);
        } catch (RuntimeException $e) {
            //As an error on the page rather than a flash: the admin layout draws only success flashes
            return back()->withErrors(['release' => $e->getMessage()]);
        }

        return back()->with('success', sprintf(
            '"%s" has been created for the customer and imported, and they have been emailed.',
            $project->name,
        ));
    }
}
