<?php

namespace EduKSX\Core\Access;

/**
 * Personen des Moduls für die Seite «Rollen vergeben» ({@see ModuleRoles}, #509; Architektur KONZEPT-ROLLEN §8m VM4, VM8): Rollen
 * erhalten nur Personen, die an dieser Schule ein Konto im Modul haben. Welche Rollen sie haben, weiss nur Ident.
 *
 * `$organizationId` ist die Kennung der Schule in Ident ({@see IdentClaims::sessionOrganization()}); führt das Modul eigene
 * Kennungen, ordnet es sie hier zu. Lernende und Erziehungsberechtigte gehören nicht in die Liste.
 *
 * @experimental
 */
interface ListsModulePeople
{
    /**
     * Eine Seite der Personen, nach Namen geordnet.
     *
     * @param  string|null  $search  Suchtext der angemeldeten Person; nicht protokollieren
     * @param  int  $page  ab 1
     * @return array{people: list<array{account: string, name: string}>, more: bool} höchstens {@see ModuleRoles::MAX_PEOPLE} Personen; `account` ist die ID des Kontos
     */
    public function people(string $organizationId, ?string $search, int $page): array;

    /** Hat dieses Konto an dieser Schule ein Konto im Modul, wie in {@see people()}? */
    public function includes(string $organizationId, string $account): bool;
}
