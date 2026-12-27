<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\UploadImport;
use App\Sandbox\Sandbox;
use App\Services\UploadImporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Imports an accepted upload and records what came of it, for the page that is waiting to hear.
 *
 * Whatever happens, the upload ends FINISHED with a sentence: a customer is watching a spinner on
 * the strength of this row, so a job that dies without writing it is the one outcome that cannot be
 * allowed. An exception is reported, the work is undone as far as the importer undoes it, and the
 * customer is told what the synchronous import used to tell them.
 */
class ProcessUploadImport implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    //Learning a template and importing is minutes; a worker's default is not enough, and a retry is a second round of model calls
    public int $timeout = 900;

    public int $tries = 1;

    public function __construct(public readonly int $uploadImportId) {}

    /**
     * One import of an upload at a time, whatever the queue believes about a slow one.
     * A second copy is dropped, not retried: the first is still writing the project.
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('upload-import-'.$this->uploadImportId))->expireAfter($this->timeout + 60)->dontRelease()];
    }

    /**
     * Whose sandbox this upload was made in, read off the row itself: a worker has no logged-in user,
     * so without this it sees live projects only and a test-mode upload is "not found".
     */
    private function owner(): ?int
    {
        return UploadImport::query()->whereKey($this->uploadImportId)->value('sandbox_user_id');
    }

    public function handle(UploadImporter $importer): void
    {
        Sandbox::runAs($this->owner(), fn () => $this->import($importer));
    }

    private function import(UploadImporter $importer): void
    {
        $upload = UploadImport::query()->with(['user', 'project'])->find($this->uploadImportId);

        if ($upload === null || $upload->isFinished()) {
            return;
        }

        //Closed between the load and now - by the sweeper, say - so there is nothing left to do
        if (! $upload->markRunning()) {
            return;
        }

        $user = $upload->user;
        $project = $upload->project;
        $files = $upload->uploadedFiles();

        if ($project === null) {
            $upload->finish(false, 'That upload could not be found. Please try again.');

            return;
        }

        $progress = fn (string $stage, ?string $detail = null) => $upload->reportStage($stage, $detail);

        try {
            $outcome = $upload->kind === UploadImport::KIND_NEW_PROJECT
                ? $importer->intoNewProject($project, $files, $user, $this->retires($upload), $progress)
                : $importer->ontoProject($project, $files[0], $user, $progress);
        } catch (Throwable $e) {
            //An admin is told the real reason, in the log where they will look for it; a customer is not
            report($e);

            $upload->finish(false, UploadImport::failureMessage($upload->undoFailedImport()));

            //In a queue the failure is the job's; inline, an admin gets the exception as they always did
            if ($user->isAdmin()) {
                throw $e;
            }

            return;
        }

        $upload->finish($outcome->succeeded, $outcome->message);
    }

    /**
     * What the worker was killed or timed out on. handle() never got to say anything.
     */
    public function failed(Throwable $e): void
    {
        Sandbox::runAs($this->owner(), fn () => $this->recordFailure($e));
    }

    private function recordFailure(Throwable $e): void
    {
        $upload = UploadImport::query()->with('project')->find($this->uploadImportId);

        if ($upload === null || $upload->isFinished()) {
            return;
        }

        report($e);

        $upload->finish(false, UploadImport::failureMessage($upload->undoFailedImport()));
    }

    private function retires(UploadImport $upload): ?Project
    {
        return $upload->retires_project_id !== null
            ? Project::query()->find($upload->retires_project_id)
            : null;
    }
}
