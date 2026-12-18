<?php

namespace EduKSX\Core\Federation;

/**
 * Zweiter Faktor des Anbieters aus `acr`/`amr` (KONZEPT-ANMELDUNG §4, docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regel 4; #353).
 * Ergebnis ist nur ein Ja oder Nein; die Rohwerte von `acr` und `amr` verlassen diese Klasse nie (Auflage R6).
 *
 * - Ab Werk aus: ohne `second_factor` beim Anbieter zählt nichts, es gilt der eigene Faktor des Moduls.
 * - Entra ID (v2.0): `amr` enthält `mfa`. Microsoft setzt `mfa` nur nach abgeschlossener MFA; in v2.0-Tokens steht
 *   `amr` nur, wenn es in der App-Registrierung als optionaler Claim eingetragen ist (Microsoft Learn, «Optional claims
 *   reference», Abschnitt «AMR values»). `acr` wertet der Core bei Entra nicht aus (gibt es nur in v1.0-Tokens).
 * - Google: liefert weder `amr` noch `acr` (OpenID-Connect-Referenz von Google): nie ein Faktor des Anbieters.
 * - Allgemeines OIDC: `amr` enthält `mfa` (RFC 8176 §2). `acr`-Werte sind je Anbieter frei festgelegt und zählen nicht.
 * - Ident (Vertrag S1: `acr` = `mfa`) bekommt mit #221 eine eigene Art und eigene Regel.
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
            ProviderKind::Entra, ProviderKind::Generic => in_array(self::MFA, $amr, true),
            // Ident (Vertrag S1, spec/v2/oidc-claims): `acr` = `mfa` belegt den zweiten Faktor (#221)
            ProviderKind::Ident => ($claims['acr'] ?? null) === self::MFA,
            default => false,
        };
    }
}
