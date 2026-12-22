<?php

namespace App\Services;

use RuntimeException;

/**
 * A second reader of where a table ends.
 *
 * CsvService decides a table has ended by a rule - the check column is blank, stays blank, and
 * nothing below reads as a material - and a rule that has to work on every layout is wrong on some.
 * The failure has no symptom: the rows below the gap are never read, the import reports success, and
 * the quote is short. CsvService::withPossiblyMissed() already notices when lines below a table
 * still read as steel. This is what it does about it.
 *
 * A model is shown the rows around where the table stopped and asked one question: does the table
 * carry on, and from which row. What it is trusted with is that answer, and nothing else:
 *
 *  - It is only asked when the cross-check has found lines below that read as steel, so a table that
 *    ended where it should costs nothing.
 *  - The row it names must be below the table, close enough to be the same table, and must read as a
 *    material to the ordinary classifier. A model that names a heading is ignored.
 *  - It does not supply any row. The template reads the rows from there, exactly as it read the ones
 *    above, so a wrong answer can add lines the classifier then sorts, and cannot add a figure.
 *  - What was read past a gap is said so - see Project::unimportedItems()['extended'].
 *
 * Every way it can fail leaves the table as the rule left it.
 */
class TableEndReader
{
    /** How many times one table may be read on: a sheet with more gaps than this has another problem. */
    private const MAX_RESUMES = 3;

    /** How far below the last row the model is shown, and how far down it may name a row. */
    private const WINDOW_ROWS = 40;

    private const MAX_COLUMNS = 14;

    private const MAX_CELL_CHARACTERS = 40;

    private readonly AnthropicService $anthropic;

    public function __construct(
        ?AnthropicService $anthropic = null,
        private readonly CsvService $csv = new CsvService,
        private readonly DataClassificationService $classifier = new DataClassificationService,
    ) {
        $this->anthropic = $anthropic ?? app(AnthropicService::class);
    }

    /**
     * @param  array<int, array<string, mixed>>  $tables  As CsvService::detectedTables() returns them
     * @param  array<int, array<int, mixed>>  $sheet  The rows they were detected in
     * @param  int|null  $businessId  Whose daily allowance a model call is taken from; null is unmetered
     * @return array<int, array<string, mixed>>
     */
    public function extend(array $tables, array $sheet, ?int $businessId = null): array
    {
        if (! config('anthropic.table_end.enabled') || ! $this->anthropic->isConfigured()) {
            return $tables;
        }

        foreach (array_keys($tables) as $key) {
            for ($round = 0; $round < self::MAX_RESUMES; $round++) {
                if (($tables[$key]['possibly_missed'] ?? []) === []) {
                    break;
                }

                if (! AnthropicBudget::spend($businessId)) {
                    break 2;
                }

                $resumeIndex = $this->whereItCarriesOn($tables[$key], $sheet);

                if ($resumeIndex === null) {
                    break;
                }

                $before = count($tables[$key]['data']);
                $tables[$key] = $this->csv->resumeTable($tables[$key], $sheet, $resumeIndex);
                $added = count($tables[$key]['data']) - $before;

                if ($added === 0) {
                    break;
                }

                $tables[$key]['extended'] = [
                    ...($tables[$key]['extended'] ?? []),
                    sprintf('%d line(s) from row %d were read on past a gap in the table', $added, $resumeIndex + 1),
                ];

                //What is still missed, now that more of the sheet has been taken. Only the cross-check's own
                //lists are rebuilt, so the note above survives it.
                $tables = $this->csv->withPossiblyMissed($sheet, $tables);
            }
        }

        return $tables;
    }

    /**
     * The row index the table carries on at, or null where it does not or the answer cannot be used.
     *
     * @param  array<string, mixed>  $table
     * @param  array<int, array<int, mixed>>  $sheet
     */
    private function whereItCarriesOn(array $table, array $sheet): ?int
    {
        $indexes = array_column($table['data'], 'index');
        $last = $indexes === [] ? $table['first_data_row'] - 1 : max($indexes);

        try {
            $answer = $this->anthropic->structuredJson(
                'table_end',
                $this->schema(),
                $this->instructions(),
                $this->window($table, $sheet, $last),
                (int) config('anthropic.table_end.timeout'),
                $this->anthropic->lightModel(),
            );
        } catch (RuntimeException) {
            return null;
        }

        $row = $answer['resume_row'] ?? null;

        if (($answer['table_continues'] ?? false) !== true || ! is_int($row)) {
            return null;
        }

        //Rows are shown to the model as a person counts them in the sheet, which is one more than the index
        $index = $row - 1;

        if ($index <= $last || $index > $last + self::WINDOW_ROWS || ! array_key_exists($index, $sheet)) {
            return null;
        }

        //The classifier has to agree that what is there is a material: the model names a place, not a fact
        $cell = $sheet[$index][$table['check_column']] ?? null;

        return trim((string) $cell) !== '' && $this->classifier->findProductConfigFromText((string) $cell) !== null
            ? $index
            : null;
    }

    /**
     * The heading, the last few rows read, and the rows below - as the model is shown them.
     *
     * @param  array<string, mixed>  $table
     * @param  array<int, array<int, mixed>>  $sheet
     */
    private function window(array $table, array $sheet, int $last): string
    {
        $headingIndex = $table['first_data_row'] - ($table['spec']['OffsetFromHeaderToFirstDataRow'] ?? 1);

        $wanted = [$headingIndex];

        for ($i = max($table['first_data_row'], $last - 2); $i <= $last; $i++) {
            $wanted[] = $i;
        }

        $wanted[] = null; //The gap

        for ($i = $last + 1; $i <= $last + self::WINDOW_ROWS; $i++) {
            $wanted[] = $i;
        }

        $lines = [];

        foreach ($wanted as $index) {
            if ($index === null) {
                $lines[] = '... (the table was read down to the row above, and stopped here) ...';

                continue;
            }

            if (array_key_exists($index, $sheet)) {
                $lines[] = $this->line($index, $sheet[$index]);
            }
        }

        return sprintf(
            "The table's materials are in column %s. Row numbers are the sheet's own.\n\n%s",
            $this->columnLetter((int) $table['check_column']),
            implode("\n", $lines),
        );
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function line(int $index, array $row): string
    {
        $cells = [];

        foreach (array_slice($row, 0, self::MAX_COLUMNS, true) as $column => $value) {
            $text = trim((string) $value);

            if ($text !== '') {
                $cells[] = $this->columnLetter((int) $column).'="'.mb_substr($text, 0, self::MAX_CELL_CHARACTERS).'"';
            }
        }

        return sprintf('R%d: %s', $index + 1, $cells === [] ? '(blank)' : implode(' ', $cells));
    }

    private function columnLetter(int $index): string
    {
        $letters = '';

        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters;
    }

    private function instructions(): string
    {
        return <<<'TEXT'
You help a steel fabricator's software read a bill of materials from a spreadsheet. You are shown the
heading of a table, the last rows the software read, a marker where it stopped, and the rows below.

Decide whether the SAME table carries on below where the software stopped - for example after a run of
blank rows, a page break, a group heading or a subtotal - or whether what is below is something else, such
as a footer, a total, a note, or a different table.

If the table carries on, give the number of the first row below the gap that holds a material, using the
row numbers shown. If it does not, say so and give no row. Do not answer for rows you cannot see.
TEXT;
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'table_continues' => ['type' => 'boolean'],
                'resume_row' => ['type' => ['integer', 'null'], 'description' => "The sheet's row number of the first material below the gap, or null."],
                'reason' => ['type' => 'string', 'description' => 'One short sentence.'],
            ],
            'required' => ['table_continues', 'resume_row', 'reason'],
            'additionalProperties' => false,
        ];
    }
}
