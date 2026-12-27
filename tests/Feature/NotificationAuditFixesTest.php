<?php

use App\Models\Project;
use App\Notifications\ProjectTentativeDateCheckEmail;
use App\Notifications\TrialEndingEmail;
use App\Services\NotificationImplementations\NotificationMaterialsDateImplementation;
use App\Support\MailText;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

function tentativeProject(App\Models\User $user, int $ageDays): Project
{
    $project = createProject($user);
    $project->forceFill(['tentative' => true, 'created_at' => now()->subDays($ageDays)])->save();

    return $project;
}

it('would be a disaster if a project were asked about its tentative date the hour it was created', function () {
    $user = createUser(1, createBusiness('fresh'), false, true);
    tentativeProject($user, 0);

    Notification::fake();
    (new NotificationMaterialsDateImplementation)->hourlyCheck();

    Notification::assertNothingSent();
});

it('asks about a date that is still tentative after two days', function () {
    $user = createUser(1, createBusiness('aged'), false, true);
    tentativeProject($user, 3);

    Notification::fake();
    (new NotificationMaterialsDateImplementation)->hourlyCheck();

    Notification::assertSentTo($user, ProjectTentativeDateCheckEmail::class);
});

it('would be a disaster if a deactivated manager were chased about their projects', function () {
    $user = createUser(1, createBusiness('left'), false, true);
    tentativeProject($user, 3);
    $user->forceFill(['deactivated_at' => now()])->save();

    Notification::fake();
    (new NotificationMaterialsDateImplementation)->hourlyCheck();

    Notification::assertNothingSent();
});

it('sends the trial notice to the earliest user who can act on it, not a deactivated founder', function () {
    Notification::fake();

    $business = createBusiness('Founder left');
    $business->trial_ends_at = now()->addDays(5);
    $business->save();

    $founder = createUser(1, $business, false, true);
    $founder->forceFill(['deactivated_at' => now()])->save();
    $current = createUser(2, $business, false, true);

    $this->artisan('billing:trial-reminders')->assertSuccessful();

    Notification::assertSentTo($current, TrialEndingEmail::class);
    Notification::assertNotSentTo($founder, TrialEndingEmail::class);
});

it('sends one trial email, not one an hour, for a trial first seen inside every mark', function () {
    Notification::fake();

    $business = createBusiness('Short trial');
    $business->trial_ends_at = now()->addHours(30);
    $business->save();
    $owner = createUser(1, $business, false, true);

    foreach (range(1, 4) as $_) {
        $this->artisan('billing:trial-reminders');
    }

    Notification::assertSentToTimes($owner, TrialEndingEmail::class, 1);
});

it('reminds again when an admin extends the trial', function () {
    Notification::fake();

    $business = createBusiness('Extended');
    $business->trial_ends_at = now()->addDays(5);
    $business->save();
    $owner = createUser(1, $business, false, true);

    $this->artisan('billing:trial-reminders');

    $business->trial_ends_at = now()->addDays(20);
    $business->save();
    $this->artisan('billing:trial-reminders');
    $business->trial_ends_at = now()->addDays(6);
    $business->save();
    $this->artisan('billing:trial-reminders');

    Notification::assertSentToTimes($owner, TrialEndingEmail::class, 2);
});

it('would be a disaster if a project name could become a link in a mail from us', function () {
    $text = MailText::inline('Is [Renew](https://evil.example) or www.evil.example ok?');

    expect($text)->not->toContain('](')
        ->and($text)->not->toContain('https:')
        ->and($text)->not->toContain('www.');

    $html = (string) Illuminate\Mail\Markdown::parse($text);
    expect($html)->not->toContain('<a ');
});

it('does not let a read-only account lock in a date through the bell', function () {
    $business = createBusiness('lapsed');
    $user = createUser(1, $business, false, true);
    $project = tentativeProject($user, 3);

    $business->forceFill(['trial_ends_at' => now()->subDays(10)])->save();

    $notification = $user->notifications()->create([
        'id' => (string) Illuminate\Support\Str::uuid(),
        'type' => ProjectTentativeDateCheckEmail::class,
        'data' => ['project_id' => $project->id],
    ]);

    $this->actingAs($user)->post(route('mark.notification.status'), ['id' => $notification->id, 'status' => 'GREEN']);

    expect((bool) $project->fresh()->tentative)->toBeTrue();
});

it('records a send that failed, so the delivery log can tell it from one never attempted', function () {
    $user = createUser(1, createBusiness('bounced'), false, true);
    $notification = new App\Notifications\RegistrationAttemptedEmail;
    $notification->id = (string) Illuminate\Support\Str::uuid();

    event(new Illuminate\Notifications\Events\NotificationFailed($user, $notification, 'mail', ['message' => 'Connection refused']));

    $row = App\Models\NotificationDelivery::query()->firstOrFail();
    expect($row->status)->toBe('failed')
        ->and($row->channel)->toBe('mail')
        ->and($row->failure)->toContain('Connection refused');
});

it('gives a reminder\'s claim back when its queued job finally fails', function () {
    $user = createUser(1, createBusiness('claim'), false, true);
    $project = tentativeProject($user, 3);
    $notification = new ProjectTentativeDateCheckEmail($project, $user, 'x');

    (new App\Services\NotificationService)->notifyOnce($user, $notification, $project->id, now()->addDay());
    expect($notification->claimKey)->not->toBeNull()
        ->and(Illuminate\Support\Facades\Cache::has($notification->claimKey))->toBeTrue();

    $notification->failed(new RuntimeException('boom'));

    expect(Illuminate\Support\Facades\Cache::has($notification->claimKey))->toBeFalse();
});
