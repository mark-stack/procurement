<?php

namespace App\Services;

use App\Models\Project;
use RuntimeException;

/**
 * Asks a model what the lines the importer could not read were probably meant to say.
 *
 * The importer drops a line it cannot classify, and says so. Most of those lines are headings and
 * notes; a few are real steel written in a way the classifier does not know, and for those the
 * message is a dead end - the user can see what was missed and can do nothing about it except
 * retype it. This closes that gap, and nothing more: it SUGGESTS.
 *
 * What the model is trusted with is rewriting. It is never trusted with a decision:
 *
 *  - Only lines this importer already dropped are sent, so it cannot touch anything that imported.
 *  - A rewrite that is not in the list it was given is discarded, so it cannot invent a line.
 *  - A rewrite is kept only if the ordinary classifier reads it as a category AND the catalogue
 *    has something for it. A suggestion that names a section the catalogue does not stock is not
 *    offered, because acting on it would produce another line in the "not found" list.
 *  - Nothing is imported. The user retypes the line or fixes the sheet, with the reading in front
 *    of them, which is the one place a wrong guess costs nothing.
 *
 * Failing to ask is never a failure: this runs after the response has gone, and every way it can go
 * wrong leaves the project exactly as the import left it.
 */
class UnclassifiedLineRescue
{
    /** The most lines one upload sends. Past this the sheet has a different problem. */
    private const MAX_LINES = 40;

    private readonly AnthropicService $anthropic;

    public function __construct(
        ?AnthropicService $anthropic = null,
        private readonly DataClassificationService $classifier = new DataClassificationService,
    ) {
        $this->anthropic = $anthropic ?? app(AnthropicService::class);
    }

    /**
     * Record a suggested reading against the project for each line that earns one.
     *
     * @return int How many suggestions were recorded
     */
    public function suggestFor(Project $project): int
    {
        if (! config('anthropic.rescue.enabled') || ! $this->anthropic->isConfigured()) {
            return 0;
        }

        $items = $project->unimportedItems();
        $lines = array_slice(array_values(array_unique([...$items['unclassified'], ...$items['possiblyMissed']])), 0, self::MAX_LINES);

        //Already suggested for, which is not worth asking twice
        $known = array_map(fn (string $entry) => explode(' → ', $entry, 2)[0], $items['suggested']);
        $lines = array_values(array_diff($lines, $known));

        if ($lines === []) {
            return 0;
        }

        if (! AnthropicBudget::spend($project->user->business_id)) {
            return 0;
        }

        try {
            $answer = $this->anthropic->structuredJson(
                'unclassified_line_rescue',
                $this->schema(),
                $this->instructions(),
                "Lines:\n".json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                (int) config('anthropic.rescue.timeout'),
                $this->anthropic->lightModel(),
            );
        } catch (RuntimeException $exception) {
            //Logged by the service where it is worth logging; the project is as the import left it
            return 0;
        }

        $suggestions = [];

        foreach ($answer['lines'] ?? [] as $entry) {
            $original = $entry['line'] ?? null;
            $reading = trim((string) ($entry['normalised_descriptor'] ?? ''));

            if (! in_array($original, $lines, true) || ($entry['is_steel_material'] ?? false) !== true || $reading === '') {
                continue;
            }

            if ($this->classifier->findProductConfigFromText($reading) === null) {
                continue;
            }

            $matches = $this->classifier->findGeneralProductMatchesFromText($reading, $project->user);

            if (($matches['results'] ?? []) === []) {
                continue;
            }

            $suggestions[] = $original.' → '.$reading;
        }

        if ($suggestions !== []) {
            $project->refresh();
            $project->recordUnimportedItems([], [], [], [], [], [], $suggestions);
        }

        return count($suggestions);
    }

    private function instructions(): string
    {
        return <<<'TEXT'
You help a steel fabricator's procurement software read a bill of materials. You are given lines from a
material list that the software could not recognise. For each line decide whether it names a piece of
structural steel, plate, bar, tube, fastener or similar stock, and if it does, rewrite it in the plain
designation a steel supplier would use, such as "310UB40", "250PFC", "100x50x3 RHS", "20PL" or "M16 x 80 bolt".

Rules:
- Rewrite only what the line already says. Never add a size, grade or length that is not in it. If the
  line is missing something you would need to name the product, answer is_steel_material true only if
  you can still give a designation; otherwise give null.
- Headings, notes, totals, subtotals, assembly names and anything that is not stock are not materials.
- Return one entry for every line you were given, with the line copied exactly as it was sent.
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
                'lines' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'line' => ['type' => 'string', 'description' => 'The line, copied exactly as it was sent.'],
                            'is_steel_material' => ['type' => 'boolean'],
                            'normalised_descriptor' => ['type' => ['string', 'null'], 'description' => 'The plain designation, or null.'],
                        ],
                        'required' => ['line', 'is_steel_material', 'normalised_descriptor'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['lines'],
            'additionalProperties' => false,
        ];
    }
}
