<?php

namespace EduKSX\Core\Federation;

/**
 * Belege des Anbieters aus `amr` (KONZEPT-ANMELDUNG §4, Tabelle «Belege je Anbieterart»; docs/PLAN-OIDC-CLIENT-2026-12.md
 * §3 Regel 4; #353, #402). Ergebnis ist nur ein Ja oder Nein; die Rohwerte von `amr` verlassen diese Klasse nie
 * (Auflage R6). `acr` wertet der Core bei keinem Anbieter aus.
 *
 * - Ab Werk aus: ohne `second_factor` beim Anbieter zählt nichts, es gilt der eigene Faktor des Moduls.
 * - Entra ID (v2.0): `amr` enthält `mfa`. Microsoft setzt `mfa` nur nach abgeschlossener MFA; in v2.0-Tokens steht
 *   `amr` nur, wenn es in der App-Registrierung als optionaler Claim eingetragen ist (Microsoft Learn, «Optional claims
 *   reference», Abschnitt «AMR values»). `acr` wertet der Core bei Entra nicht aus (gibt es nur in v1.0-Tokens).
 * - Google: liefert weder `amr` noch `acr` (OpenID-Connect-Referenz von Google): nie ein Faktor des Anbieters.
 * - Allgemeines OIDC: `amr` enthält `mfa` (RFC 8176 §2). `acr`-Werte sind je Anbieter frei festgelegt und zählen nicht.
 * - Ident (Zitadel): `amr` enthält `mfa`; `acr` liefert Zitadel nicht (#402). `amr` steht dort nur im ID-Token.
 * - Fehlt der Beleg, ist das kein Fehler: die Anmeldung gelingt, das Modul verlangt seinen eigenen Faktor.
 *
 * @experimental
 */
final class ProviderFactor
{
    /** Wert in `amr` für eine Anmeldung mit mehreren Faktoren (RFC 8176 §2; Entra). */
    public const MFA = 'mfa';

    /** @param  array<string, mixed>  $claims  geprüfte Claims des ID-Tokens */
    public static function proven(Provider $provider, array $claims): bool
    {
        if (! $provider->secondFactor) {
            return false;
        }
        $amr = is_array($claims['amr'] ?? null) ? $claims['amr'] : [];

        return match ($provider->kind) {
            ProviderKind::Ident, ProviderKind::Entra, ProviderKind::Generic => in_array(self::MFA, $amr, true),
            default => false,
        };
    }

    /**
     * Belegt der Anbieter eine Anmeldung mit Passkey (phishingresistent; KONZEPT-ANMELDUNG §3d PP8)? Nur der Beleg: Wer
     * unter der Passkey-Pflicht steht und was ohne Beleg geschieht, regelt #396; bis dahin ruft der Core das nicht auf.
     *
     * - Ident (Zitadel): `amr` enthält `user` und `mfa`, weder `pwd` noch `otp`. Eindeutig nur, wenn U2F als zweiter Faktor
     *   im Anmeldedienst abgeschaltet ist; sonst sieht «externer Anbieter und U2F» gleich aus.
     * - Entra ID: `amr` enthält `fido`; `hwk` (Windows Hello for Business) zählt vorerst nicht.
     * - Google, allgemeines OIDC: kein Beleg.
     *
     * @param  array<string, mixed>  $claims  geprüfte Claims des ID-Tokens
     */
    public static function passkey(Provider $provider, array $claims): bool
    {
        if (! $provider->secondFactor) {
            return false;
        }
        $amr = is_array($claims['amr'] ?? null) ? $claims['amr'] : [];

        return match ($provider->kind) {
            ProviderKind::Ident => in_array('user', $amr, true) && in_array(self::MFA, $amr, true)
                && ! in_array('pwd', $amr, true) && ! in_array('otp', $amr, true),
            ProviderKind::Entra => in_array('fido', $amr, true),
            default => false,
        };
    }
}
