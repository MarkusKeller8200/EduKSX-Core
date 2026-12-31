# Plan Core #396 und #413 – Passkey-Pflicht durchsetzen

Stand 22.12.2026, Basis main 8fefb1a (0.11.0), Ziel 0.12.0. #396 ist freigegeben (Kachel 22.12.2026). #413 trägt
noch `triage`; umgesetzt im Rahmen des Auftrags «Core vollständig umsetzen» vom 22.12.2026, weil Ident den Stand für das
Merkmal braucht (PD6). Massgebend: KONZEPT-ANMELDUNG §3d (EduKSX-Architektur).

## Umsetzung (Teil Ident)

| Nr. | Inhalt | Status |
| --- | --- | --- |
| T1 | `PasskeyEnforcement`: Stand `off` → `ready` → `on`, `ready` höchstens 7 Tage (PD3), ab Werk `off` (PM7) | Im Test |
| T2 | Auswertung bei Anmeldung und Bestätigung vor jeder Sitzung und jeder offenen Verknüpfung; nie beim stillen Erneuern (PM5, PM8) | Im Test |
| T3 | Fehlendes oder ungültiges Merkmal: eigene Störungsmeldung, Zähler ohne Konto, Ereignis ab Schwelle (PM3) | Im Test |
| T4 | Einschalten nur mit anerkanntem Faktor, eigenem Beleg über Ident samt Merkmal und zwei Notfallkonten; Ausschalten nur mit frischem Passkey (PM6, PM7) | Im Test |
| T5 | Bestätigung heikler Aktionen in Sitzungen aus Ident nur über Ident (§4 «Frischer Faktor») | Im Test |
| T6 | Steckbrief: `auth.passkey_enforcement`, `noindex`, Abruf begrenzt, 503 bei Lesefehler (PD1, PD2, PD7, PD10, PD12) | Im Test |
| T7 | Befehl `eduksx:passkey-durchsetzung` (Stand, Notfall aus, Zeitplan) | Im Test |
| T8 | SP17: Quellrolle bei Servicekonten, Schemas nachgeführt | Im Test |

## Festlegungen in der Umsetzung (umkehrbar)

| Nr. | Festlegung | Grund | Status |
| --- | --- | --- | --- |
| E1 | Der Stand liegt in einer eigenen Tabelle, nicht als Einstellung `auth.passkey_required` | So lässt er sich nie ohne die Bedingungen setzen; gleiches Muster wie der Anmeldemodus | Im Test |
| E2 | Der Wechsel auf `local` beendet die Durchsetzung und verlangt bei `on` einen Passkey | sonst gälte sie nach der Rückkehr ohne Prüfung wieder | Im Test |
| E3 | Mindestens zwei bereite Notfallkonten, über die neue Schnittstelle `PasskeyEnforcementAccounts` | PM7 «beide Notfallkonten»; die bisherige Abfrage genügt schon mit einem | Im Test |
| E4 | Der Core löst Ereignisse aus, die Module senden die Meldung an die Funktionsadresse | Der Core kennt die Adresse nicht | Im Test |
| E5 | Nach einer Abweisung verlangt der nächste Versuch eine neue Anmeldung (`Federation::start(…, freshLogin: true)`, #419) | sonst scheitert die bestehende Sitzung beim Anmeldedienst immer wieder | Im Test |
| E6 | Wechsel, Protokoll und Sperre in einer Transaktion; der Notausgang (Befehl, Wechsel auf `local`) wirkt auch ohne Protokoll und schreibt dann ins Betriebslog | Ausschalten im Notfall geht allem anderen vor | Im Test |
| E7 | Mit `eduksx.step_up.own_factor` (#427) folgt der eigene Faktor auf die Bestätigung bei Ident, nie an ihrer Stelle | sonst leiteten sich die beiden Bestätigungsseiten gegenseitig weiter | Im Test |

## Abgrenzung (Folge-Issue #424)

| Punkt | Warum nicht jetzt | Status |
| --- | --- | --- |
| Lokale Konten: PP2, PP3, PP6, PP7, PP10, PP11 | Einschalten braucht zwei Notfallkonten (#352), Zurücksetzen die Benutzerverwaltung (#95); beide liegen in 0.13.0. Ohne sie könnten sich Personen aussperren. Umgesetzt mit #424 Teil 1 (Rollenkonzept 1.69) | Im Test |
| PP8, letzter Satz: Verknüpfung bestehender Konten mit Passkey bestätigen | gehört zu den lokalen Konten; vor dem Einschalten in einem Modul mit nicht verknüpften Konten lösen | Offen |
| Lernende: PL1 bis PL13 | Zurücksetzen durch die Lehrperson baut auf #95 auf; im Modus mit Ident führt Ident den Schalter | Offen |
| PM7: ausdrückliche Bestätigung beim Ausschalten von `second_factor` | Das ist ein Wert der Konfiguration, kein Vorgang in der Oberfläche. Der Core weist dann ab, meldet die Störung und warnt in `eduksx:anmeldung-pruefen`; Klarstellung im Konzept: EduKSX-Architektur #317 | Offen |
| Module: Anzeige, Meldungen, Resolver | nach 0.12.0: Glossary #800, Registry #435 | Offen |

## Vor dem ersten Einschalten ausserhalb von test

| Punkt | Status |
| --- | --- |
| EduKSX-Ident #118: T1 (`amr`), T2 (U2F aus), T8 (erste Einrichtung) | Offen |
| #402 G1: `prompt=login` beginnt eine neue Sitzung beim Anmeldedienst | Offen |
| Alle bestehenden Konten des Moduls sind mit Ident verknüpft, oder PP8 (Verknüpfung mit Passkey) ist umgesetzt | Offen |
| Module mit eigener Bestätigungsseite fragen `PasskeyEnforcement::stepUpProvider()` ab | Offen |
| Vertrauenswürdige Proxys je Modul richtig gesetzt, sonst teilen sich alle die Grenze für den Steckbrief | Offen |

## Prüfungen (22.12.2026)

`privacy-reviewer`: «mit Auflagen», ab Werk aus vertretbar. `reviewer`: zwei blockierende Befunde (gleichzeitiges
Umschalten, Steckbrief bei unvollständigem Anbieter). Alle Befunde sind behoben oder stehen oben unter «Abgrenzung»;
die Nachprüfung der Korrekturen («mit Auflagen») ergab drei weitere Punkte, ebenfalls eingearbeitet. Keine Rechtsauskunft.

| Prüfung | Status |
| --- | --- |
| Datenschutz- und Code-Prüfung, Nachprüfung der Korrekturen | Erledigt 🟢 |
