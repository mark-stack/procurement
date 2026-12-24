<?php

namespace App\Services;

use App\Models\Template;
use App\Models\TemplateRowReview;

/**
 * The failing half of a template review, written as a brief for Claude Code to fix the catalogue and
 * the importer from.
 *
 * Takes the payload AdminTemplateImportedRowsController builds, so the brief says exactly what the
 * reviewer saw: the raw cells, what the importer made of them, the candidates it offered, and the
 * reviewer's comment. Writes nothing and calls nothing; the person pastes it into Claude Code, reads
 * the diff, and the re-run says whether it worked.
 */
class TemplateFixBrief
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function build(Template $template, array $payload): string
    {
        $failures = $this->failures($payload);

        $out = [
            sprintf('# Fix brief: template "%s" (#%d)', $template->name, $template->id),
            '',
            sprintf('Sample: %s. %d failing of %d reviewed units.', $payload['file'] ?? 'unknown', count($failures), $payload['progress']['total'] ?? 0),
            '',
            '## What to do',
            '',
            'A reviewer went through the importer\'s reading of this sample sheet and marked the units below incorrect. For each, decide whether the fault is:',
            '',
            '1. **Catalogue** - the product is missing or wrong in `database/seeders/Data/MasterMaterials.php` (keep the blank-column `\'\'` convention; add a mass derivation if it is a new section). A missing row is a gap, not a bad match.',
            '2. **Importer** - the description is read wrongly (`DataClassificationService`, `ProductService`, `ProductRules`, `SheetNumber`, and the section/plate/grade readers). Fix the rule, not the one row, and prefer refusing a row to guessing.',
            '3. **Template** - a heading column is read as the wrong field. Say so; that is an edit to the template, not the code.',
            '',
            'Add or extend a test for every rule changed, run `php -d memory_limit=1G vendor/bin/pest`, and do not run Pint. Do not mark anything reviewed: the re-run does that.',
            '',
            '## Failing units',
            '',
        ];

        if ($failures === []) {
            $out[] = 'None: every reviewed unit is correct.';
        }

        foreach ($failures as $i => $failure) {
            $out[] = sprintf('### %d. %s', $i + 1, $failure['title']);
            foreach ($failure['lines'] as $line) {
                $out[] = '- '.$line;
            }
            $out[] = '';
        }

        return implode("\n", $out)."\n";
    }

    /**
     * Every unit with an incorrect verdict, in sheet order.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{title: string, lines: list<string>}>
     */
    public function failures(array $payload): array
    {
        $out = [];

        foreach ($payload['sheet'] ?? [] as $line) {
            if (($line['parsed'] ?? []) === []) {
                continue;
            }

            $cells = array_values(array_filter($line['cells'], fn ($c) => trim((string) $c) !== ''));
            $read = collect($line['parsed'])->map(fn ($p) => $this->describe($p))->implode(' | ');
            $candidates = collect($line['parsed'])->pluck('candidates')->flatten()->filter()->take(8)->implode('; ');

            $verdicts = $line['skipped'] ?? false
                ? [
                    ['Rightly skipped?', $line['skip_verdict'] ?? null, $line['skip_comment'] ?? null],
                    ['Reading of the skipped row', $line['match_verdict'] ?? null, $line['match_comment'] ?? null],
                ]
                : [['Match', $line['verdict'] ?? null, $line['comment'] ?? null]];

            foreach ($verdicts as [$what, $verdict, $comment]) {
                if ($verdict !== TemplateRowReview::INCORRECT) {
                    continue;
                }

                $lines = [
                    'Sheet cells: '.json_encode($cells, JSON_UNESCAPED_UNICODE),
                    'Importer read it as: '.($read ?: 'nothing'),
                ];
                if ($candidates !== '') {
                    $lines[] = 'Candidates offered: '.$candidates;
                }
                $lines[] = 'Reviewer'.(($line['ai_row'] ?? false) || ($line['ai_skip'] ?? false) || ($line['ai_match'] ?? false) ? ' (auto review)' : '').': '.($comment ?: 'no comment');

                $out[] = ['title' => sprintf('Row %d - %s', $line['n'], $what), 'lines' => $lines];
            }
        }

        foreach ($payload['columns'] ?? [] as $column) {
            if (($column['verdict'] ?? null) === TemplateRowReview::INCORRECT) {
                $out[] = ['title' => 'Column "'.$column['label'].'"', 'lines' => [
                    'Read as: '.($column['used_for'] ? implode(', ', $column['used_for']) : 'not read'),
                    'Reviewer: '.($column['comment'] ?: 'no comment'),
                ]];
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    private function describe(array $parsed): string
    {
        return implode(', ', array_filter([
            $parsed['matched_label'] ?? null ?: ($parsed['matched'] ?? null),
            $parsed['product_category'] ?? null,
            $parsed['material'] ?? null,
            $parsed['grade'] ?? null,
            ($parsed['skip_reason'] ?? null) ? 'skipped: '.$parsed['skip_reason'] : null,
        ]));
    }
}
