<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use stdClass;

/**
 * Anfragen an die Kontoverwaltung, wenn eine Person ihr bisheriges Konto nach dem Lösen nicht selbst bestätigen kann, z. B. ohne Passwort
 * (KONZEPT-ANMELDUNG §4a, VK4 b; #500). Die Person sieht einen Code und nennt ihn der Kontoverwaltung; damit gilt der Entscheid genau
 * für die Identität dieser Anmeldung. Gespeichert sind nur HMAC-Werte. Wirksam wird der Entscheid mit der nächsten Anmeldung.
 *
 * @internal Anfrage über {@see FederatedLogin::requestConfirmation()}, Entscheid über `Access\LinkManagement`
 */
final class LinkRequests
{
    public const TABLE = 'identity_link_requests';

    /** Verknüpfung mit dem bisherigen Konto bestätigt. */
    public const ACCOUNT = 'account';

    /** Neues Konto ausdrücklich freigegeben. */
    public const NEW_ACCOUNT = 'new_account';

    /** Anderes bestehendes Konto, das die Person dort selbst bestätigt (VK4 d). */
    public const OTHER_ACCOUNT = 'other_account';

    /** So lange gilt eine Anfrage höchstens, wie die Freigabe (VK4). */
    private const DAYS = 7;

    /** Ohne leicht verwechselte Zeichen (0/O, 1/I/L). */
    private const ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private const CODE_LENGTH = 10;

    private const CODE_PURPOSE = 'eduksx-federation-link-request';

    public static function installed(): bool
    {
        return Schema::hasTable(self::TABLE);
    }

    /** Anfrage anlegen; eine frühere ohne Entscheid entfällt. Null, wenn für diese Identität schon ein Entscheid vorliegt. */
    public static function open(Identity $identity): ?string
    {
        try {
            return self::create($identity);
        } catch (UniqueConstraintViolationException) {
            return self::create($identity);   // gleichzeitig zweimal angefordert: der letzte Code gilt
        }
    }

    private static function create(Identity $identity): ?string
    {
        return DB::transaction(function () use ($identity): ?string {
            self::ofIdentity($identity)->where(fn (Builder $q): Builder => $q->whereNull('decision')->orWhere('expires_at', '<=', CarbonImmutable::now()))->delete();
            if (self::ofIdentity($identity)->lockForUpdate()->exists()) {
                return null;
            }
            $code = '';
            for ($i = 0; $i < self::CODE_LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }
            $now = CarbonImmutable::now();
            DB::table(self::TABLE)->insert([
                'id' => (string) Str::uuid7(),
                'issuer' => $identity->issuer,
                'identity_key' => IdentityLinks::identityKeys($identity)[0],
                'code_key' => PseudonymousKey::of(self::CODE_PURPOSE, $code),
                'requested_at' => $now,
                'expires_at' => $now->addDays(self::DAYS),
            ]);

            return substr($code, 0, 5).'-'.substr($code, 5);
        });
    }

    /** Offene Anfrage zum Code, ohne Entscheid; mit Sperre bis zum Ende der Transaktion. */
    public static function byCode(string $issuer, #[\SensitiveParameter] string $code): ?stdClass
    {
        $code = (string) preg_replace('/[^0-9A-Z]/', '', strtoupper($code));

        return strlen($code) !== self::CODE_LENGTH || ! self::installed() ? null : DB::table(self::TABLE)->where('issuer', $issuer)
            ->whereIn('code_key', PseudonymousKey::all(self::CODE_PURPOSE, $code))->whereNull('decision')->where('expires_at', '>', CarbonImmutable::now())->lockForUpdate()->first();
    }

    /**
     * @param  self::ACCOUNT|self::NEW_ACCOUNT|self::OTHER_ACCOUNT  $decision
     * @param  string|null  $targetId  nur bei `other_account`
     */
    public static function decide(string $id, string $accountId, string $decision, CarbonImmutable $releasedUntil, ?string $targetId = null): void
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first(['expires_at']);
        $expires = CarbonImmutable::parse((string) $row?->expires_at, 'UTC');
        DB::table(self::TABLE)->where('id', $id)->update(['account_id' => $accountId, 'target_id' => $targetId, 'decision' => $decision, 'expires_at' => $expires->min($releasedUntil)]);
    }

    /**
     * Konto, zu dem ein noch gültiger Entscheid für diese Identität vorliegt.
     *
     * @param  self::ACCOUNT|self::NEW_ACCOUNT  $decision  bei `new_account` das bisherige Konto
     */
    public static function decidedAccount(Identity $identity, string $decision): ?string
    {
        $id = self::installed() ? self::ofIdentity($identity)->where('decision', $decision)->where('expires_at', '>', CarbonImmutable::now())->value('account_id') : null;

        return $id === null ? null : (string) $id;
    }

    /**
     * Bisheriges und anderes Konto aus einer gültigen Zustimmung (VK4 d).
     *
     * @return array{previous: string, target: string}|null
     */
    public static function redirect(Identity $identity): ?array
    {
        $row = self::installed() ? self::ofIdentity($identity)->where('decision', self::OTHER_ACCOUNT)->where('expires_at', '>', CarbonImmutable::now())->first(['account_id', 'target_id']) : null;

        return $row === null ? null : ['previous' => (string) $row->account_id, 'target' => (string) $row->target_id];
    }

    /** Anfragen und Entscheide zu dieser Identität sind mit der Verknüpfung erledigt. */
    public static function forget(Identity $identity): void
    {
        if (self::installed()) {
            self::ofIdentity($identity)->delete();
        }
    }

    /** Beim Löschen des Kontos und beim erneuten Sperren: Entscheide dazu entfallen. */
    public static function forgetAccount(string $accountId): void
    {
        if (self::installed()) {
            $ids = array_values(array_unique([$accountId, strtolower($accountId)]));
            DB::table(self::TABLE)->where(fn (Builder $q): Builder => $q->whereIn('account_id', $ids)->orWhereIn('target_id', $ids))->delete();
        }
    }

    public static function prune(): int
    {
        return self::installed() ? DB::table(self::TABLE)->where('expires_at', '<=', CarbonImmutable::now())->delete() : 0;
    }

    private static function ofIdentity(Identity $identity): Builder
    {
        return DB::table(self::TABLE)->where('issuer', $identity->issuer)->whereIn('identity_key', IdentityLinks::identityKeys($identity));
    }
}
