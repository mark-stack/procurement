<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Http\Requests\UpdateProjectRequest;
use App\Models\Batch;
use App\Models\MaterialListFile;
use App\Models\Project;
use App\PrerequisiteConditions\PrerequisiteConditions;
use App\Jobs\ProcessUploadImport;
use App\Models\UploadImport;
use App\Services\NotificationImplementations\NotificationColleagueMovedDateImplementation;
use App\Services\SheetReader;
use App\Services\SheetTooLargeException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProjectController extends Controller
{
    /**
     * Create a project and import the bills of materials uploaded with it - writing the template for
     * any of them we have no template for.
     *
     * That last part is what onboarding used to be, and this is the path it mattered most on: the new
     * project modal is where a customer's very first spreadsheet arrives. A file matching nothing used
     * to fail validation here, before the project was even created, with "didn't auto-detect properly,
     * did the template change?" - to a business for which no template had ever been recorded. There
     * was no template to change.
     */
    public function store(StoreProjectRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $user = auth()->user();

        $files = $request->file('excel');

        /*
         * Read every upload once, here, only to refuse the ones that are not spreadsheets at all - or
         * that our own detection threw on - before anything is created. Nothing can be written for
         * these, so there is nothing to gain by going on, and the modal wants them named at once.
         *
         * Everything slow happens after this, in a worker: see ProcessUploadImport.
         */
        /*
         * Header only - see SheetReader::isOpenable. The full read, formulas and all, used to happen
         * here AND again in the worker, inside a web request, for up to five files.
         */
        $unreadable = [];
        $tooLarge = [];

        foreach ($files as $file) {
            try {
                SheetReader::isOpenable($file);
            } catch (SheetTooLargeException $e) {
                $unreadable[] = $file->getClientOriginalName();
                $tooLarge[] = $file->getClientOriginalName().' ('.$e->figures().')';
            } catch (\Throwable) {
                $unreadable[] = $file->getClientOriginalName();
            }
        }

        if (count($unreadable) > 0) {
            throw ValidationException::withMessages([
                //Names only: the modal matches these against the files it holds to take them off the list
                'invalid_template' => [$unreadable],
                //Why, for the ones that were refused on size - which is the one cause the user can fix
                'file_too_large' => $tooLarge,
            ]);
        }

        /*
         * Who the job is for.
         *
         * user_id is the project manager, and until now it was whoever was logged in - which in a
         * fabricator with a drawing office is the draftsman, not the manager running the job. The
         * manager is chosen on the upload page and recorded here, and the uploader is kept in
         * created_by_user_id - which is what lets them add the rest of the materials later and finish
         * an import that stops at a clarification. Null when nobody is acting on anybody's behalf:
         * see Project::isManagedBy.
         *
         * The id is already known to be a user of this business - StoreProjectRequest scopes it -
         * so nothing here can hand a project to a stranger.
         */
        //Cast: an upload is multipart, so this arrives as a string and "2" !== 2 would read every
        //manager picking themselves as somebody acting on their own behalf
        $projectManagerId = (int) ($validated['project_manager_id'] ?? $user->id);
        $onBehalfOfColleague = $projectManagerId !== $user->id;

        /*
         * Create project. Made now rather than by the worker so the name is held from the moment the
         * customer pressed the button, and discarded by the worker if nothing came of the files.
         */
        $project = Project::create([
            'user_id' => $projectManagerId,
            'created_by_user_id' => $onBehalfOfColleague ? $user->id : null,
            'name' => $validated['name'],
            'reference' => $validated['reference'] ?? null,
            //Shared by the whole business: an existing client of that name is reused, not duplicated
            'client_id' => \App\Models\Client::findOrCreateFor($user->business, $validated['client'] ?? null)?->id,
            'date_materials_required' => $validated['date_materials_required'] ?? null,
            //Required by the request, so there is always an answer here - no ?? null
            'date_fabrication_begins' => $validated['date_fabrication_begins'],
            'tentative' => $validated['tentative'],
        ]);

        /*
         * Two presses of the button at once both pass the name rule, which reads before either writes.
         * The lowest id keeps the name and the other is taken back, so the answer does not depend on
         * which request got to look last. The finished job this one is taking the name from is not a
         * rival, and is retired by the import.
         */
        $rivalIds = Project::query()
            ->whereRelation('user', 'business_id', $user->business_id)
            ->where('done', false)
            ->where('name', $project->name)
            ->where('id', '!=', $project->id)
            ->when($request->finishedProjectHoldingTheName(), fn ($q, $finished) => $q->where('id', '!=', $finished->id))
            ->pluck('id');

        if ($rivalIds->contains(fn (int $id) => $id < $project->id)) {
            $project->delete();

            throw ValidationException::withMessages([
                'name' => 'Pick a name different to your other live projects - a name comes free once its job is finished or marked done',
            ]);
        }

        /*
         * The project exists from here, holding its name. If keeping the files fails - a full disk -
         * nothing else would ever remove it, and the customer could not retry the name they just used.
         */
        try {
            $upload = UploadImport::accept(
                UploadImport::KIND_NEW_PROJECT,
                $user,
                $project,
                $files,
                $request->finishedProjectHoldingTheName(),
            );
        } catch (\Throwable $e) {
            $project->delete();

            throw $e;
        }

        return $this->answer($upload);
    }

    /**
     * Start importing, and say what the page should do next.
     *
     * Where the queue runs jobs inline - tests, and a machine with no worker - the answer is already
     * there and is given as it always was. Where it does not, the page is told which upload to ask
     * about and asks until there is one.
     */
    private function answer(UploadImport $upload): RedirectResponse
    {
        ProcessUploadImport::dispatch($upload->id);

        $upload->refresh();

        if(! $upload->isFinished()){
            return back()->with('upload', $upload->id);
        }

        return $upload->succeeded
            ? back()->with('project', $upload->project)
            : back()->with('warning', $upload->message);
    }

    /**
     * Rename a job, or move the day it starts on the saw.
     *
     * The second of those is not a private fact about one project. A batch is quoted, bought and
     * delivered as one, and the day its steel has to be at the workshop is the earliest fabrication
     * date among the jobs on it - so moving yours can move the deadline of every colleague whose work
     * is on the same batch, and their card is coloured off it. UpdateProjectRequest decides whether
     * the move is allowed at all (PrerequisiteConditions::moveFabricationDate); this tells the people
     * it lands on, which is the half nothing did.
     *
     * Only the live batches. A done one has nothing left to be late for, and the gate above has
     * already refused the edit where every batch carrying this steel is finished.
     */
    public function update(UpdateProjectRequest $request, Project $project): RedirectResponse
    {
        Gate::authorize('owned', $project);

        $validated = $request->validated();

        $user = auth()->user();

        /*
         * The batches this job is on, with the day each of them is currently wanted by - read before
         * the save, because that is the only moment the old day still exists anywhere. The column is
         * overwritten in place and every date on the page is derived from it at read time.
         */
        $liveBatches = Batch::query()
            ->active()
            ->whereIn('id', $project->pieces()->whereNotNull('batch_id')->distinct()->pluck('batch_id'))
            ->get();

        $datesBefore = $liveBatches->mapWithKeys(fn (Batch $batch) => [
            $batch->id => Project::earliestMaterialsRequiredDate($batch->projectDates(), $project->user?->business)?->toDateString(),
        ]);

        $project->update($validated);

        $notifier = new NotificationColleagueMovedDateImplementation;

        foreach ($liveBatches as $batch) {
            //Re-read: projectDates() is deliberately not memoised, so this sees the date just saved
            $projectsOnBatch = $batch->projectDates();
            $requiredBy = Project::earliestMaterialsRequiredDate($projectsOnBatch, $project->user?->business);

            //A rename, or a move that the earlier date of some other job on the batch absorbs
            if (($datesBefore[$batch->id] ?? null) === $requiredBy?->toDateString()) {
                continue;
            }

            $notifier->notifyBatchManagers($batch, $projectsOnBatch, $user, $requiredBy);
        }

        return back();
    }

    public function destroy(Project $project): RedirectResponse
    {
        /**
         * Single purpose: toggle done/reopen
         *
         * The gate only asks whether the project belongs to your business, which is every
         * colleague's project in the shared Nesting column - and the done list this
         * reopens from is filtered to your own projects, so retiring a colleague's project
         * hid it from the board with no way back for anyone but them.
         */
        Gate::authorize('owned', $project);

        /*
         * A caller that says which state it wants (?done=1 / ?done=0) gets an idempotent request: a
         * double-click or a retried post that finds the project already there changes nothing,
         * instead of flipping it straight back. Without it this is the old toggle.
         */
        $wanted = request()->has('done') ? request()->boolean('done') : null;

        if ($wanted !== null && $wanted === (bool) $project->done) {
            return back();
        }

        $user = auth()->user();
        $prerequisiteConditions = new PrerequisiteConditions();

        $allowed = $project->done
            ? $prerequisiteConditions->reopenProject($user, $project)
            : $prerequisiteConditions->markProjectDone($user, $project);

        abort_unless($allowed, 403);

        /*
         * A restore can land on a name that has been given away in the meantime - see
         * PrerequisiteConditions::reopenProjectNameIsFree for why that is worse than untidy, and why
         * this is a sentence rather than another abort_unless. The owner can rename the done
         * project and try again.
         */
        if ($project->done && ! $prerequisiteConditions->reopenProjectNameIsFree($project)) {
            return back()->withErrors([
                'done' => 'Another live project is already called "'.$project->name.'". Rename this'
                    .' one before restoring it, or the board will show two projects under the same'
                    .' name and nothing downstream can tell them apart.',
            ]);
        }

        //Flipped under a lock, from the row as it is now, so two presses that both passed the gate cannot disagree
        DB::transaction(function () use ($project, $wanted): void {
            $locked = Project::query()->whereKey($project->id)->lockForUpdate()->firstOrFail();

            //The state the gate judged, so a second plain press arriving behind the first is a no-op rather than a flip back
            $target = $wanted ?? ! $project->done;

            if ((bool) $locked->done !== $target) {
                $locked->done = $target;
                $locked->save();
            }
        });

        return back();
    }
}
