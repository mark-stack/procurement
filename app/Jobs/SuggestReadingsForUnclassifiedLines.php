<?php

namespace App\Jobs;

use App\Models\Project;
use App\Services\UnclassifiedLineRescue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Asks for suggested readings of the lines an upload dropped. Dispatched after the response, so
 * the upload never waits on it - see UnclassifiedLineRescue for what it is and is not trusted with.
 */
class SuggestReadingsForUnclassifiedLines implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    //A suggestion that fails once is not worth a second request to a paid API
    public int $tries = 1;

    public function __construct(public readonly int $projectId) {}

    public function handle(UnclassifiedLineRescue $rescue): void
    {
        $project = Project::query()->find($this->projectId);

        if ($project !== null) {
            $rescue->suggestFor($project);
        }
    }
}
