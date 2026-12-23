<?php

namespace EduKSX\Core\Federation;

use EduKSX\Core\Database\KnownTables;
use Illuminate\Support\Facades\DB;

/**
 * Konto im Modul und Kennung aus Ident zusammenbringen (#428, #434): Im Sicherheitsprotokoll nennen Anmeldungen über
 * Ident das Konto im Modul, andere Einträge die Kennung aus Ident. Nur bestehende Verknüpfungen; eine gelöste
 * Verknüpfung führt nicht mehr zur anderen Seite.
 *
 *     $wer = IdentAccounts::of($konto);
 *     $auskunft = SecurityLogReader::subject($organizationId, $wer['account'], $wer['subjects']);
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

    /** Aussteller von Ident: der Anbieter der Art `ident`, auch ohne `ident_provider`; sonst der dort genannte. */
    public static function issuer(): ?string
    {
        $key = config('eduksx.federation.ident_provider');
        foreach ((array) config('eduksx.federation.providers', []) as $name => $provider) {
            if (is_array($provider) && ($provider['kind'] ?? null) === ProviderKind::Ident->value) {
                $key = (string) $name;
            }
        }
        $provider = is_string($key) && $key !== '' ? Federation::provider($key) : null;

        return $provider !== null && KnownTables::has(Federation::TABLE) ? $provider->issuer : null;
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
            : ! in_array($issuer, array_map(fn (Provider $provider): string => $provider->issuer, Federation::providers()), true);
    }

    /** Trägt das Konto eine Kennung von Ident? Verknüpfungen mit anderen Anbietern zählen nicht. */
    public static function isLinked(string $account): bool
    {
        $issuer = $account === '' ? null : self::issuer();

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
