# Plan Core #340 – Sperrfrist des Schulpräsidiums erkennt weitere Entzugswege

Stand 18.12.2026, Basis main 0094d39. Betrifft `ProcessingRestrictions::confirmLiftAsApprovingAuthority()` (E84 h, F87).

## Befund im Code

| Weg | Wirkung heute | Befund |
| --- | --- | --- |
| Zuweisung beendet/gesperrt | erkannt (`ended_at`, `state=suspended` + `updated_at`) | ok, `updated_at` nur zu streng, nie zu lasch |
| Neue Zuordnung | erkannt (`RoleMappings::formerManifests`) | ok |
| a Manifest-Freigabe | nicht erkannt | Eine Freigabe nimmt gegenüber der vorherigen bei gleichem Modulmanifest nie ein Recht weg (Schnappschuss des jetzigen Manifests). Entzug entsteht durch ein **Modul-Update** (R29: entfernte oder geänderte Rechte sind sofort weg, geänderter Fingerabdruck wartet auf Freigabe). Der abgelöste Stand hält fest, was vorher galt. |
| b Eigene Rollen | teilweise | Das Recht ist nie vererbbar (E84 b) → Elternrolle und Kappung (`pending_parents`) ändern es nicht. Archivieren verlangt: keine offene Zuweisung, kein Eintrag in der Zuordnung → läuft über Zuordnung/Zuweisung, schon erkannt. Migration beendet die alte Zuweisung → `ended_at`, erkannt. Ablösen (`retire`) lässt Zuweisungen wirken. Lücke: keine; Test zur Absicherung. |
| c Schalter `eduksx.access_mappings.enabled` | nicht erkannt | Aus: Zuordnung und eigene Rollen fallen weg, es gilt die Vorlage ohne Freigabefilter. Ein: Freigabefilter greift. Beides kann Rechte entziehen; der Schalter ist Konfiguration ohne Zeitstempel. |
| Rollen- und Kontosperre (`AccessLocks`) | Personen zählen weiter als Inhaber:innen (`othersHold`) → Weg bleibt gesperrt, solange gesperrt | zu streng, nicht zu lasch; keine Änderung |

## Umsetzung

| Nr | Inhalt | Status |
| --- | --- | --- |
| P1 (a) | Abgelöste Freigaben im Zeitraum: Funktionsrollen, die nach dem Schnappschuss (Vorlage des Stands + jeweils geltende Zuordnung) das Recht gaben und heute nicht mehr, zählen als «entzogen». Schnappschuss als Obermenge (im Zweifel gesperrt). | Offen |
| P2 (a) | Modul-Update gegenüber dem **aktiven** Stand: Gab der aktive Stand einer Rolle das Recht und das jetzige Manifest nicht mehr (entfernt oder Fingerabdruck geändert), zählt das als Entzug, aber nur, wenn der aktive Stand im Zeitraum wirksam wurde; ältere Stände: Zeitpunkt unbekannt → über P4 (Beobachtung) abgedeckt. | Offen |
| P3 (b) | Kein neuer Code; Test: Migration, Archivieren nach Zuordnungswechsel, Ablösen. F87 hält fest, warum Elternrolle nicht zählt (nicht vererbbar). | Offen |
| P4 (c, a) | Beobachtung je Organisation in `access_states`: neue Spalten `mappings_enabled` (bool, null = nie beobachtet), `mappings_switched_at`, `manifest_fingerprint`, `manifest_changed_at`. Gesetzt im täglichen Lauf (`eduksx:zuweisungen-pruefen`) und bei jeder Bestätigung durch das Schulpräsidium. Wechsel → Zeitpunkt = erste Beobachtung (frühestens). Erste Beobachtung überhaupt: bei Schalter aus und vorhandener Zuordnung/Freigabe gilt als «gerade gewechselt», sonst kein Wechsel. | Offen |
| P5 (c) | Hat der Schalter im Zeitraum gewechselt: die Rollen der anderen Betriebsart (aus: veröffentlichte Zuordnung + aktiver Stand aus den Tabellen; ein: Vorlage ohne Filter) zählen als frühere Rollen. Hat sich der Fingerabdruck des Manifests im Zeitraum geändert: Rollen nach dem aktiven Stand zählen (P2). | Offen |
| P6 (d) | Neue Spalte `superseded_at` in `access_mappings` und `access_manifest_releases`, gesetzt beim Ablösen; Migration füllt aus `updated_at` nach. Fehlt die Spalte (Migration nicht übernommen), weiter `updated_at` (strenger). | Offen |
| P7 (e) | `int`-Weg `@deprecated` (0.10.0), entfällt mit 0.11.0 (CHANGELOG: «Veraltetes bleibt ein Release lang»). Bei Aufruf `E_USER_DEPRECATED` über `trigger_deprecation` und Warnung im Log ohne Personendaten. Kein Modul ruft ihn heute (Registry, Glossary, Connectors, Ident geprüft). | Offen |
| P8 | Ablehnung bleibt gleich (Meldung ohne Angabe, welcher Weg); Protokoll `lift_confirmed denied` mit neuem Merkmal `reason` aus fester Liste (`withdrawn`), keine Konten, keine Rollen. | Offen |
| P9 | Doku: F87 b–e, neue E/F-Nummer (beim Koordinator erfragt), CHANGELOG «Übernahme nötig» (Migrationen access-assignments, access-state), UEBERGABE, PROJEKTSTAND. | Offen |

## Datenschutz

Keine neuen Personendaten: Die neuen Spalten halten Schalterstand, Fingerabdruck des Modulmanifests und Zeitpunkte je
Organisation bzw. Version. Die Prüfung liest Zuweisungen nur als Anzahl/Existenz. Wirkung: Der Weg über das
Schulpräsidium wird öfter gesperrt (im Zweifel gesperrt); die Einschränkung bleibt dann bestehen (Schutz der betroffenen Person).

## Prüfung plan-340 (Core #340 – Sperrfrist des Schulpräsidiums), Stand 18.12.2026

Geprüft gegen main nach PR 375 (Squash af21ee4). #340 steht auf `_3 Beta-Test`.

| Punkt | Umsetzung | Status |
| --- | --- | --- |
| P1 (a) | `RestrictionWithdrawals::formerRoles()` mit `ManifestReleases::formerSnapshots()` × Zuordnungen der Frist (Auflage A1: jeder abgelöste Stand) | Im Test |
| P2 (a) | Modul-Update über den Fingerabdruck der Rechte `restrict_processing` in `processing_restriction_watch` (statt Vergleich mit dem aktiven Stand) | Im Test |
| P3 (b) | Kein Code; Begründung in F100 b. Zusätzlich Ablauf über `valid_until` (Auflage A2) | Im Test |
| P4 (c, a) | Beobachtung in eigener Hilfstabelle `processing_restriction_watch` (eine Zeile je Modul) statt Spalten in `access_states`; erste Beobachtung mit Hinweisen (A3), ohne Beobachtung gesperrt (A4) | Im Test |
| P5 (c) | Wechsel von Schalter oder Fingerabdruck sperrt 30 Tage ohne Rollenrechnung (strenger als geplant) | Im Test |
| P6 (d) | `superseded_at` in `access_mappings` und `access_manifest_releases`; Abfragen mit `coalesce(superseded_at, updated_at)` | Im Test |
| P7 (e) | Unix-Zeit abgekündigt, entfällt mit 0.11.0 | Im Test |
| P8 | Neutrale Meldung mit Ausweg (A5); Protokollmerkmal `block` (nicht `reason`, Datenschutz C1) | Im Test |
| P9 | Rollenkonzept 1.37 (F100), Folgenabschätzung Risiken 30/31 (A6), CHANGELOG, PROJEKTSTAND, UEBERGABE | Im Test |

Datenschutz: Plan «unbedenklich mit Auflagen» (A1–A6), Code «unbedenklich» (C1, C2 eingearbeitet). Review R1–R12 eingearbeitet.
