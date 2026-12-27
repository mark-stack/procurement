<?php

namespace App\Notifications;

use App\Notifications\Concerns\SignsInByLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use MagicLink\Actions\LoginAction;

/**
 * Tells a customer that the review of their material list layout is finished, what changed in their
 * lists because of it, and that nothing is needed from them.
 *
 * The reason is stated every time: a list that was read one way yesterday and another way today is
 * something a person should be told about, and the honest explanation is that a human checks every new
 * layout and the reading rules were improved as a result.
 *
 * Mail only, as UploadReleasedEmail is.
 */
class TemplateReviewedEmail extends Notification implements ShouldQueue
{
    use Queueable, SignsInByLink;

    /** Lines listed per kind of change; the rest are counted */
    public const SHOWN = 12;

    /**
     * @param  list<array{project: string, changes: array{added: list<array<string, mixed>>, removed: list<array<string, mixed>>, changed: list<array<string, mixed>>}|null, skipped: string|null}>  $projects
     */
    public function __construct(public array $projects) {}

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

        $mail = (new MailMessage)
            ->subject('Your material list has been reviewed')
            ->line('We have a person review how every new material list layout is read before steel is ordered from it. The review of your layout is finished, and the reading rules were updated as a result.')
            ->line('No action is needed from you. If anything below is not what you expect, you can edit it in the open batch Bill of Materials.');

        foreach ($this->projects as $project) {
            $mail->line('**'.\App\Support\MailText::inline($project['project']).'**');

            if ($project['skipped'] !== null) {
                $mail->line('Not re-read, because '.\App\Support\MailText::inline($project['skipped']).'.');

                continue;
            }

            $changes = $project['changes'];

            if (($changes['added'] ?? []) === [] && ($changes['removed'] ?? []) === [] && ($changes['changed'] ?? []) === []) {
                $mail->line('Nothing in this project changed.');

                continue;
            }

            //Every cell below began in a customer's spreadsheet
            $t = fn ($v) => \App\Support\MailText::inline((string) $v);

            foreach ([
                'added' => ['Added', fn ($c) => $t($c['description']).' - now read as '.$t($c['reading'])],
                'removed' => ['Removed', fn ($c) => $t($c['description']).' (was read as '.$t($c['reading']).')'],
                'changed' => ['Changed', fn ($c) => $t($c['description']).': '.$t($c['was']).' -> '.$t($c['now'])],
            ] as $kind => [$label, $line]) {
                $rows = $changes[$kind] ?? [];

                if ($rows === []) {
                    continue;
                }

                $shown = array_map(fn ($c) => '- '.$line($c), array_slice($rows, 0, self::SHOWN));
                $more = count($rows) > self::SHOWN ? "\n- and ".(count($rows) - self::SHOWN).' more' : '';
                $mail->line($label.' ('.count($rows).'):'."\n".implode("\n", $shown).$more);
            }
        }

        return $mail
            ->action('Open your projects', $this->loginLinkFor($action))
            ->line('You can now close the batch and start ordering whenever you are ready.');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['projects' => array_column($this->projects, 'project')];
    }
}
