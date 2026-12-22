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

        foreach ($files as $i => $file) {
            $path = Storage::disk(self::DISK)->putFileAs(
                'upload-imports/'.$upload->id,
                $file,
                $i.'.'.(strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION)) === 'xls' ? 'xls' : 'xlsx'),
            );

            $kept[] = ['path' => $path, 'name' => $file->getClientOriginalName(), 'mime' => $file->getClientMimeType()];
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

    public function markRunning(): void
    {
        $this->update(['status' => self::RUNNING, 'started_at' => now()]);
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

    public function finish(bool $succeeded, ?string $message): void
    {
        $this->update(['status' => self::FINISHED, 'succeeded' => $succeeded, 'message' => $message, 'finished_at' => now()]);

        $this->discardFiles();
    }

    /**
     * The kept copies, once nothing needs them. The importer keeps its own copy of any file that
     * imported - see MaterialListFile::record - so these are only ever working files.
     */
    public function discardFiles(): void
    {
        Storage::disk(self::DISK)->deleteDirectory('upload-imports/'.$this->id);
    }
}
