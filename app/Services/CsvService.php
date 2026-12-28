<?php

namespace App\Services;

use App\Enums\MeasurementUnitEnums;
use App\Enums\NestingEnums;
use App\Formatters\NestingFormatter;
use App\Models\Business;
use App\Models\ImportRun;
use App\Models\MaterialListFile;
use App\Models\Project;
use App\Models\RawMaterialQuote;
use App\Models\Template;
use App\Models\User;
use App\Notifications\AdminUnfoundItems;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class CsvService
{
    /*
     * How far past a blank check cell to look for the table carrying on. Wide enough to step over
     * the spacer rows and the group headings a grouped report puts between its bands, narrow enough
     * that the next thing down the sheet is not read as part of this table.
     */
    private const FINISH_LOOKAHEAD_ROWS = 6;

    /*
     * How many rows together count as the table carrying on rather than as a footer line. A
     * materials table is a run of rows; "End of report" and a total are one line each.
     */
    private const FINISH_RESUMES_AFTER_ROWS = 2;

    /**
     * Whether a check cell's text reads as a material, by the text itself. One classifier and one
     * answer per distinct string: the end-of-table rule asks this of the same handful of footer
     * lines over and over, and findProductConfigFromText() scores every product category each time.
     *
     * @var array<string, bool>
     */
    private array $readsAsMaterial = [];

    /**
     * Every table this user's templates find in an uploaded sheet.
     *
     * This was processCsv(), which detected, imported and then built the RedirectResponse for both
     * outcomes. Detecting is now asked on its own because the answer "nothing matched" has stopped
     * being the end of the story: ProductController takes that answer to TemplateLearningService,
     * which writes a template for the file if it can, and then asks this again. A method that
     * imported and redirected in the same breath had nowhere to put that step.
     *
     * validateTemplateExists() was deleted alongside it. It was this question with the answer
     * flattened to a bool, and nothing had called it since templates started driving detection.
     *
     * @param  array<int, array<int, mixed>>  $csvArray
     * @param  User|null  $user  Whose templates to match against. Null means whoever is signed in,
     *                           which is right for an upload and wrong wherever the file belongs to
     *                           somebody else - a colleague's project, uploaded on their behalf. The
     *                           two only ever differ inside one business today, so this is here to
     *                           stop that being load bearing.
     * @return array<int, array<string, mixed>>
     */
    public function detectTables(array $csvArray, ?User $user = null): array
    {
        return $this->detectedTables($csvArray, $this->eligibleTables($user));
    }

    public function eligibleTables(?User $user = null): array
    {
        /**
         * Single purpose: the templates this user's uploads are matched against.
         *
         * These used to be the entries in config/TableTemplates.php, filtered by comparing the
         * user's email domain to each entry's "ownerDomain". They are now rows an admin records
         * on the templates screen, filtered by who the row belongs to - so adding a customer's
         * spreadsheet is a form submission rather than a deploy.
         *
         * detectionSpec() hands back the same array shape the config did, which is why nothing
         * below this line had to change. See Template::detectionSpec().
         */
        return Template::query()
            ->eligibleFor($user ?? auth()->user())
            ->detectable()
            //Detection order decides which template a file reports as matching first
            ->orderBy('id')
            ->get()
            ->map(fn (Template $template) => $template->detectionSpec())
            /*
             * detectable() asks the two questions a query can - is there an anchor, are there
             * labels - and detectionSpec() asks the third, which needs the cells read: a row with
             * no cell reference at all has no first row of data and describes no table. It cannot
             * be saved through the form, but it can be written directly, and an empty spec reaching
             * headerStartIndex() is an "undefined array key" on a customer's upload.
             */
            ->filter(fn (array $spec) => $spec !== [])
            ->values()
            ->all();
    }

    /**
     * @param  MaterialListFile|null  $materialListFile  The upload these tables were detected in, so
     *                                                   every row it produces can be traced back to
     *                                                   it and the whole file taken off again as one
     *                                                   thing. Null only where there is no file to
     *                                                   name - the example lists, and the tests that
     *                                                   import an array directly.
     */
    public function processTemplate(
        array $detectedTables,
        Project $project,
        ?MaterialListFile $materialListFile = null,
    ): void {
        /**
         * Single purpose: extract the materials from all the tables detected
         */

        //Services
        $dataClassificationService = new DataClassificationService;

        //Prerequisite variables
        $user = $project->user;
        $business = $user->business;

        foreach ($detectedTables as $tableInstance) {
            $rows = $tableInstance['data'];

            //Sense checks
            //$productService->senseChecks(); //todo incomplete

            /*
             * A "derive a description when the column is blank" branch used to sit at the
             * top of this loop. getTableData() never emits a row with a blank description
             * (it is the condition for keeping the row at all), so it was unreachable -
             * and had it ever run it fed that same blank description to the classifier,
             * so the category it derived the label from was always null. Templates with
             * no description column use "compoundDescription" instead, which is built in
             * getTableData() where the sheet is still in reach.
             */
            $rowDataWithGeneralProductMatches = [];
            foreach ($rows as $row) {
                /*
                 * Find general product matches, with the row's own material and grade columns.
                 *
                 * They used to be read off the sheet, stored on the row and then read by nothing:
                 * matching was done on the description alone, so a Tekla export carrying "310UB40"
                 * in Profile and "GRADE 350" in Grade was matched against the catalogue with no
                 * grade at all.
                 *
                 * They fill gaps rather than overrule, and the surface column counts only for a bought
                 * coating (not PAINTED) - see DataClassificationService::findGeneralProductMatchesFromText(),
                 * which is where both of those decisions are written down.
                 */
                $generalProductMatches = $dataClassificationService->findGeneralProductMatchesFromText(
                    $row['description'],
                    $project->user,
                    [
                        'material' => $row['material'] ?? null,
                        'grade' => $row['grade'] ?? null,
                        'surface' => $row['surface'] ?? null,
                    ],
                    true,
                );

                /*
                 * A standard size the catalogue lacks is stocked here, before anything is said to be
                 * missing, so the row imports against it and not into the "not found" list. Off
                 * unless config('catalogue.proposals.enabled') - see CatalogueProposer for what it
                 * will and will not add.
                 */
                if ($generalProductMatches['results'] === []
                    && app(CatalogueProposer::class)->proposeFor($row['description'], [
                        'material' => $row['material'] ?? null,
                        'grade' => $row['grade'] ?? null,
                        'surface' => $row['surface'] ?? null,
                    ], $project) > 0) {
                    $generalProductMatches = $dataClassificationService->findGeneralProductMatchesFromText(
                        $row['description'],
                        $project->user,
                        [
                            'material' => $row['material'] ?? null,
                            'grade' => $row['grade'] ?? null,
                            'surface' => $row['surface'] ?? null,
                        ],
                        true,
                    );
                }

                //Nothing carries the column's coating and none could be stocked: match without it
                if ($generalProductMatches['results'] === []) {
                    $generalProductMatches = $dataClassificationService->findGeneralProductMatchesFromText(
                        $row['description'],
                        $project->user,
                        [
                            'material' => $row['material'] ?? null,
                            'grade' => $row['grade'] ?? null,
                            'surface' => $row['surface'] ?? null,
                        ],
                    );
                }

                /*
                 * Check for user-custom products.
                 */
                $customProductMatches = $dataClassificationService->findCustomProductMatches(
                    $row['description'],
                    $project->user,
                );

                /*
                 * Append to row
                 */
                $append = $row;
                $append['generalProductMatches'] = $generalProductMatches;
                $append['customProductMatches'] = $customProductMatches;
                $rowDataWithGeneralProductMatches[] = $append;
            }

            //Save user material list
            $this->saveRawMaterialQuoteData(
                $rowDataWithGeneralProductMatches,
                $project,
                $business,
                $materialListFile,
                $outcome,
            );

            $possiblyMissed = $tableInstance['possibly_missed'] ?? [];
            $noDescription = $tableInstance['no_description'] ?? [];
            $extended = $tableInstance['extended'] ?? [];

            //After the save, whose forgetImportedItems() would otherwise be the first to see them
            $extended = [...$extended, ...$this->skippedSteel($tableInstance['skipped'] ?? [])];

            if ($possiblyMissed !== [] || $noDescription !== [] || $extended !== []) {
                $project->refresh();
                $project->recordUnimportedItems([], [], [], [], $possiblyMissed, $noDescription, [], $extended);

                $this->shield(['possiblyMissed' => $possiblyMissed, 'noDescription' => $noDescription, 'extended' => $extended]);
            }

            $run = ImportRun::create([
                'project_id' => $project->id,
                'material_list_file_id' => $materialListFile?->id,
                'template_id' => $tableInstance['template_id'] ?? null,
                'rows_seen' => $outcome['seen'],
                'rows_imported' => $outcome['imported'],
                'rows_unclassified' => $outcome['unclassified'],
                'rows_not_found' => $outcome['not_found'],
                'rows_other_plan' => $outcome['other_plan'],
                'rows_could_not_be_read' => $outcome['could_not_be_read'],
                'rows_possibly_missed' => count($possiblyMissed),
                'rows_no_description' => count($noDescription),
            ]);

            //Reported, not refused: the import is as good as it was, and somebody should look at the template
            if ($run->hasDrifted()) {
                //And said to the customer, who is the one person certain to look at this project
                $project->refresh();
                $project->recordUnimportedItems([], [], [], [], [], [], [], [sprintf(
                    'Far fewer lines were read from %s than from earlier lists in this layout (%d of %d) - check it against your spreadsheet',
                    $materialListFile !== null ? $materialListFile->original_filename : 'this file',
                    $run->rows_imported,
                    $run->rows_seen,
                )]);

                Log::warning('A template kept far less of a file than it usually does', [
                    'template_id' => $run->template_id,
                    'import_run_id' => $run->id,
                    'project_id' => $project->id,
                    'rows_seen' => $run->rows_seen,
                    'rows_imported' => $run->rows_imported,
                ]);
            }
        }
    }

    /**
     * Rows the template's skip rule dropped that read as steel. A skip rule is meant for subtotals
     * and notes; one that is too greedy takes real lines with it, and nothing else would say so.
     *
     * @param  array<int, string>  $skipped
     * @return list<string>
     */
    private function skippedSteel(array $skipped): array
    {
        $classifier = new DataClassificationService;
        $steel = [];

        foreach ($skipped as $index => $description) {
            if ($classifier->findProductConfigFromText($description)) {
                $steel[] = sprintf('row %d (%s)', $index + 1, mb_strimwidth($description, 0, 40, '...'));
            }
        }

        if ($steel === []) {
            return [];
        }

        return [sprintf('%d line(s) that read as steel were skipped by this layout\'s skip rule: %s', count($steel), implode(', ', array_slice($steel, 0, 5)).(count($steel) > 5 ? ', ...' : ''))];
    }

    public function detectedTables(array $csvArray, array $eligibleTables): array
    {
        /**
         * Single purpose: detect multiple tables within this document
         */
        $tables = [];

        //Look through all rows
        foreach ($csvArray as $index => $csvRow) {
            $blankRow = count(array_filter($csvRow, function ($value) {
                return $value !== null;
            })) === 0;
            if (! $blankRow) {
                $detectTableInstances = $this->detectTable($csvArray, $csvRow, $index, $eligibleTables);
                //dd(2,$detectTableInstances);
                if (count($detectTableInstances) > 0) {
                    foreach ($detectTableInstances as $table) {
                        $tables[] = $table;
                    }
                }
            }
        }

        return $this->withPossiblyMissed($csvArray, $tables);
    }

    /**
     * How far below a table's last row to look for lines it may have stopped short of.
     * Bounded because every row looked at is a classification, and a table that ended early on a
     * very long sheet is exactly the case where there are thousands.
     */
    private const MISSED_SCAN_ROWS = 1000;

    /**
     * Rows inside the table, between its first row and its last, that carry a length and have
     * nothing in the description column.
     *
     * getTableData() keeps a row only if it has a description, which is right for a spacer and
     * wrong for the row whose description sits one column over: a template that is misaligned by
     * a column does not fail, it drops every row, and the rows it does keep are the ones where
     * the neighbouring cell happened to be filled. A row with a number where the length goes and
     * no text where the description goes is a line somebody wrote down.
     *
     * @param  array<int, array<int, mixed>>  $csvArray
     * @param  array<string, mixed>  $table
     * @param  array<int, bool>  $extracted
     * @return list<string>
     */
    private function rowsWithALengthAndNoDescription(array $csvArray, array $table, array $extracted): array
    {
        $indexes = array_column($table['data'], 'index');

        if ($indexes === [] || $table['length_column'] === null) {
            return [];
        }

        $found = [];

        for ($index = $table['first_data_row']; $index < max($indexes); $index++) {
            if (isset($extracted[$index]) || ! array_key_exists($index, $csvArray)) {
                continue;
            }

            if (! $this->checkCellBlank($csvArray, $index, $table['check_column'])) {
                continue;
            }

            $length = SheetNumber::tryFrom((string) ($csvArray[$index][$table['length_column']] ?? ''));

            if ($length !== null && $length->value > 0) {
                //Row numbers as a person counts them in the sheet, which is one more than the index
                $found[] = sprintf('row %d (length %s)', $index + 1, rtrim(rtrim(number_format($length->value, 2, '.', ''), '0'), '.'));
            }
        }

        return $found;
    }

    /**
     * This table, read on from a row further down, with what is found there added to what it had.
     *
     * The end-of-table rule is what stopped it, and a person or a model may know better where the
     * table carries on; what it does NOT get to decide is what is on that row. The template reads
     * the rows exactly as it read the ones above the gap - same columns, same skip rules, and the
     * same end-of-table rule to stop it again.
     *
     * @param  array<string, mixed>  $table
     * @param  array<int, array<int, mixed>>  $csvArray
     * @return array<string, mixed>
     */
    public function resumeTable(array $table, array $csvArray, int $resumeIndex): array
    {
        $more = $this->getTableData($csvArray, $resumeIndex, $table['header_column'], $table['spec']);

        $table['data'] = [...$table['data'], ...$more];

        return $table;
    }

    /**
     * Each table, told which lines below where it ended still read as a material.
     *
     * The end-of-table rule is a heuristic, and a table it ends too soon loses everything under
     * the gap with no exception and nothing in any list - the import reports success and the quote
     * is short. This is the cross-check the rule cannot make of itself: after every table has been
     * read, any row below one that no table took, whose check cell classifies as a material, is a
     * line somebody wrote down and nothing imported.
     *
     * Rows another table extracted are not counted against this one, so a sheet of several bands
     * does not report each band's rows as the previous band's misses.
     *
     * @param  array<int, array<int, mixed>>  $csvArray
     * @param  array<int, array<string, mixed>>  $tables
     * @return array<int, array<string, mixed>>
     */
    public function withPossiblyMissed(array $csvArray, array $tables): array
    {
        $extracted = [];

        foreach ($tables as $table) {
            foreach ($table['data'] as $row) {
                $extracted[$row['index']] = true;
            }
        }

        foreach ($tables as $key => $table) {
            $indexes = array_column($table['data'], 'index');
            $from = ($indexes === [] ? $table['first_data_row'] : max($indexes) + 1);
            $missed = [];

            for ($index = $from; $index < $from + self::MISSED_SCAN_ROWS; $index++) {
                if (! array_key_exists($index, $csvArray)) {
                    //Row indexes are contiguous off the reader, so this is the end of the sheet
                    break;
                }

                if (isset($extracted[$index])) {
                    continue;
                }

                $cell = $csvArray[$index][$table['check_column']] ?? null;

                if ($this->readsAsMaterial($cell)) {
                    $missed[] = trim((string) $cell);
                }
            }

            $tables[$key]['possibly_missed'] = array_values(array_unique($missed));
            $tables[$key]['no_description'] = $this->rowsWithALengthAndNoDescription($csvArray, $table, $extracted);
        }

        return $tables;
    }

    public function detectTable(array $csvArray, array $csvRow, int $index, array $tableOptions): array
    {
        /**
         * Single purpose: detect table within this document based on heading row match
         */
        $detectTableInstances = [];

        foreach ($tableOptions as $tableOption) {
            $headerStartIndex = $this->headerStartIndex($csvRow, $tableOption);

            //Not this template's heading row
            if ($headerStartIndex === null) {
                continue;
            }

            /*
             * Read straight off the row that matched. This used to be derived a second
             * time by searching the heading row again for the first label, through a
             * helper whose "not found" answer was array_search()'s false - quietly
             * coerced to column 0 by its int return type, so every offset in the table
             * was measured from the wrong origin.
             */
            $firstDataRowIndex = $index + $tableOption['OffsetFromHeaderToFirstDataRow'];

            $skipped = [];
            $data = $this->getTableData($csvArray, $firstDataRowIndex, $headerStartIndex, $tableOption, $skipped);

            $detectTableInstances[] = [
                'type' => $tableOption['type'],
                'data' => $data,
                'skipped' => $skipped,
                //Where the end-of-table rule looks, so detectedTables() can look past where it stopped
                'check_column' => $headerStartIndex + $tableOption['skipOrFinishCheckRelativeOffset'],
                'length_column' => isset($tableOption['LengthRelativeOffset'])
                    ? $headerStartIndex + $tableOption['LengthRelativeOffset']
                    : null,
                'first_data_row' => $firstDataRowIndex,
                'template_id' => $tableOption['id'] ?? null,
                //What it takes to read this table again from further down - see resumeTable()
                'spec' => $tableOption,
                'header_column' => $headerStartIndex,
            ];
        }

        return $detectTableInstances;
    }

    public function headerStartIndex(array $csvRow, array $tableOption): ?int
    {
        /**
         * Single purpose: the column the template's heading labels start at, or null
         * if this row is not that heading. Labels must appear in order, though not
         * necessarily side by side.
         */
        $expectedHeadingLabels = array_map(
            fn ($label) => $this->comparable($label),
            $tableOption['ExpectedHeadingLabels'],
        );

        /*
         * Cheap check before walking the row in order, which is the expensive part. It stops at the
         * first hit and builds nothing, which matters because the end-of-table rule asks this of
         * every data row of every table now - see shouldFinish() - on top of detectedTables()
         * asking it of every row of the sheet.
         */
        $carriesFirstLabel = false;

        foreach ($csvRow as $columnValue) {
            if ($this->comparable($columnValue) === $expectedHeadingLabels[0]) {
                $carriesFirstLabel = true;

                break;
            }
        }

        if (! $carriesFirstLabel) {
            return null;
        }

        //Blank cells arrive as null, which strtoupper() no longer accepts directly
        $upperRow = array_map(fn ($columnValue) => $this->comparable($columnValue), $csvRow);

        /*
         * Every column the first label appears in is tried as the start of the run, and the
         * tightest run wins.
         *
         * One pass that took the leftmost match of the first label and walked forward from there
         * used to be the whole of this. A row of "Mark, Length, Mark, Qty, Length" matched the
         * labels "Mark, Qty, Length" from column A - Mark in A, Qty in D, Length in E, in order,
         * which is what the rule asks for - and answered column A, when the heading run a person
         * reading the sheet would point at starts at column C. The anchor is the origin every
         * column offset is measured from, so answering two columns early shifts the whole table,
         * and every label had matched, so nothing about it looked wrong.
         *
         * Where more than one run is valid the labels are repeated in the row, and the shortest
         * span across them is the heading rather than the accident. A row holding each label once
         * has exactly one run, so this changes nothing for it.
         */
        $startIndex = null;
        $shortestSpan = null;

        foreach ($upperRow as $candidate => $columnValue) {
            if ($columnValue !== $expectedHeadingLabels[0]) {
                continue;
            }

            $end = $this->labelsRunFrom($upperRow, $expectedHeadingLabels, $candidate);

            if ($end === null) {
                continue;
            }

            if ($shortestSpan === null || ($end - $candidate) < $shortestSpan) {
                $startIndex = $candidate;
                $shortestSpan = $end - $candidate;
            }
        }

        return $startIndex;
    }

    /**
     * The column the last label lands in when every label appears in order at or after this
     * column, the first one being on it. Null when they do not.
     *
     * @param  array<int, string>  $upperRow
     * @param  array<int, string>  $labels
     */
    private function labelsRunFrom(array $upperRow, array $labels, int $startIndex): ?int
    {
        $labelIndex = 0;

        foreach ($upperRow as $columnIndex => $columnValue) {
            if ($columnIndex < $startIndex) {
                continue;
            }

            if ($columnValue === $labels[$labelIndex]) {
                $labelIndex++;

                //All labels matched, in order
                if ($labelIndex === count($labels)) {
                    return $columnIndex;
                }
            }
        }

        return null;
    }

    /**
     * A heading cell or a recorded label as the comparison sees it.
     *
     * Labels are compared literally - "Length (mm)" and "Length" are two different reports - and
     * that is deliberate. Leading and trailing space is not part of that: the labels are trimmed
     * on the way into the record, and SpreadsheetGrid trims every value before a sample is read or
     * described, so an untrimmed sheet cell was the one way a template could stop matching the
     * very file it was recorded from. A non-breaking space arrives out of a sheet that has been
     * through a web page or a PDF and is invisible in both.
     */
    private function comparable(mixed $value): string
    {
        return strtoupper(trim(str_replace(
            //The spaces a spreadsheet produces that are not the space key - see SheetNumber
            ["\u{a0}", "\u{2007}", "\u{2009}", "\u{202f}"],
            ' ',
            (string) $value,
        )));
    }

    public function isTableHeader(array $csvRow, array $tableOption): bool
    {
        /**
         * Single purpose: confirm if this CSV row matches a known table header
         */
        return $this->headerStartIndex($csvRow, $tableOption) !== null;
    }

    /**
     * @param  array<int, string>|null  $skipped  Filled with the descriptions of rows the skip rule dropped, by row index
     * @param-out array<int, string> $skipped
     */
    public function getTableData(array $csvArray, int $firstDataRowIndex, int $firstHeadingColumnAbsoluteIndex, array $tableOption, ?array &$skipped = null): array
    {
        $skipped = [];
        /**
         * Single purpose: return the derived table data
         */
        $tableData = [];

        //get specific indexes
        $descriptionColumnAbsoluteIndex = isset($tableOption['DescriptionRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['DescriptionRelativeOffset'])
            : null;
        $materialColumnAbsoluteIndex = isset($tableOption['MaterialRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['MaterialRelativeOffset'])
            : null;
        $gradeColumnAbsoluteIndex = isset($tableOption['GradeRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['GradeRelativeOffset'])
            : null;
        $surfaceColumnAbsoluteIndex = isset($tableOption['SurfaceRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['SurfaceRelativeOffset'])
            : null;
        $lengthRequiredColumnAbsoluteIndex = isset($tableOption['LengthRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['LengthRelativeOffset'])
            : null;
        $widthRequiredColumnAbsoluteIndex = isset($tableOption['WidthRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['WidthRelativeOffset'])
            : null;
        $subQtyColumnAbsoluteIndex = isset($tableOption['SubQtyRelativeOffset'])
            ? ($firstHeadingColumnAbsoluteIndex + $tableOption['SubQtyRelativeOffset'])
            : null;

        /*
         * The template's own "nominalUnits" is deliberately not read here. What a figure is in is
         * settled per cell by SheetNumber where the cell says, and by magnitude where it does not -
         * see normalisedLength(), which is where that decision is written down and why.
         */
        $skipOrFinishCheckColumnAbsoluteIndex = $firstHeadingColumnAbsoluteIndex + $tableOption['skipOrFinishCheckRelativeOffset'];

        //Loop through CSV
        foreach ($csvArray as $index => $csvRow) {
            //If at or below the 1st data row
            if ($index >= $firstDataRowIndex) {
                //End of table rule
                $shouldFinish = $this->shouldFinish($tableOption, $csvArray, $csvRow, $index, $skipOrFinishCheckColumnAbsoluteIndex, $descriptionColumnAbsoluteIndex);
                if ($shouldFinish) {
                    break;
                }

                //Skip rule
                $shouldSkip = $this->shouldSkip($tableOption['ShouldSkipRow'], $csvRow, $skipOrFinishCheckColumnAbsoluteIndex);

                //Description
                $compoundDescription = $this->decodeCompoundDescription($tableOption['compoundDescription'], $csvRow, $firstHeadingColumnAbsoluteIndex);
                if ($compoundDescription) {
                    $description = $compoundDescription;
                } else {
                    $description = ($descriptionColumnAbsoluteIndex !== null && isset($csvRow[$descriptionColumnAbsoluteIndex]))
                        ? $csvRow[$descriptionColumnAbsoluteIndex]
                        : null;
                }

                $description = $this->plainSpaces($description);

                /*
                 * A description of "0" is a description. It used to be tested for truthiness,
                 * so a row whose description column held nothing but a zero was dropped
                 * silently - and so was one holding "0.0", which is how some exports write an
                 * empty profile cell.
                 */
                $hasDescription = $description !== null && trim((string) $description) !== '';

                if ($shouldSkip && $hasDescription) {
                    $skipped[(int) $index] = trim((string) $description);
                }

                if (! $shouldSkip && $hasDescription) {
                    //Material
                    $material = ($materialColumnAbsoluteIndex !== null && isset($csvRow[$materialColumnAbsoluteIndex]))
                        ? $csvRow[$materialColumnAbsoluteIndex]
                        : null;

                    //Grade
                    $grade = ($gradeColumnAbsoluteIndex !== null && isset($csvRow[$gradeColumnAbsoluteIndex]))
                        ? $csvRow[$gradeColumnAbsoluteIndex]
                        : null;

                    //Surface
                    $surface = ($surfaceColumnAbsoluteIndex !== null && isset($csvRow[$surfaceColumnAbsoluteIndex]))
                        ? $csvRow[$surfaceColumnAbsoluteIndex]
                        : null;

                    /*
                     * Length and width, each with whatever unit its own cell declared.
                     *
                     * The unit travels with the figure because it is the only thing that can
                     * settle a reading the magnitude rule in normalisedLength() has to guess
                     * at: a cell that says "15mm" is 15mm, whatever a bare 15 in the same
                     * column would have been taken for.
                     */
                    $length = ($lengthRequiredColumnAbsoluteIndex !== null && isset($csvRow[$lengthRequiredColumnAbsoluteIndex]))
                        ? SheetNumber::tryFrom((string) $csvRow[$lengthRequiredColumnAbsoluteIndex])
                        : null;

                    $width = ($widthRequiredColumnAbsoluteIndex !== null && isset($csvRow[$widthRequiredColumnAbsoluteIndex]))
                        ? SheetNumber::tryFrom((string) $csvRow[$widthRequiredColumnAbsoluteIndex])
                        : null;

                    //Sub qty
                    $subQty = ($subQtyColumnAbsoluteIndex !== null && isset($csvRow[$subQtyColumnAbsoluteIndex]))
                        ? $this->getSubQty($csvRow[$subQtyColumnAbsoluteIndex])
                        : null;

                    /*
                     * A cell that says 0 is a decision the sheet made: nobody wants this line. A blank
                     * or a dash is not, and stays one (getSubQty). Told apart here, where the cell is.
                     */
                    $subQtyFigure = ($subQtyColumnAbsoluteIndex !== null && isset($csvRow[$subQtyColumnAbsoluteIndex]))
                        ? SheetNumber::tryFrom((string) $csvRow[$subQtyColumnAbsoluteIndex])
                        : null;

                    $tableData[] = [
                        'index' => $index,
                        'description' => $description,
                        'material' => $this->plainSpaces($material),
                        'grade' => $this->plainSpaces($grade),
                        'surface' => $this->plainSpaces($surface),
                        //0.0 rather than null for a cell with no number in it, as the cast used to give
                        'length_required' => $length === null ? ($lengthRequiredColumnAbsoluteIndex === null ? null : 0.0) : $length->value,
                        'width_required' => $width === null ? ($widthRequiredColumnAbsoluteIndex === null ? null : 0.0) : $width->value,
                        //What the cell itself said its figures were in, where it said anything
                        'length_units' => $length?->units,
                        'width_units' => $width?->units,
                        'sub_qty' => $subQty,
                        'quantity_is_zero' => $subQtyFigure !== null && $subQtyFigure->value <= 0,
                        //A cell with two figures in it ("4+2", "3 m 500", "6000-6500"): one was read and the rest dropped, so the line is not imported on a guess
                        'figures_ambiguous' => ($lengthRequiredColumnAbsoluteIndex !== null && isset($csvRow[$lengthRequiredColumnAbsoluteIndex]) && SheetNumber::isAmbiguous((string) $csvRow[$lengthRequiredColumnAbsoluteIndex]))
                            || ($widthRequiredColumnAbsoluteIndex !== null && isset($csvRow[$widthRequiredColumnAbsoluteIndex]) && SheetNumber::isAmbiguous((string) $csvRow[$widthRequiredColumnAbsoluteIndex]))
                            || ($subQtyColumnAbsoluteIndex !== null && isset($csvRow[$subQtyColumnAbsoluteIndex]) && SheetNumber::isAmbiguous((string) $csvRow[$subQtyColumnAbsoluteIndex])),
                        //The template has a quantity column and this row's cell holds no number: read as 1, which is a guess
                        'quantity_blank' => $subQtyColumnAbsoluteIndex !== null && $subQtyFigure === null,
                        'assembly_mark' => $this->getAssemblyMark($tableOption, $csvRow, $csvArray, $firstDataRowIndex, $firstHeadingColumnAbsoluteIndex),
                    ];
                }
            }
        }

        return $tableData;
    }

    /**
     * What was recorded for the project by this import so far, by cause.
     *
     * Project::forgetImportedItems() clears a listed line whenever a line of the same description
     * imports, which is right for a fixed line re-uploaded and wrong for a second table or file of
     * THIS import: "310UB40" with a blank length is listed, the next table imports a "310UB40" and
     * the warning was struck off. These are shielded from it.
     *
     * @var array<string, list<string>>
     */
    private array $recordedThisImport = [];

    private function shield(array $causes): void
    {
        foreach ($causes as $cause => $entries) {
            $this->recordedThisImport[$cause] = array_values(array_unique([...($this->recordedThisImport[$cause] ?? []), ...$entries]));
        }
    }

    /** "310UB40 (row 12)": which line, where the same description is on many */
    private function withRow(mixed $description, mixed $index): string
    {
        return is_numeric($index) ? trim((string) $description).' (row '.((int) $index + 1).')' : trim((string) $description);
    }

    /**
     * A cell's text with the spaces a spreadsheet and a PDF export write put back to ordinary ones.
     *
     * "310<NBSP>UB<NBSP>40" looks identical to "310 UB 40" and reads as nothing: the classifier's
     * patterns see a space, not a no-break space, so the line was listed as unclassified for a
     * reason nobody could see. Wider spaces become a space; zero-width characters and soft hyphens,
     * which have no width at all, are dropped.
     */
    private function plainSpaces(mixed $text): mixed
    {
        if (! is_string($text)) {
            return $text;
        }

        $text = preg_replace('/[\x{200B}-\x{200D}\x{2060}\x{FEFF}\x{00AD}]/u', '', $text) ?? $text;

        return preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $text) ?? $text;
    }

    /** A note on the line withdrawing it. Narrow on purpose: a false hit costs a line the customer must add back. */
    private function saysNotWanted(string $description): bool
    {
        return preg_match('/\b(?:do\s*not|don\'?t|dont)\s+(?:order|buy|supply)\b|\bnot\s+(?:required|needed|to\s+be\s+ordered)\b|\bno\s+longer\s+(?:required|needed)\b|\b(?:cancell?ed|superseded|voided|deleted|rejected|omitted)\b/i', $description) === 1;
    }

    /** Two or more sections in one cell, joined by "and", "&", "/", "+", a comma or a line break */
    private function namesSeveralSections(string $description, DataClassificationService $classifier): bool
    {
        if (preg_match('/\s+and\s+|\s*[&\/+,;]\s*|\R/i', $description) !== 1) {
            return false;
        }

        $readable = 0;

        foreach (preg_split('/\s+and\s+|\s*[&\/+,;]\s*|\R/i', $description) ?: [] as $part) {
            if (strlen(trim($part)) >= 4 && $classifier->findProductConfigFromText(trim($part))) {
                $readable++;
            }
        }

        return $readable >= 2;
    }

    public function getSubQty(?string $rawSubQty): float
    {
        /**
         * Single purpose: convert sub qty to a float. Also set "1" as default to avoid zero multiplication
         *
         * Read by SheetNumber rather than cast, because a cast stops at the first separator:
         * "1,500" cast to 1.5 and then, being neither zero nor a whole number of anything,
         * ordered one and a half of a part the sheet asked for fifteen hundred of.
         */
        $float = SheetNumber::quantity($rawSubQty);

        return $float === 0.0 ? 1.0 : $float;
    }

    public function normaliseLengthWidthRequired(?string $quantity, string $lengthWidthUnits): float
    {
        /**
         * Single purpose: the figure in a length or width cell, however it is written.
         *
         * $lengthWidthUnits is every template's "nominalUnits", and it is deliberately
         * not used here. Converting by the declared unit and then letting
         * normalisedLength() apply its "below 20 must be meters" rule would convert
         * twice: 0.015 in a meters column would become 15mm, then 15000mm. The two
         * rules cannot both be authoritative, and which one wins is a decision about
         * real steel, not a tidy-up. See normalisedLength().
         *
         * The reading itself is SheetNumber's - getTableData() asks it directly, because it
         * wants the unit the cell declared as well as the figure, and this is kept as the
         * figure on its own for anything that only needs that.
         */
        return SheetNumber::tryFrom($quantity)->value ?? 0.0;
    }

    private function rowFingerprint(mixed $description, mixed $length, mixed $width, mixed $subQty): string
    {
        return mb_strtolower(trim((string) $description)).'|'.round((float) $length, 1).'|'.round((float) $width, 1).'|'.round((float) $subQty, 3);
    }

    public function saveRawMaterialQuoteData(
        array $rows,
        Project $project,
        Business $business,
        ?MaterialListFile $materialListFile = null,
        ?array &$outcome = null,
    ): array {
        /**
         * Single purpose: save BOM row.
         *
         * $outcome, where given, is filled with how many rows went where - see ImportRun.
         * Note: "rows" at this point contains ALL rows imported
         */

        //Formatter
        $dataClassificationService = new DataClassificationService;
        $nestingFormatter = new NestingFormatter();
        $pieceService = new PieceService;

        $materialList = [];
        $itemsNotFound = [];
        $fromOtherPlan = [];
        $couldNotBeRead = [];
        $unclassified = [];
        $assumedUnits = [];
        $zeroQuantity = [];
        $implausible = [];
        $blankQuantities = 0;
        $withQuantityColumn = 0;
        $crashed = 0;
        $lastCrash = null;
        $repeated = 0;
        $seenThisFile = [];

        /*
         * What the project already holds from OTHER uploads, as description + length + width + quantity.
         * A byte-identical file is refused outright; a copy that was opened and saved again is not
         * byte-identical, and every row of it is valid, so the same steel is asked for twice. Counted
         * here and said after, never refused: two lists can honestly share a few lines.
         */
        $alreadyHeld = [];

        foreach ($project->rawMaterialQuotes()
            ->when($materialListFile, fn ($q) => $q->where(fn ($q) => $q->whereNull('material_list_file_id')->orWhere('material_list_file_id', '!=', $materialListFile->id)))
            ->get(['description', 'length_required', 'width_required', 'sub_qty']) as $held) {
            $alreadyHeld[$this->rowFingerprint($held->description, $held->length_required, $held->width_required, $held->sub_qty)] = true;
        }

        $outcome = ['seen' => count($rows), 'imported' => 0, 'unclassified' => 0, 'not_found' => 0, 'other_plan' => 0, 'could_not_be_read' => 0];
        foreach ($rows as $row) {
            /*
             * One unusable row used to take the rest of the file down with it. The
             * exception unwound this whole loop, every row below it was lost without
             * a trace, and the user was told the template had stopped auto-detecting.
             * Each row now fails on its own and is reported back by name.
             */
            try {
                //Find matching product config
                $productConfig = $dataClassificationService->findProductConfigFromText($row['description']);

                /*
                 * Not saved, and no longer silent about it. A heading or a note inside the table
                 * lands here and so does a real material whose descriptor the classifier cannot
                 * read, and from this side they are the same row. Saying so costs a harmless line
                 * for the first and is the only way anybody learns of the second.
                 */
                if(!$productConfig){
                    $unclassified[] = $row['description'];

                    continue; //don't save this row
                }

                /*
                 * A line the sheet itself says is not wanted ("DO NOT ORDER", "CANCELLED") is not
                 * ordered; and one that names two sections ("310UB40 and 250PFC") is one steel read
                 * and one dropped without a word. Both are listed instead of guessed at.
                 */
                if ($this->saysNotWanted((string) $row['description'])) {
                    $zeroQuantity[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                if ($this->namesSeveralSections((string) $row['description'], $dataClassificationService)) {
                    $couldNotBeRead[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                //Product category
                $productCategory = $productConfig['productCategory'];

                //Algo
                $algo = $productCategory
                    ? $nestingFormatter->getNestingLabelsFromProductCategory($productCategory)[0] ?? null
                    : null;

                //Supplier group belongs to current plan
                $supplierGroup = $productConfig['supplierGroup']->value;
                if (! $business->supplierGroupIsCurrentPlan($supplierGroup)) {
                    $fromOtherPlan[] = $row['description'];

                    continue; //don't save this row
                }

                //Business plan is meterage products only
                if($business->meterage_only){
                    if($algo !== NestingEnums::METERAGE->value){
                        $fromOtherPlan[] = $row['description'];

                        continue; //don't save this row
                    }
                }

                //Must have general product matches
                if(count($row['generalProductMatches']["results"]) === 0){
                    $itemsNotFound[] = $row['description'];

                    continue; //don't save this row
                }

                /**
                 * Create 'RawMaterialQuote' item
                 */
                $lengthRequired = $this->normalisedLength($algo, $row['length_required'] ?? null, $row['length_units'] ?? null);
                $widthRequired = $this->normalisedWidth($algo, $row['width_required'] ?? null, $row['width_units'] ?? null);

                //Asked for none of it, so none is bought - and said, so a typo of 0 for 10 is seen
                if ($row['quantity_is_zero'] ?? false) {
                    $zeroQuantity[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                /*
                 * A bare figure under 20 was taken as metres (see normalisedLength). Usually right;
                 * when it is not, the line is a thousand times too long, so say which ones it was.
                 */
                if ($algo !== NestingEnums::BUNDLE->value
                    && ($row['length_required'] ?? 0) > 0
                    && ($row['length_required'] ?? 0) < 20
                    && ! in_array($row['length_units'] ?? null, ['mm', 'm'], true)) {
                    $assumedUnits[] = $row['description'].' (length '.$row['length_required'].' read as metres)';
                }

                //The same assumption for a plate's width, which is as likely to be a bare figure
                if ($algo !== NestingEnums::BUNDLE->value
                    && ($row['width_required'] ?? 0) > 0
                    && ($row['width_required'] ?? 0) < 20
                    && ! in_array($row['width_units'] ?? null, ['mm', 'm'], true)) {
                    $assumedUnits[] = $row['description'].' (width '.$row['width_required'].' read as metres)';
                }

                /*
                 * Nesting can do nothing with a row whose length never made it off the
                 * sheet. A blank cell, a dash, an "N/A" and a formula that arrived as
                 * "#REF!" all reduce to 0 here, and length_required is NOT NULL - so
                 * this was the QueryException that used to end the import. Say which
                 * line it was instead.
                 */
                if ($lengthRequired === null) {
                    $couldNotBeRead[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                /*
                 * A negative length or width is a typo or a deduction, never steel to cut. It used to
                 * import at minus six thousand millimetres and be listed nowhere.
                 */
                if ($lengthRequired < 0 || ($widthRequired ?? 0) < 0) {
                    $couldNotBeRead[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                /*
                 * 1e12 millimetres is a cell that held a part number or a pasted total, not a length. The
                 * plausibility check below only warns, and a warned row still reaches the nest at that
                 * size; this ceiling is far above any real bar or plate so nothing true is refused.
                 */
                $maxPossible = (int) config('templates.import.max_possible_length_mm');

                if ($maxPossible > 0 && $algo !== NestingEnums::BUNDLE->value
                    && ($lengthRequired > $maxPossible || ($widthRequired ?? 0) > $maxPossible)) {
                    $couldNotBeRead[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                //"4+2", "3 m 500", "6000-6500": one figure was read and the rest dropped; ordering that is a guess
                if ($row['figures_ambiguous'] ?? false) {
                    $couldNotBeRead[] = $this->withRow($row['description'], $row['index'] ?? null);

                    continue; //don't save this row
                }

                /*
                 * A template with no SubQty column leaves this null against a NOT NULL
                 * column. One is what getSubQty() already substitutes for a zero, for
                 * the same reason: a missing multiplier must not zero the quantity.
                 */
                $subQty = $row['sub_qty'] ?? 1.0;

                if (array_key_exists('quantity_blank', $row) && $row['sub_qty'] !== null) {
                    $withQuantityColumn++;
                    $blankQuantities += $row['quantity_blank'] ? 1 : 0;
                }

                //Imported all the same: a long length or a big quantity can be real, and a typo is cheaper seen than ordered
                $maxQuantity = (int) config('templates.import.max_plausible_quantity');
                $maxLength = (int) config('templates.import.max_plausible_length_mm');

                //A part is cut whole: the nest rounds this up, so say it rather than let 2.5 become 3 unseen
                if (floor((float) $subQty) !== (float) $subQty) {
                    $implausible[] = $row['description'].' (quantity '.$subQty.' is not a whole number, ordered as '.(int) ceil((float) $subQty).')';
                }

                if ($maxQuantity > 0 && $subQty > $maxQuantity) {
                    $implausible[] = $row['description'].' (quantity '.$subQty.')';
                }

                //A bare figure of 20 or more is taken as millimetres; a metre length written that way comes out tiny
                $minLength = (int) config('templates.import.min_plausible_length_mm');

                if ($minLength > 0 && $algo !== NestingEnums::BUNDLE->value && $lengthRequired > 0 && $lengthRequired < $minLength
                    && ! in_array($row['length_units'] ?? null, ['mm', 'm'], true)) {
                    $implausible[] = $row['description'].' (length '.$lengthRequired.' mm, from a figure with no unit)';
                }

                if ($maxLength > 0 && $algo !== NestingEnums::BUNDLE->value && ($lengthRequired > $maxLength || ($widthRequired ?? 0) > $maxLength)) {
                    $implausible[] = $row['description'].' (length '.$lengthRequired.($widthRequired ? ' by width '.$widthRequired : '').' mm)';
                }

                //"To be confirmed" is a note, not a quantity: the line is kept, and said, so it is not ordered unseen
                if (preg_match('/\b(?:tbc|tbd|tba)\b|\bto\s+be\s+(?:confirmed|determined|advised)\b/i', (string) $row['description']) === 1) {
                    $implausible[] = $this->withRow($row['description'], $row['index'] ?? null).' (marked to be confirmed - check it before ordering)';
                }

                /*
                 * The same line twice in one file under the same assembly. Two assemblies may honestly
                 * share a part, so it is said and never refused; the held-from-other-uploads count
                 * below cannot see it, because both rows are from this file.
                 */
                $thisFile = $this->rowFingerprint($row['description'], $lengthRequired, $widthRequired, $subQty).'|'.($row['assembly_mark'] ?? '');

                if (isset($seenThisFile[$thisFile])) {
                    $implausible[] = $this->withRow($row['description'], $row['index'] ?? null).' (identical to an earlier line in this file - if it is a repeat, delete one)';
                }

                $seenThisFile[$thisFile] = true;

                $rawMaterialQuote = RawMaterialQuote::create([
                    'csv_index' => $row['index'],
                    'description' => $row['description'],
                    'product_category' => $productCategory,
                    'material' => $row['material'] ?? null,
                    'grade' => $row['grade'] ?? null,
                    'surface' => $row['surface'] ?? null,
                    'nominal_units' => MeasurementUnitEnums::MILLIMETERS,
                    'length_required' => $lengthRequired,
                    'width_required' => $widthRequired,
                    'sub_qty' => $subQty,
                    'project_id' => $project->id,
                    //Which upload this line came off, so the whole file can be taken back off again
                    'material_list_file_id' => $materialListFile?->id,
                    'general_product_matches' => serialize($row['generalProductMatches']),
                    'custom_product_matches' => serialize($row['customProductMatches']),
                    'assembly_mark' => $row['assembly_mark'] ?? '',
                ]);

                $materialList[] = $rawMaterialQuote;

                if (isset($alreadyHeld[$this->rowFingerprint($row['description'], $lengthRequired, $widthRequired, $subQty)])) {
                    $repeated++;
                }

                /**
                 * Create 'Pieces'
                 */
                if (count($row['generalProductMatches']['results']) === 1 && $algo) {
                    $productSpec = $row['generalProductMatches']['results'][0];
                    $piece = $pieceService->createPieceFromProductSpec($productSpec, $rawMaterialQuote, $algo);
                }
            }
            /*
             * Anything this row does that we did not anticipate. The row is lost either
             * way, but the rest of the file is not, and the bug is reported rather than
             * being dressed up as a template problem.
             */
            catch (\Throwable $e) {
                //Which row of which upload, on the log line: "undefined array key" alone is not findable
                Context::add('import_row', [
                    'project_id' => $project->id,
                    'material_list_file_id' => $materialListFile?->id,
                    'csv_index' => $row['index'] ?? null,
                    'description' => $row['description'] ?? null,
                ]);

                report($e);

                Context::forget('import_row');

                $crashed++;
                $lastCrash = $e;

                $couldNotBeRead[] = $this->withRow($row['description'] ?? '', $row['index'] ?? null);
            }
        }

        /*
         * A few rows that throw are bad rows. Most of them throwing is a bug or a database that has
         * gone, and presenting that as "could not be read" blames the customer's sheet. Fail the
         * file - its transaction rolls back - so it is reported as ours and nothing half-imported stays.
         */
        if ($lastCrash !== null && $crashed >= 10 && $crashed * 2 > count($rows)) {
            throw $lastCrash;
        }

        $outcome['unclassified'] = count($unclassified);
        $outcome['not_found'] = count($itemsNotFound);
        $outcome['other_plan'] = count($fromOtherPlan);
        $outcome['could_not_be_read'] = count($couldNotBeRead);
        $outcome['imported'] = count($materialList);

        /**
         * Anything this upload did import stops being an outstanding item, however
         * many earlier uploads left it on the list.
         *
         * Before recording this table's own failures, not after. After, it matched them on
         * description against every row of the project - so a description that one table of this
         * import read and another could not was struck off the list by the table that worked, and
         * the row that was dropped went unreported: a GR350 CHS the catalogue does not stock
         * disappeared behind a plain CHS of the same name imported from another sheet. The two are
         * different rows asking for different steel, and one of them did not import.
         */
        $project->forgetImportedItems($this->recordedThisImport);

        //A quantity column that is mostly empty is a column the template has probably misread, and every empty cell was ordered once
        $blankShare = (float) config('templates.import.blank_quantity_share');

        if ($blankShare > 0 && $blankQuantities >= 3 && $withQuantityColumn > 0 && $blankQuantities / $withQuantityColumn >= $blankShare) {
            $project->refresh();
            $project->recordUnimportedItems([], [], [], [], [], [], [], [sprintf(
                '%d of %d lines in %s have no quantity and were ordered once each - check the quantity column',
                $blankQuantities,
                $withQuantityColumn,
                $materialListFile !== null ? $materialListFile->original_filename : 'this file',
            )]);
        }

        //Most of a file being steel the project already holds is a re-saved copy, not a coincidence
        //A list of one or two lines has no "most": every line of it being held already is the same signal
        if (count($materialList) >= 1 && (count($materialList) <= 2 ? $repeated === count($materialList) : $repeated / count($materialList) >= 0.5)) {
            $project->refresh();
            $project->recordUnimportedItems([], [], [], [], [], [], [], [sprintf(
                '%d of the %d lines in %s are identical to lines already on this project - if it is the same list uploaded twice, delete one copy or the steel will be ordered twice',
                $repeated,
                count($materialList),
                $materialListFile !== null ? $materialListFile->original_filename : 'this file',
            )]);
        }

        /**
         * Notify user & admin of items not found
         */
        if(count($itemsNotFound) > 0 || count($fromOtherPlan) > 0 || count($couldNotBeRead) > 0 || count($unclassified) > 0 || count($assumedUnits) > 0 || count($zeroQuantity) > 0 || count($implausible) > 0){
            //Notify admin
            //Admin is a column, not an address: see User::isAdmin()
            $adminUser = User::query()->where('is_admin', true)->orderBy('id')->first();
            //Not for a test project: nobody should be mailed about a list somebody uploaded to see what the button did
            if ($adminUser && count($itemsNotFound) > 0 && ! $project->isSandbox()) {
                //Capped: the list is a customer's spreadsheet cells, and an email of any length is a way to fill an admin's inbox
                $message = "The following items were not found: ".implode(", ", array_slice($itemsNotFound, 0, 40))
                    .(count($itemsNotFound) > 40 ? ' ... and '.(count($itemsNotFound) - 40).' more' : '');
                //After the import commits: a file that rolls back should not have told anybody about its rows
                /*
                 * The same list for the same project is said once a day. Fixing a BOM and uploading it
                 * again, or a re-upload of the same file, finds the same unmatched sizes and used to
                 * email the admin the same sentence each time. A different list - something new not
                 * found - is a different key, and still goes.
                 */
                $once = fn () => Cache::add('admin-unfound-items:'.$project->id.':'.sha1($message), true, now()->addDay());
                /*
                 * And at most three of these a day per business. The once-a-day key above is per
                 * identical list, so a stream of different lists - which is what a script, or a
                 * customer working through a bad file, produces - was a stream of emails. The rest are
                 * still on the project's own unimported list.
                 */
                $businessKey = 'admin-unfound-items-business:'.($project->user->business_id ?? 'none');
                DB::afterCommit(function () use ($once, $businessKey, $adminUser, $message) {
                    if (\Illuminate\Support\Facades\RateLimiter::tooManyAttempts($businessKey, 3) || ! $once()) {
                        return;
                    }

                    \Illuminate\Support\Facades\RateLimiter::hit($businessKey, 86400);
                    Notification::send($adminUser, new AdminUnfoundItems($message));
                });
            }

            //Notify user
            $project->recordUnimportedItems($itemsNotFound, $fromOtherPlan, $couldNotBeRead, $unclassified, [], [], [], [], $assumedUnits, $zeroQuantity, $implausible);

            $this->shield(['notRecognised' => $itemsNotFound, 'otherPlan' => $fromOtherPlan, 'couldNotBeRead' => $couldNotBeRead, 'unclassified' => $unclassified, 'assumedUnits' => $assumedUnits, 'zeroQuantity' => $zeroQuantity, 'implausible' => $implausible]);
        }

        return $materialList;
    }

    public function normalisedLength(?string $algo, ?float $lengthRequired, ?string $cellUnits = null): ?float
    {
        /**
         * Single purpose: convert M to MM, or keep MM as MM depending on how it looks.
         * "length" for Bundle items like bolts is more likely a QTY multiplier, so leave it as null since sub qty will capture it
         *
         * Where the cell named its own unit, that is the answer and there is nothing to decide:
         * "15mm" is 15mm and "9m" is 9000mm. SheetNumber reads it off the cell, and a cell that
         * names its unit is the only unambiguous evidence there is - the template's declared units
         * describe a column, and a column is allowed to hold both.
         *
         * Where it did not, the rule is "below 20 must be meters", applied whatever the template
         * says its units are. It is right for a sheet that mixes meters and millimeters in one
         * column, which is the case it was written for and the case ImportingTest pins down, and
         * wrong for a genuine sub-20mm part in a column already in millimeters - a bare 15 becomes
         * 15000. That one is now answerable by writing "15mm" in the cell; deciding it for an
         * unmarked cell is still a decision about real steel rather than a tidy-up, and the
         * template's "nominalUnits" is checked against the sample's own magnitudes at creation -
         * see TemplateChecks::unitFindings() - rather than being used to convert.
         */
        $normalisedLength = null;

        if ($lengthRequired) {
            //Algo
            if ($algo) {
                //Bundle
                if ($algo === NestingEnums::BUNDLE->value) {
                    //more likely a QTY multiplier, so leave it as null since sub qty will capture it
                    $normalisedLength = 1; //default. Will be ignored in the tables
                }
                //Other algos
                else {
                    $normalisedLength = $this->inMillimetres($lengthRequired, $cellUnits);
                }
            } else {
                //todo check this
                $normalisedLength = $lengthRequired;
            }
        }

        return $normalisedLength;
    }

    public function normalisedWidth(?string $algo, ?float $widthRequired, ?string $cellUnits = null): ?float
    {
        /**
         * Single purpose: convert M to MM, or keep MM as MM depending on how it looks.
         * "length" for Bundle items like bolts is more likely a QTY multiplier
         */
        $normalisedWidth = null;

        if ($widthRequired) {
            //Algo
            if ($algo) {
                //Bundle
                if ($algo === NestingEnums::BUNDLE->value) {
                    //more likely a QTY multiplier, so leave it as null since sub qty will capture it
                }
                //Other algos
                else {
                    $normalisedWidth = $this->inMillimetres($widthRequired, $cellUnits);
                }
            } else {
                $normalisedWidth = $widthRequired;
            }
        }

        return $normalisedWidth;
    }

    /**
     * One figure in millimetres: by the unit its cell declared where it declared one, and by
     * magnitude where it did not. See normalisedLength() for why those are the two rules.
     */
    private function inMillimetres(float $figure, ?string $cellUnits): float
    {
        $millimetres = match ($cellUnits) {
            'mm' => $figure,
            'm' => $figure * 1000,
            default => $figure < 20 ? $figure * 1000 : $figure,
        };

        //Whole millimetres: 867.36 is cut as 867, and 0.8675m (867.5mm) as 868. Steel is not cut finer, and it keeps float dust out of the totals.
        return round($millimetres);
    }

    /**
     * Whether this row is the end of the table.
     *
     * @param  array<string, mixed>  $tableOption  The whole spec, because the table also ends where
     *                                             this template's own heading row appears again
     */
    public function shouldFinish(array $tableOption, array $csvArray, array $csvRow, int $index, int $skipOrFinishCheckColumnIndex, ?int $descriptionColumnIndex = null): bool
    {
        /*
         * The heading row again, which is a report that repeats its headings every page.
         *
         * Nothing stopped a table here, so the first match read on through the second heading row -
         * importing the heading itself as a material - and all the way down the sheet, while the
         * second match read the rows below it a second time. Both tables import, so a four-row
         * report with one repeated heading ordered two of its rows twice. The test screen called
         * it "found 2 times, each is read as its own table, and all of them import", which was
         * true and was not the whole of what was happening.
         *
         * Each band is now its own table and only its own: this one stops where the next begins.
         */
        if ($this->headerStartIndex($csvRow, $tableOption) !== null) {
            return true;
        }

        //Has text
        if ($text = $tableOption['isLastDataRow']) {
            return $this->isLastDataRowTextContains($text, $csvRow, $skipOrFinishCheckColumnIndex);
        }

        return $this->isLastDataRowNoDataBelow($csvArray, $index, $skipOrFinishCheckColumnIndex, $descriptionColumnIndex);
    }

    public function isLastDataRowNoDataBelow(array $csvArray, int $index, int $skipOrFinishCheckColumnIndex, ?int $descriptionColumnIndex = null): bool
    {
        /**
         * The check column has run out: it is blank here, and stays blank for long enough below
         * that the table has ended rather than paused.
         *
         * This was "two consecutive blank check cells", and two was not enough. A blank spacer row
         * followed by an assembly or phase heading - a row with text in column A and nothing in the
         * check column - is two blank check cells, so a grouped report stopped at the end of its
         * first group. Every material below it was silently never read: no exception, no row in the
         * "could not be read" list, and a test screen that reported the handful it did extract as
         * "2 of 2 rows would import". Under-extraction is the one failure here with no symptom, so
         * the rule errs the other way now - a row that is not a material is reported as one, which
         * is a thing somebody can see.
         */
        if (! $this->checkCellBlank($csvArray, $index, $skipOrFinishCheckColumnIndex)) {
            return false;
        }

        /*
         * What is being looked for is the table carrying on, which is a RUN of rows - two or more
         * together. One isolated line after a gap is a footer: "End of report", a total, a note.
         * Reading that as the table resuming is how the bolt summary example ended up importing
         * "MEnd of report  mm" as a material.
         */
        $run = 0;

        for ($ahead = 1; $ahead <= self::FINISH_LOOKAHEAD_ROWS; $ahead++) {
            //Past the end of the sheet, so there is certainly nothing below
            if (! array_key_exists($index + $ahead, $csvArray)) {
                break;
            }

            if ($this->checkCellBlank($csvArray, $index + $ahead, $skipOrFinishCheckColumnIndex)) {
                $run = 0;

                continue;
            }

            $run++;

            if ($run >= self::FINISH_RESUMES_AFTER_ROWS) {
                return false;
            }
        }

        /*
         * The run rule says this is the end. Before taking that, ask the one question it cannot: is
         * there a row below that actually names a material?
         *
         * A run of two is a good description of a table carrying on and a poor one of a GROUP
         * carrying on. A Tekla material list bands its rows by section and subtotals each band, and
         * a band of one - a single 300 PFC between two subtotals - is one isolated line by that
         * rule, with the next band's rows too far down to rescue it. The table ended there: on a
         * seven-row list of a customer's, four rows below the second subtotal were never read. Not
         * refused, not reported - never read, which leaves them out of "not found" and out of
         * "could not be read" too, so the import announced success and the quote was short two
         * eleven-metre RHS.
         *
         * This is the distinction the run was standing in for. A footer is a line that names no
         * material - "Subtotal", "Page 1", "End of report", a total, a rule of dashes, all of which
         * read as nothing - and a material row names one. Asking directly costs a classification of
         * at most six cells, and only on a sheet that was about to end a table anyway.
         *
         * It is deliberately only ever a reason to CARRY ON, never to stop. Where the check column
         * holds a part of a compound description rather than a description - a bolt diameter on its
         * own - nothing there reads as a material and the run rule is still what decides, exactly
         * as before.
         */
        for ($ahead = 1; $ahead <= self::FINISH_LOOKAHEAD_ROWS; $ahead++) {
            if (! array_key_exists($index + $ahead, $csvArray)) {
                break;
            }

            if ($this->readsAsMaterial($csvArray[$index + $ahead][$skipOrFinishCheckColumnIndex] ?? null)) {
                return false;
            }

            /*
             * And the description column, when the check column is some other one. A template whose
             * check cell sits on the Grade column (so that a "Subtotal" in it can be skipped) asks
             * "does this look like a material?" of "300PLUS", which never does - so the band of one
             * PFC and the three RHS under it were never read, on a sheet whose Profile column named
             * every one of them. The material is wherever the description is.
             */
            if ($descriptionColumnIndex !== null
                && $descriptionColumnIndex !== $skipOrFinishCheckColumnIndex
                && $this->readsAsMaterial($csvArray[$index + $ahead][$descriptionColumnIndex] ?? null)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether this cell names a material, which is what separates a row of a table from the footer
     * under it. Memoised per distinct string - see $readsAsMaterial.
     */
    private function readsAsMaterial(mixed $value): bool
    {
        $text = trim((string) $value);

        if ($text === '') {
            return false;
        }

        if (! array_key_exists($text, $this->readsAsMaterial)) {
            $this->readsAsMaterial[$text] = (new DataClassificationService)->findProductConfigFromText($text) !== null;
        }

        return $this->readsAsMaterial[$text];
    }

    private function checkCellBlank(array $csvArray, int $index, int $skipOrFinishCheckColumnIndex): bool
    {
        if (! isset($csvArray[$index][$skipOrFinishCheckColumnIndex])) {
            return true;
        }

        return trim((string) $csvArray[$index][$skipOrFinishCheckColumnIndex]) === '';
    }

    public function isLastDataRowTextContains(string $text, array $csvRow, int $skipOrFinishCheckColumnIndex): bool
    {
        /**
         * Description cell contains specific
         */
        $result = false;

        if (isset($csvRow[$skipOrFinishCheckColumnIndex])) {
            $result = strtoupper($csvRow[$skipOrFinishCheckColumnIndex]) === strtoupper($text);
        }

        return $result;
    }

    public function shouldSkip(?string $text, array $csvRow, int $skipOrFinishCheckColumnIndex): bool
    {
        $shouldSkip = false;

        //Blank row
        $blankRow = count(array_filter($csvRow, function ($value) {
            return $value !== null;
        })) === 0;
        if ($blankRow) {
            $shouldSkip = true;
        } else {
            //Has text
            if ($text) {
                $shouldSkip = $this->shouldSkipRowDescriptionTextContains($text, $csvRow, $skipOrFinishCheckColumnIndex);
            } else {
                $shouldSkip = $this->shouldSkipRowBlankDescription($csvRow, $skipOrFinishCheckColumnIndex);
            }
        }

        return $shouldSkip;
    }

    public function shouldSkipRowBlankDescription(array $csvRow, int $descriptionColumnIndex): bool
    {
        /**
         * If description column is blank.
         *
         * Trimmed: a cell holding a space is blank to everybody who looks at the sheet, and it
         * used to be compared to "" exactly - so a row whose check cell held whitespace was not
         * skipped, and then dropped further down for having no product in it, with nothing said.
         */
        if (! isset($csvRow[$descriptionColumnIndex])) {
            return false;
        }

        return trim((string) $csvRow[$descriptionColumnIndex]) === '';
    }

    public function shouldSkipRowDescriptionTextContains(string $text, array $csvRow, int $descriptionColumnIndex): bool
    {
        /**
         * Description cell contains specific
         *
         * A row shorter than the check column - a trailing part-filled row, say - used
         * to raise "Undefined array key" and then pass null to strtoupper(), which is a
         * fatal in PHP 9. Its two sibling rules already guarded this.
         */
        if (! isset($csvRow[$descriptionColumnIndex])) {
            return false;
        }

        return strtoupper((string) $csvRow[$descriptionColumnIndex]) === strtoupper($text);
    }

    public function getAssemblyMark(array $tableOption, array $csvRow, array $csvArray, int $firstDataRowIndex, int $firstHeadingColumnAbsoluteIndex): ?string
    {
        /**
         * Get an assembly mark (reference) for each CSV row (if available).
         * 1) Directly from a column for each row
         * 2) A fixed cell reference applied to all rows.
         *    Relative coordinates relative to first table heading. up & left = minus. e.g X,Y = [3,-1]
         * 3) None available
         */
        $assemblyMark = '';

        //1) Directly from a column for each row
        if ($tableOption['assemblyMarkRule'][0] === 'COLUMN') {
            $assemblyMark = $this->assemblyMarkRuleColumn($firstHeadingColumnAbsoluteIndex, $tableOption['assemblyMarkRule'][1], $csvRow);
        }

        //2) A fixed cell reference applied to all rows
        if ($tableOption['assemblyMarkRule'][0] === 'FIXED') {
            $assemblyMark = $this->assemblyMarkRuleFixed(
                $tableOption['assemblyMarkRule'][1],
                $csvArray,
                $firstDataRowIndex,
                $firstHeadingColumnAbsoluteIndex,
                $tableOption,
            );
        }

        return $assemblyMark;
    }

    private function assemblyMarkRuleColumn(int $firstHeadingColumnAbsoluteIndex, int $relativeOffset, array $csvRow): ?string
    {
        /**
         * The offset is the column NUMBER the rule gives (1 = the first heading column),
         * hence the -1 onto a zero-based index.
         */
        $columnIndex = $firstHeadingColumnAbsoluteIndex + $relativeOffset - 1;

        //A row that stops short of this column is not a reason to lose the row
        return isset($csvRow[$columnIndex]) ? (string) $csvRow[$columnIndex] : null;
    }

    private function assemblyMarkRuleFixed(array $relativeCoordinates, array $csvArray, int $firstDataRowIndex, int $firstHeadingColumnAbsoluteIndex, array $tableOption): ?string
    {
        /**
         * Relative coordinates relative to first table heading. up & left = minus. e.g X,Y = [3,-1]
         */
        $indexOfHeadingRow = $firstDataRowIndex - $tableOption['OffsetFromHeaderToFirstDataRow'];

        $newX = $firstHeadingColumnAbsoluteIndex + $relativeCoordinates[0];
        $newY = $indexOfHeadingRow + $relativeCoordinates[1];

        //Coordinates can land outside the sheet: an assembly mark is not worth the row
        return isset($csvArray[$newY][$newX]) ? (string) $csvArray[$newY][$newX] : null;
    }

    private function decodeCompoundDescription(?array $compoundDescription, array $csvRow, int $firstHeadingColumnAbsoluteIndex): ?string
    {
        /**
         * Decode: "M##Bolt Dia##Bolt Grade##Length(mm)"
         * see Template::compoundDescriptionSpec(), which builds this out of the cells recorded
         * on the template - it is how a table with no description column says what a row is
         */
        $decodeCompoundDescription = null;

        if ($compoundDescription) {
            $prefix = $compoundDescription['prefix'] ?? '';
            $decodeCompoundDescription = $prefix;
            foreach ($compoundDescription['relativeOffsets'] as $index => $offset) {
                //A short row contributes nothing rather than raising "Undefined array key"
                $cell = $csvRow[$firstHeadingColumnAbsoluteIndex + $offset] ?? '';

                $decodeCompoundDescription = $decodeCompoundDescription.($index > 0 ? ' ' : '').$cell;
            }
            $suffix = $compoundDescription['suffix'] ?? '';
            $decodeCompoundDescription = $decodeCompoundDescription.$suffix;
        }

        return $decodeCompoundDescription;
    }
}
