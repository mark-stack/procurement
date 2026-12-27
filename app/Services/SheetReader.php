<?php

namespace App\Services;

use App\Imports\ExcelImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Concerns\Import;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithReadFilter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use Maatwebsite\Excel\Facades\Excel;

/**
 * The one way a material list is read off disk.
 *
 * Excel::toArray() with nothing else loads every sheet of the workbook into memory, and four
 * places then took sheet 0 and threw the rest away. A two megabyte .xlsx is compressed - what it
 * becomes in memory is bounded by nothing but the file - so the sheet is chosen up front, and the
 * rows are counted and refused past a ceiling rather than discovered by running out of memory.
 */
class SheetReader
{
    /**
     * The first sheet's rows, indexed from zero, with the blank rows a sheet's formatting leaves
     * below its last cell taken off the end.
     *
     * Trailing blank rows are not a table's business - past the end of the sheet and a blank row
     * both mean there is nothing below - and they are the cheapest way for a small file to claim
     * a million rows.
     *
     * @return array<int, array<int, mixed>>
     *
     * @throws SheetTooLargeException
     */
    public static function firstSheet(UploadedFile|string $source): array
    {
        self::refuseOversizedBeforeLoading($source);

        $rowLimit = (int) config('templates.import.max_rows');
        $columnLimit = (int) config('templates.import.max_columns');

        /*
         * The cells past the ceilings are never loaded, whatever the header claimed. One more row and
         * column than the limit is let through, so a sheet that is over is seen to be over and refused
         * below rather than quietly cut short.
         */
        $import = new class($rowLimit, $columnLimit) implements Import, WithMultipleSheets, WithReadFilter
        {
            public function __construct(private int $rowLimit, private int $columnLimit) {}

            public function sheets(): array
            {
                return [0 => new ExcelImport];
            }

            public function readFilter(): IReadFilter
            {
                return new class($this->rowLimit, $this->columnLimit) implements IReadFilter
                {
                    public function __construct(private int $rowLimit, private int $columnLimit) {}

                    public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                    {
                        return ($this->rowLimit <= 0 || $row <= $this->rowLimit + 1)
                            && ($this->columnLimit <= 0 || Coordinate::columnIndexFromString($columnAddress) <= $this->columnLimit + 1);
                    }
                };
            }
        };

        $rows = Excel::toArray($import, $source, null, self::sniffedType($source))[0] ?? [];

        while ($rows !== [] && self::isBlank(end($rows))) {
            array_pop($rows);
        }

        $limit = $rowLimit;

        if ($limit > 0 && count($rows) > $limit) {
            //Counted only as far as the filter let it read, so what is said is "more than", not a number
            throw new SheetTooLargeException(count($rows), $limit, "more than {$limit} rows; the limit is {$limit}");
        }

        if ($columnLimit > 0) {
            foreach ($rows as $row) {
                foreach (array_slice($row, $columnLimit) as $value) {
                    if ($value !== null && trim((string) $value) !== '') {
                        throw new SheetTooLargeException(count($rows), $limit, "The sheet uses more than {$columnLimit} columns, which is more than the importer will read.");
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * What the file is, from its contents - not from the name somebody gave it.
     *
     * A real .xlsx saved as "list.xls", an old .xls renamed ".xlsx" and a file with no extension
     * all pass validation (which sniffs) and used to fail in the reader (which went by the name).
     * Null leaves the choice to the library, which is what happens for anything that is not one
     * of the two formats we accept.
     */
    private static function sniffedType(UploadedFile|string $source): ?string
    {
        $path = $source instanceof UploadedFile ? $source->getRealPath() : $source;

        if (! is_string($path) || ! is_file($path)) {
            return null;
        }

        try {
            $type = IOFactory::identify($path);
        } catch (\Throwable) {
            return null;
        }

        return in_array($type, ['Xlsx', 'Xls'], true) ? $type : null;
    }

    /**
     * The sheet's declared size, read without loading its cells.
     *
     * A 2MB .xlsx is a zip, and what it expands to is bounded by nothing but its own claims. The
     * dimension a sheet declares costs a stream of its header to read, so a sheet that claims more
     * rows than the ceiling is refused before a byte of its cells is held in memory. A file whose
     * header cannot be read this way is left to the load, which refuses it on its own terms.
     */
    private static function refuseOversizedBeforeLoading(UploadedFile|string $source): void
    {
        $limit = (int) config('templates.import.max_rows');
        $path = $source instanceof UploadedFile ? $source->getRealPath() : $source;

        if (! is_string($path) || ! is_file($path)) {
            return;
        }

        self::refuseOversizedArchive($path, $limit);

        if ($limit <= 0) {
            return;
        }

        try {
            $reader = IOFactory::createReaderForFile($path);
            $sheets = $reader->listWorksheetInfo($path);
        } catch (\Throwable) {
            return;
        }

        //Declared rows include the blank ones formatting leaves, so allow some slack before refusing
        $declared = (int) ($sheets[0]['totalRows'] ?? 0);

        if ($declared > $limit * 20) {
            throw new SheetTooLargeException($declared, $limit);
        }

        /*
         * Cells, not just rows: memory is rows times columns, and a sheet declaring a modest number of
         * rows across thousands of columns is as heavy as a tall one. The load holds every cell and
         * evaluates every formula, in a worker whose death says nothing to the customer.
         */
        $cells = $declared * (int) ($sheets[0]['totalColumns'] ?? 0);
        $cellLimit = (int) config('templates.import.max_cells');

        if ($cellLimit > 0 && $cells > $cellLimit) {
            throw new SheetTooLargeException($declared, $limit, sprintf(
                'The sheet is %d rows by %d columns, which is more than the %d cells the importer will read.',
                $declared,
                $sheets[0]['totalColumns'],
                $cellLimit,
            ));
        }
    }

    /**
     * An .xlsx is a zip, and a zip says how big each entry will be before any of it is inflated.
     * Summed here, so a small file that expands into gigabytes is refused before the load tries.
     */
    private static function refuseOversizedArchive(string $path, int $rowLimit): void
    {
        $limit = (int) config('templates.import.max_uncompressed_mb') * 1024 * 1024;

        if ($limit <= 0 || ! class_exists(\ZipArchive::class)) {
            return;
        }

        $zip = new \ZipArchive;

        //Not a zip (an old .xls, or not a spreadsheet at all): the reader has its own opinion
        if ($zip->open($path) !== true) {
            return;
        }

        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $total += (int) ($zip->statIndex($i)['size'] ?? 0);
        }

        $zip->close();

        if ($total > $limit) {
            throw new SheetTooLargeException(0, $rowLimit, sprintf('The workbook expands to %d MB, which is more than the %d MB the importer will read.', intdiv($total, 1048576), intdiv($limit, 1048576)));
        }
    }

    /**
     * Whether the file can be opened as a spreadsheet and is not absurdly large, found out from its
     * header alone - no cell is loaded. This is all a web request needs to know before handing an
     * upload to a worker, which does the real read.
     *
     * @throws SheetTooLargeException
     * @throws \Throwable Whatever the reader says when the file is not a spreadsheet
     */
    public static function isOpenable(UploadedFile|string $source): void
    {
        $path = $source instanceof UploadedFile ? $source->getRealPath() : $source;

        $sheets = IOFactory::createReaderForFile($path)->listWorksheetInfo($path);

        if ($sheets === []) {
            throw new \Maatwebsite\Excel\Exceptions\NoSheetsFoundException('The workbook has no sheets.');
        }

        self::refuseOversizedBeforeLoading($source);
    }

    /**
     * The names of the sheets after the first that have anything on them.
     *
     * Only the first sheet is ever read, and a workbook with a sheet per assembly imports one
     * assembly and says it succeeded. Header-only, so it costs nothing.
     *
     * @return list<string>
     */
    public static function otherSheetsWithData(UploadedFile|string $source): array
    {
        $path = $source instanceof UploadedFile ? $source->getRealPath() : $source;

        if (! is_string($path) || ! is_file($path)) {
            return [];
        }

        try {
            $sheets = IOFactory::createReaderForFile($path)->listWorksheetInfo($path);
        } catch (\Throwable) {
            return [];
        }

        return collect($sheets)->skip(1)
            ->filter(fn (array $sheet) => $sheet['totalRows'] > 1 || $sheet['totalColumns'] > 1)
            ->pluck('worksheetName')
            ->values()
            ->all();
    }

    /** @param  array<int, mixed>  $row */
    private static function isBlank(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }
}
