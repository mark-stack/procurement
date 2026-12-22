<?php

namespace App\Http\Controllers;

use App\Models\Template;
use Illuminate\Database\Eloquent\Relations\Relation;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every template a customer's upload wrote for itself that nobody has read yet, across all businesses.
 *
 * The templates screen is per business, so the only way to find an unread one was to be emailed
 * about it and open that business. This is the same list in one place, oldest first, because the
 * point of the review is that a template is live while it waits: the customer is already importing
 * with it, and the longer it sits the more of their materials were read by something no person has
 * looked at. Nothing here gates anything - see AdminTemplateReviewController.
 *
 * "Overdue" is a label, not a rule. A customer's materials sit in an open batch for days before
 * anything is ordered, so a day is the window an admin has to read a template before it can matter.
 */
class AdminTemplateReviewQueueController extends Controller
{
    /** Hours a template may sit unread before the screen says so */
    public const OVERDUE_AFTER_HOURS = 24;

    public function __invoke(): Response
    {
        $templates = Template::query()
            ->awaitingReview()
            //Named columns: the row carries a megabyte of screenshot this list never draws
            ->select(['id', 'business_id', 'name', 'created_at'])
            ->with(['business' => fn (Relation $query) => $query->select(['id', 'domain'])])
            ->oldest('created_at')
            ->oldest('id')
            ->get();

        return Inertia::render('AdminTemplateReviewQueue', [
            'overdueAfterHours' => self::OVERDUE_AFTER_HOURS,
            'templates' => $templates->map(fn (Template $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'business_id' => $template->business_id,
                'business' => $template->business?->domain,
                'created_at' => $template->created_at?->toIso8601String(),
                'overdue' => $template->created_at?->lte(now()->subHours(self::OVERDUE_AFTER_HOURS)) ?? false,
            ])->all(),
        ]);
    }
}
