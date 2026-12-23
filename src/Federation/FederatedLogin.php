<?php

namespace EduKSX\Core\Federation;

use Carbon\CarbonImmutable;
use EduKSX\Core\Auth\StepUp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Setzt die Anmeldung über OIDC zusammen (docs/PLAN-OIDC-CLIENT-2026-12.md §2 und §3 Regeln 2, 3, 8, 9; #219):
 *
 * 1. Verknüpfte Identität: Konto des Moduls laden; gesperrt → abgewiesen; Konto weg → Verknüpfung gelöst, abgewiesen.
 * 2. Ohne Verknüpfung: das Modul darf ein Konto anlegen, wenn es eine Zuweisung kennt (`AccountResolver::provision`,
 *    mit Profilangaben `ProvisionsWithProfile`).
 * 3. Sonst einmalige Bestätigung mit dem lokalen Passwort (bei Verwaltungsrechten zusätzlich zweiter Faktor), danach
 *    Verknüpfung. Bis dahin liegt nur der Schlüssel der Identität (Anbieter, Aussteller, Subjekt, bei Entra `tid`/`oid`)
 *    höchstens 10 Minuten verschlüsselt in der Sitzung; nie `acr`, `amr` oder `sid`, auch nicht der Faktor des Anbieters
 *    (nach der Bestätigung gilt die Anmeldung deshalb als ohne Faktor des Anbieters). Das Subjekt ist für die
 *    Verknüpfung nötig (begründete Ausnahme von «nie `subject` in der Sitzung», Datenschutzprüfung Etappe 4).
 *
 * Eine gleiche E-Mail-Adresse verknüpft nie. Mit `eduksx.federation.link_label` liegt sie bis zur Bestätigung im selben
 * verschlüsselten Eintrag, nur zur Anzeige für die Person ({@see pendingLabel()}, #455).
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

    /** @param  array<string, ?string>  $profile  freigegebene Profilangaben (ProfileClaims), gehen nur an syncProfile() und provisionWithProfile() */
    public static function complete(Request $request, Identity $identity, AccountResolver $accounts, #[\SensitiveParameter] array $profile = [], ?ModuleAssignment $assignment = null): Response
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

        // Profilangaben nur mit Zuweisung zum Modul: ohne sie entsteht kein Datensatz (KONZEPT-ANMELDUNG §4, #414)
        // Anlegen und Verknüpfen zusammen: nie ein Konto ohne Verknüpfung zurücklassen, das keine Löschung aus Ident erreicht
        $account = DB::transaction(function () use ($accounts, $identity, $profile, $assignment): ?Authenticatable {
            $account = $accounts instanceof ProvisionsWithProfile
                ? ($assignment !== null ? $accounts->provisionWithProfile($identity, $profile, $assignment) : null)
                : $accounts->provision($identity);
            if ($account !== null) {
                if ($accounts->isLocked($account)) {
                    throw FederationFailed::because('account_locked');
                }
                IdentityLinks::link($identity, (string) $account->getAuthIdentifier());
            }

            return $account;
        });
        if ($account !== null) {
            FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier(), organizationId: $identity->organizationId);

            return self::login($request, $accounts, $account, $identity, $profile);
        }

        return self::await($request, $identity, null);
    }

    /**
     * Identität mit dem angemeldeten Konto verknüpfen ({@see Federation::startLink()}, #419): legt nie ein
     * Konto an und wechselt nie die Person. Danach bestätigt die Person das Konto mit dem Passwort wie beim ersten Mal.
     */
    public static function link(Request $request, Identity $identity, AccountResolver $accounts, string $accountId): Response
    {
        $account = Federation::currentAccount() === $accountId ? $accounts->find($accountId) : null;
        if ($account === null) {
            throw FederationFailed::because('subject_mismatch');   // inzwischen abgemeldet oder jemand anderes angemeldet
        }
        if ($accounts->isLocked($account) || self::reconciliationBlocks($identity, $accountId)) {
            throw FederationFailed::because('account_locked');
        }
        $linked = IdentityLinks::accountFor($identity);
        if ($linked === $accountId) {
            return self::login($request, $accounts, $account, $identity);
        }
        if ($linked !== null) {
            throw FederationFailed::because('already_linked');
        }

        return self::await($request, $identity, $accountId);
    }

    /** Identität bis zur Bestätigung merken; mit `$accountId` lässt sich nur dieses Konto bestätigen. */
    private static function await(Request $request, Identity $identity, ?string $accountId): Response
    {
        $request->session()->put(self::SESSION, Crypt::encryptString((string) json_encode([
            'provider' => $identity->provider,
            'issuer' => $identity->issuer,
            'subject' => $identity->subject,
            'tenant_id' => $identity->tenantId,
            'object_id' => $identity->objectId,
            'at' => CarbonImmutable::now()->getTimestamp(),
        ] + ($accountId !== null ? ['account' => $accountId] : [])
            + (($handle = self::keepOrganization($identity)) !== null ? ['organization' => $handle] : [])
            + (is_string($label = $request->attributes->get(Federation::LINK_LABEL)) ? ['label' => $label] : [])   // nur zur Anzeige (#455)
            // Abmeldung vom Anbieter während der Bestätigung (#415), nur HMAC-Werte
            + (FederatedSessions::enabled() ? ['logout' => FederatedSessions::describe($identity)] : []))));

        return redirect()->route('eduksx.federation.link');
    }

    /**
     * Organisation bis zur Bestätigung für das Protokoll merken (#428): verschlüsselt im Cache, in der Sitzung steht nur ein
     * zufälliger Griff (Auflage Q7: nie als UUID in der Sitzung).
     */
    private static function keepOrganization(Identity $identity): ?string
    {
        if ($identity->organizationId === null) {
            return null;
        }
        $handle = Str::random(40);
        Cache::put(self::organizationKey($handle), Crypt::encryptString($identity->organizationId), self::TTL);

        return $handle;
    }

    /** Gemerkte Organisation einmal lesen und löschen; null, wenn keine mehr da ist. */
    private static function keptOrganization(mixed $handle): ?string
    {
        $value = is_string($handle) ? Cache::pull(self::organizationKey($handle)) : null;
        try {
            return is_string($value) ? Crypt::decryptString($value) : null;
        } catch (DecryptException) {
            return null;
        }
    }

    private static function organizationKey(string $handle): string
    {
        return 'eduksx.federation.link_organization.'.hash('sha256', $handle);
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
        $data = self::pendingData($request);

        return $data === null ? null : new Identity((string) $data['provider'], (string) $data['issuer'], (string) $data['subject'], tenantId: $data['tenant_id'] ?? null, objectId: $data['object_id'] ?? null);
    }

    /**
     * Bezeichnung des Kontos beim Anbieter für die Bestätigungsseite (#455), solange die Verknüpfung offen ist; null ohne
     * `eduksx.federation.link_label` oder ohne bestätigte Angabe. Nur anzeigen, nie speichern oder zuordnen.
     */
    public static function pendingLabel(Request $request): ?string
    {
        $label = self::pendingData($request)['label'] ?? null;

        return is_string($label) ? $label : null;
    }

    /**
     * Offene Verknüpfung abbrechen, z. B. weil die Person das falsche Konto sieht (#455): Alle Angaben dazu sind weg, und die
     * nächste Anmeldung beginnt beim Anbieter neu, damit dort nicht dieselbe Sitzung wieder gilt.
     */
    public static function cancel(Request $request): void
    {
        $data = self::pendingData($request);
        if ($data === null) {
            return;
        }
        self::keptOrganization($data['organization'] ?? null);
        $request->session()->forget(self::SESSION);
        $request->session()->put(Federation::SESSION_REAUTHENTICATE, (string) $data['provider']);
    }

    /** @return array<string, mixed>|null */
    private static function pendingData(Request $request): ?array
    {
        try {
            $data = json_decode(Crypt::decryptString((string) $request->session()->get(self::SESSION, '')), true);
        } catch (DecryptException) {
            $data = null;
        }
        if (! is_array($data) || CarbonImmutable::now()->getTimestamp() - (int) ($data['at'] ?? 0) > self::TTL
            || (is_array($data['logout'] ?? null) && FederatedSessions::enabled() && FederatedSessions::loggedOut($data['logout']))
            || (isset($data['account']) && Federation::currentAccount() !== $data['account'])) {   // nur für das Konto, aus dem das Verknüpfen begann (#455)
            $request->session()->forget(self::SESSION);

            return null;
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /** Bestätigung prüfen, verknüpfen und anmelden; wirft `link_expired` oder `link_refused`, erst danach die Gründe aus {@see IdentityLinks::link()}. */
    public static function confirm(Request $request, AccountResolver $accounts, string $login, #[\SensitiveParameter] string $password, #[\SensitiveParameter] ?string $code): Response
    {
        $data = self::pendingData($request);
        $identity = self::pending($request);
        if ($data === null || $identity === null) {
            throw FederationFailed::because('link_expired');
        }
        try {
            $account = LinkPolicy::confirm($accounts, $login, $password, $code);
            $only = $data['account'] ?? null;
            if ($only !== null && ((string) $account->getAuthIdentifier() !== $only || Federation::currentAccount() !== $only)) {
                throw FederationFailed::because('link_refused');   // nur das Konto, aus dem das Verknüpfen begann (#419)
            }
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, null, $e->reason);

            throw $e;
        }
        try {
            IdentityLinks::link($identity, (string) $account->getAuthIdentifier());
        } catch (FederationFailed $e) {
            FederationAudit::record('identity.link_refused', $identity->provider, (string) $account->getAuthIdentifier(), $e->reason);   // zweite Verknüpfung (VK3)

            throw $e;
        }
        $organizationId = self::keptOrganization($data['organization'] ?? null);
        FederationAudit::record('identity.linked', $identity->provider, (string) $account->getAuthIdentifier(), organizationId: $organizationId);
        $request->session()->forget(self::SESSION);
        $request->session()->regenerate();

        return self::login($request, $accounts, $account, $identity, logout: is_array($data['logout'] ?? null) ? $data['logout'] : null, organizationId: $organizationId);
    }

    /**
     * Anmelden, Profil abgleichen (#184 F2, nur mit ProfileSync und Freigabe; nach `confirm()` erst bei der nächsten
     * Anmeldung), Anbieter der Sitzung merken (für das
     * Abmelden, nur der Schlüssel) und protokollieren.
     *
     * @param  array<string, ?string>  $profile
     * @param  array<mixed>|null  $logout  Angaben für eine spätere Abmeldung beim Anbieter aus der offenen Bestätigung
     * @param  string|null  $organizationId  Organisation aus der offenen Bestätigung, nur für das Protokoll (#428)
     */
    private static function login(Request $request, AccountResolver $accounts, Authenticatable $account, Identity $identity, #[\SensitiveParameter] array $profile = [], ?array $logout = null, ?string $organizationId = null): Response
    {
        if ($profile !== [] && $accounts instanceof ProfileSync) {
            $accounts->syncProfile($account, $profile);
        }
        if (Federation::currentAccount() !== (string) $account->getAuthIdentifier()) {
            StepUp::forget($request);   // Bestätigung einer anderen Person in diesem Browser gilt nicht weiter (#427)
        }
        $response = $accounts->login($request, $account, $identity);
        $request->session()->forget(self::SESSION);   // keine offene Bestätigung einer früheren Anmeldung übrig lassen
        $request->session()->put(Federation::SESSION_PROVIDER, $identity->provider);
        FederatedSessions::begin($request, $identity, $logout);   // nur HMAC-Werte von sid und sub (#415)
        // nur das Ergebnis, nie acr/amr (R6, #353); ohne Beleg verlangt das Modul seinen eigenen Faktor
        if ($identity->providerFactor) {
            $request->session()->put(Federation::SESSION_FACTOR, (string) $account->getAuthIdentifier());
        } else {
            $request->session()->forget(Federation::SESSION_FACTOR);
        }
        AuthMode::rememberProbe($request, $identity->provider, (string) $account->getAuthIdentifier());
        FederationAudit::record('login.succeeded', $identity->provider, (string) $account->getAuthIdentifier(), providerFactor: $identity->providerFactor, organizationId: $identity->organizationId ?? $organizationId);

        return $response;
    }
}
