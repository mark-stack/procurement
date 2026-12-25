<?php

namespace App\Services;

use App\Http\Controllers\AdminTemplateImportedRowsController;
use App\Models\TemplateRowReview;
use RuntimeException;

/**
 * Gives the verdicts an admin would give on a template's sample: for each imported row, each skipped
 * row and each heading column, did the importer read it right.
 *
 * It fills gaps and redoes its own earlier verdicts. A unit a person has given a verdict on is never
 * sent and never overwritten, so pressing it again, or after reviewing by hand, cannot undo anyone's work. Its verdicts are stored with by_ai so the screen can say whose they are.
 *
 * Takes the payload AdminTemplateImportedRowsController builds, and returns the verdicts to store; it
 * writes nothing itself. Never throws: no key, a timeout or a refusal come back as an error sentence.
 */
class TemplateAutoReview
{
    //Units per call: the answer is one short object per unit, and a smaller call fails smaller
    public const CHUNK = 40;

    //Calls per press. A big sheet takes a second press, which only asks about what is left
    public const MAX_CHUNKS = 6;

    private readonly AnthropicService $anthropic;

    public function __construct(?AnthropicService $anthropic = null)
    {
        $this->anthropic = $anthropic ?? app(AnthropicService::class);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{verdicts: list<array<string, mixed>>, asked: int, remaining: int, error: string|null}
     */
    public function review(array $payload): array
    {
        $all = $this->units($payload);
        $units = array_values(array_filter($all, fn ($u) => ! ($u['by_rule'] ?? false)));
        $verdicts = [];

        //A row skipped only because its group is outside the plan was rightly skipped, whatever it is
        foreach ($all as $unit) {
            if ($unit['by_rule'] ?? false) {
                if (($unit['line']['skip_verdict'] ?? null) === TemplateRowReview::CORRECT) {
                    continue;
                }
                $verdicts[] = ['sheet_row' => $unit['sheet_row'], 'column_index' => -2, 'verdict' => TemplateRowReview::CORRECT, 'comment' => null, 'description' => $unit['description'], 'matched_label' => $unit['matched_label']];
            }
        }

        $ruled = count($verdicts);

        if ($units === []) {
            return ['verdicts' => $verdicts, 'asked' => count($verdicts), 'remaining' => 0, 'error' => null];
        }

        if (! $this->anthropic->isConfigured()) {
            return ['verdicts' => $verdicts, 'asked' => count($verdicts), 'remaining' => count($units), 'error' => 'ANTHROPIC_API_KEY is not set, so nothing was reviewed.'];
        }

        $error = null;
        $chunks = array_slice(array_chunk($units, self::CHUNK), 0, self::MAX_CHUNKS);

        foreach ($chunks as $chunk) {
            try {
                //A correct/incorrect verdict per row, up to 240 a press and again each re-run round: the bulk call, and a narrow one
                $answer = $this->anthropic->structuredJson('template_auto_review', $this->schema(), $this->instructions(), $this->input($payload, $chunk), null, $this->anthropic->lightModel());
            } catch (RuntimeException $exception) {
                $error = $exception->getMessage();

                break;
            }

            $byId = collect($chunk)->keyBy('id');

            foreach ($answer['verdicts'] ?? [] as $given) {
                $unit = $byId->get($given['id'] ?? null);
                $verdict = $given['verdict'] ?? null;

                //Anything not asked about, or not one of the two verdicts, is ignored rather than stored
                if ($unit === null || ! in_array($verdict, [TemplateRowReview::CORRECT, TemplateRowReview::INCORRECT], true)) {
                    continue;
                }

                $verdicts[] = [
                    'sheet_row' => $unit['sheet_row'],
                    'column_index' => $unit['column_index'],
                    'verdict' => $verdict,
                    'comment' => $verdict === TemplateRowReview::INCORRECT ? mb_substr(trim((string) ($given['comment'] ?? '')), 0, 2000) ?: null : null,
                    'description' => $unit['description'],
                    'matched_label' => $unit['matched_label'],
                ];
            }
        }

        return [
            'verdicts' => $verdicts,
            'asked' => count($verdicts),
            'remaining' => count($units) - (count($verdicts) - $ruled),
            'error' => $error,
        ];
    }

    /**
     * Everything still without a verdict, in the shape it is stored in.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    public function units(array $payload): array
    {
        $units = [];

        foreach ($payload['sheet'] ?? [] as $line) {
            if (($line['parsed'] ?? []) === []) {
                continue;
            }

            $first = $line['parsed'][0];
            $description = $first['description'] ?? null ?: trim(implode(' ', array_filter($line['cells'], fn ($c) => trim($c) !== '')));
            $label = collect($line['parsed'])->pluck('matched_label')->filter()->implode(', ') ?: null;
            $base = ['sheet_row' => $line['n'], 'description' => $description, 'matched_label' => $label, 'line' => $line];

            if ($line['skipped'] ?? false) {
                //Plan scope is a business decision, not a reading fault, so it is never put to the model
                if ($this->outsidePlan($line)) {
                    $units[] = [...$base, 'id' => $line['n'].'s', 'column_index' => -2, 'question' => '', 'by_rule' => true];
                } elseif (($line['skip_verdict'] ?? null) === null || ($line['ai_skip'] ?? false)) {
                    $units[] = [...$base, 'id' => $line['n'].'s', 'column_index' => -2, 'question' => 'Was it right to skip this row, i.e. is it NOT a material line the import should have kept?'];
                }
                if (($line['match_verdict'] ?? null) === null || ($line['ai_match'] ?? false)) {
                    $units[] = [...$base, 'id' => $line['n'].'m', 'column_index' => -3, 'question' => 'Is the reading shown for this skipped row (category, product, material, grade) a correct reading of the row?'];
                }

                continue;
            }

            if (($line['verdict'] ?? null) === null || ($line['ai_row'] ?? false)) {
                $units[] = [...$base, 'id' => (string) $line['n'], 'column_index' => -1, 'question' => 'Is the product, material and grade this imported row was matched to the right one for the row?'];
            }
        }

        foreach ($payload['columns'] ?? [] as $column) {
            if ((($column['verdict'] ?? null) !== null && ! ($column['ai'] ?? false)) || ! ($payload['heading_row'] ?? null)) {
                continue;
            }

            $units[] = [
                'id' => 'c'.$column['index'],
                'sheet_row' => $payload['heading_row'],
                'column_index' => $column['index'],
                'description' => 'Column: '.$column['label'],
                'matched_label' => $column['used_for'] ? 'read as '.implode(', ', $column['used_for']) : 'not read',
                'column' => $column,
                'question' => 'Is this heading column read as the right field, or rightly left unread?',
            ];
        }

        //Gaps before redos, so a sheet bigger than one press reaches its gaps rather than redoing the same first rows
        $units = array_map(fn ($u) => [...$u, 'redo' => $this->isRedo($u, $payload)], $units);
        usort($units, fn ($a, $b) => $a['redo'] <=> $b['redo']);

        return $units;
    }

    /**
     * @param  array<string, mixed>  $line
     */
    private function outsidePlan(array $line): bool
    {
        return collect($line['parsed'] ?? [])->contains(fn ($p) => ($p['skip_reason'] ?? null) === AdminTemplateImportedRowsController::OUTSIDE_PLAN);
    }

    /**
     * @param  array<string, mixed>  $unit
     * @param  array<string, mixed>  $payload
     */
    private function isRedo(array $unit, array $payload): bool
    {
        if (isset($unit['column'])) {
            return $unit['column']['verdict'] !== null;
        }

        return match ($unit['column_index']) {
            -2 => $unit['line']['skip_verdict'] !== null,
            -3 => $unit['line']['match_verdict'] !== null,
            default => $unit['line']['verdict'] !== null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['verdicts'],
            'properties' => [
                'verdicts' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id', 'verdict', 'comment'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'verdict' => ['type' => 'string', 'enum' => [TemplateRowReview::CORRECT, TemplateRowReview::INCORRECT]],
                            'comment' => ['type' => ['string', 'null']],
                        ],
                    ],
                ],
            ],
        ];
    }

    private function instructions(): string
    {
        return <<<'PROMPT'
        You are reviewing how a steel fabrication business's bill-of-materials importer read one of its
        spreadsheets. A person would normally go through the sheet row by row and column by column and
        mark each one Correct or Incorrect; you are doing that for them.

        You are given the sheet's heading row, then a list of items to judge. Each item has an id, a
        question, the raw cells of its sheet row, and what the importer made of it: the catalogue product
        it matched, and its category, material, grade, quantity and length.

        Judge only what is in front of you:
        - A matched product is correct when it is the section, plate, tube, bar or fixing the description
          names: the same profile and size (310UB40 is a 310 UB at 40 kg/m, not a 360UB), the same
          family, and a material and grade that agree with the row.
        - Several possible products is NOT a fault. A sheet is often ambiguous - "M16x100" does not say
          the grade or finish, so grade 4.6 galvanised, 8.8 galvanised and 8.8 zinc are all fair
          readings. Judge the whole list: it is correct when every candidate is a plausible reading of
          what the sheet specifies, and incorrect only when a candidate is clearly off (a different
          size or family, such as an M20 or a washer offered for an M16 bolt), or when none of them
          fits. Do not mark a row incorrect merely because it was not narrowed to one.
        - No match at all is incorrect whenever the row reads as a material to buy - anything with a
          size or profile, in any material. A row whose skipped_because says it is outside the plan is
          a business scope decision (plate and timber are not bought through this plan): judge only
          whether its category is read right, never that it has no product. Only a row that is plainly not an item to buy (a total, a note, a heading) is correctly
          unmatched. A catalogue gap is exactly the fault this review exists to find.
        - A skipped row was rightly skipped when it is not an item to buy: a total, a note, a heading, a
          blank, a bolt or fixing the plan excludes. It was wrongly skipped when it reads as a
          material to buy with a size or profile, whatever the material and whether or not the
          importer recognised it. Say which in the comment.
        - A heading column is correct when what it is read as matches what the column holds in the rows
          below, or when it is rightly unread (marks, weights, notes, prices). Incorrect when a column
          of lengths is read as quantity, a description column is not read, and the like.
        - When the evidence is thin, prefer correct: an incorrect verdict sends someone to fix the code,
          so use it only when you can say what is wrong.

        Give one verdict for every item, using its id exactly. For an incorrect verdict write a short
        comment naming what is wrong and what it should be; for a correct one the comment is null.
        PROMPT;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $chunk
     */
    private function input(array $payload, array $chunk): string
    {
        $heading = $payload['heading_row'] ? ($payload['sheet'][$payload['heading_row'] - 1]['cells'] ?? []) : [];
        $out = ["Heading row: ".json_encode($heading, JSON_UNESCAPED_UNICODE), '', 'Items:'];

        foreach ($chunk as $unit) {
            $item = ['id' => $unit['id'], 'question' => $unit['question']];

            if (isset($unit['line'])) {
                $item['cells'] = array_values(array_filter($unit['line']['cells'], fn ($c) => trim($c) !== ''));
                $item['importer'] = array_map(fn ($p) => array_filter([
                    'matched' => $p['matched'] ?? null,
                    'product' => $p['matched_label'] ?? null,
                    'candidates' => array_slice($p['candidates'] ?? [], 0, 8) ?: null,
                    'category' => $p['product_category'] ?? null,
                    'material' => $p['material'] ?? null,
                    'grade' => $p['grade'] ?? null,
                    'quantity' => $p['sub_qty'] ?? null,
                    'length' => $p['length_required'] ?? null,
                    'skipped_because' => $p['skip_reason'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''), $unit['line']['parsed']);
            } else {
                $item['column'] = $unit['column']['label'];
                $item['read_as'] = $unit['column']['used_for'] ?: 'not read';
                //The column's own values below the heading, so "Length" can be seen holding lengths
                $item['values_below'] = $this->valuesBelow($payload, (int) $unit['column']['index']);
            }

            $out[] = json_encode($item, JSON_UNESCAPED_UNICODE);
        }

        return implode("\n", $out);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private function valuesBelow(array $payload, int $index): array
    {
        $values = [];

        foreach (array_slice($payload['sheet'] ?? [], (int) $payload['heading_row']) as $line) {
            $cell = trim($line['cells'][$index] ?? '');
            if ($cell !== '') {
                $values[] = mb_substr($cell, 0, 40);
            }
            if (count($values) >= 6) {
                break;
            }
        }

        return $values;
    }
}
