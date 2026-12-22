<?php

namespace App\Console\Commands;

use App\Models\UploadImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Notices that nothing is working the queue, before a customer has waited twenty minutes to be told.
 *
 * Imports, the suggested-readings job and the stuck-upload sweeper all assume a running
 * `queue:work` and `schedule:run`. Neither failing has a symptom of its own: the upload page spins.
 * This asks the two questions that tell them apart, and logs an error - which is what an
 * error-tracker or a log alert is watching for - when the answer is bad.
 *
 * php artisan imports:check            (scheduled every five minutes)
 */
class CheckImportQueue extends Command
{
    protected $signature = 'imports:check {--minutes=5 : How long a job or an upload may sit unclaimed}';

    protected $description = 'Check that a queue worker is picking up uploads, and say so loudly if not';

    public function handle(): int
    {
        $problems = [];

        if (config('queue.default') === 'sync') {
            $this->info('Queue is sync: imports run inside the request, so there is no worker to check.');

            return self::SUCCESS;
        }

        $cutoff = now()->subMinutes((int) $this->option('minutes'));

        $waiting = UploadImport::query()->where('status', UploadImport::QUEUED)->where('created_at', '<', $cutoff)->count();

        if ($waiting > 0) {
            $problems[] = "{$waiting} upload(s) have been queued for more than {$this->option('minutes')} minutes - is `queue:work` running?";
        }

        if (config('queue.default') === 'database' && Schema::hasTable(config('queue.connections.database.table', 'jobs'))) {
            $old = DB::table(config('queue.connections.database.table', 'jobs'))
                ->whereNull('reserved_at')
                ->where('available_at', '<', $cutoff->getTimestamp())
                ->count();

            if ($old > 0) {
                $problems[] = "{$old} queued job(s) have been waiting to start for more than {$this->option('minutes')} minutes.";
            }
        }

        if (! filled(config('anthropic.key'))) {
            $problems[] = 'ANTHROPIC_API_KEY is not set: an upload in a layout we have no template for cannot be learned.';
        }

        foreach ($problems as $problem) {
            logger()->error('Import queue check: '.$problem);
            $this->error($problem);
        }

        if ($problems === []) {
            $this->info('The import queue is being worked.');
        }

        return $problems === [] ? self::SUCCESS : self::FAILURE;
    }
}
