<?php

namespace App\Http\Controllers;

use App\Models\ImportRun;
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

    /** Rows drawn. The count of what is waiting is always the true one, so a backlog is not hidden by the cap */
    public const LIMIT = 200;

    /** Days of imports the "used" column counts */
    public const USAGE_DAYS = 30;

    public function __invoke(): Response
    {
        /*
         * Active only. A template an admin has switched off matches nothing, so it cannot be reading
         * anybody's materials, and leaving it here made rejecting a bad template look like unfinished
         * work. Switching it back on puts it back in the queue, since reviewed_at is still empty.
         */
        $waiting = Template::query()->awaitingReview()->where('active', true);
        $total = (clone $waiting)->count();

        $templates = $waiting
            ->limit(self::LIMIT)
            //Named columns: the row carries a megabyte of screenshot this list never draws
            ->select(['id', 'business_id', 'name', 'created_at'])
            ->with(['business' => fn (Relation $query) => $query->select(['id', 'domain'])])
            ->oldest('created_at')
            ->oldest('id')
            ->get();

        /*
         * How much each one has actually read lately - the difference between a template nobody has
         * used yet and one that has been importing a customer's orders for a month. One grouped
         * query for the page, not one per row.
         */
        $used = ImportRun::query()
            ->whereIn('template_id', $templates->pluck('id'))
            ->where('created_at', '>=', now()->subDays(self::USAGE_DAYS))
            ->selectRaw('template_id, count(*) as runs')
            ->groupBy('template_id')
            ->pluck('runs', 'template_id');

        return Inertia::render('AdminTemplateReviewQueue', [
            'overdueAfterHours' => self::OVERDUE_AFTER_HOURS,
            'usageDays' => self::USAGE_DAYS,
            'total' => $total,
            'templates' => $templates->map(fn (Template $template) => [
                'id' => $template->id,
                'name' => $template->name,
                'business_id' => $template->business_id,
                'business' => $template->business?->domain,
                'created_at' => $template->created_at?->toIso8601String(),
                'imports' => (int) ($used[$template->id] ?? 0),
                //Counted from the saved verdicts against what the sample has to be given verdicts on
                'progress' => app(AdminTemplateImportedRowsController::class)->payload($template->business, $template)['progress'],
                'overdue' => $template->created_at?->lte(now()->subHours(self::OVERDUE_AFTER_HOURS)) ?? false,
            ])->all(),
        ]);
    }
}
