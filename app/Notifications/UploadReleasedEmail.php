<?php

namespace App\Notifications;

use App\Models\Project;
use App\Notifications\Concerns\SignsInByLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use MagicLink\Actions\LoginAction;

/**
 * An upload we could not read automatically has been finished for the customer.
 *
 * It keeps the promise the upload screen made: "our team will finish the import for you and email
 * you when it is done". Without this the customer's only way to learn the project exists is to look.
 *
 * Mail only, for the reason given on NewUserEmail::via(): the bell draws only the types
 * NotificationService::implementations() lists.
 */
class UploadReleasedEmail extends Notification implements ShouldQueue
{
    use Queueable, SignsInByLink;

    /**
     * @param  list<string>  $files  What was imported, by the name the customer gave it
     */
    public function __construct(
        public Project $project,
        public array $files,
        public bool $createdNow,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $action = new LoginAction($notifiable);
        $action->response(redirect()->route('dashboard'));

        $list = \App\Support\MailText::inline(implode(', ', $this->files));
        $name = \App\Support\MailText::inline($this->project->name);

        return (new MailMessage)
            ->subject(($this->createdNow ? 'Your project is ready: ' : 'Your materials are in: ').$this->project->name)
            ->line($this->createdNow
                ? "We could not read {$list} automatically when you uploaded it, so our team has finished the import for you. Your project \"{$name}\" has been created with the name and dates you entered, and the materials from the spreadsheet are in it."
                : "We could not read {$list} automatically when you uploaded it, so our team has finished the import for you. The materials from it have been added to \"{$name}\".")
            ->line('Nothing else is needed from you. Please have a look through the materials, and tell us if anything is not as you expect.')
            ->action('Open the project', $this->loginLinkFor($action))
            ->line('Future uploads of a spreadsheet laid out like this one will import straight away.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['project_id' => $this->project->id, 'files' => $this->files];
    }
}
