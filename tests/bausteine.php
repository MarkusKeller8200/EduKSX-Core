<?php

/**
 * Bausteinmatrix (#99): jeder Bereich von Core mit Pflicht-Suiten und Grenzen. `BausteinMatrixTest` prüft, dass jeder
 * Ordner unter src/ hier steht und je Pflicht-Suite Tests in tests/<Suite>/<Bereich>/ hat; `bin/eduksx-coverage
 * --bereiche=tests/bausteine.php` prüft die Abdeckung je Bereich, `bin/eduksx-msi` den Anteil erkannter Mutationen.
 *
 * - suiten: unit, feature, vertrag, integration, extern (Ordner tests/Unit, tests/Feature, …)
 * - pfade: Quellen des Bereichs; ohne Angabe src/<Bereich>/
 * - abdeckung: Mindestabdeckung der Zeilen in % (null = nicht gemessen, z. B. Skripte in bin/)
 * - schicht: basis, dienste, fach oder einstieg (#127); ein Bereich verweist nur auf gleiche oder tiefere Schichten und
 *   nie im Kreis (`php bin/bereiche.php check`, SchichtenTest); null = nicht in src/. kurz: Text fürs Schichtenbild
 * - msi: Mindestanteil erkannter Mutationen in % (Nachtlauf, null = nur messen). Startwerte = Messung im ersten
 *   Nachtlauf (07.12.2026, abgerundet), damit nichts schlechter wird; «Ziel» ist der Wert aus #99 – beim Ergänzen von
 *   Tests die Grenze schrittweise anheben.
 *
 * Neuer Baustein: Ordner unter src/ anlegen, Zeile hier ergänzen, Tests in den Pflicht-Suiten schreiben.
 *
 * @return array<string, array{schicht: string|null, kurz?: string, suiten: list<string>, pfade?: list<string>, abdeckung: int|null, msi: int|null}>
 */
return [
    // Sicherheit, Zugang und Versand: höchste Grenzen
    'Access' => ['schicht' => 'fach', 'kurz' => 'Rechte, Rollen, Vier-Augen, Notfall', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 72], // Ziel 80 %
    'Accounts' => ['schicht' => 'fach', 'kurz' => 'Einladung, Registrierung, Freigabe', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null], // #354
    'Auth' => ['schicht' => 'dienste', 'kurz' => 'Anmeldung, Step-up, Passkeys, Domains', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 73], // Ziel 80 %
    'Federation' => ['schicht' => 'dienste', 'kurz' => 'Anmeldung über OIDC (im Aufbau)', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => null], // msi nach dem ersten Nachtlauf festlegen
    'Events' => ['schicht' => 'fach', 'kurz' => 'Plattform-Ereignisse (S4)', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 63], // Ziel 80 %
    'Mail' => ['schicht' => 'fach', 'kurz' => 'E-Mail-Versand, Mail-Protokoll', 'suiten' => ['unit', 'feature', 'integration'], 'abdeckung' => 90, 'msi' => 66], // Ziel 80 %
    'Security' => ['schicht' => 'dienste', 'kurz' => 'Sicherheitsprotokoll', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 52], // Ziel 80 %
    'Spam' => ['schicht' => 'dienste', 'kurz' => 'Spam-Schutz für öffentliche Formulare', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null], // #97
    'Erasure' => ['schicht' => 'dienste', 'kurz' => 'Register ausserhalb der Datenbank: Löschregister (B3), Bau des Ruheregisters', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null], // #276
    'Service' => ['schicht' => 'fach', 'kurz' => 'Servicekonten, Tokens', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 68], // Ziel 80 %

    // Daten und Betrieb
    'Backup' => ['schicht' => 'fach', 'kurz' => 'Datensicherung: Liste, Schalter, verschlüsselter Dump', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => null], // #277, #278
    'Archive' => ['schicht' => 'fach', 'kurz' => 'Archivangebot', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 67], // Ziel 70 %
    'Data' => ['schicht' => 'basis', 'kurz' => 'Datenklassen, Historie, Maskierung, AHV-Nummer', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Database' => ['schicht' => 'basis', 'kurz' => 'StrictSchema, Tabellenarten, Trennung in PostgreSQL', 'suiten' => ['feature', 'integration'], 'abdeckung' => 85, 'msi' => 70],
    'Eloquent' => ['schicht' => 'basis', 'kurz' => 'Optimistisches Sperren', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Logging' => ['schicht' => 'dienste', 'kurz' => 'Protokollierung, Debug', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 59], // Ziel 70 %
    'Spreadsheet' => ['schicht' => 'basis', 'kurz' => 'Excel und CSV lesen und schreiben', 'suiten' => ['unit', 'feature'], 'abdeckung' => 85, 'msi' => null], // #96
    'System' => ['schicht' => 'fach', 'kurz' => 'Systemseite: Prüfungen, Umgebung, Versionen', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => null], // #93
    'Settings' => ['schicht' => 'dienste', 'kurz' => 'Einstellungen, Schalter', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 66], // Ziel 70 %

    // Schnittstellen und Prüfungen
    'Http' => ['schicht' => 'einstieg', 'kurz' => 'Problem, Pagination, ETag, Middleware, Controller', 'suiten' => ['feature', 'vertrag'], 'abdeckung' => 80, 'msi' => 60],
    'Platform' => ['schicht' => 'fach', 'kurz' => 'Steckbrief, /health, /metrics, Protokollpaket', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 48], // Ziel 60 %
    'Spec' => ['schicht' => 'basis', 'kurz' => 'Plattform-Schemas', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 40], // Ziel 60 %
    'Testing' => ['schicht' => 'einstieg', 'kurz' => 'Konformitätstest, Test-Traits', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 53], // Ziel 60 %

    // Übriges
    'Codes' => ['schicht' => 'basis', 'kurz' => 'Codelisten', 'suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null],
    'Problem' => ['schicht' => 'basis', 'kurz' => 'ProblemException (A6)', 'suiten' => ['unit'], 'abdeckung' => 90, 'msi' => null], // #124: Fehler nach API A6, ohne Abhängigkeiten
    'Console' => ['schicht' => 'einstieg', 'kurz' => 'Artisan-Befehle', 'suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null],
    'Kern' => ['schicht' => 'basis', 'kurz' => 'Module, OrganizationContext, RequestId', 'suiten' => ['unit'], 'pfade' => ['src/CoreServiceProvider.php', 'src/Module.php', 'src/OrganizationContext.php', 'src/RequestId.php'], 'abdeckung' => 80, 'msi' => null],
    'Werkzeuge' => ['schicht' => null, 'suiten' => ['unit'], 'pfade' => ['bin/'], 'abdeckung' => null, 'msi' => null],
];
