<?php

namespace EduKSX\Core\Federation;

/**
 * Zuweisung der Person zum Modul, wie sie das geprüfte ID-Token von Ident nennt (KONZEPT-ANMELDUNG §4, #414). Es gibt sie
 * nur, wenn mindestens eine Rolle gilt oder alle im Modul ausgesetzt sind (dann ohne Rollen und mit `opensAccount` = false, VM11,
 * #509); ohne Zuweisung erhält das Modul null. Nur im Speicher, nie in Sitzung oder
 * Protokoll. Die Angabe dient dem Anlegen des Kontos; Rechte prüft weiterhin die Zugriffsprüfung.
 *
 * @experimental
 */
final readonly class ModuleAssignment
{
    /**
     * @param  string|null  $organizationId  Zielorganisation; null, wenn nur Plattformrollen zugewiesen sind
     * @param  list<string>  $roles  Modulrollen in der Zielorganisation
     * @param  list<string>  $platformRoles  Plattformrollen für dieses Modul
     * @param  bool  $opensAccount  false, wenn die Modulrollen für sich kein Konto begründen (GR1, #493: nur Rollen ohne Rechte für die
     *                              Governance); ein bestehendes Konto meldet sich damit an, ein neues entsteht nicht
     */
    public function __construct(
        public ?string $organizationId,
        public array $roles,
        public array $platformRoles = [],
        public bool $opensAccount = true,
    ) {}
}
