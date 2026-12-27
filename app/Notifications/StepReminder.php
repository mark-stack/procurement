<?php

namespace App\Notifications;

use App\Notifications\Concerns\BellFirst;
use App\Notifications\Concerns\ReleasesClaimOnFailure;
use App\Notifications\Concerns\SignsInByLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use MagicLink\Actions\LoginAction;

/**
 * The shared shape of the reminders that chase a step of the board nobody has pressed.
 *
 * One class per reminder rather than one class with a type field, because the class name is the
 * `type` column of every row in somebody's bell and is what NotificationService matches on to decide
 * who renders it. The subclasses say nothing of their own: the wording lives in their implementation
 * and the row only carries the ids that wording is rebuilt from.
 */
abstract class StepReminder extends Notification implements ShouldQueue
{
    use BellFirst, Queueable, ReleasesClaimOnFailure, SignsInByLink;

    /**
     * @param  array<string, mixed>  $data  what toArray() stores - ids and names, never the sentence
     */
    public function __construct(
        public array $data,
        public object $recipient,
        public string $message,
    ) {}

    public function toMail(object $notifiable): MailMessage
    {
        $action = new LoginAction($this->recipient);
        $action->response(redirect()->route('dashboard'));

        return (new MailMessage)
            ->subject('Procurement actions')
            ->line(\App\Support\MailText::inline($this->message))
            ->action('Action this', $this->loginLinkFor($action));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return $this->data;
    }
}
