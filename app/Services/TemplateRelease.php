<?php

namespace App\Services;

use App\Models\ImportRun;
use App\Models\MaterialListFile;
use App\Models\Template;
use App\Models\User;
use App\Notifications\TemplateReviewedEmail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Gives a verified template's fixes to the customers it has been reading for.
 *
 * Every list the template read is read again with the current code (TemplateReread::apply), the
 * template is marked released - which is what lifts the hold on closing a batch - and each affected
 * person is emailed what changed. The order matters: the hold lifts only after the lists have been
 * re-read, so nobody closes a batch on the old reading.
 *
 * A list that cannot be re-read (steel already on a batch, quote or order; a spreadsheet no longer
 * kept; a failure) is left exactly as it was and said so in the email. Done projects are left alone.
 */
class TemplateRelease
{
    public function __construct(private readonly TemplateReread $reread) {}

    /**
     * @return array{files: int, skipped: int, emailed: int}
     */
    public function release(Template $template, User $by): array
    {
        /*
         * One release of a template at a time. The guard below is read before a slow loop that
         * rewrites customers' files and ends in emails, so two presses (a double-click, two admins)
         * both passed it and both did all of it. The second now waits, then finds it released.
         */
        $lock = Cache::lock('template-release-'.$template->id, 900);

        try {
            $lock->block(60);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            throw new RuntimeException('This template is already being released. Give it a minute.');
        }

        try {
            return $this->releaseLocked($template->refresh(), $by);
        } finally {
            $lock->release();
        }
    }

    private function releaseLocked(Template $template, User $by): array
    {
        if ($template->verified_at === null) {
            throw new RuntimeException('This template has not passed a clean re-run, so it cannot be released.');
        }

        if ($template->released_at !== null) {
            throw new RuntimeException('This template has already been released.');
        }

        $fileIds = ImportRun::query()->where('template_id', $template->id)->whereNotNull('material_list_file_id')->distinct()->pluck('material_list_file_id');
        $byUser = [];
        $files = 0;
        $skipped = 0;

        foreach (MaterialListFile::query()->with('project.user')->whereIn('id', $fileIds)->get() as $file) {
            $project = $file->project;

            if ($project === null || $project->done || $project->user->business_id !== $template->business_id) {
                continue;
            }

            try {
                $result = $this->reread->apply($file);
            } catch (Throwable $e) {
                report($e);
                $result = ['skipped' => 'it could not be read again just now'];
            }

            isset($result['skipped']) ? $skipped++ : $files++;

            $entry = ['project' => $project->name, 'changes' => $result['changes'] ?? null, 'skipped' => $result['skipped'] ?? null];
            $byUser[$project->user_id]['user'] = $project->user;
            $byUser[$project->user_id]['projects'][] = $entry;

            //Whoever uploaded it for them is told as well
            if ($file->user_id !== null && $file->user_id !== $project->user_id) {
                $uploader = User::query()->where('business_id', $template->business_id)->find($file->user_id);
                if ($uploader !== null) {
                    $byUser[$uploader->id]['user'] = $uploader;
                    $byUser[$uploader->id]['projects'][] = $entry;
                }
            }
        }

        $template->update(['released_at' => now(), 'released_by_user_id' => $by->id]);

        foreach ($byUser as $group) {
            try {
                $group['user']->notify(new TemplateReviewedEmail($group['projects']));
            } catch (Throwable $e) {
                Log::warning('Could not email a template release', ['user_id' => $group['user']->id, 'exception' => $e->getMessage()]);
            }
        }

        return ['files' => $files, 'skipped' => $skipped, 'emailed' => count($byUser)];
    }
}
