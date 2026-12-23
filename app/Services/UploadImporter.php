<?php

namespace App\Services;

use App\Enums\TemplateLearningEnums;
use App\Jobs\SuggestReadingsForUnclassifiedLines;
use App\Models\MaterialListFile;
use App\Models\Project;
use App\Models\UploadImport;
use App\Models\User;
use App\PrerequisiteConditions\PrerequisiteConditions;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Reads the uploaded material lists into a project, writing a template for any we have none for.
 *
 * This is what ProjectController::store and ProductController::store each did inline, in the
 * request. It is here so a worker can do it: nothing in it knows about a request, a redirect or a
 * flash - it answers with an UploadOutcome and the caller says it however it needs to.
 *
 * Nothing here is wrapped in a transaction as a whole, deliberately. Learning makes two calls to a
 * model, and a transaction held open across an outbound HTTP call is a database connection pinned
 * to somebody else's API; each file's own import has the transaction it needs.
 */
class UploadImporter
{
    /** The record kept for the file importFile() last imported, so a caller can ask what came of it */
    private ?MaterialListFile $lastImported = null;

    public function __construct(
        private readonly CsvService $csv = new CsvService,
        private readonly TableEndReader $tableEnds = new TableEndReader,
    ) {}

    /**
     * Import into a project that was just created for these lists, discarding it if nothing imports.
     *
     * @param  array<int, UploadedFile>  $files
     * @param  Project|null  $retires  The finished job whose name this one took, retired once this one has earned it
     * @param  (callable(string, ?string): void)|null  $progress  Told which stage the import has reached
     */
    public function intoNewProject(Project $project, array $files, User $user, ?Project $retires = null, ?callable $progress = null): UploadOutcome
    {
        $progress ??= fn () => null;
        $progress(UploadImport::STAGE_READING, count($files) > 1 ? count($files).' files' : $files[0]->getClientOriginalName());

        $supportEmail = config('env.admin_email');
        $learner = app(TemplateLearningService::class);

        /*
         * Matched against the templates of whoever the project belongs to, named here rather than left
         * to the signed-in user: this runs in a queue worker, where nobody is signed in, and a null
         * user matched no template at all - so a layout the business already had was "learned" again
         * and refused as a duplicate of itself.
         */
        $read = (new TemplateService)->readFiles($files, $project->user);

        //Refused before the project was created, in the request; reached only if a file changed under us
        //The ones refused on size say so, with their numbers: "could not read" would send them off to support
        $unreadable = array_map(
            fn ($name, $index) => isset($read['tooLarge'][$index]) ? $read['tooLarge'][$index].' - split it into smaller lists' : $name,
            $read['unreadable'],
            array_keys($read['unreadable']),
        );

        /*
         * The spreadsheets we could read and had no template for.
         *
         * Each one is described, tested against itself and recorded if it passes - see
         * TemplateLearningService - and then re-read, because a template that now exists is a template
         * detection will find.
         *
         * A file this cannot write a template for is reported as a failure below, the same as one that
         * threw: the customer is told we have it and are dealing with it, which is true - the attempt
         * is recorded and an admin has been emailed.
         */
        $unlearnable = [];

        /*
         * How many files this upload will try to write a template for. Each is two calls to a model
         * and a full extraction, so five unknown formats in one upload is minutes of somebody's
         * quota. The rest are told to send them on their own, which is a promise the next upload
         * can keep.
         */
        $learningBudget = (int) config('templates.learning.max_files_per_upload');

        foreach ($read['unmatched'] as $index => $name) {
            if ($learningBudget-- <= 0) {
                $unlearnable[$name] = "We could not read {$name} along with the other files in this upload. Please upload it on its own.";

                continue;
            }

            $progress(UploadImport::STAGE_LEARNING, $name);

            $learning = $learner->learn($files[$index], $project);

            if (! $learning->learned()) {
                $unlearnable[$name] = $learning->message;

                continue;
            }

            //Already read once, for the match that failed
            $detected = $this->csv->detectTables($read['sheets'][$index], $project->user);

            if ($detected === []) {
                /*
                 * A template was written and then found nothing in the file it was written for. It
                 * should not be reachable, since the template was tested against this very file moments
                 * ago, which is exactly why it is worth reporting rather than passing over.
                 */
                report(new RuntimeException(sprintf(
                    'Template %d was recorded for "%s" and then detected nothing in it.',
                    $learning->template->id,
                    $name,
                )));

                $unlearnable[$name] = "We have read {$name} and saved how to read it, but it did not import. We are looking at it.";

                continue;
            }

            $read['tables'][$index] = $detected;
        }

        $failedFiles = $unreadable;

        //The same file twice in one upload: an earlier file of this upload that is byte for byte this one
        $seenHashes = [];

        $position = 0;
        $total = count($read['tables']);

        foreach ($read['tables'] as $index => $detectedTables) {
            $position++;
            $progress(UploadImport::STAGE_IMPORTING, $files[$index]->getClientOriginalName().($total > 1 ? " ({$position} of {$total})" : ''));

            $hash = MaterialListFile::hashOf($files[$index]);

            if ($hash !== null && in_array($hash, $seenHashes, true)) {
                $failedFiles[] = $files[$index]->getClientOriginalName().' (a copy of another file in this upload)';

                continue;
            }

            $seenHashes[] = $hash;

            $failure = $this->importFile($files[$index], $detectedTables, $read['sheets'][$index] ?? null, $project, $user);

            if ($failure) {
                $failedFiles[] = $files[$index]->getClientOriginalName();
            }
        }

        /*
         * Nothing extracted. The template matched and no exception was thrown, but not a single row
         * produced a material. Without this the project is a success and the user is handed an empty
         * BOM with no explanation.
         */
        if ($project->rawMaterialQuotes()->count() === 0) {
            //Any copy kept of the uploads: the rows cascade off the project and the files on disk do not
            foreach ($project->materialListFiles()->get() as $materialListFile) {
                $materialListFile->deleteWithRows($user->business);
            }

            //Discard the empty shell so the user can retry with the same name
            $project->delete();

            /*
             * The learning message in preference to the support one, where there is a learning message
             * to give. It says we have the file and are dealing with it, which is true and is the
             * opposite of what the support line asks of them - we already have it, an admin has been
             * emailed, and asking them to send it in would be asking for a second copy.
             */
            if ($unlearnable !== []) {
                return UploadOutcome::refused($this->unlearnableMessage($unlearnable));
            }

            return UploadOutcome::refused(count($failedFiles) > 0
                ? "We couldn't read ".implode(', ', $failedFiles).". Please email the file to {$supportEmail} so we can take a look."
                : "No materials could be matched from the uploaded file. Please email it to {$supportEmail} so we can take a look.");
        }

        /*
         * Something imported. The BOM opens either way - a file that failed outright is named there,
         * alongside the individual rows that could not be used. A file we could not write a template
         * for is in here too: from the BOM's point of view it is the same thing as one that threw.
         */
        $notImported = [...$failedFiles, ...array_keys($unlearnable)];

        if (count($notImported) > 0) {
            $project->recordUnimportedItems([], [], $notImported);
        }

        $progress(UploadImport::STAGE_FINISHING, null);

        SuggestReadingsForUnclassifiedLines::dispatch($project->id);

        /*
         * The finished project that was carrying this name, retired now the new one has earned it.
         *
         * Down here rather than beside the create: a project that imports nothing is deleted above so
         * the name can be retried, and retiring somebody's old job as a side effect of an upload that
         * then failed would be a change they never asked for and never saw. Re-asked rather than
         * trusted: the answer was worked out before any of the importing above.
         */
        if ($retires !== null && (new PrerequisiteConditions)->markProjectDone($user, $retires)) {
            $retires->done = true;
            $retires->save();
        }

        return UploadOutcome::imported($project->id);
    }

    /**
     * Import one more list onto a project that already has materials, or none.
     */
    public function ontoProject(Project $project, UploadedFile $file, User $user, ?callable $progress = null): UploadOutcome
    {
        $progress ??= fn () => null;
        $progress(UploadImport::STAGE_READING, $file->getClientOriginalName());

        $learner = app(TemplateLearningService::class);

        /*
         * Matched against the templates of the business whose project this is, which is the business
         * whose spreadsheet it is - a colleague's project, uploaded on their behalf, is theirs.
         */
        $read = (new TemplateService)->readFiles([$file], $project->user);

        if ($read['tooLarge'] !== []) {
            return UploadOutcome::refused('That file is too large to import: '.implode(', ', $read['tooLarge']).'. Split it into smaller lists and upload them separately.');
        }

        if ($read['unreadable'] !== []) {
            return UploadOutcome::refused('That file could not be read as a spreadsheet. If it opens for you, saving it again as .xlsx and uploading that usually fixes it.');
        }

        //The same bytes again would ask for the same steel twice, and every row of it would be valid
        if (MaterialListFile::alreadyUploadedTo($project, $file)) {
            return UploadOutcome::refused($file->getClientOriginalName().' has already been uploaded to this project, so it was not imported again.');
        }

        $detected = $read['tables'][0] ?? [];
        $sheet = $read['sheets'][0] ?? null;

        //Learning happens outside any transaction: two model calls and a full extraction, tens of seconds
        if ($detected === []) {
            $progress(UploadImport::STAGE_LEARNING, $file->getClientOriginalName());
        }

        $learning = $detected === [] ? $learner->learn($file, $project) : null;

        if ($learning?->learned()) {
            //A template that now exists is a template detection will find
            $detected = $this->csv->detectTables($read['sheets'][0], $project->user);
        }

        /*
         * Still nothing, which means learning ran and failed - or was never asked, which is only
         * possible if nothing was detected before it either. The sentence comes from the result where
         * there is one, because it says we have the file and are dealing with it.
         */
        if ($detected === []) {
            return UploadOutcome::refused($learning === null ? $this->supportMessage() : ($learning->outcome?->customerMessage([$file->getClientOriginalName()]) ?? $learning->message));
        }

        $progress(UploadImport::STAGE_IMPORTING, $file->getClientOriginalName());

        if ($this->importFile($file, $detected, $sheet, $project, $user)) {
            return UploadOutcome::refused($this->supportMessage());
        }

        /*
         * A file that read, matched a template and added nothing - every line unclassified, unmatched
         * or unreadable. Told as a success it sends the customer off believing the steel is on the
         * job. Taken off again, so the same file can be uploaded once it is fixed (an identical copy
         * is refused), and the lines it could not use stay listed on the project.
         */
        if ($this->lastImported !== null && $this->lastImported->rawMaterialQuotes()->doesntExist()) {
            $this->lastImported->deleteWithRows($user->business);

            //The skipped lines are the ones worth a suggested reading
            SuggestReadingsForUnclassifiedLines::dispatch($project->id);

            return UploadOutcome::refused($file->getClientOriginalName().' was read, but none of its lines could be added to this project. The lines that were skipped, and why, are listed on the project - fix them in the sheet and upload it again.');
        }

        $progress(UploadImport::STAGE_FINISHING, null);

        SuggestReadingsForUnclassifiedLines::dispatch($project->id);

        //Only when a template was just written for this file is anything said: see TemplateLearningResult
        return $learning?->learned()
            ? UploadOutcome::importedWith($project->id, $learning->message)
            : UploadOutcome::imported($project->id);
    }

    /**
     * One file's detected tables, kept and imported in a transaction of their own.
     *
     * The spreadsheet itself is recorded first, with every row about to be produced pointing back
     * at it - outside the transaction, because it writes to the disk as well as the database and a
     * rolled-back row would leave the file behind it orphaned. A file that fails leaves nothing
     * behind: the copy and its rows are taken off again.
     *
     * Admins get the exception, because a broken extraction is theirs to read.
     *
     * @param  array<int, array<string, mixed>>  $detectedTables
     * @param  array<int, array<int, mixed>>|null  $sheet  The rows the tables were detected in
     * @return bool Whether the file failed
     */
    private function importFile(UploadedFile $file, array $detectedTables, ?array $sheet, Project $project, User $user): bool
    {
        //Outside the transaction: it may make a model call, and the answer is only ever a longer table
        if ($sheet !== null) {
            $detectedTables = $this->tableEnds->extend($detectedTables, $sheet, $project->user->business_id);
        }

        //Said, not guessed at: nothing past the first sheet is read
        $ignoredSheets = SheetReader::otherSheetsWithData($file);

        $this->lastImported = null;

        try {
            $materialListFile = MaterialListFile::record($file, $project, $user);
            $this->lastImported = $materialListFile;
        } catch (UniqueConstraintViolationException) {
            //Another upload of the same bytes to this project got in first; it is theirs to import
            return true;
        }

        try {
            DB::transaction(fn () => $this->csv->processTemplate($detectedTables, $project, $materialListFile));

            if ($ignoredSheets !== []) {
                $project->refresh();
                $project->recordUnimportedItems([], [], [], [], [], [], [], [sprintf(
                    '%s has more sheets (%s) that were not read - only the first sheet is imported. Upload each sheet as its own file if they hold materials',
                    $file->getClientOriginalName(),
                    implode(', ', $ignoredSheets),
                )]);
            }

            return false;
        } catch (Throwable $e) {
            report($e);

            //Nothing came of it, so nothing is listed as having come of it
            $materialListFile->deleteWithRows($user->business);

            if ($user->isAdmin()) {
                throw $e;
            }

            return true;
        }
    }

    /**
     * What to tell a customer whose every file was one we could not write a template for.
     *
     * Names the files: the one sentence used to be the first file's, whichever it was and however
     * many had failed. Files that failed for the same generic reason are said once, together; one
     * with its own message (the over-budget one, "saved but did not import") keeps it.
     *
     * @param  array<string, string>  $unlearnable  Message by file name
     */
    private function unlearnableMessage(array $unlearnable): string
    {
        $byCase = [];
        $own = [];

        foreach ($unlearnable as $name => $message) {
            $case = collect(TemplateLearningEnums::cases())->first(fn ($c) => $c->customerMessage() === $message);

            if ($case === null) {
                $own[] = $message;

                continue;
            }

            $byCase[$case->value][] = $name;
        }

        $parts = [];

        foreach ($byCase as $case => $names) {
            $parts[] = TemplateLearningEnums::from($case)->customerMessage($names);
        }

        return implode(' ', [...$parts, ...$own]);
    }

    private function supportMessage(): string
    {
        $supportEmail = config('env.admin_email');

        return "Something went wrong reading that spreadsheet. Please email the file to {$supportEmail} and we will look at it.";
    }
}
