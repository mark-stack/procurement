<?php

namespace App\Http\Controllers;

use App\Enums\TemplateEnums;
use App\Enums\TemplateSourceEnums;
use App\Http\Requests\StoreTemplateRequest;
use App\Http\Requests\UpdateTemplateRequest;
use App\Models\Business;
use App\Models\ImportRun;
use App\Models\Template;
use App\Models\TemplateLearningAttempt;
use App\Services\TemplateChecks;
use App\Services\TemplateLearningService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class TemplateController extends Controller
{
    /*
     * Everything except the screenshot. Each one is up to 750KB of base64, and sending them all
     * inline put every screenshot in the page props on every visit - including the redirect back
     * after each create, update and delete - to render a 128x80 thumbnail. The thumbnails come
     * from AdminTemplateScreenshotController, which the browser can cache per template.
     *
     * The same mistake on the admin users page measured an 11.5MB response.
     */
    //How recent a read makes a template "in use" for the delete guard
    private const IN_USE_DAYS = 30;

    private const COLUMNS = [
        'id',
        'business_id',
        'name',
        'source',
        'type',
        'heading_cell',
        'expected_heading_labels',
        'first_description_cell',
        'first_material_cell',
        'first_grade_cell',
        'first_surface_cell',
        'first_length_required_cell',
        'first_width_required_cell',
        'first_sub_qty_cell',
        'skip_or_finish_check_cell',
        'should_skip_row',
        'is_last_data_row',
        'compound_description_prefix',
        'compound_description_suffix',
        'compound_description_cells',
        'assembly_mark_rule',
        'assembly_mark_cell',
        'length_width_units',
        'web_source',
        'active',
        //Who wrote this row and whether anybody has read it since - see the provenance migration
        'generated_by_ai',
        'reviewed_at',
        //awaiting_release and verified are read off these two; left out of the select they read as null, so a released template looked held
        'verified_at',
        'released_at',
        'updated_at',
    ];

    /**
     * Display a listing of the resource.
     */
    public function index(Business $business): Response
    {
        return Inertia::render('AdminTemplatesIndex', [
            'templates' => $this->present($this->listed($business->templates())),
            /*
             * The uploads this business made that matched nothing and could not be read automatically.
             * This is the only thing in the product that still needs a person, so it is the first
             * thing on the screen when there is one - see the Vue page.
             */
            'attempts' => $this->attempts($business),
            /*
             * Two fields, not the model. A Business serializes 23 columns including every
             * cost and pricing setting, and this page reads the id and the domain.
             */
            'business' => [
                'id' => $business->id,
                'domain' => $business->domain,
            ],
            'sources' => array_column(TemplateSourceEnums::cases(), 'value'),
            'types' => array_column(TemplateEnums::cases(), 'value'),
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(
        StoreTemplateRequest $request,
        Business $business,
        TemplateLearningService $learning,
    ): RedirectResponse {
        /*
         * Without the token, which is proof that this template was tested and not a column of the
         * table - the model is $guarded = [], so anything left in here is handed straight to the
         * insert. See TemplateTestCertificate.
         */
        $template = $business->templates()->create(
            collect($request->validated())->except('template_test_token')->all(),
        );

        /*
         * An admin recording a template answers the failed uploads it can read. Each unresolved
         * attempt's stored spreadsheet is re-read and matched the way an upload is, so the list
         * closes itself rather than leaving somebody to work out which rows this covered - including
         * the ones they were not looking at, which is the case worth having: one customer's format
         * usually arrives several times before anybody gets to it.
         */
        /*
         * The template is already saved, so a sample that cannot be read must not turn this into a 500:
         * the admin would press Create again and be told the name is taken. The attempts stay open and
         * the next template recorded tries them again.
         */
        try {
            $resolved = $learning->resolveSettled($business, $template, $request->user());
        } catch (Throwable $e) {
            report($e);
            $resolved = 0;
        }

        return back()->with($resolved > 0 ? [
            'success' => sprintf(
                '"%s" recorded, and it reads %s that could not be read before.',
                $template->name,
                $resolved === 1 ? '1 upload' : $resolved.' uploads',
            ),
        ] : []);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(UpdateTemplateRequest $request, Business $business, Template $template): RedirectResponse
    {
        /*
         * No screenshot key when the field came back blank, so the stored one is left alone.
         *
         * Without the token, for the same reason store() drops it: an edit that changes what gets
         * read now has to carry one - see UpdateTemplateRequest - and it is proof of a test rather
         * than a column of the table.
         */
        $attributes = collect($request->validated())->except(['template_test_token', 'version'])->all();

        /*
         * A person has just changed what a machine-written template reads and watched it pass a test
         * against a real sheet, which is more than a review is. Leaving the old stamp would show a
         * template as read by somebody last month when its cells are not the ones they read; leaving
         * it empty would keep a template an admin has just rewritten in the unread queue.
         */
        if ($request->changesWhatIsRead() && ($template->generated_by_ai || $template->reviewed_at !== null)) {
            $attributes['reviewed_at'] = now();
            $attributes['reviewed_by_user_id'] = $request->user()?->id;
        }

        $template->update($attributes);

        return back();
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Business $business, Template $template): RedirectResponse
    {
        /*
         * A template that has read an upload in the last month is in use, and the delete is a hard one:
         * the row goes and so does its screenshot, which the change log leaves out. Switching it off is
         * the same thing for the customer and can be undone.
         */
        if ($template->active && ImportRun::where('template_id', $template->id)->where('created_at', '>=', now()->subDays(self::IN_USE_DAYS))->exists()) {
            return back()->with('warning', sprintf(
                '"%s" has read an upload in the last %d days. Switch it off instead - that stops it matching and can be undone.',
                $template->name,
                self::IN_USE_DAYS,
            ));
        }

        $template->delete();

        return back();
    }

    /**
     * The failed learning attempts this screen leads with, newest first.
     *
     * Unresolved only. A resolved attempt is a question that has been answered - usually by the
     * template that answered it, which is in the list above - and a screen that kept showing them
     * would turn into a log nobody reads rather than a list of work.
     *
     * The proposal travels in full, because it is what fills the form in when the admin opens the
     * row: the whole value of keeping a failed attempt is that they start from what was proposed and
     * wrong rather than from an empty form. The checks travel in full for the same reason - they say
     * which part was wrong.
     *
     * @return array<int, array<string, mixed>>
     */
    private function attempts(Business $business): array
    {
        return $business->templateLearningAttempts()
            ->unresolved()
            ->with('user:id,name,email')
            ->orderByDesc('id')
            ->get()
            ->map(fn (TemplateLearningAttempt $attempt) => [
                'id' => $attempt->id,
                'file_name' => $attempt->file_name,
                'outcome' => $attempt->outcome->value,
                'headline' => $attempt->headline,
                'proposal' => $attempt->proposal,
                'checks' => $attempt->checks ?? [],
                'findings' => $attempt->findings ?? [],
                //Who uploaded it, so an admin can ask them about their own report
                'uploaded_by' => $attempt->user?->email,
                'uploaded_at' => $attempt->created_at->toDateTimeString(),
                /*
                 * Whether the file is still there. It is deleted when the attempt is resolved and
                 * pruned after the retention window, so the download is offered rather than assumed -
                 * a dead download button on the one screen that exists to reproduce a failure would
                 * be the most annoying possible bug here.
                 */
                'has_sample' => $attempt->hasSample(),
                /*
                 * A customer is waiting on this upload becoming a project. What they asked for is
                 * shown so the admin knows what releasing will create, and whether a template has
                 * been recorded since that reads the file.
                 */
                'awaits_release' => $attempt->awaitsRelease(),
                'answered' => $attempt->template_id !== null,
                'project_name' => $attempt->project_details['name'] ?? null,
                'fabrication_date' => $attempt->project_details['date_fabrication_begins'] ?? null,
            ])
            ->all();
    }

    /**
     * Every column the screen reads, and the first few characters of the one it must not load.
     *
     * @param  Builder<Template>|HasMany<Template, Business>  $query
     * @return Collection<int, Template>
     */
    private function listed(Builder|HasMany $query): Collection
    {
        return $query
            ->select(self::COLUMNS)
            //substr(), so "is there a screenshot" costs 22 characters instead of 750KB
            ->selectRaw('substr(screenshot, 1, 22) as screenshot_head')
            /*
             * By id, not created_at. Recording a business's templates is one sitting at one
             * screen, so several rows share a timestamp stored to the second - and "newest
             * first" then picks between them arbitrarily.
             */
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  Collection<int, Template>  $templates
     * @return array<int, array<string, mixed>>
     */
    /**
     * The earliest stored upload a template read, or null where there is none (or the disk lost it).
     */
    public static function sourceFileFor(Template $template): ?\App\Models\MaterialListFile
    {
        $file = \App\Models\MaterialListFile::query()
            ->whereIn('id', \App\Models\ImportRun::query()
                ->where('template_id', $template->id)
                ->whereNotNull('material_list_file_id')
                ->select('material_list_file_id'))
            ->whereNotNull('path')
            ->oldest('id')
            ->first();

        return $file?->isDownloadable() ? $file : null;
    }

    /**
     * @param  Collection<int, Template>  $templates
     */
    private function present(Collection $templates): array
    {
        //One query for the page: the name of the first upload each template read
        $sourceNames = \App\Models\ImportRun::query()
            ->whereIn('import_runs.template_id', $templates->pluck('id'))
            ->whereNotNull('import_runs.material_list_file_id')
            ->join('material_list_files', 'material_list_files.id', '=', 'import_runs.material_list_file_id')
            ->whereNotNull('material_list_files.path')
            ->orderBy('material_list_files.id')
            ->get(['import_runs.template_id', 'material_list_files.original_filename'])
            ->unique('template_id')
            ->pluck('original_filename', 'template_id');

        return $templates->map(fn (Template $template) => [
            ...$template->only(array_diff(self::COLUMNS, ['business_id', 'updated_at'])),
            /*
             * Whether there is a thumbnail to ask for. The screenshot itself is deliberately not
             * in these props, so without this the page points an <img> at an endpoint that 404s
             * for every seeded template - none of them is a photograph of a customer's file.
             *
             * Read from the first few characters rather than the column, because the column is
             * the 750KB this whole select exists to leave behind.
             */
            'has_screenshot' => str_starts_with((string) $template->screenshot_head, 'data:image/'),
            //The row as loaded; the edit sends it back so a save over somebody else's can be refused
            'version' => $template->updated_at?->getTimestamp(),
            'detection' => $this->detectionSummary($template),
            /*
             * Written by a customer's own upload and never read by a person. Both halves are needed
             * to say that, and "needs reading" is the only thing the screen does with either - see
             * Template::scopeAwaitingReview().
             */
            'awaiting_review' => $template->generated_by_ai && $template->reviewed_at === null,
            //Reviewed, but customers are still held from closing batches on it: fix, re-run until clean, then release
            'awaiting_release' => $template->generated_by_ai && $template->released_at === null,
            'verified' => $template->verified_at !== null,
            'source_file_name' => isset($sourceNames[$template->id]) ? (string) $sourceNames[$template->id] : null,
        ])->all();
    }

    /**
     * Whether this row is matched against uploads at all, and everything questionable about it.
     *
     * A row recorded before templates drove detection has cell references and no heading row, so
     * there is nothing to find it by; it says which part is missing rather than sitting there
     * looking like a working template.
     *
     * @return array{detects: bool, blocked_by: list<string>, warnings: array<int, string>}
     */
    private function detectionSummary(Template $template): array
    {
        return [
            'detects' => $template->active && $template->canDetect(),
            'blocked_by' => $template->undetectableReasons(),
            /*
             * Everything odd about the row that is not bad enough to refuse. None of it is refused
             * on save, so this list is the only place it shows.
             */
            'warnings' => array_map(
                fn (array $finding) => $finding['message'],
                TemplateChecks::warnings((new TemplateChecks)->record($template->attributesToArray())),
            ),
        ];
    }
}
