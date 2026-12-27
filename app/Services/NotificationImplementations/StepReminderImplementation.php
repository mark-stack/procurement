<?php

namespace App\Services\NotificationImplementations;

use App\Models\Project;
use App\Notifications\StepReminder;
use App\Services\Interfaces\NotificationInterface;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Notifications\DatabaseNotification;

/**
 * A daily bell reminder about a step of the board that has gone quiet.
 *
 * What the three subclasses share is everything but the question. Each says which things are
 * overdue for attention (subjects), who to tell (recipientFor), what the row stores (dataFor) and
 * what it says (message); this does the once-a-day gate, the replacement of yesterday's row and the
 * clearing of a row whose subject has since been put right.
 *
 * Keyed on whatever id the subclass names - an order or a project - held in the row's own data, so a
 * reminder can be matched to its subject without a column on the notifications table.
 */
abstract class StepReminderImplementation implements NotificationInterface
{
    public string $subInterval;

    public string $addInterval;

    public function __construct()
    {
        $testMode = config('env.test_mode');
        $this->subInterval = $testMode ? 'subMinutes' : 'subDays';
        $this->addInterval = $testMode ? 'addMinutes' : 'addDays';
    }

    /** The data key that ties a row to its subject: 'order_id' or 'project_id' */
    abstract protected function key(): string;

    /**
     * Everything that needs chasing right now, keyed by the id stored under key().
     *
     * @return iterable<int, object>
     */
    abstract protected function subjects(): iterable;

    abstract protected function recipientFor(object $subject): ?object;

    /**
     * @return array<string, mixed>
     */
    abstract protected function dataFor(object $subject): array;

    /** The notification class, which must extend StepReminder */
    abstract protected function notificationClass(): string;

    public function hourlyCheck(): void
    {
        $stillDue = [];

        foreach ($this->subjects() as $subject) {
            $recipient = $this->recipientFor($subject);

            //A job nobody owns any more has nobody to tell. Not a reason to stop the rest.
            if ($recipient === null) {
                continue;
            }

            //Deactivated or held-out accounts cannot act on it, and it must not be mailed to them. Not "still due" either, so their row is cleared.
            if (method_exists($recipient, 'canActOnWarnings') && ! $recipient->canActOnWarnings()) {
                continue;
            }

            $stillDue[] = (int) $subject->id;

            if ($this->hasBeenNotified($recipient, $subject->id)) {
                continue;
            }

            $this->markPreviousAsRead($recipient, $subject);
            $this->sendNotification($recipient, $subject);
        }

        $this->clearStale($stillDue);
    }

    /**
     * Read the rows whose subject is no longer due, for every recipient.
     *
     * Compared in PHP for the reason NotificationService::clearStaleProjectReminders gives: a JSON
     * path in a where clause is a string on mysql and a number on sqlite.
     *
     * @param  array<int, int>  $stillDueIds
     */
    private function clearStale(array $stillDueIds): void
    {
        $key = $this->key();

        $stale = DatabaseNotification::query()
            ->where('type', 'App\Notifications\\'.$this->getNotificationClass())
            ->where('notifiable_type', 'App\Models\User')
            ->whereNull('read_at')
            ->get(['id', 'data'])
            ->filter(fn (DatabaseNotification $row) => isset($row->data[$key])
                && ! in_array((int) $row->data[$key], $stillDueIds, true))
            ->pluck('id');

        if ($stale->isNotEmpty()) {
            DatabaseNotification::query()->whereIn('id', $stale)->update(['read_at' => now()]);
        }
    }

    /**
     * Once a day per subject, the window the hourly quoting reminders use.
     */
    public function hasBeenNotified(object $recipient, int $uniqueModelId): bool
    {
        $subInterval = $this->subInterval;

        return $recipient->notifications()
            ->where('type', 'App\Notifications\\'.$this->getNotificationClass())
            ->where('notifiable_type', 'App\Models\User')
            ->where('data->'.$this->key(), $uniqueModelId)
            ->whereBetween('created_at', [Carbon::now()->$subInterval(1), Carbon::now()])
            ->exists();
    }

    public function sendNotification(object $recipient, object $otherObject): void
    {
        $data = $this->dataFor($otherObject);
        $class = $this->notificationClass();

        (new NotificationService)->notifyOnce(
            $recipient,
            new $class($data, $recipient, $this->sentence($data)),
            $data[$this->key()],
            Carbon::now()->{$this->addInterval}(1),
        );
    }

    public function markPreviousAsRead(object $recipient, object $otherObject): void
    {
        $recipient->notifications()
            ->where('type', 'App\Notifications\\'.$this->getNotificationClass())
            ->where('notifiable_type', 'App\Models\User')
            ->where('data->'.$this->key(), $otherObject->id)
            ->update(['read_at' => now()]);
    }

    public function checkProjectChanges(Project $project): void
    {
        //Nothing to react to: the hourly sweep clears a row once its subject is put right
    }

    public function getNotificationClass(): string
    {
        return class_basename($this->notificationClass());
    }

    public function isCorrectClass(DatabaseNotification $notification): bool
    {
        return $notification->type === 'App\Notifications\\'.$this->getNotificationClass();
    }

    public function trafficLight(DatabaseNotification $notification, string $status): ?RedirectResponse
    {
        if (! $this->isCorrectClass($notification)) {
            return null;
        }

        return match ($status) {
            'GREEN' => $this->markGreen($notification),
            'YELLOW' => $this->markYellow($notification),
            'RED' => $this->markRed($notification),
            default => back(),
        };
    }

    public function markGreen(DatabaseNotification $notification): RedirectResponse
    {
        $notification->markAsRead();

        return back();
    }

    public function markYellow(DatabaseNotification $notification): RedirectResponse
    {
        $notification->markAsRead();

        return back();
    }

    public function markRed(DatabaseNotification $notification): RedirectResponse
    {
        //Not used
        return back();
    }

    public function notificationData(DatabaseNotification $notification): ?array
    {
        if (! $this->isCorrectClass($notification)) {
            return null;
        }

        return [
            'id' => $notification->id,
            'message' => $this->sentence($notification->data),
            'timestamp' => $notification->created_at->diffForHumans(),
            'trafficLights' => [
                'green' => ['Ok', '(Go to)'],
                'yellow' => ['Wait', '(Ask later)'],
                'red' => null,
            ],
        ];
    }

    /**
     * The sentence for a row's stored data. Nullable throughout: the bell redraws old rows, and a
     * null name was a TypeError thrown while rendering the page once before.
     *
     * @param  array<string, mixed>  $data
     */
    abstract protected function sentence(array $data): string;

    /**
     * Required by the interface, which was written for the reminders that take two strings. These
     * build their wording from the stored data instead - see sentence().
     */
    public function message(?string $string_1, ?string $string_2): string
    {
        return $this->sentence(['project_name' => $string_2, 'batch_name' => $string_1]);
    }
}
