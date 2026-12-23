<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * An account here belongs to a company, not to a person.
 *
 * Registration finds or creates a Business keyed on the email domain, so everyone whose
 * address ends in acmesteel.com.au lands in the one business and shares its projects,
 * templates, offcuts and subscription. That is the feature - a fabricator's second
 * estimator signs up and is already in the right place, with no invite to chase.
 *
 * It is also why a personal address cannot be allowed through. Two strangers who both
 * happen to use Gmail are not colleagues, but the domain says they are: they would be
 * dropped into one shared "gmail.com" business, reading each other's cutting lists. The
 * first one to sign up also burns the free trial and the subscription for everyone who
 * follows, because both hang off the business rather than the user.
 *
 * Hence the lists below. Consumer webmail is the obvious half; the ISP mailboxes matter
 * just as much here, because a Bigpond or Optus address is what a one-man fabrication
 * shop in Australia is most likely to type in. Throwaway domains are last: a trial per
 * business is only worth anything if a new business costs something to make.
 *
 * Matching is on the exact domain. Resolving @mail.acme.com back to acme.com needs the
 * public suffix list to do safely - .com.au alone makes naive truncation wrong - and a
 * wrong answer here merges two real companies, which is the thing being prevented.
 */
class BusinessEmailDomain implements ValidationRule
{
    /**
     * Consumer webmail.
     *
     * @var list<string>
     */
    private const WEBMAIL = [
        'gmail.com', 'googlemail.com',
        'hotmail.com', 'hotmail.co.uk', 'hotmail.com.au', 'hotmail.co.nz',
        'hotmail.fr', 'hotmail.de', 'hotmail.it', 'hotmail.es', 'hotmail.co.jp',
        'outlook.com', 'outlook.com.au', 'outlook.co.nz', 'outlook.co.uk',
        'outlook.fr', 'outlook.de', 'outlook.es', 'outlook.it',
        'live.com', 'live.com.au', 'live.co.uk', 'live.co.nz', 'live.fr', 'live.de', 'live.it', 'live.nl',
        'msn.com', 'windowslive.com',
        'yahoo.com', 'yahoo.com.au', 'yahoo.co.nz', 'yahoo.co.uk', 'yahoo.co.in', 'yahoo.in', 'yahoo.ca',
        'yahoo.fr', 'yahoo.de', 'yahoo.it', 'yahoo.es', 'yahoo.com.br', 'yahoo.com.sg', 'yahoo.com.hk',
        'yahoo.com.ph', 'yahoo.com.mx', 'yahoo.co.id', 'yahoo.co.jp',
        'ymail.com', 'rocketmail.com',
        'icloud.com', 'me.com', 'mac.com',
        'aol.com', 'aol.co.uk', 'aol.com.au', 'aim.com',
        'protonmail.com', 'protonmail.ch', 'proton.me', 'pm.me',
        'gmx.com', 'gmx.net', 'gmx.de', 'gmx.at', 'gmx.ch', 'gmx.co.uk', 'gmx.us', 'gmx.fr',
        'web.de', 'freenet.de',
        'mail.com', 'email.com', 'usa.com', 'post.com', 'consultant.com', 'engineer.com',
        'techie.com', 'myself.com', 'writeme.com',
        'zoho.com', 'zohomail.com', 'zohomail.com.au',
        'yandex.com', 'yandex.ru', 'ya.ru', 'mail.ru', 'inbox.ru', 'list.ru', 'bk.ru', 'rambler.ru',
        'fastmail.com', 'fastmail.fm', 'fastmail.com.au', 'hey.com', 'duck.com',
        'tutanota.com', 'tutanota.de', 'tuta.io', 'tuta.com', 'tutamail.com',
        'hushmail.com', 'runbox.com', 'mailbox.org', 'posteo.de', 'posteo.net', 'disroot.org', 'riseup.net',
        'qq.com', 'foxmail.com', '163.com', '126.com', 'yeah.net', 'sina.com', 'sina.cn', 'sohu.com', '139.com',
        'naver.com', 'daum.net', 'hanmail.net',
        'rediffmail.com', 'lycos.com', 'inbox.com', 'juno.com', 'netzero.net', 'earthlink.net',
        'seznam.cz', 'centrum.cz', 'wp.pl', 'o2.pl', 'onet.pl', 'interia.pl', 'abv.bg',
        'libero.it', 'virgilio.it', 'tiscali.it', 'alice.it', 'tin.it',
    ];

    /**
     * ISP mailboxes. Mostly Australian, because that is who buys this.
     *
     * @var list<string>
     */
    private const ISP = [
        'bigpond.com', 'bigpond.com.au', 'bigpond.net.au', 'telstra.com', 'telstra.com.au',
        'optusnet.com.au', 'optus.com.au',
        'iinet.net.au', 'westnet.com.au', 'internode.on.net', 'adam.com.au',
        'tpg.com.au', 'iprimus.com.au', 'dodo.com.au', 'exetel.com.au',
        'ozemail.com.au', 'exemail.com.au', 'aussiebroadband.com.au',
        'primus.com.au', 'ihug.com.au', 'netspace.net.au',
        'xtra.co.nz', 'clear.net.nz', 'paradise.net.nz', 'slingshot.co.nz', 'orcon.net.nz', 'ihug.co.nz',
        'btinternet.com', 'btopenworld.com', 'sky.com', 'virginmedia.com', 'ntlworld.com', 'talktalk.net',
        'blueyonder.co.uk', 'tiscali.co.uk', 'freeserve.co.uk', 'plus.net',
        'comcast.net', 'verizon.net', 'sbcglobal.net', 'att.net', 'bellsouth.net', 'cox.net', 'charter.net',
        'roadrunner.com', 'rr.com', 'optonline.net', 'frontier.com', 'windstream.net', 'centurylink.net',
        'shaw.ca', 'rogers.com', 'sympatico.ca', 'bell.net', 'telus.net', 'videotron.ca',
        'orange.fr', 'wanadoo.fr', 'free.fr', 'laposte.net', 'sfr.fr', 'neuf.fr', 't-online.de',
    ];

    /**
     * Throwaway addresses.
     *
     * @var list<string>
     */
    private const DISPOSABLE = [
        'mailinator.com', 'guerrillamail.com', 'sharklasers.com', 'yopmail.com',
        '10minutemail.com', 'tempmail.com', 'temp-mail.org', 'throwawaymail.com',
        'trashmail.com', 'dispostable.com', 'maildrop.cc', 'getnada.com',
        'fakeinbox.com', 'mailnesia.com', 'mintemail.com', 'moakt.com',
        'emailondeck.com', 'spamgourmet.com', 'discard.email', 'mailedu.de',
        'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.biz', 'guerrillamail.de',
        'guerrillamailblock.com', 'grr.la', 'pokemail.net', 'spam4.me',
        'yopmail.fr', 'yopmail.net', '10minutemail.net',
        'temp-mail.io', 'tempmail.net', 'tempmailo.com', 'tempail.com', 'tempinbox.com',
        'trashmail.net', 'trashmail.de', 'nada.email', 'mohmal.com', 'emailfake.com', 'fakemail.net',
        'mailcatch.com', 'mailforspam.com', 'inboxkitten.com', 'mail.tm', 'dropmail.me',
        'harakirimail.com', 'jetable.org', 'meltmail.com', 'spambox.us', 'spamex.com',
        'tmail.ws', 'tmpmail.net', 'tmpmail.org', 'getairmail.com', 'mytemp.email', 'burnermail.io',
        'cock.li', 'anonaddy.com', 'anonaddy.me', 'simplelogin.com', '33mail.com', 'mozmail.com',
        'privaterelay.appleid.com',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        $domain = User::domainFromEmail($value);

        /*
         * Unreadable, so there is nothing to judge. The "email" rule alongside this one has
         * already objected, and two messages about one typo is one too many.
         */
        if ($domain === null) {
            return;
        }

        if ($this->isAllowedAnyway($domain)) {
            return;
        }

        /*
         * A domain an admin has looked at and rejected - the obscure free mail service no list here
         * knew about. Said the same way as the lists above, because the person typing it does not
         * need to know which check caught them.
         */
        if (in_array($domain, self::blockedDomains(), true) || $this->rejectedByAdmin($domain)) {
            $fail('Please use your work email address. :domain is a personal email provider, and an account here is shared by everyone at your company.')
                ->translate(['domain' => $domain]);
        }
    }

    /**
     * A domain let through regardless, for the sake of a development machine where the
     * addresses being typed came out of a form filler. See config/registration.php.
     *
     * Never in production. The check the rest of this class performs is the only thing
     * keeping two unrelated companies out of one business, and it is not something a
     * stray line in a deployed .env should be able to switch off.
     */
    private function isAllowedAnyway(string $domain): bool
    {
        if (app()->environment('production')) {
            return false;
        }

        /** @var list<string> $allowed */
        $allowed = config('registration.allowed_email_domains', []);

        return in_array($domain, $allowed, true);
    }

    private function rejectedByAdmin(string $domain): bool
    {
        return \App\Models\Business::query()
            ->where('domain', $domain)
            ->whereNotNull('domain_rejected_at')
            ->exists();
    }

    /**
     * @return list<string>
     */
    private static function blockedDomains(): array
    {
        return [...self::WEBMAIL, ...self::ISP, ...self::DISPOSABLE];
    }
}
