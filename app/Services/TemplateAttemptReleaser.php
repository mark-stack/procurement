<?php

namespace App\Services;

use App\Models\MaterialListFile;
use App\Models\Project;
use App\Models\TemplateLearningAttempt;
use App\Models\User;
use App\Notifications\UploadReleasedEmail;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Finishes a customer's failed upload on their behalf, once a template can read it.
 *
 * The customer was told their upload would be finished for them and emailed when it was. This is
 * that: it takes the file kept with the attempt and the name and dates they typed, makes the project
 * as they asked for it - or adds to the one that survived - runs the ordinary importer over it as
 * them, closes the attempt, and tells them.
 *
 * It refuses rather than guesses. If no template reads the file yet, or the name is now taken, it
 * says so and changes nothing, because a half-made project with somebody else's name on it is a
 * worse outcome than an admin being told to go and fix the template first.
 */
class TemplateAttemptReleaser
{
    public function __construct(private readonly UploadImporter $importer) {}

    /**
     * @param  string|null  $name  Replaces the name the customer typed, for when it is now taken
     * @return Project The project the file went into
     *
     * @throws RuntimeException With a sentence an admin can act on
     */
    public function release(TemplateLearningAttempt $attempt, User $by, ?string $name = null): Project
    {
        if ($attempt->released_at !== null) {
            throw new RuntimeException('This upload has already been released.');
        }

        if (! $attempt->awaitsRelease()) {
            throw new RuntimeException('There is nothing to release here: the customer\'s file or the details they entered are no longer kept.');
        }

        //Releasing creates a real project for a real customer; this one was a test, and the clear-out owns it
        if ($attempt->sandbox_user_id !== null) {
            throw new RuntimeException('This upload was made in test mode, so there is no customer waiting on it. It is removed when its owner clears their test data.');
        }

        $details = $attempt->project_details;

        $owner = User::query()->where('business_id', $attempt->business_id)->find($attempt->user_id);

        if ($owner === null) {
            throw new RuntimeException('The customer this upload belongs to no longer has an account.');
        }

        $uploader = filled($details['created_by_user_id'] ?? null)
            ? (User::query()->where('business_id', $attempt->business_id)->find($details['created_by_user_id']) ?? $owner)
            : $owner;

        $file = new UploadedFile(
            Storage::disk(TemplateLearningAttempt::DISK)->path((string) $attempt->sample_path),
            $attempt->file_name,
            null,
            null,
            true,
        );

        //Read as the customer reads it, against their own templates: the answer an upload would get
        $read = (new TemplateService)->readFiles([$file], $owner);

        if (($read['tables'][0] ?? []) === []) {
            throw new RuntimeException('No template of this business reads this file yet. Open it in the form, fix the template and save it, then release it.');
        }

        $this->requireWorkingTemplates($read['tables'][0], $owner, $file);

        $existing = $attempt->project_id !== null ? Project::query()->find($attempt->project_id) : null;

        //A project that survived the upload - added to, or a sibling file of the same upload released first
        $project = $existing ?? $this->siblingsProject($attempt);

        $createdNow = $project === null;

        if ($createdNow) {
            $project = $this->create($attempt, $owner, $uploader, $details, $name);

            $outcome = $this->importer->intoNewProject($project, [$file], $uploader);

            if (! $outcome->succeeded) {
                //intoNewProject deletes the empty shell itself, so the name is free for the next try
                throw new RuntimeException('The file was read but nothing imported: '.$outcome->message);
            }
        } else {
            $outcome = $this->importer->ontoProject($project, $file, $uploader);

            if (! $outcome->succeeded) {
                throw new RuntimeException('The file was read but nothing imported: '.$outcome->message);
            }
        }

        $attempt->forceFill([
            'released_at' => now(),
            'released_by_user_id' => $by->id,
            'released_project_id' => $project->id,
        ])->save();

        //Closes it, and deletes the kept copy - the file now lives with the project
        $attempt->resolve($attempt->template, $by);

        $owner->notify(new UploadReleasedEmail($project, [$attempt->file_name], $createdNow));

        return $project;
    }

    /**
     * Refuses to release through a template that does not pass its own test against this file.
     *
     * Finding a table is not the same as reading it: a template with a wrong column, or one that
     * would drop every row, still matches the file, and releasing through it would send the customer
     * an email saying their project is ready over a broken or empty import. Every template that read
     * a table of this file is put through the same checklist a template has to pass to be saved.
     *
     * @param  array<int, array<string, mixed>>  $tables
     *
     * @throws RuntimeException
     */
    private function requireWorkingTemplates(array $tables, User $owner, UploadedFile $file): void
    {
        $ids = collect($tables)->pluck('template_id')->filter()->unique();

        foreach ($owner->business->templates()->whereIn('id', $ids)->get() as $template) {
            $test = (new TemplateTestService)->run($file, $owner->business, $template->attributesToArray(), $template->id);

            if (! ($test['passed'] ?? false)) {
                $failed = collect($test['checks'] ?? [])->firstWhere('status', TemplateTestChecklist::FAIL);

                throw new RuntimeException(sprintf(
                    'The template "%s" reads this file but does not pass its test, so nothing was released. %s Fix the template and save it, then release it.',
                    $template->name,
                    $failed !== null ? $failed['label'].': '.$failed['detail'] : 'Run it from the templates form to see which check fails.',
                ));
            }
        }
    }

    /**
     * The project an earlier file of the same upload was released into, if one was.
     *
     * An upload of two files that both failed leaves two attempts with the same snapshot. The first
     * released makes the project; the second should join it rather than fail on its own name.
     */
    private function siblingsProject(TemplateLearningAttempt $attempt): ?Project
    {
        $name = $attempt->project_details['name'] ?? null;

        if ($name === null) {
            return null;
        }

        $sibling = TemplateLearningAttempt::query()
            ->where('business_id', $attempt->business_id)
            ->where('user_id', $attempt->user_id)
            ->whereNotNull('released_project_id')
            ->where('project_details->name', $name)
            ->where('id', '<>', $attempt->id)
            ->latest('released_at')
            ->first();

        return $sibling?->released_project_id !== null ? Project::query()->find($sibling->released_project_id) : null;
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function create(TemplateLearningAttempt $attempt, User $owner, User $uploader, array $details, ?string $name): Project
    {
        $name = trim($name ?? (string) ($details['name'] ?? ''));

        if ($name === '') {
            throw new RuntimeException('The project has no name.');
        }

        $taken = $owner->business->projects()
            ->where('projects.done', false)
            ->where('projects.name', $name)
            ->exists();

        if ($taken) {
            throw new RuntimeException("\"{$name}\" is already the name of one of this business's live projects. Give it a different name to release it under.");
        }

        return Project::create([
            'user_id' => $owner->id,
            'created_by_user_id' => $uploader->id !== $owner->id ? $uploader->id : null,
            'name' => $name,
            'reference' => $details['reference'] ?? null,
            'date_materials_required' => $details['date_materials_required'] ?? null,
            'date_fabrication_begins' => $details['date_fabrication_begins'] ?? null,
            'tentative' => (bool) ($details['tentative'] ?? false),
        ]);
    }
}
