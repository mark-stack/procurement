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
