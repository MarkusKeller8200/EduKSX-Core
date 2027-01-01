<?php

namespace EduKSX\Core\Mail;

use EduKSX\Core\Module;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;

/**
 * Mails auf dev und test umleiten (#648): Empfänger ausserhalb der erlaubten Domains (`EDUKSX_MAIL_ALLOWED_DOMAINS`, Vorgabe
 * `.example`) gehen an `EDUKSX_MAIL_REDIRECT_TO`, auch in Cc und Bcc. Ohne diese Adresse entfallen sie; bleibt niemand übrig, geht
 * keine Mail hinaus. So schreibt ein Testlauf nie Eltern, Lernende oder Lehrpersonen an.
 *
 * Gilt für jede Mail, die das Modul über Laravel verschickt, auch für die Testmail des Core. Ausserhalb der Produktion von selbst
 * eingeschaltet, in der Produktion immer aus. Ausgenommen sind Versandwege, die nichts verschicken (`array`, `log`).
 *
 * Umgeleitete Mails tragen den Namen «Umgeleitet: m***@schule.ch» und die Kopfzeile {@see HEADER}. Der Inhalt bleibt, wie er ist.
 *
 * @api
 */
final class MailRedirect
{
    public const HEADER = 'X-EduKSX-Redirected';

    /** So viele ursprüngliche Adressen stehen höchstens im Namen. */
    private const SHOWN = 3;

    /** Nur `false` in der Einstellung schaltet sie aus; eine unklare Angabe nicht. */
    public static function active(): bool
    {
        return ! Module::isProduction() && config('eduksx.mail_redirect.enabled') !== false;
    }

    /** Umleitungsadresse; null ohne oder mit ungültiger Angabe. */
    public static function address(): ?string
    {
        $address = trim((string) config('eduksx.mail_redirect.to'));

        return filter_var($address, FILTER_VALIDATE_EMAIL) !== false ? $address : null;
    }

    /** Darf diese Adresse auf dev und test Mails erhalten? */
    public static function allowed(string $address): bool
    {
        $address = strtolower(trim($address));
        $at = strrpos($address, '@');
        if ($at === false) {
            return false;
        }
        if ($address === strtolower((string) self::address())) {
            return true;
        }
        $domain = substr($address, $at + 1);
        foreach (self::domains() as $entry) {
            // «.example» erlaubt alle Domains darunter, «schule.ch» nur genau diese, «a@schule.ch» nur diese eine Adresse
            if (match (true) {
                str_contains($entry, '@') => $address === $entry,
                str_starts_with($entry, '.') => strlen($entry) > 1 && str_ends_with($domain, $entry),
                default => $domain === $entry,
            }) {
                return true;
            }
        }

        return false;
    }

    /**
     * Ginge an diese Adresse jetzt nichts hinaus? Für eine ehrliche Antwort, bevor das Modul «gesendet» meldet.
     */
    public static function drops(string $address): bool
    {
        return self::active() && self::address() === null && ! self::allowed($address);
    }

    /**
     * Ereignis vor jedem Versand. False hält die Mail auf; null lässt auch andere Empfänger des Ereignisses zu.
     *
     * @internal CoreServiceProvider
     */
    public static function handle(MessageSending $event): ?bool
    {
        if (! self::active() || self::local($event)) {
            return null;
        }
        $message = $event->message;
        $counts = ['redirected' => 0, 'dropped' => 0];
        $to = self::filter($message->getTo(), $counts);
        $cc = self::filter($message->getCc(), $counts);
        $bcc = self::filter($message->getBcc(), $counts);
        if (array_sum($counts) === 0) {
            return null;
        }
        Log::info('eduksx.mail.redirected', $counts);   // nie Adressen
        if ($to === [] && $cc === [] && $bcc === []) {
            return false;
        }
        foreach (['To' => $to, 'Cc' => $cc, 'Bcc' => $bcc] as $header => $addresses) {
            $message->getHeaders()->remove($header);
            if ($addresses !== []) {
                $message->getHeaders()->addMailboxListHeader($header, $addresses);
            }
        }
        if ($counts['redirected'] > 0) {
            $message->getHeaders()->addTextHeader(self::HEADER, 'yes');
        }

        return null;
    }

    /**
     * Zustand für die Administration; die Umleitungsadresse nur maskiert.
     *
     * @return array{active: bool, to: string|null, allowed: list<string>}
     */
    public static function state(): array
    {
        $address = self::address();

        return ['active' => self::active(), 'to' => $address === null ? null : MailLog::mask($address),
            'allowed' => array_map(fn (string $entry): string => str_contains($entry, '@') ? MailLog::mask($entry) : $entry, self::domains())];
    }

    /**
     * Zeile für die Systemseite (Prüfung `mail`).
     *
     * @return array{0: 'ok'|'warning', 1: string}
     */
    public static function health(): array
    {
        $state = self::state();
        $configured = trim((string) config('eduksx.mail_redirect.to')) !== '';

        return match (true) {
            Module::isProduction() => ['ok', 'In der Produktion ausgeschaltet.'],
            ! $state['active'] => ['warning', 'Ausgeschaltet: Mails gehen auch hier an echte Personen. EDUKSX_MAIL_REDIRECT entfernen.'],
            $state['to'] !== null => ['ok', 'Mails an fremde Adressen gehen an '.$state['to'].'.'],
            $configured => ['warning', 'EDUKSX_MAIL_REDIRECT_TO ist keine gültige Adresse: Mails an fremde Adressen gehen nicht hinaus.'],
            default => ['ok', 'Mails an fremde Adressen gehen nicht hinaus. Um sie zu sehen, EDUKSX_MAIL_REDIRECT_TO setzen.'],
        };
    }

    /**
     * Erlaubte bleiben, die übrigen werden zu einem einzigen Eintrag mit der Umleitungsadresse. Je Kopfzeile getrennt: Wer in Bcc
     * stand, erscheint nie in To oder Cc.
     *
     * @param  array<Address>  $addresses
     * @param  array{redirected: int, dropped: int}  $counts
     * @return list<Address>
     */
    private static function filter(array $addresses, array &$counts): array
    {
        $keep = [];
        $foreign = [];
        foreach ($addresses as $address) {
            self::allowed($address->getAddress()) ? $keep[] = $address : $foreign[] = MailLog::mask($address->getAddress());
        }
        if ($foreign === []) {
            return $keep;
        }
        $redirect = self::address();
        if ($redirect === null) {
            $counts['dropped'] += count($foreign);

            return $keep;
        }
        $counts['redirected'] += count($foreign);
        $more = count($foreign) - self::SHOWN;
        $keep[] = new Address($redirect, 'Umgeleitet: '.implode(', ', array_slice($foreign, 0, self::SHOWN)).($more > 0 ? " und {$more} weitere" : ''));

        return $keep;
    }

    /** @return list<string> */
    private static function domains(): array
    {
        $entries = config('eduksx.mail_redirect.allowed_domains', ['.example']);
        $entries = is_string($entries) ? explode(',', $entries) : (array) $entries;

        return array_values(array_filter(array_map(fn (mixed $entry): string => strtolower(trim((string) $entry)), $entries), fn (string $entry): bool => $entry !== ''));
    }

    private static function local(MessageSending $event): bool
    {
        $mailer = is_string($event->data['mailer'] ?? null) ? $event->data['mailer'] : (string) config('mail.default');

        return in_array(config("mail.mailers.{$mailer}.transport"), ['array', 'log'], true);
    }
}
