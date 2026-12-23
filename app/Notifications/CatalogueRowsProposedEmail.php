<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A customer's upload asked for a standard size the catalogue lacked, and it was added and is live.
 *
 * It is a reading list rather than an alarm, for the same reason TemplateLearnedEmail is: nothing is
 * wrong and nothing is waiting - the customer's import has already used the new rows. What has not
 * happened is that anybody checked them, and that is the one thing the proposer promises will be
 * possible, so telling an admin each time is what keeps it true.
 */
class CatalogueRowsProposedEmail extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<string>  $descriptions  What was added, one line per row
     */
    public function __construct(
        public array $descriptions,
        public int $projectId,
    ) {}

    /**
     * Mail only, for the reason given on NewUserEmail::via(): the bell renders only the types
     * NotificationService::implementations() lists, so a row for this one would be an unread
     * notification with no wording and no way to clear it.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->descriptions);

        $message = (new MailMessage)
            ->subject($count === 1 ? 'A catalogue row was added from an upload' : "{$count} catalogue rows were added from an upload")
            ->line(sprintf(
                'Project #%d listed a standard size the master catalogue did not hold. It passed the standards check, so the rows below were added and its import used them straight away:',
                $this->projectId,
            ));

        foreach (array_slice($this->descriptions, 0, 12) as $description) {
            //Mail lines are markdown: strip what could make a link or markup out of text that began as a customer's
            $message->line('- '.mb_substr(preg_replace('/[\[\]<>`*_#|\\\\]/u', ' ', $description), 0, 160));
        }

        return $message
            ->line('Their mass was worked out, not looked up, and nobody has checked them. They stay flagged as unreviewed until somebody does. Further sizes from the same project within the hour are not mailed separately; they are all in the queue.')
            ->action('Open the catalogue reviews', route('admin.catalogue-reviews.index'));
    }

    /*
     * No toArray(): mail is the only channel - see via().
     */
}
