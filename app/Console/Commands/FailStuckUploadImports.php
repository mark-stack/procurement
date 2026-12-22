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

    public function handle(): int
    {
        $cutoff = now()->subMinutes((int) $this->option('minutes'));
        $support = config('env.admin_email');
        $count = 0;

        UploadImport::query()
            ->where('status', '!=', UploadImport::FINISHED)
            ->where('created_at', '<', $cutoff)
            ->each(function (UploadImport $upload) use ($support, &$count) {
                logger()->error('An upload import was stuck and has been closed', [
                    'upload_import_id' => $upload->id,
                    'status' => $upload->status,
                    'stage' => $upload->stage,
                ]);

                $upload->finish(false, "Something went wrong reading that spreadsheet. Please email the file to {$support} and we will look at it.");
                $count++;
            });

        $this->info("Closed {$count} stuck upload(s).");

        return self::SUCCESS;
    }
}
