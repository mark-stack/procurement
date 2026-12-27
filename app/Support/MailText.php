<?php

namespace App\Support;

/**
 * Text a customer controls, made safe to put in a line of a Laravel mail.
 *
 * MailMessage::line() is rendered as markdown: HTML is escaped, but [text](url) and bare www.
 * addresses become links. A filename or a model-written template name taken from a customer's
 * spreadsheet is therefore a way to put a link into an email from us to our admins.
 */
class MailText
{
    /**
     * Text a customer controls, kept whole but unable to become a link or markup.
     *
     * plain() strips and truncates, which suits a filename in an admin's inbox and not a sentence we
     * wrote around a project name for the customer. This leaves the wording alone, backslash-escapes
     * what Markdown would act on, and removes the schemes and www. that autolink without any markup.
     */
    public static function inline(?string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', (string) $text) ?? '';
        $text = preg_replace('/(?i)(?:https?|ftp|mailto)\s*:|www\.|\/\//u', '', $text) ?? '';
        $text = preg_replace('/(?i)(?:https?|ftp|mailto)\s*:|www\./u', '', $text) ?? '';

        return preg_replace('/([\\\\`*_{}\[\]()<>#+!|~])/u', '\\\\$1', $text) ?? '';
    }

    public static function plain(?string $text, int $limit = 200): string
    {
        $text = preg_replace('/\s+/u', ' ', (string) $text) ?? '';
        //What autolinks without any markdown at all, removed first so what the next line joins up cannot become one
        $text = preg_replace('/(?i)(?:https?|ftp|mailto)\s*:|www\.|\/\//u', '', $text) ?? '';
        $text = preg_replace('/[\\\\`*_{}\[\]()<>#+!|~]/u', '', $text) ?? '';
        $text = preg_replace('/(?i)(?:https?|ftp|mailto)\s*:|www\./u', '', $text) ?? '';

        return mb_substr(trim($text), 0, $limit);
    }
}
