<?php

use App\Models\CatalogueReview;
use App\Models\Template;
use App\Models\TemplateReviewRound;
use App\Notifications\CatalogueReviewOverdueEmail;
use App\Services\TemplateFixBrief;
use App\Services\TemplateReverification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

/*
 * The artisan commands that had no test: the weekly catalogue reminder, the two template commands an
 * admin runs from a terminal, and the classifier report.
 */

function cmdTemplate(): Template
{
    return Template::query()->create([
        ...collect((new Tests\Support\ExampleTemplates)->definitions())->firstWhere('name', 'Assembly List'),
        'business_id' => createBusiness('customer')->id,
        'generated_by_ai' => true,
    ]);
}

function reviewedDaysAgo(int $days): void
{
    CatalogueReview::query()->create(['reviewed_at' => now()->subDays($days), 'products_reviewed' => 1, 'untrusted' => []]);
}

it('says nothing while the catalogue review is in date', function () {
    Notification::fake();
    createUser(1, createBusiness('admin'), true, true);
    reviewedDaysAgo(10);

    $this->artisan('catalogue:review-reminder')->assertSuccessful();

    Notification::assertNothingSent();
});

it('would be a disaster if a catalogue never reviewed went unmentioned, or reached anyone but admins', function () {
    Notification::fake();
    $business = createBusiness('admin');
    $admin = createUser(1, $business, true, true);
    $customer = createUser(2, $business, false, true);

    $this->artisan('catalogue:review-reminder')->expectsOutput('Told 1 admins.')->assertSuccessful();

    Notification::assertSentTo($admin, CatalogueReviewOverdueEmail::class, fn ($n) => $n->days === null);
    Notification::assertNotSentTo($customer, CatalogueReviewOverdueEmail::class);
});

it('nags once the interval has passed and reports how late', function () {
    Notification::fake();
    $admin = createUser(1, createBusiness('admin'), true, true);
    reviewedDaysAgo(200);

    $this->artisan('catalogue:review-reminder')->assertSuccessful();

    Notification::assertSentTo($admin, CatalogueReviewOverdueEmail::class, fn ($n) => $n->days === 200 && $n->interval === 92);
});

it('words the overdue email for a catalogue never reviewed and one gone stale', function () {
    $admin = createUser(1, createBusiness('admin'), true, true);

    $never = (new CatalogueReviewOverdueEmail(null, 92))->toMail($admin);
    $stale = (new CatalogueReviewOverdueEmail(200, 92))->toMail($admin);

    expect($never->subject)->toBe('The master catalogue review is overdue')
        ->and($never->introLines)->toBe(['The master catalogue has never been reviewed.'])
        ->and($stale->introLines)->toBe(['The master catalogue was last reviewed 200 days ago; the interval is 92.'])
        ->and($stale->actionUrl)->toBe(route('admin.materials.index'))
        ->and((new CatalogueReviewOverdueEmail(1, 92))->via($admin))->toBe(['mail']);
});

it('refuses a template id that does not exist, on both template commands', function () {
    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldNotReceive('run'));

    $this->artisan('template:rerun', ['template' => 999])->expectsOutput('No such template.')->assertFailed();
    $this->artisan('template:fix-brief', ['template' => 999])->expectsOutput('No such template.')->assertFailed();
});

it('succeeds a re-run only when the round is clean, so a script can gate on it', function () {
    $template = cmdTemplate();
    $round = fn (array $a) => new TemplateReviewRound($a + ['number' => 1, 'units' => 10, 'correct' => 10, 'incorrect' => 0, 'unjudged' => 0, 'rejudged' => 2, 'error' => null]);

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()->andReturn($round([])));
    $this->artisan('template:rerun', ['template' => $template->id])
        ->expectsOutputToContain('Round 1: 10 units, 10 correct, 0 incorrect, 0 unjudged (2 judged again).')
        ->expectsOutput('Clean: the template is verified and can be released.')
        ->assertSuccessful();

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()->andReturn($round(['correct' => 8, 'incorrect' => 2])));
    $this->artisan('template:rerun', ['template' => $template->id])
        ->expectsOutput('Not clean yet.')
        ->assertFailed();

    $this->mock(TemplateReverification::class, fn ($m) => $m->shouldReceive('run')->once()->andReturn($round(['error' => 'The model timed out.'])));
    $this->artisan('template:rerun', ['template' => $template->id])
        ->expectsOutput('The model timed out.')
        ->assertFailed();
});

it('prints the fix brief for a template', function () {
    $template = cmdTemplate();

    $this->mock(App\Http\Controllers\AdminTemplateImportedRowsController::class, fn ($m) => $m->shouldReceive('payload')->once()->andReturn(['file' => 'sample.xlsx']));
    $this->mock(TemplateFixBrief::class, fn ($m) => $m->shouldReceive('build')->once()->andReturn('# Fix brief for the Assembly List'));

    $this->artisan('template:fix-brief', ['template' => $template->id])
        ->expectsOutput('# Fix brief for the Assembly List')
        ->assertSuccessful();
});

it('reports how many golden descriptors the classifier reads as a buyer would', function () {
    seedMasterMaterials();
    $golden = require base_path('tests/Fixtures/golden_descriptors.php');
    $total = count($golden['expected']) + count($golden['gaps']);

    $this->artisan('importer:eval')
        ->expectsOutputToContain("of {$total} descriptors read as a buyer would")
        ->assertSuccessful();
});
