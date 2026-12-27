<?php

namespace App\Console\Commands;

use App\Models\UploadImport;
use Illuminate\Console\Command;

/**
 * Ends the uploads a customer is still watching a spinner for after nothing could be working on them.
 *
 * Two ways to get here: no queue worker is running, so the job was never picked up, or a worker was
 * killed mid-import. Either way the page polls forever. This says so, and logs it where someone
 * will see it - a queue that is not being worked is the operator's problem, not the customer's.
 */
class FailStuckUploadImports extends Command
{
    protected $signature = 'uploads:fail-stuck {--minutes=20 : How long an import may go without finishing}';

    protected $description = 'Finish uploads that have been queued or running for too long, so their page stops waiting';

    private function workerHoldingAJob(\Illuminate\Support\Carbon $cutoff): bool
    {
        $table = config('queue.connections.database.table', 'jobs');

        if (config('queue.default') !== 'database' || ! \Illuminate\Support\Facades\Schema::hasTable($table)) {
            return false;
        }

        return \Illuminate\Support\Facades\DB::table($table)->where('reserved_at', '>=', $cutoff->getTimestamp())->exists();
    }

    public function handle(): int
    {
        $cutoff = now()->subMinutes((int) $this->option('minutes'));
        $count = 0;

        /*
         * Queued ones are measured from when they were accepted: a healthy queue picks one up in
         * seconds, so twenty minutes unclaimed means nobody is working. Running ones are measured
         * from when they started - waiting behind other imports is not the import being stuck.
         */
        /*
         * A worker that started something inside the window is alive, so what is queued behind it is
         * waiting its turn, not abandoned. Closing those told a customer their upload had failed and
         * undid it, minutes before the worker reached it.
         */
        $workerAlive = UploadImport::query()
                ->where('status', UploadImport::RUNNING)
                ->where('started_at', '>=', $cutoff)
                ->exists()
            //An import finished inside the window was worked by somebody, just now
            || UploadImport::query()->where('finished_at', '>=', $cutoff)->exists()
            //Or a worker is holding any job at all - the queue is shared with mail, reminders and rescue calls
            || $this->workerHoldingAJob($cutoff);

        UploadImport::query()
            ->with(['project', 'user'])
            ->where('status', '!=', UploadImport::FINISHED)
            ->where(fn ($q) => $q
                ->where(fn ($q) => $q->where('status', UploadImport::RUNNING)->where('started_at', '<', $cutoff))
                ->when(! $workerAlive, fn ($q) => $q->orWhere(fn ($q) => $q->where('status', '!=', UploadImport::RUNNING)->where('created_at', '<', $cutoff))))
            ->each(function (UploadImport $upload) use (&$count) {
                //Re-read: it may have finished between the query and here, and undoing a finished import deletes its project
                $upload->refresh();

                if ($upload->isFinished()) {
                    return;
                }

                logger()->error('An upload import was stuck and has been closed', [
                    'upload_import_id' => $upload->id,
                    'status' => $upload->status,
                    'stage' => $upload->stage,
                ]);

                //Undone as the job itself would: an empty project left behind keeps its name taken
                $upload->finish(false, UploadImport::failureMessage($upload->undoFailedImport()));
                $count++;
            });

        $this->info("Closed {$count} stuck upload(s).");

        return self::SUCCESS;
    }
}
