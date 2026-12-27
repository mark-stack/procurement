<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class AdminUnfoundItems extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(
        public string $message,
    ) {}

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        /*
         * Mail only, for the reason on NewUserEmail::via(): toArray() below is empty and no
         * NotificationService implementation claims this type, so the database row was an unread
         * notification with no wording and no way to clear it - one more for every upload with an
         * unmatched line, for ever.
         */
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            //Escaped: the text is a customer's spreadsheet cells, and a line is rendered as Markdown - in a code span, a link in a cell cannot arrive as a link
            ->line('`'.str_replace(['`', "\r", "\n"], ["'", ' ', ' '], $this->message).'`');

    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            //
        ];
    }
}
