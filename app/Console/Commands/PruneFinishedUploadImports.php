<?php

namespace App\Console\Commands;

use App\Models\UploadImport;
use Illuminate\Console\Command;

class PruneFinishedUploadImports extends Command
{
    protected $signature = 'uploads:prune-finished';

    protected $description = 'Delete the rows of uploads that finished long ago';

    /**
     * A finished upload is a status and a sentence for the page that was waiting on it, and its files
     * went when it finished. Nothing reads it after that, and left alone the table only grows.
     * Chunked by id so nothing holds the lot in memory.
     */
    public function handle(): int
    {
        $cutoff = now()->subDays((int) config('retention.housekeeping.finished_uploads_days'));
        $pruned = 0;

        UploadImport::query()
            ->where('status', UploadImport::FINISHED)
            ->where('finished_at', '<', $cutoff)
            ->chunkById(500, function ($uploads) use (&$pruned) {
                $pruned += UploadImport::query()->whereIn('id', $uploads->modelKeys())->delete();
            });

        $this->info("Pruned {$pruned} finished upload(s).");

        return self::SUCCESS;
    }
}
