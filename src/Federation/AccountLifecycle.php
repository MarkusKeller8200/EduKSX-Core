<?php

namespace EduKSX\Core\Federation;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Ergänzung zum `AccountResolver` für Konten aus Ident (S3, Core #184; EduKSX-Architektur `docs/PLAN-S3-S6-S7-2026-12.md`
 * §1). Core führt keine Konten (Entscheid D): Er ordnet ein S4-Ereignis von Ident über `identity_links` einem Konto des
 * Moduls zu und ruft dann diese Methoden auf. Nur ein Resolver, der auch diese Schnittstelle umsetzt, erhält die
 * Ereignisse; eingeschaltet wird das mit `eduksx.federation.ident_provider`.
 *
 * Verbindlich für alle Methoden (Datenschutzprüfung #184, Q3):
 *
 * - **idempotent:** Ein zweiter Aufruf, auch nach einem Teilerfolg, ist gefahrlos. Wirft eine Methode, antwortet Core
 *   mit 500 und Ident stellt das Ereignis erneut zu.
 * - keine Personendaten in Ausnahmetexten; Core protokolliert nur Ereignisart und Fehlerklasse.
 * - Konto-IDs sind UUIDs, damit das Sicherheitsprotokoll das Konto nachweist (wie `ModeAccounts`).
 *
 * - kurz halten: Die Methoden laufen in der Empfangstransaktion, die das Sicherheitsprotokoll bis zum Ende sperrt.
 *   Schwere Arbeit (Dateien, Sicherungen) in eine Warteschlange legen; sie wird bei einem Fehler nicht zurückgerollt.
 *
 * Wie lange ein gesperrtes Konto bestehen bleibt, legt das Löschkonzept des Moduls fest (`docs/DATENSCHUTZ.md`,
 * Entscheid K6 vom 18.12.2026).
 *
 * @experimental Der Entzug der Zugehörigkeit folgt mit #184, sobald Ident `subject` mitsendet (EduKSX-Ident #87).
 */
interface AccountLifecycle
{
    /**
     * `ident.user.disabled` (F4): Konto sperren und alle Sitzungen sowie «Angemeldet bleiben» sofort beenden. Ein
     * späteres `ident.user.updated` entsperrt nicht (Rückkehr nach einer Sperre ist noch nicht geplant, D7). Das gesperrte
     * Konto bleibt bis zur Frist im Löschkonzept des Moduls (K6) und wird dann gelöscht.
     */
    public function lock(string $accountId): void;

    /**
     * `ident.user.deleted` (F6): Konto nach dem Löschkonzept des Moduls löschen, einschliesslich Sicherungen, Exporten
     * und Zwischenspeichern (D3), und seine Sitzungen beenden. Core entfernt danach die Verknüpfungen
     * (`IdentityLinks::forgetAccount`, Auflage P5) und hält die Ausführung im Sicherheitsprotokoll fest.
     */
    public function delete(string $accountId): void;

    /**
     * `ident.organization.deleted` (F10): alle Zugehörigkeiten zu dieser Organisation entfernen, Sitzungen und
     * «Angemeldet bleiben» der betroffenen Personen in dieser Organisation sofort beenden (Q5) und die Daten der
     * Organisation nach dem Löschkonzept des Moduls löschen. Verliert eine Person damit ihre letzte Zugehörigkeit,
     * enden alle ihre Sitzungen, und ihr Konto bleibt gesperrt bis zur Frist im Löschkonzept (K2, K6).
     */
    public function removeOrganization(string $organizationId): void;

    /**
     * Bei jeder Anmeldung über den Ident-Anbieter (F2, K4): nur die Felder aus `eduksx.federation.profile_claims`,
     * fehlende als null (Berichtigung oder Entfernung übernehmen). Nur übernehmen, was das Modul fachlich braucht; nie
     * protokollieren. Ohne Freigabeliste wird die Methode nicht aufgerufen.
     *
     * @param  array<string, ?string>  $profile
     */
    public function syncProfile(Authenticatable $account, #[\SensitiveParameter] array $profile): void;
}
