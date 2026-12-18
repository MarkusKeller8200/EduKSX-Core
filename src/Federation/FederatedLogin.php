<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setzt die Anmeldung über OIDC zusammen (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §3 Regeln 2, 3, 8, 9; #219):
 *
 * 1. Verknüpfte Identität: Konto des Moduls laden; gesperrt → abgewiesen; Konto weg → Verknüpfung gelöst, abgewiesen.
 * 2. Ohne Verknüpfung: das Modul darf ein Konto anlegen, wenn es eine Zuweisung kennt (`AccountResolver::provision`).
 * 3. Sonst einmalige Bestätigung mit dem lokalen Passwort (bei Verwaltungsrechten zusätzlich zweiter Faktor), danach
 *    Verknüpfung. Bis dahin liegt nur der Schlüssel der Identität (Anbieter, Aussteller, Subjekt, bei Entra `tid`/`oid`)
 *    höchstens 10 Minuten verschlüsselt in der Sitzung; nie `acr`, `amr` oder `sid`, auch nicht der Faktor des Anbieters
 *    (nach der Bestätigung gilt die Anmeldung deshalb als ohne Faktor des Anbieters). Das Subjekt ist für die
 *    Verknüpfung nötig (begründete Ausnahme von «nie `subject` in der Sitzung», Datenschutzprüfung Etappe 4).
 *
 * Eine gleiche E-Mail-Adresse verknüpft nie (Core kennt sie nicht).
 *
 * @experimental
 */
final class FederatedLogin
{
    public const SESSION = 'eduksx.federation.link';

    public const TTL = 600;

    /** Tabellen des Bestandsabgleichs (Bereich Events, #310); hier nur gelesen, damit Federation nicht auf Events verweist. */
    private const RECONCILIATION_MARKS = 'ident_reconciliation_marks';

    private const RECONCILIATION_SETTINGS = 'ident_reconciliation_settings';

    /** @param  array<string, ?string>  $profile  freigegebene Profilangaben (ProfileClaims), gehen nur an syncProfile() */
    public static function complete(Request $request, Identity $identity, AccountResolver $accounts, #[\SensitiveParameter] array $profile = []): Response
    {
        if (self::reconciliationBlocks($identity, null)) {
            throw FederationFailed::because('account_locked');   // Pflichtlauf nach dem Zurückspielen offen (#310)
        }
        $accountId = IdentityLinks::accountFor($identity);
        if ($accountId !== null) {
            $account = $accounts->find($accountId);
            if ($account === null) {
                IdentityLinks::forgetAccount($accountId);
                FederationAudit::record('identity.unlinked', $identity->provider, $accountId, 'account_missing');

                throw FederationFailed::because('account_missing');
            }
            if ($accounts->isLocked($account) || self::reconciliationBlocks($identity, $accountId)) {
                throw FederationFailed::because('account_locked');
            }

            return self::login($request, $accounts, $account, $identity, $profile);
        }

        $account = $accounts->provision($identity);
        if ($account !== null) {
            if ($accounts->isLocked($account)) {
                throw FederationFailed::because('account_locked');
            }
            IdentityLinks::link($identity, (string) $account->getAuthIdentifier());
            FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier());

            return self::login($request, $accounts, $account, $identity, $profile);
        }

        $request->session()->put(self::SESSION, Crypt::encryptString((string) json_encode([
            'provider' => $identity->provider,
            'issuer' => $identity->issuer,
            'subject' => $identity->subject,
            'tenant_id' => $identity->tenantId,
            'object_id' => $identity->objectId,
            'at' => CarbonImmutable::now()->getTimestamp(),
        ])));

        return redirect()->route('eduksx.federation.link');
    }

    /**
     * Bestandsabgleich (#310): Konto aus Ident mit Vermerk «unknown» oder offener Pflichtlauf nach dem Zurückspielen
     * (§4.2). Gilt nur für den Anbieter für Ident; andere Anbieter, lokale Anmeldung und Notfallkonten bleiben.
     */
    private static function reconciliationBlocks(Identity $identity, ?string $accountId): bool
    {
        $key = config('eduksx.federation.ident_provider');
        if (! is_string($key) || $key !== $identity->provider || ! Schema::hasTable(self::RECONCILIATION_MARKS)) {
            return false;
        }
        if (DB::table(self::RECONCILIATION_SETTINGS)->where('id', 1)->whereNotNull('restore_pending_at')->exists()) {
            return true;
        }

        return $accountId !== null && DB::table(self::RECONCILIATION_MARKS)->where('account_id', $accountId)->where('organization_id', '00000000-0000-0000-0000-000000000000')->exists();
    }

    /** Wartet eine Identität auf die Bestätigung? */
    public static function pending(Request $request): ?Identity
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $request->session()->get(self::SESSION, '')), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_array($data) || CarbonImmutable::now()->getTimestamp() - (int) ($data['at'] ?? 0) > self::TTL) {
            $request->session()->forget(self::SESSION);

            return null;
        }

        return new Identity((string) $data['provider'], (string) $data['issuer'], (string) $data['subject'], tenantId: $data['tenant_id'] ?? null, objectId: $data['object_id'] ?? null);
    }

    /** Bestätigung prüfen, verknüpfen und anmelden; wirft `link_expired` oder `link_refused`. */
    public static function confirm(Request $request, AccountResolver $accounts, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): Response
    {
        $identity = self::pending($request) ?? throw FederationFailed::because('link_expired');
        try {
            $account = LinkPolicy::confirm($accounts, $login, $password, $code);
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, null, $e->reason);

            throw $e;
        }
        IdentityLinks::link($identity, (string) $account->getAuthIdentifier());
        FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier());
        $request->session()->forget(self::SESSION);
        $request->session()->regenerate();

        return self::login($request, $accounts, $account, $identity);
    }

    /**
     * Anmelden, Profil abgleichen (#184 F2, nur mit ProfileSync und Freigabe; nach `confirm()` erst bei der nächsten
     * Anmeldung), Anbieter der Sitzung merken (für das
     * Abmelden, nur der Schlüssel) und protokollieren.
     *
     * @param  array<string, ?string>  $profile
     */
    private static function login(Request $request, AccountResolver $accounts, Authenticatable $account, Identity $identity, #[\SensitiveParameter] array $profile = []): Response
    {
        if ($profile !== [] && $accounts instanceof ProfileSync) {
            $accounts->syncProfile($account, $profile);
        }
        $response = $accounts->login($request, $account, $identity);
        $request->session()->put(Federation::SESSION_PROVIDER, $identity->provider);
        // nur das Ergebnis, nie acr/amr (R6, #353); ohne Beleg verlangt das Modul seinen eigenen Faktor
        if ($identity->providerFactor) {
            $request->session()->put(Federation::SESSION_FACTOR, (string) $account->getAuthIdentifier());
        } else {
            $request->session()->forget(Federation::SESSION_FACTOR);
        }
        AuthMode::rememberProbe($request, $identity->provider, (string) $account->getAuthIdentifier());
        FederationAudit::record('login.succeeded', $identity->provider, (string) $account->getAuthIdentifier(), providerFactor: $identity->providerFactor);

        return $response;
    }
}
