<?php

namespace App\Services;

use App\Models\MaterialListFile;
use App\Models\Piece;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * Reads a stored spreadsheet again with the code as it is now.
 *
 * Two uses, one reading. dryRun() does it for a template's sample inside a transaction that is always
 * rolled back, against a scratch project, so verifying a fix never touches a customer's materials.
 * apply() does it for real on a customer's list: the file's rows are replaced by what the current code
 * reads, and the difference is returned so the customer can be told exactly what changed.
 *
 * apply() refuses a list with anything on a batch, quote or order: that steel is a commitment to a
 * supplier, and a reading change must not move under it.
 */
class TemplateReread
{
    public function __construct(
        private readonly CsvService $csv = new CsvService,
        private readonly TableEndReader $tableEnds = new TableEndReader,
        private readonly ProductService $products = new ProductService,
    ) {}

    /**
     * Run $inspect against the state the sample would be in if it were imported now, then undo it all.
     *
     * @param  callable(MaterialListFile): mixed  $inspect  Given the scratch copy of the file, while its rows exist
     */
    public function dryRun(MaterialListFile $sample, callable $inspect): mixed
    {
        $owner = $sample->project->user;

        DB::beginTransaction();

        try {
            $scratch = Project::create([
                'user_id' => $owner->id,
                'name' => 'Template re-run '.uniqid(),
                'tentative' => true,
            ]);

            //Same path, no copy: the row is undone with the transaction and the stored file is never touched
            $file = MaterialListFile::create([
                'project_id' => $scratch->id,
                'user_id' => $sample->user_id,
                'original_filename' => $sample->original_filename,
                'mime_type' => $sample->mime_type,
                'size_bytes' => $sample->size_bytes,
                'content_hash' => $sample->content_hash,
                'path' => $sample->path,
            ]);

            $this->import($file, $scratch, $owner);

            return $inspect($file);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Replace a customer's list with the current reading.
     *
     * @return array{changes: array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}}|array{skipped: string}
     */
    public function apply(MaterialListFile $file): array
    {
        if (! $file->isDownloadable()) {
            return ['skipped' => 'its spreadsheet is no longer kept'];
        }

        if (! $file->isDeletable()) {
            return ['skipped' => 'some of it is already on a batch, quote or order'];
        }

        $project = $file->project;
        $before = $this->snapshot($file);

        DB::transaction(function () use ($file, $project) {
            $ids = $file->rawMaterialQuotes()->pluck('id');
            Piece::query()->whereIn('raw_material_quote_id', $ids)->delete();
            RawMaterialQuote::query()->whereIn('id', $ids)->delete();

            $this->import($file, $project, $project->user);
        });

        return ['changes' => $this->diff($before, $this->snapshot($file))];
    }

    /**
     * What a file's rows read as, by sheet row: the thing a customer would notice changing.
     *
     * @return array<int, array<string, mixed>>
     */
    public function snapshot(MaterialListFile $file): array
    {
        return $file->rawMaterialQuotes()->orderBy('csv_index')->orderBy('id')->get()
            ->mapWithKeys(function (RawMaterialQuote $row) {
                $general = $this->products->decodeProductMatches($row->general_product_matches)['results'] ?? [];

                return [(int) $row->csv_index + 1 => [
                    'sheet_row' => (int) $row->csv_index + 1,
                    'description' => (string) $row->description,
                    'reading' => count($general) === 1 ? $this->products->getDerivedProductLabel($general[0]) : (count($general).' possible products'),
                    'quantity' => (float) $row->sub_qty,
                    'length' => (float) $row->length_required,
                ]];
            })->all();
    }

    /**
     * @param  array<int, array<string, mixed>>  $before
     * @param  array<int, array<string, mixed>>  $after
     * @return array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}
     */
    public function diff(array $before, array $after): array
    {
        $changed = [];

        foreach ($after as $row => $now) {
            $was = $before[$row] ?? null;

            if ($was !== null && ($was['reading'] !== $now['reading'] || $was['quantity'] !== $now['quantity'] || $was['length'] !== $now['length'])) {
                $changed[] = ['sheet_row' => $row, 'description' => $now['description'], 'was' => $was['reading'], 'now' => $now['reading']];
            }
        }

        return [
            'added' => array_values(array_diff_key($after, $before)),
            'removed' => array_values(array_diff_key($before, $after)),
            'changed' => $changed,
        ];
    }

    private function import(MaterialListFile $file, Project $project, User $owner): void
    {
        $upload = new UploadedFile($file->disk()->path((string) $file->path), $file->original_filename, null, null, true);

        $read = (new TemplateService)->readFiles([$upload], $owner);
        $tables = $read['tables'][0] ?? [];

        if ($tables === []) {
            throw new \RuntimeException('No template of this business reads '.$file->original_filename.' now.');
        }

        if (($read['sheets'][0] ?? null) !== null) {
            $tables = $this->tableEnds->extend($tables, $read['sheets'][0], $owner->business_id);
        }

        $this->csv->processTemplate($tables, $project, $file);
    }
}
