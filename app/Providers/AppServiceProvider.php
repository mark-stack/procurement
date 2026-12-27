<?php

namespace App\Providers;

use App\Models\MaterialCertificate;
use App\Models\Order;
use App\Models\Piece;
use App\Models\Product;
use App\Models\Template;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Vite::prefetch(concurrency: 3);

        /*
         * A reminder whose queued send has failed for good gives its once-per-window claim back, so the
         * next hourly run tries again instead of waiting out the window. See ClaimedReminder.
         */
        \Illuminate\Support\Facades\Queue::failing(function (\Illuminate\Queue\Events\JobFailed $event): void {
            try {
                $command = unserialize($event->job->payload()['data']['command'] ?? '', ['allowed_classes' => true]);

                if ($command instanceof \Illuminate\Notifications\SendQueuedNotifications
                    && property_exists($command->notification, 'claimKey')
                    && filled($command->notification->claimKey)) {
                    \Illuminate\Support\Facades\Cache::forget($command->notification->claimKey);
                }
            } catch (\Throwable) {
                //Best effort: a listener on the failure path must never be the next failure
            }
        });

        /*
         * Exception detail is for the developer's screen and nobody else's. APP_DEBUG=true in
         * production puts the stack trace, the source around each frame, the request body and every
         * environment value (database password, APP_KEY, API keys) on the page of whoever triggers a
         * 500. .env.example ships with it on for local work, so a deploy that copies the example
         * would expose all of that. Production overrides it off, and says so in the log so the
         * misconfiguration gets fixed rather than hidden.
         */
        if (app()->isProduction() && config('app.debug')) {
            config(['app.debug' => false]);

            \Illuminate\Support\Facades\Log::critical('APP_DEBUG was true in production and has been forced off. Set APP_DEBUG=false in the environment.');
        }

        /*
         * A stack trace records the arguments of every frame, and a frame such as Hash::check or
         * attempt() holds a plaintext password. Traces reach the log file, failed_jobs and Telescope,
         * so argument capture is switched off outside local development.
         */
        if (! app()->environment('local')) {
            ini_set('zend.exception_ignore_args', '1');
        }

        /*
         * Passwords. An account here opens a company's cutting lists, so production wants twelve
         * characters that are not in a known breach. The breach check calls out to a third party, so
         * it is production only; everywhere else keeps the eight-character minimum.
         */
        Password::defaults(fn () => app()->isProduction()
            ? Password::min(12)->uncompromised()
            : Password::min(8));

        /*
         * Uploads per business per hour. Keyed on the business, not the person or the address: the
         * cost is the business's, and a trial account is made for nothing. Generous for real use - a
         * drawing office uploads a handful of lists an hour - and a wall for a loop.
         */
        RateLimiter::for('uploads', fn (Request $request) => Limit::perHour((int) config('templates.import.uploads_per_hour'))
            ->by('uploads:'.($request->user()->business_id ?? $request->ip())));

        /*
         * No listener is registered here, and that is the point of the comment.
         *
         * Event::listen(Verified::class, AnnounceVerifiedColleague::class) stood here, described as
         * registered by hand because discovery might be off. Discovery is on - it is the framework
         * default for app/Listeners, and `artisan event:list` showed Verified resolving to
         * AnnounceVerifiedColleague twice - so the line was a second registration of a listener that
         * was already registered, and handle() ran twice per verification. Nothing came of it only
         * because NotificationNewColleagueImplementation::hasBeenNotified() keys on the new user's id
         * and refused the second announcement.
         *
         * It cost something the day RecordNotificationDelivery was added: a log of what was sent,
         * registered the same careful way, wrote every row twice, and "we emailed them twice" is a
         * claim that log exists to make truthfully.
         *
         * So discovery is the one mechanism now. Both listeners are found by their handle()
         * type-hint - App\Listeners\AnnounceVerifiedColleague on Verified,
         * App\Listeners\RecordNotificationDelivery on NotificationSent - and a listener added to
         * app/Listeners needs nothing here. Check with `artisan event:list`, which is what would have
         * answered this question in the first place.
         */

        /*
         * Short names for the models the change log records, so record_changes.record_type holds
         * "order" rather than "App\Models\Order".
         *
         * The log outlives the code. A class that moves namespace takes every row pointing at it with
         * it, and the one table that must survive a refactor is the one an auditor reads.
         *
         * morphMap, NOT enforceMorphMap, and User is deliberately absent from it. Laravel's own
         * notifications table is polymorphic on the same mechanism, and a dozen places in this
         * application compare notifiable_type to the literal string "App\Models\User" - enforcing a
         * map would reject that column outright, and mapping User would change what new notification
         * rows store while those comparisons went on looking for the class name.
         */
        Relation::morphMap([
            'order' => Order::class,
            'piece' => Piece::class,
            'material_certificate' => MaterialCertificate::class,
            'product' => Product::class,
            'template' => Template::class,
            'business' => \App\Models\Business::class,
        ]);
    }
}
