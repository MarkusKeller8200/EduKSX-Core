<?php

namespace EduKSX\Core\Federation;

/**
 * Art eines OIDC-Anbieters (docs/PLAN-OIDC-CLIENT-2026-12.md §2, Entscheid C). Die Art `ident` kam mit #221.
 *
 * @experimental
 */
enum ProviderKind: string
{
    /** Microsoft Entra ID: Aussteller mit fester Mandanten-ID, «common» nicht erlaubt (Plan §3 Zeile 7). */
    case Entra = 'entra';
    /**
     * Google (Workspace): fester Aussteller `https://accounts.google.com`, Anmeldung nur mit `hd` aus den freigegebenen
     * Domänen (#353). Google belegt keinen zweiten Faktor (kein `amr`), es gilt immer der eigene des Moduls.
     */
    case Google = 'google';
    /** Allgemeines OIDC. */
    case Generic = 'generic';
    /**
     * EduKSX-Ident: liefert zusätzlich die Claims `eduksx_roles`/`eduksx_platform` (spec/v2/oidc-claims), die der Core je
     * Anfrage an die Zugriffsprüfung gibt und nach höchstens 5 Minuten erneuert (`Access\IdentClaims`, #221). Höchstens
     * ein Anbieter dieser Art.
     */
    case Ident = 'ident';
}
