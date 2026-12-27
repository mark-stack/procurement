<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Takes the stored files behind a row away when the row goes, and only if it really went.
 *
 * Rows that hang off a parent cascade in the database, which fires no model events, so a file kept by
 * a cascaded row would be left on the disk with nothing pointing at it - and since retention is
 * enumerated from rows, nothing could ever dispose of it either. The paths are read in `deleting`,
 * while the rows still exist, and removed in `deleted`.
 *
 * `deleted` and not `deleting` for the second half because DB::afterCommit runs at once when no
 * transaction is open: registered from `deleting` it ran before the DELETE did, so a delete that
 * then failed on a foreign key had already lost its files.
 */
class FilesFollowingRows
{
    /** @var array<string, array{0: string, 1: list<string>}> */
    private static array $held = [];

    /**
     * @param  list<string>  $paths
     */
    public static function hold(Model $model, string $disk, array $paths): void
    {
        $paths = array_values(array_filter($paths));

        if ($paths !== []) {
            self::$held[self::key($model)][] = [$disk, $paths];
        }
    }

    public static function release(Model $model): void
    {
        $held = self::$held[self::key($model)] ?? null;

        unset(self::$held[self::key($model)]);

        if ($held === null) {
            return;
        }

        DB::afterCommit(function () use ($held): void {
            foreach ($held as [$disk, $paths]) {
                Storage::disk($disk)->delete($paths);
            }
        });
    }

    private static function key(Model $model): string
    {
        return $model::class.':'.$model->getKey();
    }
}
