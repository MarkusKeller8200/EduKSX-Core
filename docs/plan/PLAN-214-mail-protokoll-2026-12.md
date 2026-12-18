<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan EduKSX-Core #214 – Mail-Protokoll: Fehlertext ohne Adressen

Status: In Arbeit (Plan zur Prüfung durch privacy-reviewer)

## Befund im Code (Stand main f6a34de)
| # | Stelle | Befund | Status |
|---|---|---|---|
| B1 | `MailLog::failed()` | speichert schon heute nur `class_basename($event->exception)`, keine Meldung | Offen (nur absichern) |
| B2 | `MailLog::write()` | Spalte `error` ist Freitext, nur auf 120 Zeichen gekürzt; nichts verhindert, dass künftig eine Meldung landet | Offen |
| B3 | `MailLog::overview()` Abschnitt `failed_jobs` | Art des Fehlers per `strtok(exception, ':')`; bei Ausnahme ohne Meldung lautet der Text «Klasse in /pfad/datei.php:12» → Ausgabe enthält Pfadteil statt Klassenname | Offen |
| B4 | `MailLog::overview()` Abschnitt `versendet` | `error` wird ungeprüft aus der Tabelle angezeigt (Altbestand, Tabelle stammt ursprünglich aus dem Glossary) | Offen |

## Massnahmen
| # | Massnahme | Status |
|---|---|---|
| M1 | Neue Methode `MailLog::errorKind(Throwable\|string\|null): ?string` – liefert nur einen festen Fehlerschlüssel: Kurzname der Ausnahmeklasse, wenn er dem Muster `^[A-Za-z_][A-Za-z0-9_]{0,79}$` entspricht, sonst `Fehler`. Kein Freitext mehr möglich (Variante «feste Fehlerschlüssel» aus dem Issue) | Offen |
| M2 | `write()` lässt `error` immer durch `errorKind()` laufen (Absicherung an der einzigen Schreibstelle) | Offen |
| M3 | `overview()`: `failed_jobs` – Klasse nur aus dem Teil vor dem ersten `:` **und** vor dem ersten Leerraum, dann `errorKind()` | Offen |
| M4 | `overview()`: `versendet` – `error` beim Lesen durch `errorKind()` (Altbestand wird nie angezeigt) | Offen |
| M5 | Altbestand: keine Datenmigration; Einträge laufen mit der bestehenden Frist von 90 Tagen aus (`eduksx:mailprotokoll --prune`, täglich). Begründung: Anzeige ist durch M4 schon sauber, Core selbst hat nie Meldungen gespeichert | Offen |
| M6 | Tests: Fehler mit Adresse in Meldung → Protokoll und Übersicht ohne Adresse; Ausnahme ohne Meldung → Klassenname ohne Pfad; Altbestand mit Adresse in `error` → Anzeige `Fehler` | Offen |
| M7 | Doku: Docblock `MailLog`, CHANGELOG «Unveröffentlicht», Hinweis in docs (Mail-Protokoll als begründete Ausnahme «keine Rohprotokolle»: nur Art, maskierte Adresse, fester Fehlerschlüssel) | Offen |

## Nicht im Umfang
- Keine Änderung an Tabelle, Frist oder Rechten. Keine Änderung an `src/Access`, `src/Federation`, `docs/KONZEPT-ROLLEN.md`.

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-214.md (Core #214, Mail-Protokoll ohne Adressen)

Stand: origin/main EduKSX-Core. Nur gelesen.

**Einstufung: Plan** (Befunde und Massnahmen M1–M7, kein eigenes Konzept).

Issue Core #214: closed. Umsetzung: Commit e1f9439 «Mail-Protokoll ohne Fehlertext (#214), Tests für Servicekonten (#146) (#270)», Feld `merged_at` von PR #270 gesetzt (18.12.2026).

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| B1 | `failed()` speichert nur Klassenname | 🟢 Erledigt | `src/Mail/MailLog.php` Z. 60 (`errorKind($event->exception)`) |
| B2 | Spalte `error` Freitext | 🟢 Erledigt | `write()` nimmt nur noch den Schlüssel (Docblock Z. 210) |
| B3 | `failed_jobs`: Pfadteil statt Klassenname | 🟢 Erledigt | Z. 155, `errorKind()` nimmt das erste Wort vor `:`/Leerraum |
| B4 | `versendet`: Altbestand ungeprüft | 🟢 Erledigt | Z. 162, Lesen über `errorKind()`; Empfänger zusätzlich maskiert |
| M1 | `errorKind()` fester Schlüssel | 🟢 Erledigt | Z. 69; Test `test_fehlerschluessel_statt_freitext` |
| M2 | `write()` nur über `errorKind()` | 🟢 Erledigt | Abweichung: `write()` ist privat, einziger Aufrufer `failed()` ruft `errorKind()`; die Sicherung liegt am Aufrufer, nicht in `write()` selbst |
| M3 | `failed_jobs`: Klasse vor `:` und Leerraum | 🟢 Erledigt | Z. 155; Test mit «in /var/www/vendor/x.php» |
| M4 | `versendet`: Anzeige über `errorKind()` | 🟢 Erledigt | Z. 162; Test `test_altbestand_wird_beim_lesen_bereinigt` |
| M5 | Altbestand: keine Migration, Frist 90 Tage | 🟢 Erledigt | CHANGELOG Z. 613; UEBERGABE Z. 235 |
| M6 | Tests | 🟢 Erledigt | `tests/Feature/Mail/MailLogTest.php` (Adresse, Pfad, Altbestand) |
| M7 | Doku: Docblock, CHANGELOG, Hinweis | In Arbeit | Docblock und CHANGELOG da; Hinweis nur in UEBERGABE Z. 235–239, Freigabe der Ausnahme «keine Rohprotokolle» steht als Offen |

Zähler: Erledigt 10, Im Test 0, In Arbeit 1, Offen 0.

## Offen oder unklar
- Freigabe der begründeten Ausnahme «keine Rohprotokolle auf Systemseiten» durch Projektverantwortliche:n (UEBERGABE: Status Offen).
- Offen laut UEBERGABE: Domain-Anteil der maskierten Adresse (private Domains), Frist und Rechte für `failed_jobs`, Backups nicht geprüft.
- M2 weicht leicht ab (siehe oben): Absicherung per Konvention, nicht per Code in `write()`.
