<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Offene Hinweisseite vor dem Anlegen eines Kontos (KONZEPT-ANMELDUNG FA8, #489): Identität der ersten Anfrage und Texte des
 * Moduls, verschlüsselt im Cache; in der Sitzung steht nur ein zufälliger Griff. Gilt höchstens {@see TTL} Sekunden ab der
 * ersten Anfrage und nur einmal. Name und Adresse stehen nie darin.
 *
 * @internal
 */
final class AccountOffer
{
    /** Griff der offenen Hinweisseite. */
    public const SESSION = 'eduksx.federation.account';

    /** Eben angelegtes Konto für die Seite danach: Konto-ID, Zieladresse und Zeit, keine Angaben zur Person. */
    public const SESSION_CREATED = 'eduksx.federation.account_created';

    /** Anfrage-Attribut: Diese Anmeldung endet auf der Hinweisseite. */
    public const OPENED = 'eduksx.federation.account_opened';

    public const TTL = 600;

    public const PREFIX = 'eduksx.federation.account_offer.';

    /** @param  array<mixed>|null  $logout  {@see FederatedSessions::describe()} */
    private function __construct(
        public readonly string $handle,
        public readonly Identity $identity,
        public readonly AccountNotice $notice,
        public readonly ?array $logout,
        public readonly int $openedAt,
    ) {}

    public static function open(Request $request, Identity $identity, AccountNotice $notice): void
    {
        self::close($request);
        $handle = Str::random(40);
        Cache::put(self::key($handle), Crypt::encryptString(json_encode([
            'at' => CarbonImmutable::now()->getTimestamp(),
            'account' => Federation::currentAccount(),   // meldet sich danach jemand anderes an, gilt die Seite nicht mehr
            // ohne `sid`: für eine spätere Abmeldung genügen die HMAC-Werte (#415)
            'identity' => ['provider' => $identity->provider, 'issuer' => $identity->issuer, 'subject' => $identity->subject, 'providerFactor' => $identity->providerFactor, 'freshFactor' => $identity->freshFactor,
                'organizationId' => $identity->organizationId, 'issuedAt' => $identity->issuedAt, 'platformOperator' => $identity->platformOperator],
            'notice' => get_object_vars($notice),
            'logout' => FederatedSessions::enabled() ? FederatedSessions::describe($identity) : null,
        ], JSON_THROW_ON_ERROR)), self::TTL);
        $request->session()->put(self::SESSION, $handle);
        $request->attributes->set(self::OPENED, true);
    }

    /** Offene Hinweisseite dieser Sitzung; null, wenn es keine gibt, sie abgelaufen ist oder der Anbieter inzwischen abgemeldet hat. */
    public static function current(Request $request): ?self
    {
        $handle = $request->session()->get(self::SESSION);
        $value = is_string($handle) ? Cache::get(self::key($handle)) : null;
        try {
            $data = is_string($value) ? json_decode(Crypt::decryptString($value), true) : null;
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_string($handle) || ! is_array($data) || Federation::currentAccount() !== $data['account'] || CarbonImmutable::now()->getTimestamp() - (int) $data['at'] > self::TTL
            || (is_array($data['logout']) && FederatedSessions::enabled() && FederatedSessions::loggedOut($data['logout']))) {
            self::close($request);

            return null;
        }

        return new self($handle, new Identity(...$data['identity']), new AccountNotice(...$data['notice']), $data['logout'], (int) $data['at']);
    }

    /** Für den Rücksprung der zweiten Anfrage: nur die Seite, von der sie ausging, und nur einmal. */
    public static function pull(Request $request, string $handle): ?self
    {
        $offer = self::current($request);
        self::close($request);

        return $offer !== null && hash_equals($offer->handle, $handle) ? $offer : null;
    }

    public static function close(Request $request): void
    {
        $handle = $request->session()->pull(self::SESSION);
        if (is_string($handle)) {
            Cache::forget(self::key($handle));
        }
    }

    private static function key(string $handle): string
    {
        return self::PREFIX.hash('sha256', $handle);
    }
}
