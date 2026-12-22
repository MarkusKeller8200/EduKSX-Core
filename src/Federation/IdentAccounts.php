<?php

namespace EduKSX\Core\Federation;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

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
     * @return array{account: string, subjects: list<string>, linked: bool|null}
     */
    public static function of(string $reference): array
    {
        $issuer = $reference === '' ? null : self::issuer();
        if ($issuer === null) {
            return ['account' => $reference, 'subjects' => [], 'linked' => null];
        }
        $subjects = self::subjects($issuer, $reference);
        if ($subjects !== []) {
            return ['account' => $reference, 'subjects' => $subjects, 'linked' => true];
        }
        $account = IdentityLinks::accountForSubject($issuer, $reference);

        return $account === null
            ? ['account' => $reference, 'subjects' => [$reference], 'linked' => false]
            : ['account' => $account, 'subjects' => self::subjects($issuer, $account), 'linked' => true];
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

        return $provider !== null && Schema::hasTable(Federation::TABLE) ? $provider->issuer : null;
    }

    /** Trägt das Konto eine Kennung von Ident? Verknüpfungen mit anderen Anbietern zählen nicht. */
    public static function isLinked(string $account): bool
    {
        $issuer = $account === '' ? null : self::issuer();

        return $issuer !== null && self::subjects($issuer, $account) !== [];
    }

    /** @return list<string> */
    private static function subjects(string $issuer, string $account): array
    {
        return array_values(array_map(strval(...), DB::table(Federation::TABLE)->where('issuer', $issuer)
            ->whereIn('account_id', array_unique([$account, strtolower($account)]))->orderBy('linked_at')->pluck('subject')->all()));
    }
}
