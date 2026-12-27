<?php

namespace App\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** Mail only, for the reason given on CatalogueRowsProposedEmail::via(). */
class CatalogueReviewOverdueEmail extends Notification
{
    public function __construct(public ?int $days, public int $interval) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('The master catalogue review is overdue')
            ->line($this->days === null
                ? 'The master catalogue has never been reviewed.'
                : "The master catalogue was last reviewed {$this->days} days ago; the interval is {$this->interval}.")
            ->action('Open Master Materials', route('admin.materials.index'));
    }
}
