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
     * Konto und Kennungen aus Ident zu einer Angabe, die das eine oder das andere sein kann. Ohne Verknüpfung oder ohne
     * Anmeldung über Ident nur die Angabe selbst.
     *
     * @return array{account: string, subjects: list<string>}
     */
    public static function of(string $reference): array
    {
        $issuer = $reference === '' ? null : self::issuer();
        if ($issuer === null) {
            return ['account' => $reference, 'subjects' => []];
        }
        $subjects = self::subjects($issuer, $reference);
        if ($subjects !== []) {
            return ['account' => $reference, 'subjects' => $subjects];
        }
        $account = IdentityLinks::accountForSubject($issuer, $reference);

        return $account === null ? ['account' => $reference, 'subjects' => []] : ['account' => $account, 'subjects' => self::subjects($issuer, $account)];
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

    /** @return list<string> */
    private static function subjects(string $issuer, string $account): array
    {
        return array_values(array_map(strval(...), DB::table(Federation::TABLE)->where('issuer', $issuer)
            ->whereIn('account_id', array_unique([$account, strtolower($account)]))->orderBy('linked_at')->pluck('subject')->all()));
    }
}
