<?php

namespace App\Http\Controllers;

use App\Models\Business;
use App\Models\CatalogueReview;
use App\Models\Product;
use App\Models\Template;
use App\Models\TemplateLearningAttempt;
use App\Models\User;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The admin's landing page: what is waiting for a person, in one place, with a link to each queue.
 *
 * Every figure is a count the queue screens already compute for themselves - this page decides
 * nothing and writes nothing. The tasks come first and are ordered by how much a customer is
 * affected by waiting: an upload that could not be read has a person waiting on it; an unread
 * template or catalogue row is already live and merely unchecked.
 */
class AdminDashboardController extends Controller
{
    /** Days a trial may have left before it is listed as ending soon */
    private const TRIAL_WARNING_DAYS = 7;

    /** Days since the catalogue was last read before the page says it is due (quarterly) */
    private const CATALOGUE_REVIEW_DAYS = 90;

    public function __invoke(): Response
    {
        $overdueCutoff = now()->subHours(AdminTemplateReviewQueueController::OVERDUE_AFTER_HOURS);

        $templatesWaiting = Template::query()->awaitingReview()->where('active', true);
        $attempts = TemplateLearningAttempt::query()->unresolved();
        $catalogueWaiting = Product::query()->platformCreated()->awaitingReview();

        $lastReview = CatalogueReview::query()->latestFirst()->first();
        $catalogueDue = $lastReview === null
            || $lastReview->reviewed_at->lte(now()->subDays(self::CATALOGUE_REVIEW_DAYS));

        $tasks = [
            [
                'key' => 'attempts',
                'title' => 'Uploads that could not be read',
                'detail' => 'A customer is waiting. Record a template for the file, then release the project.',
                'count' => (clone $attempts)->count(),
                'urgent' => (clone $attempts)->count() > 0,
                'sub' => (clone $attempts)->whereNull('released_at')->whereNotNull('project_details')->count().' waiting to be released',
                'href' => route('admin.users.index'),
                'cta' => 'Find the business',
            ],
            [
                'key' => 'domains',
                'title' => 'People held on an unapproved domain',
                'detail' => 'A second person joined a business whose email domain nobody has approved.',
                'count' => User::query()->whereNotNull('membership_pending_since')->distinct()->count('business_id'),
                'urgent' => User::query()->whereNotNull('membership_pending_since')->exists(),
                'sub' => Business::query()->whereNull('domain_approved_at')->count().' domains unapproved in total',
                'href' => route('admin.domain-reviews.index'),
                'cta' => 'Review domains',
            ],
            [
                'key' => 'templates',
                'title' => 'Templates nobody has read',
                'detail' => 'Written by a customer\'s upload and already live.',
                'count' => (clone $templatesWaiting)->count(),
                'urgent' => (clone $templatesWaiting)->where('created_at', '<=', $overdueCutoff)->exists(),
                'sub' => (clone $templatesWaiting)->where('created_at', '<=', $overdueCutoff)->count().' overdue',
                'href' => route('admin.template-reviews.index'),
                'cta' => 'Review templates',
            ],
            [
                'key' => 'catalogue',
                'title' => 'Catalogue rows nobody has read',
                'detail' => 'Sizes added by a customer\'s upload, live and unchecked.',
                'count' => (clone $catalogueWaiting)->count(),
                'urgent' => (clone $catalogueWaiting)->where('proposed_at', '<=', $overdueCutoff)->exists(),
                'sub' => $catalogueDue
                    ? ($lastReview ? 'Whole catalogue last reviewed '.$lastReview->reviewed_at->diffForHumans() : 'Whole catalogue never reviewed')
                    : 'Whole catalogue reviewed '.$lastReview->reviewed_at->diffForHumans(),
                'href' => route('admin.catalogue-reviews.index'),
                'cta' => 'Review catalogue rows',
            ],
        ];

        $recent = User::query()
            ->with(['business' => fn ($query) => $query->select(['id', 'domain', 'trial_ends_at'])])
            ->latest('id')
            ->limit(8)
            ->get(['id', 'name', 'email', 'business_id', 'email_verified_at', 'created_at']);

        return Inertia::render('AdminDashboard', [
            'tasks' => $tasks,
            'totals' => [
                'users' => User::query()->count(),
                'businesses' => Business::query()->count(),
                'signups_week' => User::query()->where('created_at', '>=', now()->subDays(7))->count(),
                'unverified' => User::query()->whereNull('email_verified_at')->count(),
                'trials_ending' => Business::query()
                    ->whereNull('manual_access_until')
                    ->whereBetween('trial_ends_at', [now(), now()->addDays(self::TRIAL_WARNING_DAYS)])
                    ->count(),
                'trialWarningDays' => self::TRIAL_WARNING_DAYS,
            ],
            'recent' => $recent->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'business' => $user->business?->domain,
                'verified' => $user->email_verified_at !== null,
                'created_at' => $user->created_at?->toIso8601String(),
            ])->all(),
            'links' => [
                ['label' => 'Users', 'href' => route('admin.users.index')],
                ['label' => 'Master materials', 'href' => route('admin.materials.index')],
                ['label' => 'Nesting algorithm', 'href' => route('admin.nesting.algorithm')],
                ['label' => 'Economics', 'href' => route('admin.economics')],
                ['label' => 'Notifications log', 'href' => route('admin.notifications.index')],
                ['label' => 'Measures', 'href' => route('measures.index')],
                ['label' => 'Proof', 'href' => route('proof')],
                ['label' => '2D nesting', 'href' => route('admin.nesting.2d')],
            ],
        ]);
    }
}
