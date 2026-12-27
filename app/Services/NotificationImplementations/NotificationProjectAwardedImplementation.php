<?php

namespace App\Services\NotificationImplementations;

use App\Models\Project;
use App\Notifications\ProjectAwardedCheckEmail;
use App\PrerequisiteConditions\PrerequisiteConditions;
use App\Services\Interfaces\NotificationInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * @deprecated
 */
class NotificationProjectAwardedImplementation implements NotificationInterface
{
    public string $subInterval;

    public function __construct()
    {
        $testMode = config('env.test_mode');
        $this->subInterval = $testMode ? 'subMinutes' : 'subDays';
    }

    public function hourlyCheck(): void
    {
        /*
         * Sends nothing. It is also not on NotificationService::hourlyImplementations(), so this is
         * never called - both, because the two together are what "deprecated" has to mean for a
         * class that emails customers. It used to ask every project manager, every two days, whether
         * they had won the work yet, and "Lost it" marked the project done.
         *
         * The rest of the class stays live so that reminders already sitting in somebody's bell can
         * still be read and cleared. See the note on NotificationService::implementations().
         */
    }

    public function hasBeenNotified(object $recipient, int $uniqueModelId): bool
    {
        $class = $this->getNotificationClass();

        $subInterval = $this->subInterval;
        $classWithPath = "App\Notifications\\".$class;

        return $recipient->notifications()
            ->where('type', $classWithPath)
            ->where('notifiable_type', "App\Models\User")
            ->where('data->project_id', $uniqueModelId)
            ->whereBetween('created_at', [Carbon::now()->$subInterval(2), Carbon::now()]) //4)
            ->exists();
    }

    public function sendNotification(object $recipient, object $otherObject): void
    {
        $project = $otherObject;
        $message = $this->message($project->name, '');
        $recipient->notify(new ProjectAwardedCheckEmail($project, $recipient, $message));
    }

    public function checkProjectChanges(Project $project): void
    {
        /**
         * Look for any notifications made redundant by project model update, and mark as read
         */

        /*
         * Has the project been awarded to you?
         * Condition: awarded=true
         * enum: HAS_THE_PROJECT_BEEN_AWARDED_TO_YOU
         */
        if ($project->awarded) {
            $class = $this->getNotificationClass();
            $classWithPath = "App\Notifications\\".$class;
            $recipient = $project->user()->first();

            $recipient->notifications()
                ->where('type', $classWithPath)
                ->where('notifiable_type', "App\Models\User")
                ->where('data->project_id', $project->id)
                ->update(['read_at' => now()]);
        }
    }

    public function getNotificationClass(): string
    {
        return 'ProjectAwardedCheckEmail';
    }

    public function markPreviousAsRead(object $recipient, object $otherObject): void
    {
        $class = $this->getNotificationClass();
        $classWithPath = "App\Notifications\\".$class;

        $recipient->notifications()
            ->where('type', $classWithPath)
            ->where('notifiable_type', "App\Models\User")
            ->where('data->project_id', $otherObject->id)
            ->update(['read_at' => now()]);
    }

    public function trafficLight(DatabaseNotification $notification, string $status): ?RedirectResponse
    {
        $return = null;
        if ($this->isCorrectClass($notification)) {
            $return = match ($status) {
                'GREEN' => $this->markGreen($notification),
                'YELLOW' => $this->markYellow($notification),
                'RED' => $this->markRed($notification),
                default => back(),
            };
        }

        return $return;
    }

    public function markGreen(DatabaseNotification $notification): RedirectResponse
    {
        //Mark as read
        $notification->markAsRead();

        //Go to project index
        return redirect()->route('dashboard');
    }

    public function markRed(DatabaseNotification $notification): RedirectResponse
    {
        //This marks a project done, and the route is outside the read-only gate: an expired trial stays read-only
        if (auth()->user()?->business?->allowsWrites() === false) {
            return back()->with('warning', 'Your account is read-only, so the project could not be marked done.');
        }

        //Mark as read
        $notification->markAsRead();

        /*
         * Mark the project done
         *
         * The same rule the Done button answers to - your own project, and only while it is
         * still pre-nesting. This used to mark done whatever project the notification named, no
         * questions asked, which is a project stuck off the board and a batch that can never be
         * re-nested for a click meaning nothing more than "we didn't win it".
         */
        if (isset($notification->data['project_id'])) {
            $project = Project::findOrFail($notification->data['project_id']);
            $user = auth()->user();

            if (! $user || ! (new PrerequisiteConditions())->markProjectDone($user, $project)) {
                return back()->with('warning', 'That project is already nested, so it was left on the board. Re-nest its batch first if you want it marked done.');
            }

            $project->done = true;
            $project->save();
        }

        return back();
    }

    public function markYellow(DatabaseNotification $notification): RedirectResponse
    {
        $notification->markAsRead();

        return back();
    }

    public function isCorrectClass(DatabaseNotification $notification): bool
    {
        $class = $this->getNotificationClass();
        $classWithPath = "App\Notifications\\".$class;

        return $notification->type === $classWithPath;
    }

    public function notificationData(DatabaseNotification $notification): ?array
    {
        $notificationData = null;

        if ($this->isCorrectClass($notification)) {
            $projectName = $notification->data['project_name'] ?? null;
            $message = $this->message($projectName, '');

            $notificationData = [
                'id' => $notification->id,
                'message' => $message,
                'timestamp' => $notification->created_at->diffForHumans(),
                'trafficLights' => [
                    'green' => ['Yes', '(Edit)'],
                    'yellow' => ['Not yet', '(Ask later)'],
                    'red' => ['Lost it', '(Mark done)'],
                ],
            ];
        }

        return $notificationData;
    }

    public function message(string $string_1, string $string_2): string
    {
        $projectName = $string_1;

        return 'Has the project "'.$projectName.'" been awarded to you?';
    }
}
