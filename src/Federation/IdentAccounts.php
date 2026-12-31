<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Database\KnownTables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * Konto im Modul und Kennung aus Ident zusammenbringen (#428, #434): Im Sicherheitsprotokoll nennen Anmeldungen über
 * Ident das Konto im Modul, andere Einträge die Kennung aus Ident. Nur bestehende Verknüpfungen; eine gelöste
 * Verknüpfung führt nicht mehr zur anderen Seite.
 *
 *     $wer = IdentAccounts::of($konto);
 *     $auskunft = SecurityLogReader::subject($organizationId, $zweck, $wer['account'], $wer['subjects']);
 *
 * @experimental
 */
final class IdentAccounts
{
    /**
     * Konto und Kennungen aus Ident zu einer Angabe, die das eine oder das andere sein kann. `linked`: null ohne
     * Anmeldung über Ident; false, wenn keine Verknüpfung besteht: Dann gilt nur die Angabe selbst, zeichengenau, und
     * Einträge unter der anderen Angabe können fehlen. Die Auskunft sagt das.
     *
     * `ambiguous`: Das Konto hat oder hatte mehrere Verknüpfungen zum selben Anbieter, auch wenn dieser nicht Ident ist. Solange
     * offen ist, wem das Konto gehört, nennt `subjects` nur eine ausdrücklich angegebene Kennung, nie die der anderen Person. Einträge unter einer
     * Kennung können dann fehlen; die Auskunft weist auf beides hin (KONZEPT-ANMELDUNG §4a, VK11).
     *
     * @return array{account: string, subjects: list<string>, linked: bool|null, ambiguous: bool}
     */
    public static function of(string $reference): array
    {
        $issuer = $reference === '' ? null : self::issuer();
        if ($issuer === null && $reference !== '' && self::misconfigured()) {
            // Aussteller zurzeit nicht lesbar: nur die Angabe selbst, mit dem Hinweis auf fehlende Einträge (#474)
            return ['account' => $reference, 'subjects' => [$reference], 'linked' => false, 'ambiguous' => self::ambiguous($reference)];
        }
        if ($issuer === null) {
            return ['account' => $reference, 'subjects' => [], 'linked' => null, 'ambiguous' => $reference !== '' && self::ambiguous($reference)];
        }
        $subjects = self::subjects($issuer, $reference);
        if ($subjects !== []) {
            return ['account' => $reference, 'subjects' => IdentityLinks::ambiguous($issuer, $reference) || count($subjects) > 1 ? [] : $subjects, 'linked' => true, 'ambiguous' => self::ambiguous($reference)];
        }
        $account = IdentityLinks::accountForSubject($issuer, $reference);

        if ($account === null) {
            return ['account' => $reference, 'subjects' => [$reference], 'linked' => false, 'ambiguous' => self::ambiguous($reference)];
        }
        $subjects = self::subjects($issuer, $account);

        return ['account' => $account, 'subjects' => IdentityLinks::ambiguous($issuer, $account) || count($subjects) > 1 ? [$reference] : $subjects, 'linked' => true, 'ambiguous' => self::ambiguous($account)];
    }

    /**
     * Aussteller von Ident: der Anbieter der Art `ident`, auch ohne `ident_provider`; sonst der dort genannte. Null auch bei
     * ungültigen Einstellungen: Sperren, Lösen und Löschen hängen nicht davon ab (#474); die Anmeldung weist sie weiter ab.
     */
    public static function issuer(): ?string
    {
        $key = self::key();
        $provider = $key !== null ? self::provider($key) : null;

        return $provider !== null && KnownTables::has(Federation::TABLE) ? $provider->issuer : null;
    }

    /**
     * Wie {@see issuer()}, für Schritte, die ohne den Aussteller unvollständig wären (Ruheregister): bricht bei ungültigen
     * Einstellungen ab.
     *
     * @internal
     *
     * @throws InvalidArgumentException
     */
    public static function issuerOrFail(): ?string
    {
        $key = self::key();
        if ($key !== null) {
            Federation::provider($key);
        }

        return self::issuer();
    }

    /**
     * Ist Ident eingetragen, aber mit ungültigen Einstellungen (#474)? Dann ist sein Aussteller nicht bekannt.
     *
     * @internal
     */
    public static function misconfigured(): bool
    {
        $key = self::key();

        return $key !== null && is_array(((array) config('eduksx.federation.providers', []))[$key] ?? null) && self::provider($key) === null;
    }

    private static function key(): ?string
    {
        $key = config('eduksx.federation.ident_provider');
        foreach ((array) config('eduksx.federation.providers', []) as $name => $provider) {
            if (is_array($provider) && ($provider['kind'] ?? null) === ProviderKind::Ident->value) {
                $key = (string) $name;
            }
        }

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Gehört dieser Aussteller zu Ident? Ohne eingetragenes Ident: jeder, den das Modul nicht mehr kennt, denn er kann es
     * gewesen sein; ein eingetragener anderer Anbieter nie.
     *
     * @internal
     */
    public static function isIdentIssuer(string $issuer): bool
    {
        $ident = self::issuer();

        return $ident !== null ? $issuer === $ident
            : ! in_array($issuer, self::otherIssuers(), true);
    }

    /**
     * Konto und Kennungen, die zu dieser Angabe gehören können, wenn der Aussteller von Ident nicht bekannt ist (Anbieter
     * entfernt oder ungültig eingetragen): alle Verknüpfungen ausser jenen mit einem anderen eingetragenen Anbieter. Nur
     * für den Sperrstand, wo ein Treffer zu viel höchstens sperrt; nie für Auskunft oder Rechte.
     *
     * @internal für `Access\LocalStanding`
     *
     * @return list<string>
     */
    public static function possible(string $reference): array
    {
        if ($reference === '' || self::issuer() !== null || ! KnownTables::has(Federation::TABLE)) {
            return [];
        }
        $others = self::otherIssuers();
        $links = fn () => DB::table(Federation::TABLE)->whereNotIn('issuer', $others);
        $own = array_unique([$reference, strtolower($reference)]);
        $rows = $links()->where(fn ($query) => $query->where('subject', $reference)->orWhereIn('account_id', $own))->get(['account_id', 'subject']);
        $accounts = $rows->whereStrict('subject', $reference)->pluck('account_id')->map(strval(...))->all();
        // Der zweite Schritt ist nur bei einer Kennung aus Ident nötig: Die Prüfung läuft bei jeder Anfrage
        $more = $accounts === [] ? [] : $links()->whereIn('account_id', $accounts)->pluck('subject')->map(strval(...))->all();

        return array_values(array_unique([...$accounts, ...$rows->whereInStrict('account_id', $own)->pluck('subject')->map(strval(...))->all(), ...$more]));
    }

    /** @return list<string> Aussteller der eingetragenen Anbieter ausser Ident; bei ungültigen Einstellungen so, wie sie dort stehen */
    private static function otherIssuers(): array
    {
        $issuers = [];
        foreach ((array) config('eduksx.federation.providers', []) as $key => $config) {
            if (is_array($config) && ($config['kind'] ?? null) !== ProviderKind::Ident->value && (string) $key !== config('eduksx.federation.ident_provider')) {
                $issuers[] = self::provider((string) $key)->issuer ?? self::writtenIssuer($config);
            }
        }

        return array_values(array_filter($issuers));
    }

    /**
     * Aussteller, wie er in einem ungültigen Eintrag steht oder für die Art feststeht; null, wenn er sich nicht ablesen lässt.
     * Nur zum Zuordnen bestehender Verknüpfungen, nie für eine Anmeldung.
     *
     * @internal
     *
     * @param  array<array-key, mixed>  $config
     */
    public static function writtenIssuer(array $config): ?string
    {
        $tenant = is_string($config['tenant_id'] ?? null) ? strtolower(trim($config['tenant_id'])) : '';
        $issuer = match ($config['kind'] ?? null) {
            ProviderKind::Google->value => Provider::GOOGLE_ISSUER,
            ProviderKind::Entra->value => $tenant !== '' ? 'https://login.microsoftonline.com/'.$tenant.'/v2.0' : null,
            default => $config['issuer'] ?? null,
        };

        return is_string($issuer) && trim($issuer) !== '' ? rtrim(trim($issuer), '/') : null;
    }

    /** Anbieter, bei ungültigen Einstellungen null mit Vermerk im Betriebsprotokoll. */
    private static function provider(string $key): ?Provider
    {
        try {
            return Federation::provider($key);
        } catch (InvalidArgumentException) {
            once(fn () => Log::warning('eduksx.federation.provider_invalid', ['provider' => $key]));   // einmal je Anfrage; Einzelheiten nennt eduksx:anmeldung-pruefen

            return null;
        }
    }

    /**
     * Trägt das Konto eine Kennung von Ident? Verknüpfungen mit anderen Anbietern zählen nicht. Ist Ident ungültig
     * eingetragen, zählt jede, die von Ident sein kann: Das Konto erhält deswegen keine lokalen Rollen (MX5, #474).
     */
    public static function isLinked(string $account): bool
    {
        $issuer = $account === '' ? null : self::issuer();
        if ($issuer === null && $account !== '' && self::misconfigured()) {
            return KnownTables::has(Federation::TABLE) && DB::table(Federation::TABLE)->whereNotIn('issuer', self::otherIssuers())
                ->whereIn('account_id', array_unique([$account, strtolower($account)]))->exists();
        }

        return $issuer !== null && self::subjects($issuer, $account) !== [];
    }

    private static function ambiguous(string $account): bool
    {
        return IdentityLinks::ambiguousAnywhere($account) || FederationAudit::wasAmbiguous($account);
    }

    /** @return list<string> */
    private static function subjects(string $issuer, string $account): array
    {
        return array_values(array_map(strval(...), DB::table(Federation::TABLE)->where('issuer', $issuer)
            ->whereIn('account_id', array_unique([$account, strtolower($account)]))->orderBy('linked_at')->pluck('subject')->all()));
    }
}
