<?php

use App\Notifications\TrialEndingEmail;
use App\Notifications\UploadReleasedEmail;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Delivery of these two is covered where they are sent (the trial reminder command, the attempt
 * releaser), but those tests fake the channel, so the email itself was never built. These build it.
 */

it('says how long a trial has left, in words, and when it has gone', function (?int $days, string $subject, string $line) {
    $business = createBusiness('biz1');
    $owner = createUser(1, $business, false, true);

    $mail = (new TrialEndingEmail($business, $days))->toMail($owner);
    $lines = implode(' ', $mail->introLines);

    expect($mail->subject)->toBe($subject)
        ->and($lines)->toContain($line);
})->with([
    'a week' => [7, 'Your SteelNesting trial ends in 7 days', 'Your free trial ends in 7 days.'],
    'tomorrow' => [1, 'Your SteelNesting trial ends tomorrow', 'Your free trial ends tomorrow.'],
    'today' => [0, 'Your SteelNesting trial ends today', 'Your free trial ends today.'],
    'over' => [null, 'Your SteelNesting trial has ended', 'your account is now read-only'],
]);

it('would be a disaster if the trial email’s button did not sign the owner into billing', function () {
    $business = createBusiness('biz1');
    $owner = createUser(1, $business, false, true);

    $mail = (new TrialEndingEmail($business, 3))->toMail($owner);

    expect($mail->actionText)->toBe('See plans');

    $this->get($mail->actionUrl)->assertRedirect(route('billing.index'));
    $this->assertAuthenticatedAs($owner);

    //The ended email asks for the subscription itself
    expect((new TrialEndingEmail($business, null))->toMail($owner)->actionText)->toBe('Subscribe');
});

it('sends the trial email by mail only, carrying what the delivery log needs', function () {
    $business = createBusiness('biz1');
    $owner = createUser(1, $business, false, true);
    $notification = new TrialEndingEmail($business, 5);

    //A database channel would store a type the bell draws nowhere, unread for ever
    expect($notification->via($owner))->toBe(['mail'])
        ->and($notification->toArray($owner))->toBe(['business_id' => $business->id, 'days_remaining' => 5]);
});

it('tells a customer whether their project was created or their materials added', function (bool $createdNow, string $subject, string $line) {
    $owner = createUser(1, createBusiness('biz1'), false, true);
    $project = createProject($owner);

    $mail = (new UploadReleasedEmail($project, ['bom.xlsx', 'extras.xlsx'], $createdNow))->toMail($owner);

    expect($mail->subject)->toBe($subject.$project->name)
        ->and(implode(' ', $mail->introLines))->toContain($line)
        ->and(implode(' ', $mail->introLines))->toContain('bom.xlsx, extras.xlsx');
})->with([
    'new project' => [true, 'Your project is ready: ', 'has been created with the name and dates you entered'],
    'added to existing' => [false, 'Your materials are in: ', 'have been added to'],
]);

it('would be a disaster if the upload email’s button did not sign the customer into their dashboard', function () {
    $owner = createUser(1, createBusiness('biz1'), false, true);
    $mail = (new UploadReleasedEmail(createProject($owner), ['bom.xlsx'], true))->toMail($owner);

    expect($mail->actionText)->toBe('Open the project');

    $this->get($mail->actionUrl)->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($owner);
});

it('would be a disaster if a filename could put a link in an email from us', function () {
    $owner = createUser(1, createBusiness('biz1'), false, true);
    $project = createProject($owner);
    $project->name = '[free steel](https://evil.example/p)';

    $html = (string) (new UploadReleasedEmail($project, ['[click here](https://evil.example/f) www.evil.example'], false))
        ->toMail($owner)->render();

    //The only link in the email is the signed-in button
    preg_match_all('/href="([^"]+)"/', $html, $found);
    $hosts = collect($found[1])->map(fn ($u) => parse_url($u, PHP_URL_HOST))->unique()->values()->all();

    expect($html)->not->toContain('href="https://evil')
        ->and($html)->not->toContain('href="http://www.evil')
        ->and($hosts)->toBe([parse_url(config('app.url'), PHP_URL_HOST)]);
});

it('sends the upload email by mail only, naming the project and files', function () {
    $owner = createUser(1, createBusiness('biz1'), false, true);
    $project = createProject($owner);
    $notification = new UploadReleasedEmail($project, ['bom.xlsx'], true);

    expect($notification->via($owner))->toBe(['mail'])
        ->and($notification->toArray($owner))->toBe(['project_id' => $project->id, 'files' => ['bom.xlsx']]);
});
