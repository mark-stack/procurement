<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\Template;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;

/**
 * Records that a person has read a template a customer's upload wrote for itself.
 *
 * It changes nothing about importing. A machine-written template is live from the moment it passes
 * its test, because the point of the whole feature is that the next upload of that format needs
 * nobody - gating it on a review would put us back where onboarding was, with a customer waiting on
 * an admin. This is the opposite end: an audit of templates in production that no human has seen.
 *
 * So the only thing it writes is who looked and when. An admin who disagrees with what they are
 * looking at does not press this - they edit the template, or deactivate it, both of which already
 * exist and both of which are recorded by RecordsChanges.
 */
class AdminTemplateReviewController extends Controller
{
    public function __invoke(Business $business, Template $template): RedirectResponse
    {
        /*
         * The queue only ever lists machine-written templates, so that is all there is to review. A
         * template an admin typed was read by the person who typed it, and stamping it would put a
         * review on the record that never happened.
         */
        if (! $template->generated_by_ai) {
            return back()->with('warning', sprintf('"%s" was written by a person, so there is nothing to review.', $template->name));
        }

        //Only a complete review counts: every row and heading column has a verdict, so "reviewed" means all of it was read
        $progress = app(AdminTemplateImportedRowsController::class)->payload($business, $template)['progress'];

        if ($progress['total'] === 0 || $progress['done'] < $progress['total']) {
            return back()->with('warning', $progress['total'] === 0
                ? sprintf('"%s" has no sample to review: its source spreadsheet is not kept.', $template->name)
                : sprintf('"%s" is %d of %d reviewed. Give every row and column a verdict first.', $template->name, $progress['done'], $progress['total']));
        }

        /*
         * Locked, then checked. Two admins pressing together used to both pass an unlocked check and
         * the second overwrote the first reviewer, which broke "the first review is the one that
         * counts". Through the model, inside the lock, so the change log still records it.
         */
        $reviewed = DB::transaction(function () use ($template, $progress) {
            $current = Template::query()->lockForUpdate()->find($template->id);

            if ($current === null || $current->reviewed_at !== null) {
                return false;
            }

            /*
             * Reviewed is "a person read all of it"; verified is "and all of it was right". With nothing
             * marked incorrect there is nothing to fix and nothing to tell the customer, so it is
             * released in the same breath. Anything incorrect keeps the gate on closing batches until a
             * fix and a clean re-run have been through.
             */
            $clean = ($progress['incorrect'] ?? 0) === 0;

            $current->update([
                'reviewed_at' => now(),
                'reviewed_by_user_id' => auth()->id(),
                ...($clean ? ['verified_at' => now(), 'released_at' => now(), 'released_by_user_id' => auth()->id()] : []),
            ]);

            return true;
        });

        //Idempotent: a second press is not a correction, and says nothing
        if (! $reviewed) {
            return back();
        }

        return back()->with(($progress['incorrect'] ?? 0) === 0 ? 'success' : 'warning', ($progress['incorrect'] ?? 0) === 0
            ? sprintf('"%s" marked as reviewed.', $template->name)
            : sprintf('"%s" reviewed with %d incorrect. Customers cannot close batches on it until it is fixed and re-run clean - use "Copy fix brief".', $template->name, $progress['incorrect'] ?? 0));
    }
}
