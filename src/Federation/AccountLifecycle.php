<?php

namespace EduKSX\Core\Federation;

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
 * @experimental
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
     * `ident.membership.removed` (F5, F9; Core #302): die Zugehörigkeit des Kontos zu dieser Organisation entfernen,
     * einschliesslich der Rollen im Modul, und die Sitzungen der Person in dieser Organisation sofort beenden (Q5).
     * Bleibt keine Zugehörigkeit übrig, enden alle Sitzungen und «Angemeldet bleiben», und das Konto bleibt gesperrt
     * bis zur Frist im Löschkonzept (K2, K6: 30 Tage). Eine spätere neue Zugehörigkeit (`ident.membership.added`)
     * entsperrt das Konto nicht von selbst.
     */
    public function removeMembership(string $accountId, string $organizationId): void;

    /**
     * `ident.organization.deleted` (F10): alle Zugehörigkeiten zu dieser Organisation entfernen, Sitzungen und
     * «Angemeldet bleiben» der betroffenen Personen in dieser Organisation sofort beenden (Q5) und die Daten der
     * Organisation nach dem Löschkonzept des Moduls löschen. Verliert eine Person damit ihre letzte Zugehörigkeit,
     * enden alle ihre Sitzungen, und ihr Konto bleibt gesperrt bis zur Frist im Löschkonzept (K2, K6).
     */
    public function removeOrganization(string $organizationId): void;
}
