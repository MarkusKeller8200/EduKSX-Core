# Plan Core #379 – erlaubte Zugriffe mit fachlichen Plattformrechten zusammenfassen

Stand 22.12.2026, Basis main 427df4a. Freigabe des Issues: Kachel vom 22.12.2026 («Alle drei»).
Konzept: EduKSX-Architektur #321 (RO23; entschieden per Kachel am 22.12.2026: «Alle fachlichen Plattformrechte»); betroffen sind E33, E65, E68 und F81 d.

## Befund

| Punkt | Befund |
| --- | --- |
| Konzept | Jedes Plattformrecht ist mindestens `privileged` (E65); E33 verlangt für privilegierte Rechte ein Protokoll, F81 d einzeln je Zugriff. Der Code entspricht dem Konzept; weniger Einträge brauchen einen Entscheid |
| Wirkung | Jede Prüfung zählt, auch die Prüfung für die Anzeige eines Knopfs. Aus normaler Redaktionsarbeit entsteht je Person eine dichte zeitliche Spur über 12 Monate |

## Umsetzung (Variante A)

| Nr. | Inhalt | Status |
| --- | --- | --- |
| Z1 | Zusammengefasst wird nur, wenn alles zutrifft: erlaubt, Kontext Plattform, Art `person`, Recht im Manifest mit `category: functional` und `protection: privileged`, nicht `sensitive`, nicht `elevated`, ohne Freigabe (`approval`), Aktion beginnt nicht mit `export`. Fehlt eine Angabe oder ist sie unlesbar: einzeln | Im Test |
| Z2 | Gleich heisst: Akteur, Recht, Grund, Kontext, Zuweisungen und Konfigurationsversion. Neue Zuweisung oder neue Konfiguration ergibt einen neuen Eintrag | Im Test |
| Z3 | Der erste Zugriff steht sofort im Protokoll; Wiederholungen im Fenster werden gezählt und beim Abschluss ein Eintrag `access.decision.allowed` mit `repeated`, `window_from` und `last_at` (täglicher Befehl oder nächster gleicher Zugriff) | Im Test |
| Z4 | E68: Das Fenster öffnet erst, wenn der erste Eintrag gesichert ist; in einer offenen Transaktion nie (dort bleibt es bei Einzeleinträgen). Misslingt der Eintrag, wird verweigert und kein Fenster geöffnet. Ohne eingerichtetes Protokoll wird auch im Fenster verweigert | Im Test |
| Z5 | Einstellung `eduksx.security_log.allowed_window_minutes`, ab Werk 60, 0 = einzeln, höchstens 1440 | Im Test |
| Z6 | Eigene Zähler, getrennt von den Ablehnungen: Schlüssel als Hash, höchstens 5000 offen (darüber einzeln). Lässt sich eine Wiederholung nicht zählen, wird sie einzeln geschrieben | Im Test |
| Z7 | Kontolöschung: Zähler beider Arten verfallen, auch bei Kennungen aus Ident (Lücke bestand schon bei den Ablehnungen); eine kurze Löschmarke hält gleichzeitige Anfragen ab | Im Test |
| Z8 | Auskunft, Liste und Export der Plattform nennen Anzahl, Beginn und letzte Wiederholung | Im Test |

## Datenschutzprüfung (22.12.2026)

Urteil des `privacy-reviewer`: vertretbar, mit Auflagen.

| Auflage | Umgang | Status |
| --- | --- | --- |
| Entscheid zu E33 und F81 d einholen | Kachel vom 22.12.2026, RO23 | Erledigt 🟢 |
| Nur Rechte fachlicher Plattformrollen (E87) statt aller fachlichen Rechte | Nicht übernommen: Der Entscheid fiel in Kenntnis dieser Auflage auf alle fachlichen Plattformrechte, weil sonst die Prüfung «Offizielle Felder ändern» weiter jeden geöffneten Begriff festhielte | Erledigt 🟢 |
| Zähler bei Kennungen aus Ident verwerfen; Auskunft kennzeichnen; `last_at`; Ergebnis `ok`, Zähler erst nach gesichertem Eintrag weg; Cacheausfall; eigene Obergrenze | Z3 bis Z8 mit Tests | Im Test |
| Prüfungen nur für die Anzeige getrennt behandeln | Core #431 (`AccessGates::shows()`) | Im Test |
| Cache wie das Protokoll schützen (F81 d) | Betrieb, vor dem Produktivbetrieb | Offen |

## Unverändert

Ablehnungen, Rechteverwaltung (`access`), Technik, Kontrolle (`governance`), Datensicherung, Notfallzugriff, Protokoll der
Plattform, Exporte, `sensitive`, `elevated`, Servicekonten und alle Rechte einer Organisation. Frist 12 Monate (E40).

## Grenzen

- Geht der Cache verloren, fehlt die Anzahl der Wiederholungen, nie der erste Zugriff.
- Das Protokoll sagt danach nicht mehr, wann genau innerhalb des Fensters ein Recht wiederholt genutzt wurde. Welche
  Änderung entstand, belegt die Historie des Moduls.
