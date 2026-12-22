<?php

namespace App\Enums;

/**
 * Why an upload that matched no template did not end with one being recorded.
 *
 * There is no case for the attempt that worked. A successful one records a Template and imports the
 * file, and that template is the record of it - an attempts table that also held the successes
 * would be a second, worse copy of the templates table.
 */
enum TemplateLearningEnums: string
{
    /**
     * The template was proposed and tested, and the test failed. The one case where there is
     * something for an admin to pick up: the proposal is in the row, and it is wrong in a way the
     * checklist names.
     */
    case REFUSED = 'REFUSED';

    /**
     * Nothing could be proposed. No API key, Anthropic unreachable, a file that is not a spreadsheet -
     * all of them mean the attempt never got as far as having an opinion to test.
     */
    case UNREADABLE = 'UNREADABLE';

    /**
     * This business has already had its hour's worth of attempts. Recorded rather than passed over
     * in silence, because a customer uploading the same unreadable file ten times is worth seeing.
     */
    case THROTTLED = 'THROTTLED';

    /**
     * What the customer is told.
     *
     * The same sentence for the two failures that are ours to fix, and its own for the throttle:
     * telling someone their file was unreadable when it was never read would send them off to fix a
     * spreadsheet that is fine, whereas "too many in an hour" is something they can understand.
     *
     * Every one of them promises the same thing, and it is kept: the file and the details typed with
     * it are held, and an admin finishes the import and emails the customer - see
     * TemplateAttemptReleaser.
     *
     * @param  list<string>  $names  The files this is about, so the customer is not left to guess which
     */
    public function customerMessage(array $names = []): string
    {
        $many = count($names) > 1;
        $it = $many ? 'them' : 'it';

        if ($this === self::THROTTLED) {
            $what = match (true) {
                $names === [] => 'This spreadsheet has',
                $many => implode(', ', $names).' have',
                default => $names[0].' has',
            };

            return "You have uploaded a lot of new spreadsheet formats in the last hour, so we have paused reading them automatically. {$what} been passed to our team instead, who will finish the import for you and email you when it is done. There is no need to upload {$it} again.";
        }

        $lead = match (true) {
            $names === [] => 'We could not read this spreadsheet format automatically.',
            $many => 'We could not read these spreadsheets automatically: '.implode(', ', $names).'.',
            default => "We could not read {$names[0]} automatically.",
        };

        return "{$lead} Our team has been sent {$it} and will finish the import for you and email you when it is done - there is no need to email {$it} to anyone.";
    }
}
