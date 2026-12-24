<?php

namespace App\Services;

use App\Http\Controllers\AdminTemplateImportedRowsController;
use App\Http\Controllers\TemplateController;
use App\Models\Template;
use App\Models\TemplateReviewRound;
use App\Models\TemplateRowReview;
use App\Models\User;
use RuntimeException;

/**
 * Checks that a fix worked: reads the template's sample again with the code as it is now, judges again
 * every unit that was wrong or whose reading changed, and records a round.
 *
 * A template is verified only by a clean round - every unit judged, none incorrect. Units whose
 * reading did not change keep the verdict they have; units whose reading DID change are judged again
 * even if they were correct, because a fix to one rule is exactly what breaks the row next to it.
 *
 * Nothing a customer owns is touched: the re-read happens on a scratch project inside a transaction
 * that is always rolled back (see TemplateReread::dryRun), and the model is only called after it.
 */
class TemplateReverification
{
    public function __construct(
        private readonly TemplateReread $reread,
        private readonly TemplateAutoReview $auto,
    ) {}

    public function run(Template $template, ?User $by = null): TemplateReviewRound
    {
        $sample = TemplateController::sourceFileFor($template);

        if ($sample === null) {
            throw new RuntimeException('There is no sample to re-run: the source spreadsheet is not kept.');
        }

        //A catalogue fix only counts once it is in THIS database; missing products are added, anything bigger stops the run
        app(CatalogueDrift::class)->addMissing();

        $rows = app(AdminTemplateImportedRowsController::class);
        $business = $template->business;

        $before = $rows->payload($business, $template);
        $after = $this->reread->dryRun($sample, fn ($scratch) => $rows->payload($business, $template, $scratch));

        [$forModel, $rejudged] = $this->markForJudging($before, $after);

        $result = $this->auto->review($forModel);

        foreach ($result['verdicts'] as $verdict) {
            //A person's incorrect verdict is overruled only here, and only because the reading changed
            TemplateRowReview::updateOrCreate(
                ['template_id' => $template->id, 'sheet_row' => $verdict['sheet_row'], 'column_index' => $verdict['column_index']],
                [
                    'verdict' => $verdict['verdict'],
                    'comment' => $verdict['comment'],
                    'description' => $verdict['description'],
                    'matched_label' => $verdict['matched_label'],
                    'reviewed_by' => $by?->id,
                    'by_ai' => true,
                ],
            );
        }

        $this->dropStaleVerdicts($template, $after);

        $tally = $this->tally($after, TemplateRowReview::where('template_id', $template->id)->get());

        $round = TemplateReviewRound::create([
            'template_id' => $template->id,
            'number' => ((int) TemplateReviewRound::where('template_id', $template->id)->max('number')) + 1,
            ...$tally,
            'rejudged' => $rejudged,
            'code_ref' => $this->codeRef(),
            'error' => $result['error'],
            'run_by_user_id' => $by?->id,
        ]);

        //Only a clean round verifies; a dirty one withdraws an earlier verification
        $template->update(['verified_at' => $round->passed() ? now() : null]);

        return $round;
    }

    /**
     * A row that was skipped and now imports (or the reverse) is judged under a different column, so the
     * verdicts it carried under the old shape are for a question nobody is asking any more. Left in
     * place they were counted as incorrect forever.
     *
     * @param  array<string, mixed>  $after
     */
    private function dropStaleVerdicts(Template $template, array $after): void
    {
        foreach ($after['sheet'] ?? [] as $line) {
            if (($line['parsed'] ?? []) === []) {
                continue;
            }

            TemplateRowReview::where('template_id', $template->id)
                ->where('sheet_row', $line['n'])
                ->whereIn('column_index', ($line['skipped'] ?? false) ? [-1] : [-2, -3])
                ->delete();
        }
    }

    /**
     * The payload to send the model: only the units that need judging again are left without a verdict.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return array{0: array<string, mixed>, 1: int}
     */
    public function markForJudging(array $before, array $after): array
    {
        $beforeLines = collect($before['sheet'] ?? [])->keyBy('n');
        $beforeColumns = collect($before['columns'] ?? [])->keyBy('index');
        $count = 0;

        $after['sheet'] = array_map(function (array $line) use ($beforeLines, &$count) {
            if (($line['parsed'] ?? []) === []) {
                return $line;
            }

            $was = $beforeLines->get($line['n']);
            $wrong = $was !== null && in_array(TemplateRowReview::INCORRECT, [$was['verdict'] ?? null, $was['skip_verdict'] ?? null, $was['match_verdict'] ?? null], true);
            $moved = $was === null || $this->signature($was['parsed'] ?? []) !== $this->signature($line['parsed']);

            if ($wrong || $moved) {
                $count++;
                foreach (['verdict', 'skip_verdict', 'match_verdict'] as $key) {
                    $line[$key] = null;
                }
                $line['ai_row'] = $line['ai_skip'] = $line['ai_match'] = false;
            } else {
                //Kept as it is, and not asked about again
                $line['ai_row'] = $line['ai_skip'] = $line['ai_match'] = false;
            }

            return $line;
        }, $after['sheet'] ?? []);

        $after['columns'] = array_map(function (array $column) use ($beforeColumns, &$count) {
            $was = $beforeColumns->get($column['index']);
            $redo = $was === null || ($was['verdict'] ?? null) === TemplateRowReview::INCORRECT || ($was['used_for'] ?? []) !== $column['used_for'];

            if ($redo) {
                $count++;
                $column['verdict'] = null;
            }
            $column['ai'] = false;

            return $column;
        }, $after['columns'] ?? []);

        return [$after, $count];
    }

    /**
     * What the importer made of a line, as one comparable string.
     *
     * @param  list<array<string, mixed>>  $parsed
     */
    private function signature(array $parsed): string
    {
        return json_encode(array_map(fn ($p) => [
            $p['matched_label'] ?? null, $p['candidates'] ?? null, $p['product_category'] ?? null, $p['material'] ?? null,
            $p['grade'] ?? null, $p['sub_qty'] ?? null, $p['length_required'] ?? null, $p['skip_reason'] ?? null,
        ], $parsed));
    }

    /**
     * How the sample stands once the verdicts are in.
     *
     * @param  array<string, mixed>  $payload
     * @param  \Illuminate\Support\Collection<int, TemplateRowReview>  $reviews
     * @return array{units: int, correct: int, incorrect: int, unjudged: int}
     */
    public function tally(array $payload, $reviews): array
    {
        $verdict = fn (int $row, int $column) => $reviews->first(fn ($r) => $r->sheet_row === $row && $r->column_index === $column)?->verdict;
        $keys = [];

        foreach ($payload['sheet'] ?? [] as $line) {
            if (($line['parsed'] ?? []) === []) {
                continue;
            }
            foreach (($line['skipped'] ?? false) ? [-2, -3] : [-1] as $column) {
                $keys[] = [$line['n'], $column];
            }
        }

        foreach ($payload['columns'] ?? [] as $column) {
            $keys[] = [(int) $payload['heading_row'], (int) $column['index']];
        }

        $verdicts = array_map(fn ($k) => $verdict($k[0], $k[1]), $keys);

        return [
            'units' => count($keys),
            'correct' => count(array_filter($verdicts, fn ($v) => $v === TemplateRowReview::CORRECT)),
            'incorrect' => count(array_filter($verdicts, fn ($v) => $v === TemplateRowReview::INCORRECT)),
            'unjudged' => count(array_filter($verdicts, fn ($v) => $v === null)),
        ];
    }

    private function codeRef(): ?string
    {
        $ref = @shell_exec('git -C '.escapeshellarg(base_path()).' rev-parse --short HEAD 2>/dev/null');

        return $ref ? trim($ref) : null;
    }
}
