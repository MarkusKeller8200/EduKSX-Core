# Übersicht der Arbeitspläne im Core (Stand 18.12.2026)

Die Dateien in diesem Ordner sind Arbeitspläne der Threads. Verbindlich sind die Konzepte (`docs/KONZEPT-ROLLEN.md`,
Architektur-Repository) und die Folgenabschätzung. Jede Plandatei enthält den Originalplan und danach die Prüfung gegen
den Stand der Repos. Status je Punkt: Offen, In Arbeit, Im Test, 🟢 Erledigt.

## Abgelegte Pläne

| Plan | Erledigt | Im Test | In Arbeit | Offen | Offene Reste |
| --- | --- | --- | --- | --- | --- |
| [PLAN-94 Datensicherung](PLAN-94-datensicherung-2026-12.md) | 47 | 0 | 5 | 1 | Registry #389 und Glossary #741 (Entwürfe), Q9 Vorabkontrolle |
| [PLAN-184 Konten aus Ident](PLAN-184-konten-aus-ident-2026-12.md) | 30 | 0 | 0 | 1 | U10 Nachführung Architektur `PLAN-S3-S6-S7` |
| [PLAN-188 Sicherheitsprotokoll](PLAN-188-sicherheitsprotokoll-2026-12.md) | 17 | 0 | 0 | 0 | Festlegungen F77 b, F80, F81 c/d, F82, F83 im Konzept |
| [PLAN-189 Moduswechsel](PLAN-189-moduswechsel-2026-12.md) | alle | 0 | 0 | 0 | Umgang mit deaktivierten Konten |
| [PLAN-214 Mail-Protokoll](PLAN-214-mail-protokoll-2026-12.md) | 10 | 0 | 1 | 0 | M7 Doku, Freigabe der Ausnahme |
| [PLAN-232 Modulliste](PLAN-232-modulliste-2026-12.md) | 19 | 0 | 0 | 1 | H1 `referrerpolicy` in EduKSX-UI |
| [PLAN-310 Bestandsabgleich](PLAN-310-bestandsabgleich-2026-12.md) | 16 | 0 | 0 | 0 | D7 Stabilität der Subjekte |
| [PLAN-316 Notfallzugriff](PLAN-316-notfallzugriff-2026-12.md) | 22 | 0 | 1 | 1 | Q11 Ersatz bei unbesetztem Präsidium |
| [PLAN-317 Bekanntgaben](PLAN-317-bekanntgaben-2026-12.md) | 9 | 0 | 0 | 0 | Auskunft nach Referenz (#299) |
| [PLAN-318 Eingeschränkte Bearbeitung](PLAN-318-eingeschraenkte-bearbeitung-2026-12.md) | 9 | 0 | 0 | 0 | E84 h, Folge-Issue #330 |
| [PLAN-340 Sperrfrist Schulpräsidium](PLAN-340-sperrfrist-entzugswege-2026-12.md) | 0 | 9 | 0 | 0 | Beta-Test #340 |
| [PLAN-402 Faktor von Ident über `amr`](PLAN-402-faktor-ueber-amr-2026-12.md) | 3 | 8 | 0 | 8 | Erprobung auf test, PP-O6 in EduKSX-Architektur |
| [PLAN-379 Protokollmenge](PLAN-379-protokollmenge-2026-12.md) | 2 | 9 | 0 | 2 | #431, Schutz des Cache |
| [PLAN-396 Passkey-Pflicht](PLAN-396-passkey-pflicht-2026-12.md) | 1 | 16 | 0 | 9 | Erprobung mit dem Anmeldedienst, Verknüpfen mit Passkey und Lernende (#424) |

## Laufende Pläne (noch nicht abgelegt)

Diese Pläne gehören zu Arbeit, die noch läuft. Sie werden nach Core 0.9.0 geprüft und abgelegt.

| Plan | Erledigt | Im Test | In Arbeit | Offen | Stand |
| --- | --- | --- | --- | --- | --- |
| Core #221 Ident-Token | 0 | 8 | 0 | 0 | PR 356 (Entwurf, Konflikt mit main) |
| Core #86/#95 Anmeldung Stufe 2 | 23 | 8 | 1 | 8 | PR 358 offen, Notfallkonten #352 gebaut (AM33, Vorbau 0.13.0) |
| Core #333 Plattformrecht Protokoll | 2 | 10 | 3 | 3 | PR 350 (Konflikt mit main) |
| Core #343 Plattformprotokoll | 0 | 18 | 2 | 0 | PR 350 |

## Fortführung

Diese Übersicht wird bei jeder Prüfung nachgeführt: Beim Abschluss eines laufenden Plans kommt die Plandatei mit der
Prüfung dazu, und die Zeile wandert in die obere Tabelle.
