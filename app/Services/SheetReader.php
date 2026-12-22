<?php

namespace App\Services;

use App\Imports\ExcelImport;
use Illuminate\Http\UploadedFile;
use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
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
        $import = new class implements Import, WithMultipleSheets
        {
            public function sheets(): array
            {
                return [0 => new ExcelImport];
            }
        };

        $rows = Excel::toArray($import, $source)[0] ?? [];

        while ($rows !== [] && self::isBlank(end($rows))) {
            array_pop($rows);
        }

        $limit = (int) config('templates.import.max_rows');

        if ($limit > 0 && count($rows) > $limit) {
            throw new SheetTooLargeException(count($rows), $limit);
        }

        return $rows;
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
