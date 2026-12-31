<?php

namespace EduKSX\Core\Federation;

use RuntimeException;
use Throwable;

/**
 * Anmeldung über OIDC abgewiesen oder Anbieter nicht erreichbar (docs/PLAN-OIDC-CLIENT-2026-12.md §3). `reason` ist ein
 * fester Code fürs Sicherheitsprotokoll (Plan §3 Zeile 10); die Meldung enthält nie Token, Claims oder Rohantworten des
 * Anbieters.
 *
 * @experimental
 */
final class FederationFailed extends RuntimeException
{
    /** Feste Codes; nur diese stehen im Protokoll. */
    public const REASONS = [
        'discovery_failed', 'jwks_failed', 'malformed', 'algorithm', 'unknown_key', 'signature', 'issuer', 'audience',
        'azp', 'expired', 'not_yet_valid', 'nonce', 'claims', 'tenant', 'state', 'redirect_uri', 'denied', 'token_failed',
        'not_configured', 'unknown_provider', 'already_linked', 'link_refused', 'link_expired', 'account_locked',
        'account_missing',
        // Google und Faktor des Anbieters (#353)
        'domain', 'step_up_failed', 'subject_mismatch',
        // Claims von Ident (#221, P221-12)
        'refresh_failed', 'organization_mismatch', 'claims_invalid', 'state_stale',
        // neue Anmeldung verlangt (#419), Abmeldung vom Anbieter (#415), Zugriffstoken von Diensten (#417)
        'login_not_fresh', 'token_type', 'replayed', 'logout_failed',
        // Token eines Dienstes: andere Organisation, gesperrt, Sperrstand ausgeschaltet (#445, #454)
        'service_organization', 'service_blocked', 'state_disabled',
        // höchstens eine Verknüpfung je Konto und Aussteller, Lösen (#453)
        'account_linked', 'link_ambiguous', 'relink_not_released', 'unlink_refused', 'unlink_by_management',
        // wer die Verknüpfung durch eine Änderung am Konto gelöst hat, gibt nicht selbst frei (VK14, #477)
        'release_by_other',
        // gelöste Verknüpfung: bis zur Freigabe kein neues Konto (VK4, GR5); Konto ohne anderen Anmeldeweg (VK5; #497)
        'identity_blocked', 'unlink_no_other_login',
        // Bestätigung durch die Kontoverwaltung: Code unbekannt, selbst beteiligt, andere Identität als die gelöste,
        // anderes Konto nicht zulässig (VK4 b und d, #500)
        'link_request_unknown', 'confirm_by_other', 'confirm_by_person', 'link_request_other_identity', 'link_target_refused',
        // Passkey-Pflicht mit Ident (#396, PM3, PM7, PM8)
        'passkey_required', 'passkey_claim_missing', 'passkey_recognition_off',
        // Modul verlangt einen belegten zweiten Faktor (KONZEPT-ANMELDUNG FA2, #479)
        'factor_missing',
        // Konto mit lokaler Betriebsrolle, die Ident der Person noch nicht gibt (KONZEPT-ROLLEN §8p PE3, #563)
        'operator_role_missing',
        // Token ohne Rolle für dieses Modul, und die Installation ist nicht «nur Anmeldung» (OA5, #487)
        'no_assignment',
        // Token für eine Organisation, die auf die lokale Anmeldung zurückgekehrt ist (AU4, #632)
        'organization_returned',
        // Ident stellt für diese Anwendung kein Token aus (OA4, OA8; #504)
        'token_refused',
        // Konto nach der Hinweisseite nicht angelegt: abgelaufen oder nicht (mehr) erlaubt (FA8, #489)
        'account_offer_expired', 'account_not_allowed', 'account_not_saved',
    ];

    /** Immer eine Störung beim Anbieter: Sein Verzeichnis oder seine Schlüssel sind nicht abrufbar. */
    private const OUTAGES = ['discovery_failed', 'jwks_failed'];

    /** Anmeldung beim Anbieter gelungen, das Konto gilt aber nicht für diese Anwendung: alle mit derselben Meldung (OA8). */
    private const ACCOUNT_REFUSED = ['organization_mismatch', 'organization_returned', 'no_assignment', 'identity_blocked', 'token_refused'];

    /** @param  bool  $outage  Der Anbieter antwortet nicht oder meldet selbst eine Störung (AU3, #627); die Person kann nichts dafür */
    private function __construct(public readonly string $reason, ?Throwable $previous = null, public readonly bool $outage = false)
    {
        parent::__construct('Anmeldung beim Anbieter abgewiesen ('.$reason.').', 0, $previous);
    }

    /** Meldung an die Person: nennt den Grund nur, wo sie sich schon ausgewiesen hat und ihn kennen muss (VK3, VK9). */
    public function message(): string
    {
        if ($this->outage) {
            $contact = trim((string) config('eduksx.federation.support'));

            return $contact !== '' ? __('eduksx::auth.federation_outage_contact', ['contact' => $contact]) : __('eduksx::auth.federation_outage');
        }
        if ($this->refusesAccount()) {
            return __('eduksx::auth.federation_organization_refused');   // gleich in allen Fällen (OA8)
        }

        return __(match ($this->reason) {
            'link_ambiguous' => 'eduksx::auth.federation_link_ambiguous',
            'account_linked' => 'eduksx::auth.federation_account_linked',
            'relink_not_released' => 'eduksx::auth.federation_relink_not_released',
            'factor_missing' => 'eduksx::auth.federation_factor_missing',
            'operator_role_missing' => 'eduksx::auth.federation_operator_role_missing',
            'account_offer_expired', 'account_not_allowed', 'account_not_saved' => 'eduksx::auth.federation_account_failed',
            default => 'eduksx::auth.federation_failed',
        });
    }

    /** Hilft ein anderes Konto beim Anbieter (#508)? Nicht bei einem Ausfall oder einem Fehler der Einrichtung. */
    public function refusesAccount(): bool
    {
        return in_array($this->reason, self::ACCOUNT_REFUSED, true);
    }

    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'malformed', $previous, in_array($reason, self::OUTAGES, true));
    }

    /** Störung beim Anbieter, etwa keine Antwort oder ein Fehler 5xx; der Grund im Protokoll bleibt derselbe. */
    public static function outage(string $reason, ?Throwable $previous = null): self
    {
        return new self(in_array($reason, self::REASONS, true) ? $reason : 'malformed', $previous, true);
    }
}
