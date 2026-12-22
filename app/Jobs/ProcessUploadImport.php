<?php

namespace App\Jobs;

use App\Models\Project;
use App\Models\UploadImport;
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

    public function handle(UploadImporter $importer): void
    {
        $upload = UploadImport::query()->with(['user', 'project'])->find($this->uploadImportId);

        if ($upload === null || $upload->isFinished()) {
            return;
        }

        $upload->markRunning();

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

            $this->undo($upload, $project);

            $upload->finish(false, $this->supportMessage());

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
        $upload = UploadImport::query()->with('project')->find($this->uploadImportId);

        if ($upload === null || $upload->isFinished()) {
            return;
        }

        report($e);

        if ($upload->project !== null) {
            $this->undo($upload, $upload->project);
        }

        $upload->finish(false, $this->supportMessage());
    }

    private function retires(UploadImport $upload): ?Project
    {
        return $upload->retires_project_id !== null
            ? Project::query()->find($upload->retires_project_id)
            : null;
    }

    /**
     * A new project that imported nothing is not left behind to hold its name. One that had
     * something imported before the failure is a real project with a short list, and is left.
     */
    private function undo(UploadImport $upload, Project $project): void
    {
        if ($upload->kind === UploadImport::KIND_NEW_PROJECT && $project->rawMaterialQuotes()->doesntExist()) {
            foreach ($project->materialListFiles()->get() as $materialListFile) {
                $materialListFile->deleteWithRows($upload->user->business);
            }

            $project->delete();
        }
    }

    private function supportMessage(): string
    {
        $supportEmail = config('env.admin_email');

        return "Something went wrong reading that spreadsheet. Please email the file to {$supportEmail} and we will look at it.";
    }
}
