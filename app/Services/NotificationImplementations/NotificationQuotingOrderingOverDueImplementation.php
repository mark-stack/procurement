<?php

namespace App\Services\NotificationImplementations;

use App\Models\Project;
use App\Notifications\QuoteOverdueEmail;
use App\Services\Interfaces\NotificationInterface;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Notifications\DatabaseNotification;

class NotificationQuotingOrderingOverDueImplementation implements NotificationInterface
{
    public string $subInterval;

    public string $addInterval;

    public function __construct()
    {
        $testMode = config('env.test_mode');
        $this->subInterval = $testMode ? 'subMinutes' : 'subDays';
        $this->addInterval = $testMode ? 'addMinutes' : 'addDays';
    }

    public function hourlyCheck(): void
    {
        /**
         * Quoting/Ordering "Overdue"
         *
         * The critical path = quote time + delivery time.
         * "Overdue" is when the time between now and planned project material received date is less than critical path
         *
         * 1) Project is active
         * 2)
         * 3) Less than [critical path] before planned project material received date
         * 4) At least 1 day since last reminder
         * 5) Order coverage < 100%
         * 6) Not notified already
         *
         * (3) was a query scope reading the platform's default lead times instead of the business's,
         * against a column modern projects do not carry - see the same change in
         * NotificationQuotingOrderingDueImplementation, and Project::isOverdueForQuotingAndOrdering.
         */
        $quoteDueProjects = Project::query()
            ->active()                        //1) Project is active (not done)
            ->datedAndChaseable()             //Cheap half of (3) - a project with no date is never late
            ->get()
            ->filter(fn (Project $project) => $project->isOverdueForQuotingAndOrdering()); //3)

        //Projects that still deserve a reminder, whether or not one is sent this run
        $stillDue = [];

        foreach ($quoteDueProjects as $project) {
            //Prerequisite variables
            $projectManager = $project->user;

            //A manager who cannot sign in cannot act on it, and is not who the chase is for
            if (! $projectManager || ! $projectManager->canActOnWarnings()) {
                continue;
            }

            /*
             * continue, not break - see the same loop in
             * NotificationQuotingOrderingDueImplementation. One project that is already fully
             * ordered, or already reminded, used to end the run for every project manager
             * after it.
             */

            //5) Order coverage < 100% - see Project::everyOrderableRowOrdered for why it is not the
            //percentage, which a single unmatched BOM row held below 100 forever
            if ($project->everyOrderableRowOrdered()) {
                continue;
            }

            $stillDue[] = $project->id;

            //6) Not notified already
            if ($this->hasBeenNotified($projectManager, $project->id)) {
                continue;
            }

            //Mark all previous as read
            $this->markPreviousAsRead($projectManager, $project);

            //Send notification
            $this->sendNotification($projectManager, $project);
        }

        //See the same call in NotificationQuotingOrderingDueImplementation
        (new NotificationService)->clearStaleProjectReminders($this->getNotificationClass(), $stillDue);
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
            ->whereBetween('created_at', [Carbon::now()->$subInterval(1), Carbon::now()]) //At least 1 day since last reminder
            ->exists();
    }

    public function sendNotification(object $recipient, object $otherObject): void
    {
        $project = $otherObject;
        //See the same call in NotificationQuotingOrderingDueImplementation
        $message = $this->message(
            $project->materialsRequiredOn()?->format('j M y'),
            $project->name,
        );
        (new NotificationService)->notifyOnce(
            $recipient,
            new QuoteOverdueEmail($project, $recipient, $message),
            $project->id,
            Carbon::now()->{$this->addInterval}(1),
        );
    }

    public function checkProjectChanges(Project $project): void
    {
        /**
         * Look for any notifications made redundant by project model update, and mark as read
         */
    }

    public function getNotificationClass(): string
    {
        return 'QuoteOverdueEmail';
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

        return back();
    }

    public function markRed(DatabaseNotification $notification): RedirectResponse
    {
        //Not used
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
            $materialsDate = $notification->data['date_materials_required']
                ? Carbon::parse($notification->data['date_materials_required'])->format('j M y')
                : null;

            $projectName = $notification->data['project_name'] ?? null;

            $message = $this->message($materialsDate, $projectName);

            $notificationData = [
                'id' => $notification->id,
                'message' => $message,
                'timestamp' => $notification->created_at->diffForHumans(),
                'trafficLights' => [
                    'green' => ['Ok', '(Go to)'],
                    'yellow' => ['Wait', '(Ask later)'],
                    'red' => null,
                ],
            ];
        }

        return $notificationData;
    }

    /**
     * Nullable for the reason NotificationQuotingOrderingDueImplementation::message gives - the bell
     * redraws old rows, and a null here used to be a TypeError thrown while rendering the page.
     */
    public function message(?string $string_1, ?string $string_2): string
    {
        $materialsDate = $string_1;
        $projectName = $string_2;

        return 'The procurement critical path deadline for the batch containing "'.$projectName.'" has passed. You should quote/order this batch today.';
    }
}
