<?php

namespace App\Services;

use App\Enums\GradeEnums;
use App\Enums\SurfaceEnums;
use App\Models\Product;
use App\Models\Project;
use App\Models\User;
use App\Notifications\CatalogueRowsProposedEmail;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Stocks a standard size a customer's list asked for and the catalogue lacks.
 *
 * It is the only thing that writes to the catalogue without a person, so it is narrow on purpose.
 * Every decision about whether a size is real belongs to StandardSectionCheck, which is arithmetic
 * over what the catalogue already says. This reads what the description asks for, hands the check a
 * fully-specified size, and writes what the check returns - nothing the check did not derive.
 *
 * What it will not do:
 *  - guess a grade. A line that names none, or could mean several, is not proposed: a new grade of an
 *    existing size is a decision about what the business sells, and that stays with a person.
 *  - propose past the check. A refusal is logged and the row is reported to the customer as not found,
 *    exactly as before.
 *
 * What it writes is live at once - the customer's import matches it in the same request - but marked
 * proposed and unreviewed, and carries the project that asked so the reviewer can see why it exists.
 */
class CatalogueProposer
{
    public function __construct(
        private readonly DataClassificationService $classifier = new DataClassificationService,
    ) {}

    /**
     * @param  array{material?: ?string, grade?: ?string, surface?: ?string}  $declared  The row's own columns
     * @return int How many catalogue rows were added
     */
    public function proposeFor(string $description, array $declared, Project $project): int
    {
        if (! config('catalogue.proposals.enabled')) {
            return 0;
        }

        /*
         * Never from test mode. The catalogue is the platform's and is not sandboxed: a proposal
         * written from a test upload would be live, unreviewed, mailed to every admin, and left
         * behind by a clear-out. The size is reported as not found, as it would be with proposals off.
         */
        if ($project->isSandbox()) {
            return 0;
        }

        $spec = $this->specFor($description, $declared, $project);

        if ($spec === null) {
            return 0;
        }

        /*
         * One proposal at a time, platform-wide. The check reads the catalogue and the insert writes
         * it, and the table has no unique key on a spec to stop two uploads asking for the same size
         * at once from each adding it. Whoever waits re-checks and finds the rows already there.
         */
        try {
            return Cache::lock('catalogue-proposals', 30)->block(10, fn () => $this->propose($description, $spec, $project));
        } catch (LockTimeoutException) {
            Log::warning('A catalogue proposal gave up waiting for the proposals lock', ['description' => $description, 'project_id' => $project->id]);

            return 0;
        }
    }

    /**
     * @param  array<string, mixed>  $spec
     */
    private function propose(string $description, array $spec, Project $project): int
    {
        if ($this->overCap($project, $description)) {
            return 0;
        }

        //Fresh each time: its view of the catalogue is read once, and a row added a moment ago must be in it
        $check = (new StandardSectionCheck)->check($spec);

        if (! $check['standard']) {
            Log::info('A size the catalogue lacks was not proposed', [
                'description' => $description,
                'project_id' => $project->id,
                'reasons' => $check['reasons'],
            ]);
            self::noteRefusal($description, $project->id, implode('; ', (array) $check['reasons']));

            return 0;
        }

        $provenance = mb_substr(sprintf('Proposed from project #%d: "%s". Mass from %s.', $project->id, $description, $check['mass']['source']), 0, 1000);

        $added = DB::transaction(function () use ($check, $provenance, $project) {
            $added = [];

            foreach ($check['rows'] as $row) {
                $product = Product::query()->create([
                    ...ProductRules::attributes([...$row, 'baseline_supplier' => $provenance]),
                    'proposed_at' => now(),
                    'proposed_from_project_id' => $project->id,
                ]);
                $added[] = (string) $product->description;
            }

            return $added;
        });

        $this->tellTheAdmins($added, $project);

        return count($added);
    }

    public const REFUSALS_KEY = 'catalogue-proposals-refused';

    /**
     * Sizes refused, newest first, for the review queue. A refusal used to reach the log and nobody:
     * a customer's size reported as not found with no admin-visible sign it was ever asked for.
     */
    public static function noteRefusal(string $description, int $projectId, string $reason): void
    {
        try {
            $list = Cache::get(self::REFUSALS_KEY, []);
            array_unshift($list, ['description' => mb_substr($description, 0, 200), 'project_id' => $projectId, 'reason' => mb_substr($reason, 0, 300), 'at' => now()->toIso8601String()]);
            Cache::put(self::REFUSALS_KEY, array_slice($list, 0, 50), now()->addDays(30));
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The catalogue is shared and these rows are live at once, so one customer cannot add without
     * limit: a ceiling per project and one across the platform per day. Past either, the size is
     * reported as not found, as with proposals off, and the log says why.
     */
    private function overCap(Project $project, string $description): bool
    {
        $perProject = (int) config('catalogue.proposals.max_rows_per_project');
        $perDay = (int) config('catalogue.proposals.max_rows_per_day');

        $project_rows = Product::query()->where('proposed_from_project_id', $project->id)->count();
        $today = Product::query()->where('proposed_at', '>=', now()->subDay())->count();

        $perBusiness = (int) config('catalogue.proposals.max_rows_per_business_per_day');
        $businessId = $project->user?->business_id;
        $business_rows = $businessId === null ? 0 : Product::query()
            ->where('proposed_at', '>=', now()->subDay())
            ->whereIn('proposed_from_project_id', Project::query()
                ->whereIn('user_id', User::query()->where('business_id', $businessId)->select('id'))
                ->select('id'))
            ->count();

        if (($perProject > 0 && $project_rows >= $perProject) || ($perDay > 0 && $today >= $perDay) || ($perBusiness > 0 && $business_rows >= $perBusiness)) {
            Log::warning('A catalogue proposal was refused: a cap was reached', [
                'description' => $description,
                'project_id' => $project->id,
                'project_rows' => $project_rows,
                'rows_last_24h' => $today,
                'business_rows_last_24h' => $business_rows,
            ]);
            self::noteRefusal($description, $project->id, 'a proposal cap was reached');

            return true;
        }

        return false;
    }

    /**
     * Every admin, by email, once per size - see CatalogueRowsProposedEmail.
     *
     * After the commit and never allowed to throw: the rows are already live and the customer's
     * import is waiting on them, so a mail server that is down must not undo either. The queue and
     * the unreviewed flag are what make it findable regardless.
     *
     * @param  list<string>  $descriptions
     */
    private function tellTheAdmins(array $descriptions, Project $project): void
    {
        try {
            //One email per project per hour: the rest of a big upload's sizes are in the queue the first one links to
            if (! Cache::add('catalogue-proposal-mail:'.$project->id, 1, now()->addHour())) {
                return;
            }

            $admins = User::query()->where('is_admin', true)->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new CatalogueRowsProposedEmail($descriptions, $project->id));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The fully specified size a description asks for, or null when it does not pin one down.
     *
     * @param  array<string, mixed>  $declared
     * @return array<string, mixed>|null
     */
    private function specFor(string $description, array $declared, Project $project): ?array
    {
        $read = $this->classifier->readSpecFromText($description, $declared);

        if ($read === null) {
            return null;
        }

        //A row the business is not sold is left out of its import whatever the catalogue holds
        if (! $project->user->business->supplierGroupIsCurrentPlan($read['config']['supplierGroup']->value)) {
            return null;
        }

        $grades = $read['grades'] ?? [];

        //One grade, or none: see the class note
        if (count($grades) !== 1 || ! $grades[0] instanceof GradeEnums || $read['material'] === null) {
            return null;
        }

        $category = (string) $read['config']['productCategory'];

        $spec = [
            'product_category' => $category,
            'material' => $read['material']->value,
            'grade' => $grades[0]->value,
            //A line that says nothing about its finish is bought plain; a catalogue row cannot have no surface
            'surface' => ($read['surface'] ?? SurfaceEnums::NONE)->value,
            'wall' => $read['wall'],
        ];

        return match ($category) {
            //A tube is read by its outside diameter; the nominal bore is the catalogue's to say
            'CHS' => [...$spec, 'precise_width' => $read['width']],
            'ROUND' => [...$spec, 'nominal_width' => $read['width']],
            'EA' => [...$spec, 'nominal_width' => $read['width'], 'nominal_height' => $read['height'] ?? $read['width']],
            //Both sides handed over as read; the check puts the short one first, as the catalogue does
            'RHS', 'SHS' => [...$spec, 'nominal_width' => $read['width'], 'nominal_height' => $read['height'] ?? $read['width']],
            default => null,
        };
    }
}
