<?php

use App\Http\Controllers\AdminBusinessPaidDestroyController;
use App\Http\Controllers\AdminBusinessPaidStoreController;
use App\Http\Controllers\AdminCatalogueProposalController;
use App\Http\Controllers\AdminDashboardController;
use App\Http\Controllers\AdminEconomicsController;
use App\Http\Controllers\AdminDomainReviewController;
use App\Http\Controllers\AdminDomainReviewQueueController;
use App\Http\Controllers\AdminCatalogueReviewController;
use App\Http\Controllers\AdminCatalogueReviewQueueController;
use App\Http\Controllers\AdminImpersonationController;
use App\Http\Controllers\AdminUserActivationController;
use App\Http\Controllers\AdminMaterialDestroyController;
use App\Http\Controllers\AdminMaterialExportController;
use App\Http\Controllers\AdminMaterialImportController;
use App\Http\Controllers\AdminMaterialIndexController;
use App\Http\Controllers\AdminMaterialStoreController;
use App\Http\Controllers\AdminMaterialUpdateController;
use App\Http\Controllers\AdminNestingAlgorithmController;
use App\Http\Controllers\AdminNestingSettingsController;
use App\Http\Controllers\AdminNotificationIndexController;
use App\Http\Controllers\AdminStopImpersonationController;
use App\Http\Controllers\AdminTemplateAttemptReleaseController;
use App\Http\Controllers\AdminTemplateAttemptResolveController;
use App\Http\Controllers\AdminTemplateAttemptSampleController;
use App\Http\Controllers\AdminTemplateProposalController;
use App\Http\Controllers\AdminTemplateAutoReviewController;
use App\Http\Controllers\AdminTemplateFixBriefController;
use App\Http\Controllers\AdminTemplateRerunController;
use App\Http\Controllers\AdminTemplateReleaseController;
use App\Http\Controllers\AdminTemplateReviewController;
use App\Http\Controllers\AdminTemplateReviewQueueController;
use App\Http\Controllers\AdminTemplateImportedRowsController;
use App\Http\Controllers\AdminTemplateRowReviewController;
use App\Http\Controllers\AdminTemplateScreenshotController;
use App\Http\Controllers\AdminTemplateSourceFileController;
use App\Http\Controllers\AdminTemplateTestController;
use App\Http\Controllers\AdminUserIndexController;
use App\Http\Controllers\MeasuresController;
use App\Http\Controllers\ProofController;
use App\Http\Controllers\TemplateController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\TwoDimensionalNestingController;
use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\PlatformProductMiddleware;
use Illuminate\Support\Facades\Route;

/*
 * 'verified' after AdminMiddleware, not before: AdminMiddleware is the one that knows how to answer
 * a signed-out visitor (login, with the url it stored) and a non-admin (home, with a reason), and
 * putting the verification check in front of it would answer both with the verification prompt.
 *
 * It is here at all because the admin panel is the only group in this application that was gated on
 * identity alone. Nothing in it was reachable without the is_admin column now, but an admin account
 * whose address has never been confirmed should not be editing every business's templates either.
 */
Route::prefix('admin')->name('admin.')->middleware([AdminMiddleware::class, 'verified'])->group(function () {
    //The landing page: what is waiting for a person, with a link to each queue
    Route::get('/', AdminDashboardController::class)->name('dashboard');

    //Templates
    //scoped(): {template} must belong to {business}, or a mistyped URL edits/deletes
    //another business's row while the page you are on shows nothing changed
    //only(): the screen is a single create-and-list page, so create/show/edit have no
    //handlers and would otherwise answer with a blank 200
    Route::resource('businesses.templates', TemplateController::class)
        ->scoped()
        ->only(['index', 'store', 'update', 'destroy']);

    //Reads an uploaded sample spreadsheet and fills the template form in from it. POST because it
    //takes a file and spends money at Anthropic, but it writes nothing - the form still has to be
    //submitted by hand afterwards.
    Route::post('businesses/{business}/templates/propose', AdminTemplateProposalController::class)
        ->middleware('throttle:20,1')
        ->name('businesses.templates.propose');

    //Runs the importer over an uploaded sample using the values in the form, and reports every row
    //it would extract and what would become of each. POST because it takes a file; it writes
    //nothing at all - no template, no project, no material row.
    Route::post('businesses/{business}/templates/test', AdminTemplateTestController::class)
        ->middleware('throttle:30,1')
        ->name('businesses.templates.test');

    //scopeBindings(): same reason as scoped() above - without it a mistyped business id
    //serves another business's screenshot
    Route::get('businesses/{business}/templates/{template}/screenshot', AdminTemplateScreenshotController::class)
        ->scopeBindings()
        ->name('businesses.templates.screenshot');

    Route::get('businesses/{business}/templates/{template}/source-file', AdminTemplateSourceFileController::class)
        ->scopeBindings()
        ->name('businesses.templates.source-file');

    Route::get('businesses/{business}/templates/{template}/imported-rows', AdminTemplateImportedRowsController::class)
        ->scopeBindings()
        ->name('businesses.templates.imported-rows');

    Route::post('businesses/{business}/templates/{template}/row-reviews', AdminTemplateRowReviewController::class)
        ->scopeBindings()
        ->name('businesses.templates.row-reviews');

    Route::get('businesses/{business}/templates/{template}/fix-brief', AdminTemplateFixBriefController::class)
        ->scopeBindings()
        ->name('businesses.templates.fix-brief');

    Route::post('businesses/{business}/templates/{template}/rerun', AdminTemplateRerunController::class)
        ->scopeBindings()
        ->name('businesses.templates.rerun');

    Route::post('businesses/{business}/templates/{template}/release', AdminTemplateReleaseController::class)
        ->scopeBindings()
        ->name('businesses.templates.release');

    Route::post('businesses/{business}/templates/{template}/auto-review', AdminTemplateAutoReviewController::class)
        ->scopeBindings()
        ->name('businesses.templates.auto-review');

    //Every unread machine-written template across all businesses, oldest first
    Route::get('template-reviews', AdminTemplateReviewQueueController::class)->name('template-reviews.index');

    //Every catalogue row a customer's upload added that nobody here has read yet. The rows are live;
    //these two only record the decision. Both take ids[] and ignore any row not awaiting review.
    Route::get('catalogue-reviews', AdminCatalogueReviewQueueController::class)->name('catalogue-reviews.index');
    Route::post('catalogue-reviews/approve', [AdminCatalogueProposalController::class, 'approve'])->name('catalogue-reviews.approve');
    Route::post('catalogue-reviews/deprecate', [AdminCatalogueProposalController::class, 'deprecate'])->name('catalogue-reviews.deprecate');

    /*
     * Records that a person has read a template a customer's upload wrote for itself. POST because it
     * writes, and nothing else: the template is already live, and reviewing it changes nothing about
     * what the importer reads. scopeBindings() so {template} must belong to {business}.
     */
    Route::post('businesses/{business}/templates/{template}/reviewed', AdminTemplateReviewController::class)
        ->scopeBindings()
        ->name('businesses.templates.reviewed');

    /*
     * Failed learning attempts: the uploads that matched no template and could not be read
     * automatically. The only part of setting a customer up that still needs a person.
     *
     * The sample is a customer's bill of materials on a private disk, so this route is the only way
     * to it. Both are scoped to {business} in the controller rather than by scopeBindings(), because
     * the binding is on a plain id and the relation name would have to be guessed from it.
     */
    Route::get('businesses/{business}/template-attempts/{attempt}/sample', AdminTemplateAttemptSampleController::class)
        ->whereNumber('attempt')
        ->name('businesses.template.attempts.sample');

    //POST: it writes, and it deletes the stored spreadsheet - not something a link or a prefetch does
    Route::post('businesses/{business}/template-attempts/{attempt}/resolve', AdminTemplateAttemptResolveController::class)
        ->whereNumber('attempt')
        ->name('businesses.template.attempts.resolve');

    //POST: it creates a project in a customer's account, imports into it and emails them
    Route::post('businesses/{business}/template-attempts/{attempt}/release', AdminTemplateAttemptReleaseController::class)
        ->whereNumber('attempt')
        ->name('businesses.template.attempts.release');

    //Master materials
    //The catalogue is edited here row by row. It used to be authored in a spreadsheet and
    //re-imported wholesale, which meant one click rewrote all 1,150 rows and any correction
    //made in the app was deprecated and duplicated by the next import.
    Route::get('materials', AdminMaterialIndexController::class)->name('materials.index');
    Route::post('materials', AdminMaterialStoreController::class)->name('materials.store');

    //Bulk changes as JSON: generated elsewhere, or exported from the other environment.
    //Always two steps - preview writes nothing, apply re-derives the plan and refuses it if the
    //catalogue moved while it was being reviewed.
    Route::post('materials/import/preview', [AdminMaterialImportController::class, 'preview'])->name('materials.import.preview');
    Route::post('materials/import/apply', [AdminMaterialImportController::class, 'apply'])->name('materials.import.apply');

    //GET: reads nothing but the catalogue and changes nothing
    Route::get('materials/export', AdminMaterialExportController::class)->name('materials.export');

    /*
     * Records that a person has read the catalogue, and what the trust report still said when they
     * did. POST because it writes, and above materials/{product} because that route binds on a bare
     * id - "reviewed" is not a product, but nothing in the pattern says so.
     *
     * Appended to rather than overwritten: a periodic review is a claim about a sequence of dates,
     * so each one is its own row. See AdminCatalogueReviewController.
     */
    Route::post('materials/reviewed', AdminCatalogueReviewController::class)->name('materials.reviewed');

    //PlatformProductMiddleware: {product} resolves by id alone, so without it a mistyped id
    //edits or deletes a business's own private product
    Route::middleware([PlatformProductMiddleware::class])->group(function () {
        Route::patch('materials/{product}', AdminMaterialUpdateController::class)->name('materials.update');
        Route::delete('materials/{product}', AdminMaterialDestroyController::class)->name('materials.destroy');
    });

    /*
     * Email domains nobody has approved yet. A second person joining an unapproved domain is held
     * out of that business's data until it is approved here - see EnsureMembershipApproved - so this
     * is where somebody checks it is a company and not a free mail service the denylist missed.
     */
    Route::get('domain-reviews', AdminDomainReviewQueueController::class)->name('domain-reviews.index');
    Route::post('businesses/{business}/domain/approve', [AdminDomainReviewController::class, 'approve'])->name('domain-reviews.approve');
    Route::post('businesses/{business}/domain/reject', [AdminDomainReviewController::class, 'reject'])->name('domain-reviews.reject');

    //Users
    Route::get('users', AdminUserIndexController::class)->name('users.index');

    /*
     * Notifications: every bell entry and every email this application has sent, with the channel on
     * each row. The users list links here with ?channel=mail&user={id} - "what have we emailed this
     * person" - and the page's own pills widen it back out.
     *
     * Read-only, and there is deliberately no resend here.
     */
    Route::get('notifications', AdminNotificationIndexController::class)->name('notifications.index');

    //POST: this swaps which account the session is authenticated as, so it must not be
    //reachable by a link, a prefetch or a cross-site <img> pointed at a logged-in admin
    /*
     * password.confirm: this is the one action that turns a stolen or left-open admin session into
     * every customer's data, signed in as them. Asking for the admin's password again (good for
     * three hours) means a hijacked session cookie alone is not enough to use it. Throttled so the
     * confirm prompt is not the thing that gets brute-forced instead.
     */
    Route::post('users/{user}/deactivate', [AdminUserActivationController::class, 'deactivate'])
        ->middleware('throttle:30,1')->name('users.deactivate');
    Route::post('users/{user}/reactivate', [AdminUserActivationController::class, 'reactivate'])
        ->middleware('throttle:30,1')->name('users.reactivate');

    Route::post('impersonate/{user}', AdminImpersonationController::class)
        ->middleware(['password.confirm', 'throttle:30,1'])
        ->name('impersonate');

    //POST: this sends mail, so it must not be reachable by a link, a prefetch or the back
    //button. Per user rather than per business - see the controller
    //Mark a business as paid (an invoice settled by hand), or cancel that. Per business: access is.
    Route::post('businesses/{business}/paid', AdminBusinessPaidStoreController::class)->name('businesses.paid.store');
    Route::delete('businesses/{business}/paid', AdminBusinessPaidDestroyController::class)->name('businesses.paid.destroy');

    /*
     * Activate and deactivate stood here. Activating wrote admin_setup_complete, started the trial and
     * welcomed every user in the business by email; deactivating put them all back on onboarding.
     *
     * Both are gone with the column. A business can import from its first upload - see
     * TemplateLearningService - so there is nothing for an admin to switch on, and the trial now runs
     * from registration because that is when the product starts working. The resend-welcome button
     * that outlived them has gone too.
     */

    //Nesting algorithm
    //{business?}: the cost settings are per business, so an admin can inspect any of them, but the
    //page explains the algorithm either way and defaults to the admin's own
    Route::get('nesting-algorithm/{business?}', AdminNestingAlgorithmController::class)->name('nesting.algorithm');

    //Economics: every factor the nest weighs, as two checklists. Same optional business as the page above
    Route::get('economics/{business?}', AdminEconomicsController::class)->name('economics');

    /*
     * And writing them, which until now nothing could do. Every coefficient had a column and an
     * explainer and no form, so every yard ran on the documented defaults - including no freight
     * at all, which the model itself calls the main lever on when a remnant gets written off.
     *
     * The business is required here where it is optional above: reading the page falls back to the
     * admin's own business, or to an unsaved one carrying the defaults, because the page explains
     * the algorithm either way. There is no equivalent fallback for a write.
     */
    Route::patch('nesting-algorithm/{business}', AdminNestingSettingsController::class)->name('nesting.settings.update');

    /*
     * 2D nesting: a proof of concept, and inside the admin group rather than beside /proof because that
     * is what it is. /proof is a page you open in front of a customer to answer "does the nesting
     * actually work"; this one answers "would the same idea work on plate", which is a question for us.
     *
     * It writes nothing, reads nothing and binds no model - every scenario is fixed and nested in memory,
     * so this is a GET with no parameters and no business to scope to. There is no plate nesting anywhere
     * else in the application for it to be scoped to in any case.
     */
    Route::get('2d-nesting', TwoDimensionalNestingController::class)->name('nesting.2d');
});

/*
 * Measures: yield, scrap and on-time delivery by month, for one business.
 *
 * Admin-only and gated exactly as the group above is, but at /measures rather than /admin/measures,
 * for the same reason /proof is - the url is older than the gate, and moving it would break every
 * link to it that is already written down.
 *
 * {business?} rather than the signed-in user's own business, which is how the page read until now:
 * an admin's own yard has no batches on it, so a page about one business's month-by-month figures
 * has to be told which business. The users list links here one row at a time, and the optional
 * parameter falls back the way /admin/nesting-algorithm does.
 *
 * A read, and only a read - every figure on the page was written down by the event it measures, so
 * there is nothing here for anybody to submit. See App\Services\MeasuresReport.
 */
Route::get('measures/{business?}', MeasuresController::class)
    ->middleware([AdminMiddleware::class, 'verified'])
    ->name('measures.index');

/*
 * Proof: three nesting lifecycles run end to end, offcuts-of-offcuts included.
 *
 * Admin-only and gated exactly as the group above is, but at /proof rather than /admin/proof - it is the
 * page you open in front of somebody to answer "does the nesting actually work", and a url you can say out
 * loud is worth more here than tidiness in the routes file.
 *
 * It writes nothing and reads nothing: every scenario is fixed and nested in memory, so this is a GET with
 * no model binding and no business to scope to. See Services\NestingProof.
 */
Route::get('proof', ProofController::class)
    ->middleware([AdminMiddleware::class, 'verified'])
    ->name('proof');

//Outside the group on purpose: while impersonating, isAdmin() reads the impersonated
//user's email, so AdminMiddleware would block the only route back out
Route::post('admin/stop-impersonating', AdminStopImpersonationController::class)
    ->middleware('auth')
    ->name('admin.stop.impersonating');

/*
 * Two-factor for the admin.
 *
 * The challenge is 'auth' only: it is where an admin who has not yet answered is sent, so it cannot
 * sit behind the gate that sends them. It turns away anyone who is not an admin with a second factor.
 * Setup is behind the admin gate in its 'setup' stage, which lets an admin with nothing set up reach
 * it and nobody else - and makes an admin who has it set up answer the challenge first, so a hijacked
 * session cannot swap the secret for its own.
 */
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('two-factor-challenge', [TwoFactorController::class, 'challenge'])->name('two-factor.challenge');
    Route::post('two-factor-challenge', [TwoFactorController::class, 'verify'])->name('two-factor.verify');
});

Route::prefix('admin/two-factor')->name('admin.two-factor.')
    ->middleware([AdminMiddleware::class.':setup', 'verified'])
    ->group(function () {
        Route::get('/', [TwoFactorController::class, 'setup'])->name('setup');
        Route::post('/', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1')->name('confirm');
        Route::post('recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes'])
            ->middleware('password.confirm')->name('recovery-codes');
    });
