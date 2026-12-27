<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * An upload of material lists that is being, or has been, imported. See the migration for why it
 * exists.
 *
 * @property list<array{path: string, name: string, mime: string|null}> $files
 */
class UploadImport extends Model
{
    public const KIND_NEW_PROJECT = 'new_project';

    public const KIND_ADD_MATERIALS = 'add_materials';

    public const QUEUED = 'queued';

    public const RUNNING = 'running';

    public const FINISHED = 'finished';

    public const STAGE_READING = 'reading';

    public const STAGE_LEARNING = 'learning';

    public const STAGE_IMPORTING = 'importing';

    public const STAGE_FINISHING = 'finishing';

    private const DISK = 'local';

    protected $guarded = [];

    /**
     * Whose test mode made this, for SandboxCleaner. No scope: a queue worker and an admin both have
     * to read these rows whichever mode they are in.
     */
    protected static function booted(): void
    {
        static::creating(function (self $row): void {
            $row->sandbox_user_id ??= \App\Sandbox\Sandbox::ownerId();
        });
    }

    protected function casts(): array
    {
        return [
            'files' => 'array',
            'succeeded' => 'boolean',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /**
     * Accept these uploads: keep each where a worker can reach it, and write the row that says so.
     *
     * The files have to be kept because the request that received them is over by the time the
     * worker runs, and the temp files PHP handed it go with the request.
     *
     * @param  list<UploadedFile>  $files
     */
    public static function accept(string $kind, User $user, Project $project, array $files, ?Project $retires = null): self
    {
        $upload = self::create([
            'user_id' => $user->id,
            'project_id' => $project->id,
            'kind' => $kind,
            'files' => [],
            'retires_project_id' => $retires?->id,
        ]);

        $kept = [];

        try {
            foreach ($files as $i => $file) {
                $path = Storage::disk(self::DISK)->putFileAs(
                    'upload-imports/'.$upload->id,
                    $file,
                    $i.'.'.(strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION)) === 'xls' ? 'xls' : 'xlsx'),
                );

                //false is the disk refusing quietly; kept as a path it would fail later, somewhere nobody is looking
                if ($path === false) {
                    throw new \RuntimeException('The upload could not be written to disk.');
                }

                $kept[] = ['path' => $path, 'name' => $file->getClientOriginalName(), 'mime' => $file->getClientMimeType()];
            }
        } catch (\Throwable $e) {
            //Nothing will ever pick this row up, and a half-kept upload is litter
            $upload->discardFiles();
            $upload->delete();

            throw $e;
        }

        $upload->update(['files' => $kept]);

        return $upload;
    }

    /**
     * The kept files as uploads again, which is what everything downstream of a request takes.
     *
     * @return list<UploadedFile>
     */
    public function uploadedFiles(): array
    {
        return array_map(
            fn (array $file) => new UploadedFile(Storage::disk(self::DISK)->path($file['path']), $file['name'], $file['mime'], null, true),
            $this->files,
        );
    }

    public function isFinished(): bool
    {
        return $this->status === self::FINISHED;
    }

    /**
     * Take the upload for this worker, unless somebody has already closed it.
     *
     * A compare-and-set rather than an update of whatever this instance last read: the stuck-upload
     * sweeper can finish an upload - and delete its project - between the worker loading the row and
     * calling this, and a plain update turned that FINISHED row back into RUNNING.
     *
     * @return bool Whether this caller now holds it
     */
    public function markRunning(): bool
    {
        $claimed = self::query()
            ->whereKey($this->id)
            ->where('status', '!=', self::FINISHED)
            ->update(['status' => self::RUNNING, 'started_at' => now()]);

        if ($claimed === 0) {
            return false;
        }

        $this->refresh();

        return true;
    }

    /**
     * Say where the import has got to. Best effort: a progress note must never be the reason an
     * import fails, so a write that does not go through is dropped.
     */
    public function reportStage(string $stage, ?string $detail = null): void
    {
        try {
            $this->update(['stage' => $stage, 'detail' => $detail !== null ? mb_substr($detail, 0, 250) : null]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Close it, once. The first caller to get here - the job, its failed() hook or the sweeper - writes
     * the outcome; a later one finds it closed and leaves the first answer standing.
     *
     * @return bool Whether this call was the one that closed it
     */
    public function finish(bool $succeeded, ?string $message): bool
    {
        $closed = self::query()
            ->whereKey($this->id)
            ->where('status', '!=', self::FINISHED)
            ->update(['status' => self::FINISHED, 'succeeded' => $succeeded, 'message' => $message, 'finished_at' => now()]);

        if ($closed === 0) {
            return false;
        }

        $this->refresh();
        $this->discardFiles();

        return true;
    }

    /**
     * The kept copies, once nothing needs them. The importer keeps its own copy of any file that
     * imported - see MaterialListFile::record - so these are only ever working files.
     */
    /**
     * Undo what a failed import left, and say whether anything real was kept.
     *
     * A new project that imported nothing is not left behind to hold its name. One that had
     * something imported before the failure is a real project with a short list, and is left -
     * which the customer is then told, rather than being told it failed outright.
     *
     * @return bool Whether a partly imported project was left in place
     */
    public function undoFailedImport(): bool
    {
        $project = $this->project;

        if ($project === null || $this->kind !== self::KIND_NEW_PROJECT) {
            return false;
        }

        if ($project->rawMaterialQuotes()->doesntExist()) {
            foreach ($project->materialListFiles()->get() as $materialListFile) {
                $materialListFile->deleteWithRows($this->user->business);
            }

            $project->delete();

            return false;
        }

        return true;
    }

    /**
     * What a customer is told when the import broke part way.
     */
    public static function failureMessage(bool $keptPartial): string
    {
        $support = config('env.admin_email');

        return $keptPartial
            ? "Part of that upload was imported before something went wrong, so the project has some of your materials but probably not all of them. Please check it against your spreadsheet, and email the file to {$support} so we can finish it."
            : "Something went wrong reading that spreadsheet. Please email the file to {$support} and we will look at it.";
    }

    public function discardFiles(): void
    {
        Storage::disk(self::DISK)->deleteDirectory('upload-imports/'.$this->id);
    }
}
