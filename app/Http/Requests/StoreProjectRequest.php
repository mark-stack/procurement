<?php

namespace App\Http\Requests;

use App\Models\Project;
use App\PrerequisiteConditions\PrerequisiteConditions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProjectRequest extends FormRequest
{
    /**
     * Keep in step with the limits the modal advertises
     * (resources/js/Components/Modals/NewProjectModal.vue).
     */
    public const MAX_FILES = 10;

    /**
     * The ceiling on one bill of materials, and the only one.
     *
     * It was 1024 here and 2048 on the other upload path, so the same spreadsheet could be refused
     * by the new project modal and accepted by the Bill of Materials one - and a template could be
     * tested against a sample a quarter the size of the file it was being recorded for. The higher
     * of the two, because the lower one refuses files that import today. Everything that takes a
     * material list reads this: ProductController, TestTemplateRequest and the proposal screen.
     */
    public const MAX_FILE_KILOBYTES = 2048;

    /**
     * The finished project whose name this one is taking, resolved while validating.
     *
     * @see self::finishedProjectHoldingTheName()
     */
    private ?Project $projectToRetire = null;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * Trim before validating, not after.
     *
     * The modal trims the name on its way out because a project saved as "   " is blank everywhere
     * it is displayed. Anything posting straight at the route skipped that, and "required" is happy
     * with a string of spaces - so the guard lived only in the browser. Doing it here also means the
     * duplicate-name check compares what will actually be stored.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('name'))) {
            $this->merge(['name' => trim($this->input('name'))]);
        }

        //A reference of nothing but spaces is no reference, and the card only draws it when it is set
        if (is_string($this->input('client'))) {
            $this->merge(['client' => trim($this->input('client')) ?: null]);
        }

        if (is_string($this->input('reference'))) {
            $this->merge(['reference' => trim($this->input('reference')) ?: null]);
        }
    }

    public function rules(): array
    {
        $user = auth()->user();
        $business = $user->business;
        /*
         * Every live project of the business, read directly. This used to go through
         * Business::currentProjects(), which only reached projects that already had
         * pieces in an active batch - a project being created has none, so the guard
         * never fired and duplicate names went straight through. That method and the
         * inverted scope behind it have since been deleted.
         */
        $allCurrentProjectNames = $business->projects()
            ->where("projects.done", false)
            ->pluck("projects.name")
            ->toArray();

        /*
         * A finished job is not holding its name.
         *
         * The list above is every project not yet marked done, and a project that went all the way
         * through - quoted, ordered, delivered, its batch closed - keeps that flag until its owner
         * retires it by hand. So a name whose job is over, and which the board stopped showing when
         * the batch was marked done, was still refused here; the user was told to go and mark done
         * a project they could only find under Past Batches.
         *
         * Finished is deliberately not read off projects.done - see Project::isFinished, which asks
         * the batches. Only a project this user may retire on their own is let go of: a colleague's
         * is not ours to file away, and that is markProjectDone's second condition.
         */
        $finishedClash = $this->finishedProjectHoldingTheName();

        if ($finishedClash !== null) {
            $allCurrentProjectNames = array_values(
                array_diff($allCurrentProjectNames, [$finishedClash->name]),
            );
        }

        return [
            /*
             * "max" and a typed reference, both of which were missing. The modal puts no maxlength on
             * either input and never renders the reference field at all, so the only limit on what
             * reached the database was whatever the poster felt like sending - see the constants on
             * the Project model for what each one costs.
             */
            'name' => [
                'required',
                'string',
                'max:'.Project::MAX_NAME_CHARACTERS,
                Rule::notIn($allCurrentProjectNames),
            ],
            'reference' => ['nullable', 'string', 'max:'.Project::MAX_REFERENCE_CHARACTERS],
            //Who the job is for. Optional; matched to the business's existing clients by ProjectController
            'client' => ['nullable', 'string', 'max:'.\App\Models\Client::MAX_NAME_CHARACTERS],
            /*
             * Which colleague this job is for, when somebody is uploading on their behalf - the
             * draftsman case this whole column exists for (see the migration adding
             * created_by_user_id). Absent, or your own id, means the plain case.
             *
             * Scoped to the business, not just to "a user that exists": this id decides who owns a
             * project, who is reminded about its deadline and who may mark it done, so an arbitrary id
             * would hand a stranger a project - and hide it from the person who uploaded it, since
             * their own board is drawn from their business's users.
             */
            'project_manager_id' => [
                'nullable',
                'integer',
                Rule::exists('users', 'id')
                    ->where('business_id', $business->id)
                    ->whereNull('membership_pending_since')
                    ->whereNull('deactivated_at'),
            ],
            'date_materials_required' => 'nullable|date|after:today',
            /*
             * When the shop starts fabricating - the one date asked for, and the only one required.
             *
             * No "after:today", deliberately. Every other date rule here is about a deadline being
             * worth setting; this one is a fact about the job, and a material list often arrives for
             * a job already on the floor (a late change, a line that was missed, a project being put
             * on the board after it started). Refusing those would refuse the upload itself, with
             * the file attached and nothing the user can do about it but lie about the date. See the
             * same lesson in UpdateProjectRequest, where "after:today" on the materials date made
             * older projects impossible to rename.
             */
            'date_fabrication_begins' => ['required', 'date', 'after:2000-01-01', 'before:'.now()->addYears(5)->toDateString()],
            'tentative' => 'required|boolean',
            'excel' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            /*
             * Every one of these was previously enforced in the browser only - the
             * modal's accept attribute, its file counter and its size check. Anything
             * posting straight at the route could hand Excel::toArray an executable
             * of any size.
             */
            'excel.*' => [
                'required',
                'file',
                'mimes:xls,xlsx',
                'max:'.self::MAX_FILE_KILOBYTES,
            ],
        ];
    }

    /**
     * The finished project of this user's that is still carrying the requested name, if any.
     *
     * Its name is let through the uniqueness rule, and ProjectController::store marks it done once
     * the new project has actually imported something - the same press the user used to be asked
     * for, made on their behalf. Nothing here writes: a request that goes on to fail validation for
     * some other reason must leave the old project exactly as it found it.
     *
     * Only ever a project this user may retire on their own (PrerequisiteConditions::markProjectDone
     * asks, and answers "your own" among other things), and only a finished one: a live job keeps
     * its name, and the rejection the user gets for it is the whole story.
     */
    public function finishedProjectHoldingTheName(): ?Project
    {
        if ($this->projectToRetire !== null) {
            return $this->projectToRetire;
        }

        $name = $this->input('name');

        if (! is_string($name) || $name === '') {
            return null;
        }

        $user = auth()->user();

        /*
         * Off Project rather than through Business::projects(), which is an untyped
         * HasManyThrough and hands back a bare Model - see the same choice in
         * Business::projectsReadyForBatching.
         */
        $clash = Project::query()
            ->whereRelation('user', 'business_id', $user->business->id)
            ->where('done', false)
            ->where('name', $name)
            ->first();

        if ($clash === null || ! $clash->isFinished()) {
            return null;
        }

        if (! (new PrerequisiteConditions)->markProjectDone($user, $clash)) {
            return null;
        }

        return $this->projectToRetire = $clash;
    }

    public function messages(): array
    {
        return [
            'name.not_in' => 'Pick a name different to your other live projects - a name comes free once its job is finished or marked done',
            'date_fabrication_begins.required' => 'Tell us when fabrication begins - the materials have to be quoted, ordered and delivered before then.',
            'project_manager_id.exists' => 'Pick a project manager from your own company.',
            'excel.max' => 'Maximum '.self::MAX_FILES.' BOM files can be uploaded.',
            'excel.*.mimes' => 'Each material list must be an Excel file (.xls or .xlsx).',
            'excel.*.max' => 'Each material list must be under 2Mb.',
        ];
    }

    public function attributes(): array
    {
        return [
            'excel' => 'material lists',
            'excel.*' => 'material list',
            //Otherwise a bad date reads as "The date fabrication begins is not a valid date"
            'date_fabrication_begins' => 'fabrication start date',
        ];
    }
}
