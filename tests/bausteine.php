<?php

/**
 * Bausteinmatrix (#99): jeder Bereich von Core mit Pflicht-Suiten und Grenzen. `BausteinMatrixTest` prüft, dass jeder
 * Ordner unter src/ hier steht und je Pflicht-Suite Tests in tests/<Suite>/<Bereich>/ hat; `bin/eduksx-coverage
 * --bereiche=tests/bausteine.php` prüft die Abdeckung je Bereich, `bin/eduksx-msi` den Anteil erkannter Mutationen.
 *
 * - suiten: unit, feature, vertrag, integration, extern (Ordner tests/Unit, tests/Feature, …)
 * - pfade: Quellen des Bereichs; ohne Angabe src/<Bereich>/
 * - abdeckung: Mindestabdeckung der Zeilen in % (null = nicht gemessen, z. B. Skripte in bin/)
 * - msi: Mindestanteil erkannter Mutationen in % (Nachtlauf, null = nur messen)
 *
 * Neuer Baustein: Ordner unter src/ anlegen, Zeile hier ergänzen, Tests in den Pflicht-Suiten schreiben.
 *
 * @return array<string, array{suiten: list<string>, pfade?: list<string>, abdeckung: int|null, msi: int|null}>
 */
return [
    // Sicherheit, Zugang und Versand: höchste Grenzen
    'Access' => ['suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 80],
    'Auth' => ['suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 80],
    'Events' => ['suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 80],
    'Mail' => ['suiten' => ['unit', 'feature', 'integration'], 'abdeckung' => 90, 'msi' => 80],
    'Security' => ['suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 80],
    'Service' => ['suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 80],

    // Daten und Betrieb
    'Archive' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Data' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Database' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Eloquent' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Logging' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],
    'Settings' => ['suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70],

    // Schnittstellen und Prüfungen
    'Http' => ['suiten' => ['feature', 'vertrag'], 'abdeckung' => 80, 'msi' => 60],
    'Platform' => ['suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 60],
    'Spec' => ['suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 60],
    'Testing' => ['suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 60],

    // Übriges
    'Codes' => ['suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null],
    'Console' => ['suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null],
    'Kern' => ['suiten' => ['unit'], 'pfade' => ['src/CoreServiceProvider.php', 'src/Module.php'], 'abdeckung' => 80, 'msi' => null],
    'Werkzeuge' => ['suiten' => ['unit'], 'pfade' => ['bin/'], 'abdeckung' => null, 'msi' => null],
];
