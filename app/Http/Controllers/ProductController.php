<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreProjectRequest;
use App\Models\Project;
use App\PrerequisiteConditions\PrerequisiteConditions;
use App\Jobs\ProcessUploadImport;
use App\Models\UploadImport;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ProductController extends Controller
{
    /**
     * Extract and save the materials in an uploaded bill of materials - and, when nothing recorded
     * can read it, work out how to read it first.
     *
     * That second half is new and is the whole of what onboarding used to be. A file matching none of
     * the business's templates used to end here with "didn't auto-detect properly, did the template
     * change? Please email the file to support", which is the product telling a customer that the
     * next step is an email and two business days. It is now taken to TemplateLearningService, which
     * describes the sheet, runs the real importer over its description, and records a template if
     * every check that would stop an admin saving one passes. Then detection is asked again - and the
     * ordinary path below runs, because by then there is nothing unusual about this file.
     */
    public function store(Request $request, Project $project): RedirectResponse
    {
        Gate::authorize('owned', $project);

        $user = auth()->user();

        //Prerequisite conditions
        //Not uploadMaterials: steel already on a batch does not stop more being added - see addMaterials
        $prerequisiteAddMaterials = (new PrerequisiteConditions())->addMaterials(
            $user,
            $project,
        );
        abort_if(! $prerequisiteAddMaterials, 403);

        //Validate
        //One ceiling for a material list wherever it is uploaded - see StoreProjectRequest
        $request->validate([
            'excel' => 'required|mimes:xlsx,xls|max:'.StoreProjectRequest::MAX_FILE_KILOBYTES,
        ]);

        /*
         * Kept and handed to a worker. Reading the list, writing a template for it if there is none,
         * and importing it is two model calls and a full extraction for a format we have never seen -
         * see UploadImporter, which is where all of it now happens, and ProcessUploadImport.
         */
        $upload = UploadImport::accept(
            UploadImport::KIND_ADD_MATERIALS,
            $user,
            $project,
            [$request->file('excel')],
        );

        ProcessUploadImport::dispatch($upload->id);

        $upload->refresh();

        //Not finished: the page is told which upload to ask about, and asks until there is an answer
        if (! $upload->isFinished()) {
            return back()->with('upload', $upload->id);
        }

        if (! $upload->succeeded) {
            return back()->with('warning', $upload->message);
        }

        return back()
            ->with('project', $project)
            /*
             * Only when a template was just written for this file. Saying nothing would leave the
             * customer to notice for themselves that a format we had never seen now works, and the
             * sentence is also the only place the name we gave it appears.
             */
            ->with($upload->message ? ['success' => $upload->message] : []);
    }
}
