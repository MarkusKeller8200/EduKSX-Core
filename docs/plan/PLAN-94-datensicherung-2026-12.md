<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Baustein «Datensicherung» im Core (EduKSX-Core #94)

Stand: 18.12.2026, Entwurf zur Freigabe. Grundlage: Entscheid Projektverantwortliche:r vom 18.12.2026 (voller Umfang
im Core, je Modul einstellbar). Planung mit `architect` und `database-designer`, Prüfung durch `privacy-reviewer`
(Abschnitt 8). Umgesetzt wird erst nach Freigabe; Konzeptänderungen laufen über EduKSX-Architektur.

## 1. Ausgangslage

| Punkt | Befund |
| --- | --- |
| Glossary | Eigener Dump in PHP (ZIP mit Tabellen als JSONL, `manifest.json` mit SHA-256 und Zeilen je Tabelle, bei SQLite zusätzlich `VACUUM INTO`). Verschlüsselung: ZIP-AES-256 mit Passwort. Wiederherstellen per Befehl mit Bestätigungswort, Vorher-Sicherung, Wartungsmodus, Zählung. Download und Wiederherstellen in der Oberfläche seit Auflage Nr. 17 («hoch») nur noch in der Entwicklung. |
| Registry | Nur Liste (Datum, Grösse, Status) aus dem Ordner des Betriebs; AD13, Auflage 90. |
| Betrieb | Täglich `pg_dumpall` und restic nach Swiss Backup (7/4/6), monatlicher Wiederherstellungstest; Litestream für SQLite. Das ist die laufende Sicherung nach DB-Standard C2. |
| Core | Kein Sicherungsbaustein. Vorbilder: `Platform\LogPackage` (verschlüsselt mit öffentlichem Schlüssel, Ablage 0700/0600, Sicherheitsprotokoll), `SystemChecks`, Step-up, Seiten nach Muster «Mail». |
| DB-Standard C2 | Sicherungen immer verschlüsselt, Schlüssel getrennt vom System; nach dem Zurückspielen Migrationen, Löschregister, Löschfristen, erst dann Anfragen. `pg_dump` allein ersetzt die laufende Sicherung nicht. |

## 2. Zielbild

Der Baustein **ergänzt** die Sicherung des Betriebs (Einzelsnapshot vor Update oder Migration, Umzug einer Instanz); er ersetzt sie nicht.

- Namensraum `EduKSX\Core\Backup`: `BackupStore` (Liste; eigene Sicherungen und, nur lesend, Ordner des Betriebs),
  `BackupEntry`, `BackupWriter`, `BackupArchive`, `BackupCipher`, `BackupRestore`, `BackupFeatures` (Schalter).
- Befehle: `eduksx:sicherung` (erstellen), `eduksx:sicherungen` (Liste, Aufräumen), `eduksx:wiederherstellen`
  (mit Probelauf).
- Seite «Sicherungen» nach Muster «Mail»: Liste, «Sicherung erstellen», «Herunterladen». Kein Endpunkt zum
  Wiederherstellen, kein Upload.
- Konfiguration `eduksx.backups`, je Modul: `list` (Standard an), `create`, `download`, `restore_command`
  (Standard aus), dazu Ablage, öffentlicher Schlüssel, Fristen, Routen und Middleware. Ohne `eduksx.step-up` in der
  Schreib-Middleware startet der Download nicht (Startprüfung).
- Sicherheitsprotokoll: `backup.created`, `backup.downloaded`, `backup.deleted`, `backup.restore.started`,
  `backup.restore.done`, dazu abgelehnte und fehlgeschlagene Versuche; ohne Pfad, ohne Namen.
- Systemprüfung `backup`: letzte Sicherung zu alt, Schlüssel fehlt, Ablage unter `public/`, liegengebliebene Datei.
- Rechte: `backups.read`, `backups.create`, `backups.download`. Weil ein Dump alle Organisationen enthält, gehören
  Erstellen und Herunterladen in den Plattformkontext (mindestens `privileged`, Step-up, Protokoll), nie zum
  Organisations-Admin. Wiederherstellen hat kein Recht, nur den Befehl auf dem Server.

## 3. Entscheide (Vorschlag)

| Nr. | Thema | Empfehlung | Alternativen | Status |
| --- | --- | --- | --- | --- |
| S1 | Verschlüsselung | Öffentlicher Schlüssel des Betriebs (libsodium, Zufallsschlüssel versiegelt, Inhalt als Strom). Der Server kann die Datei nicht entschlüsseln; erfüllt «Schlüssel getrennt» (C2). | Passwort je Download (ZIP-AES wie Glossary; für Produktion ausgeschlossen, Auflage 2); age | Offen |
| S2 | Datenbanken | SQLite und PostgreSQL | zusätzlich MySQL | Offen |
| S3 | Werkzeug | PHP mit JSONL wie Glossary, streamend; auf PostgreSQL in einer Lesetransaktion (`REPEATABLE READ, READ ONLY`), bei SQLite aus der `VACUUM INTO`-Kopie | `pg_dump` | Offen |
| S4 | Liste | Begleit-Manifest je Sicherung ausserhalb der Datenbank, Vorgänge im Sicherheitsprotokoll; keine neue Tabelle (eine Tabelle ginge beim Wiederherstellen selbst zurück) | Tabelle `backups`; nur Verzeichnis lesen | Offen |
| S5 | Datei für den Download | Entsteht für den Download, wird nach dem Versand gelöscht; nicht abgeholte nach 24 Stunden | dauerhaft in `storage` | Offen |
| S6 | Fristen | Snapshots auf dem Server höchstens 30 Tage (wie Rotation in Registry; gelöschte Daten bleiben nach B3 bis zum Ablauf der Sicherung, darum nur mit Löschregister), Manifest gelöschter Sicherungen 1 Jahr | andere Fristen | Offen |
| S7 | Wiederherstellen | Wie Glossary, zusätzlich: Sicherheitsprotokoll, Halte und Sperrstand (`security_*`, `access_states*`) gehen im laufenden System nie zurück; danach Migrationen, Löschregister, Löschlauf, Abgleich mit Ident, erst dann Anfragen; nicht anonymisierte Dumps auf dev/test abweisen | nur wie Glossary | Offen |
| S8 | Schema | Erste Stufe: nur bei gleichem Migrationsstand; später Dump mit älterem Stand, nie mit neuerem | sofort mit älterem Stand | Offen |
| S9 | Mandanten | Nur Volldump, nur Plattformbetrieb. Wiederherstellung einer einzelnen Organisation (C2) ist ein eigenes Vorhaben. | Dump je Organisation | Offen |
| S10 | Step-up-Alter | 10 Minuten wie heute in `eduksx.step_up` (E65 nennt höchstens 15) | 15 Minuten | Offen |

## 4. Voraussetzungen und Widersprüche

| Nr. | Punkt | Folge | Status |
| --- | --- | --- | --- |
| V1 | Im Core fehlt das Löschregister (DB-Standard B3). Ohne es darf nicht zurückgespielt werden. | Eigenes Issue vor dem Wiederherstellen | Offen |
| V2 | Glossary-Auflage Nr. 17 («hoch») verbietet den Abzug über die Oberfläche auf test und produktion. Der Entscheid vom 18.12.2026 erlaubt den Download mit zweitem Faktor. | Neues Urteil des `privacy-reviewer` (Abschnitt 8); je Modul bleibt der Schalter aus, bis dessen Auflage neu beurteilt ist | Offen |
| V3 | Nichtziel «keine eigene Oberfläche, keine eigene Datenbank» in KONZEPT-CORE gegen Seiten und Migrationen, die der Core schon liefert | Präzisierung in KONZEPT-CORE | Offen |
| V4 | `ext-sodium` ist keine Pflicht im Core | Als Voraussetzung des Bausteins aufnehmen | Offen |
| V5 | Rechte `backups.*` brauchen eine Einordnung in `docs/KONZEPT-ROLLEN.md` (wird von einem anderen Thread bearbeitet) | Nur nach Absprache, eigenes Issue | Offen |

## 5. Konzeptänderungen in EduKSX-Architektur

| Dokument | Ergänzung | Status |
| --- | --- | --- |
| KONZEPT-CORE | Baustein «Datensicherung», Nichtziel präzisieren | Offen |
| KONZEPT-DB-GUIDELINE C2, A7a, B9 | Zeile «Dump aus der Anwendung» (Format, Konsistenz, Manifest, Schlüssel), Behalten-Liste beim Zurückspielen, Fristen für Dateien und Manifeste, neuer Entscheid | Offen |
| KONZEPT-NOTFALL | Dump des Core als Quelle, privater Schlüssel auf dem Wiederherstellungsblatt | Offen |
| KONZEPT-SELBSTHOSTING | Sicherung und Schlüssel beim Selbst-Hosting | Offen |
| KONZEPT-PROTOKOLLIERUNG | Aktionen `backup.*` | Offen |

## 6. Etappen (Folge-Issues, alle mit `triage`)

| Nr. | Repo | Inhalt | Nach | Status |
| --- | --- | --- | --- | --- |
| 1 | Architektur | Konzept «Datensicherung im Core» (Abschnitte 3 bis 5) | – | Offen |
| 2 | Core | Löschregister (B3) | 1 | Offen |
| 3 | Core | Liste, Schalter, Seite, Systemprüfung | 1 | Offen |
| 4 | Core | Verschlüsselter Dump, Schlüsselpaar, Protokoll, Aufräumen | 1 | Offen |
| 5 | Core | Download mit zweitem Faktor, Rechte im Manifest | 4, 10, V5 | Offen |
| 6 | Core | Wiederherstellen per Befehl | 2, 4 | Offen |
| 7 | Registry | Umstellung auf die Liste des Core | 3 | Offen |
| 8 | Glossary | Umstellung auf den Baustein, Auflage 17 neu beurteilen | 5, 6 | Offen |
| 9 | Operation | Öffentlicher Schlüssel in die Umgebung, Ordner des Betriebs nur lesend | 4 | Offen |
| 10 | Core | Nachtrag Folgenabschätzung und ISDS-Konzept, Regel für heruntergeladene Kopien | 1 | Offen |

## 7. Offene Fragen an Projektverantwortliche:n

| Nr. | Frage | Status |
| --- | --- | --- |
| Q1 | Wer hält den privaten Schlüssel (Betrieb; Schule beim Selbst-Hosting), was gilt bei Verlust? | Offen |
| Q2 | Zeigt die Liste auch die Stände des Betriebs (restic, Litestream) oder nur Dumps des Bausteins? | Offen |
| Q3 | Dump im Web-Aufruf oder als Auftrag mit späterem Download (Datei liegt dann länger)? | Offen |
| Q4 | Fristen S5 und S6 | Offen |
| Q5 | Zweck des Downloads über die Oberfläche: Wozu braucht ihn der Betrieb, der ohnehin Serverzugang hat? (Auflage 1) | Offen |
| Q6 | Sind Dateien ausserhalb der Datenbank (Scans, Ablagen) Teil der Sicherung? | Offen |
| Q7 | Selbst-Hosting: Wer ist dort «Betrieb», und gilt die Trennung des Schlüssels noch? | Offen |
| Q8 | Austritt einer Organisation: Volldumps enthalten sie bis zum Ablauf weiter | Offen |
| Q9 | Für Datenschutzbeauftragte:n bzw. Fachperson Recht: Erweitert der Baustein die Vorabkontrolle? Genügen 30 Tage Verbleib gelöschter Daten in Sicherungen? | Offen |

## 8. Datenschutzprüfung

Urteil des `privacy-reviewer` vom 18.12.2026 zum Plan: **«unbedenklich mit Auflagen»** (fachliche Einschätzung, keine
Rechtsauskunft). Der Plan trägt als Grundlage des Konzepts. Der Download auf Produktion ist damit **nicht**
freigegeben; er setzt die Auflagen 1 bis 6 voraus. In Registry bleibt er aus (AD13, Auflagen 90 und 188 gelten
weiter; eine Änderung bräuchte einen eigenen Entscheid und einen Nachtrag der Folgenabschätzung dort). Zur
Glossary-Auflage Nr. 17: Sie betraf einen Abzug mit Passwort; mit S1 ist die Datei ohne den getrennt gehaltenen
Schlüssel nicht lesbar, darum ist der Download unter den Auflagen vertretbar.

| Nr. | Schwere | Auflage | Bis | Status |
| --- | --- | --- | --- | --- |
| 1 | hoch | Zweck und Notwendigkeit des Downloads festhalten; ein Volldump dient nicht der Auskunft an Betroffene | vor Umsetzung | Offen |
| 2 | hoch | Download nur mit öffentlichem Schlüssel (S1); ohne gültigen Schlüssel weder Erstellen noch Download, keine unverschlüsselte Rückfallstufe | in Umsetzung | Offen |
| 3 | hoch | Schlüsselführung (Q1) vor Etappe 4 entscheiden: privater Schlüssel nie auf dem Server und nie bei der Person, die herunterlädt; im Plattformbetrieb nicht auf dem Wiederherstellungsblatt einer einzelnen Schule | vor Umsetzung | Offen |
| 4 | hoch | Download: Plattformkontext, Step-up, Pflichtgrund ohne Personendaten, Protokoll auch bei Abbruch, einmaliger kurzlebiger Link, Obergrenze je Zeitraum, Alarm; Schalter nur über die Konfiguration des Betriebs, nie über die Oberfläche | in Umsetzung | Offen |
| 5 | hoch | Nachtrag in der Folgenabschätzung (Risiken 21, 22) und im ISDS-Konzept (M15, M16, L4); Frage zum Download in die Unterlagen der Vorabkontrolle | Entwurf vor Etappe 5, erfüllt vor Produktivbetrieb | Offen |
| 6 | hoch | Regel für heruntergeladene Kopien: Ablageort, Frist, Vernichtungsnachweis; gestützt durch Schlüsselwechsel | vor Produktivbetrieb | Offen |
| 7 | hoch | Kein Wiederherstellen ohne Löschregister; Etappe 6 hart an Etappe 2 gebunden, mit Test nach B3 | vor Etappe 6 | Offen |
| 8 | mittel | Klartext-Zwischenstände (`VACUUM INTO`-Kopie, Stromdaten) nur in 0700/0600, Löschung auch im Fehlerfall, nicht in der restic-Sicherung | in Umsetzung | Offen |
| 9 | mittel | Manifest abschliessend: Format, Zeit, Version, Migrationsstand, Grösse, Prüfsumme, Zeilenzahlen, Schlüsselkennung; kein Akteur, kein Grund, keine Organisationsnamen (Akteur nur im Sicherheitsprotokoll) | in Umsetzung | Offen |
| 10 | mittel | Liste ohne Dateinamen und Pfade; Ordner des Betriebs nur lesend | in Umsetzung | Offen |
| 11 | mittel | Nach dem Zurückspielen holt der Löschlauf das Leeren des Protokolls nach, bevor es lesbar ist; Halte prüfen; als Test | in Umsetzung | Offen |
| 12 | mittel | Umgebungen über eine Erlaubnisliste; «staging» zählt nicht zur Entwicklung | in Umsetzung | Offen |
| 13 | mittel | Bei Dump als Auftrag (Q3): kürzere Frist als 24 Stunden erwägen, Systemprüfung «liegengeblieben» | vor Umsetzung | Offen |
| 14 | tief | Step-up-Alter 10 Minuten übernehmen (S10) | in Umsetzung | Offen |

Zusätzlich empfohlen: Für Module mit besonders schützenswerten Personendaten lässt der Core `download` nur mit einem
zweiten, bewusst gesetzten Schalter zu. Im Konzept ausserdem zu regeln: Schlüsselwechsel und Schlüsselverlust,
Vorgehen bei abhandengekommener Datei oder Schlüssel (Verletzungsmeldung), Eintrag im Verzeichnis der Bearbeitungen,
Information der Organisationen und Vertragsanhang. Nach der Umsetzung prüft der `privacy-reviewer` erneut.

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-94.md (Core #94, Datensicherung) – Stand der Repos, 18.12.2026

**Einstufung: Mischform** (Plan mit Konzeptentscheiden S1–S10, Voraussetzungen, Etappen und Datenschutzauflagen). Das Konzept steht als Architektur `docs/KONZEPT-DATENSICHERUNG.md` (SI1–SI21, BESCHLOSSEN, PR 248 gemergt 09:56Z). Umsetzung im Core auf main: PR 285 (#276–#278), PR 319 (#279–#281), PR 327/313 (Übergabe); Operation PR 210 (#209). Issue Core #94 ist geschlossen (completed 10:00Z), ebenso Core #276–#281, Architektur #246 und Operation #209. Offen: Registry #389 (PR 390, Entwurf) und Glossary #741 (PR 744, Entwurf).

## S: Entscheide

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| S1 | Verschlüsselung mit öffentlichem Schlüssel (libsodium) | 🟢 Erledigt | SI3; Core `src/Backup/BackupCipher.php` (secretstream, keine Rückfallstufe), PR 285 |
| S2 | SQLite und PostgreSQL | 🟢 Erledigt | SI5; `BackupWriter` |
| S3 | PHP/JSONL, REPEATABLE READ bzw. VACUUM INTO | 🟢 Erledigt | SI6; `BackupWriter.php` Zeilen 24–25, 183 |
| S4 | Manifest ausserhalb der Datenbank, keine Tabelle | 🟢 Erledigt | SI7; `BackupWriter`/`BackupStore` |
| S5 | Datei für Download | 🟢 Erledigt | SI13/SI14 (als Auftrag, 1 Stunde); `BackupDownload` (PR 319) – weicht vom Plan ab (24 h) |
| S6 | Fristen 30 Tage, Manifest 1 Jahr | 🟢 Erledigt | SI14; `eduksx:sicherungen --prune` |
| S7 | Wiederherstellen mit Behalten-Liste, Löschregister | 🟢 Erledigt | SI15/SI16; `BackupRestore` (`access_states*`, `ErasureRegister`), PR 319 |
| S8 | Nur gleicher Migrationsstand | 🟢 Erledigt | SI17; `BackupRestore.php` Zeile 201 |
| S9 | Nur Volldump, nur Plattformbetrieb | 🟢 Erledigt | SI11; Rechte E78 |
| S10 | Step-up höchstens 10 Minuten | 🟢 Erledigt | `BackupDownload` (Middleware, 10 Minuten) |

## V: Voraussetzungen

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| V1 | Löschregister im Core | 🟢 Erledigt | Core #276, PR 285; `src/Erasure/ErasureRegister.php` |
| V2 | Glossary-Auflage Nr. 17 neu beurteilen | In Arbeit | Glossary #741 offen, PR 744 Entwurf; Core-Schalter `download` ab Werk aus |
| V3 | Nichtziel in KONZEPT-CORE präzisieren | 🟢 Erledigt | Architektur PR 248; KONZEPT-CORE (Fahrplan 4.1a, Nichtziel) |
| V4 | `ext-sodium` als Voraussetzung | 🟢 Erledigt | Core `composer.json` (nur «suggest», keine Pflicht) |
| V5 | Rechte `backups.*` im Rollenkonzept | 🟢 Erledigt | Core `docs/KONZEPT-ROLLEN.md` E78 |

## §5: Konzeptänderungen Architektur

| Dokument | Status heute | Beleg |
| --- | --- | --- |
| KONZEPT-CORE | 🟢 Erledigt | PR 248 |
| KONZEPT-DB-GUIDELINE (C2, B9) | 🟢 Erledigt | main: «Nachtrag C2 ist beschlossen», Zeile «Dump aus der Anwendung» |
| KONZEPT-NOTFALL | 🟢 Erledigt | main §2 «Dump aus der Anwendung» |
| KONZEPT-SELBSTHOSTING | 🟢 Erledigt | main §4.3a |
| KONZEPT-PROTOKOLLIERUNG | 🟢 Erledigt | main: `backup.*` (Zeile 87) |

## §6: Etappen

| Nr | Inhalt | Status heute | Beleg |
| --- | --- | --- | --- |
| 1 | Konzept (Architektur #246) | 🟢 Erledigt | PR 248 gemergt |
| 2 | Löschregister (#276) | 🟢 Erledigt | PR 285 |
| 3 | Liste, Schalter, Seite, Systemprüfung (#277) | 🟢 Erledigt | PR 285; `BackupStore`, `BackupHealth`, Seite `backups/index` |
| 4 | Verschlüsselter Dump (#278) | 🟢 Erledigt | PR 285; `BackupWriter`, `BackupCipher` |
| 5 | Download mit zweitem Faktor (#280) | 🟢 Erledigt | PR 319; `BackupDownload`, `BackupController` |
| 6 | Wiederherstellen per Befehl (#281) | 🟢 Erledigt | PR 319; `eduksx:wiederherstellen` |
| 7 | Registry auf Liste des Core (#389) | In Arbeit | Registry #389 offen, PR 390 Entwurf |
| 8 | Glossary auf Baustein (#741) | In Arbeit | Glossary #741 offen, PR 744 Entwurf |
| 9 | Operation: Schlüssel, Ordner (#209) | 🟢 Erledigt | Operation PR 210 gemergt 11:55Z; später PR 213 (Löschregister-Volume) |
| 10 | Folgenabschätzung, ISDS, Regel für Kopien (#279) | 🟢 Erledigt | PR 319: DSFA Risiken 24–28, O13/O14; ISDS M20–M22; `docs/DATENSICHERUNG-KOPIEN.md` |

## §7: Offene Fragen

| Nr | Frage | Status heute | Beleg |
| --- | --- | --- | --- |
| Q1 | Privater Schlüssel, Verlust | 🟢 Erledigt | SI4; KONZEPT-NOTFALL |
| Q2 | Stände des Betriebs in der Liste | 🟢 Erledigt | SI8 (ja, nur lesend) |
| Q3 | Dump als Auftrag | 🟢 Erledigt | SI13 |
| Q4 | Fristen | 🟢 Erledigt | SI14 |
| Q5 | Zweck des Downloads | 🟢 Erledigt | SI10 (nur Umzug einer Instanz) |
| Q6 | Dateien ausserhalb der DB | 🟢 Erledigt | SI19 (nicht im Dump) |
| Q7 | Selbst-Hosting | 🟢 Erledigt | SI4/SI9; KONZEPT-SELBSTHOSTING |
| Q8 | Austritt einer Organisation | 🟢 Erledigt | SI21 |
| Q9 | Vorabkontrolle, 30 Tage Verbleib | Offen | Fachperson; PRUEFAUFTRAG-DATENSCHUTZ Frage 14; DSFA O13 |

## §8: Auflagen privacy-reviewer

| Nr | Auflage (Stichwort) | Status heute | Beleg |
| --- | --- | --- | --- |
| 1 | Zweck des Downloads festhalten | 🟢 Erledigt | SI10, `BackupDownload` (einziger Zweck «Umzug») |
| 2 | Nur mit öffentlichem Schlüssel | 🟢 Erledigt | `BackupCipher` «keine unverschlüsselte Rückfallstufe» |
| 3 | Schlüsselführung | 🟢 Erledigt | SI4 |
| 4 | Download: Plattform, Step-up, Grund, Link, Obergrenze, Alarm | 🟢 Erledigt | `BackupDownload` (`download_limit`, `Log::alert`, einmaliger Link) |
| 5 | Nachtrag DSFA/ISDS, Vorabkontrolle-Frage | In Arbeit | DSFA Risiken 24–28, ISDS M20–M22 vorhanden; ISDS offener Punkt 7 und Vorabkontrolle offen |
| 6 | Regel für heruntergeladene Kopien | In Arbeit | `docs/DATENSICHERUNG-KOPIEN.md` (Stand «Entwurf»); Betriebsnachweis vor Produktivbetrieb offen |
| 7 | Kein Wiederherstellen ohne Löschregister | 🟢 Erledigt | SI16; `BackupRestore`, Test `BackupRestoreTest` |
| 8 | Klartext-Zwischenstände 0700/0600 | 🟢 Erledigt | `BackupStore`, `BackupDownload` (chmod), `BackupWriter` (unlink/finally) |
| 9 | Manifest abschliessend, ohne Akteur | 🟢 Erledigt | `BackupWriter` Kopfkommentar |
| 10 | Liste ohne Dateinamen/Pfade | 🟢 Erledigt | `BackupEntry::toPublicArray()`, Seite |
| 11 | Löschlauf nach Zurückspielen | 🟢 Erledigt | `BackupRestore` (Protokoll-Nachlauf, `after()` je Modul) – Anbindung im Modul nötig |
| 12 | Erlaubnisliste der Umgebungen | 🟢 Erledigt | `config/eduksx.php` `backups.environments` |
| 13 | Kürzere Frist bei Auftrag | 🟢 Erledigt | SI13 (1 Stunde) |
| 14 | Step-up 10 Minuten | 🟢 Erledigt | `BackupDownload` |

## Offen oder unklar

- Etappe 7 (Registry #389/PR 390) und Etappe 8 (Glossary #741/PR 744): Entwürfe, nicht gemergt; Registry-Auflagen 90/188 und Glossary-Auflage 17 noch neu zu beurteilen.
- Q9 und Vorabkontrolle: Entscheid der Fachperson; ISDS offener Punkt 7.
- Auflage 6: Regel liegt als Entwurf vor, Ablage/Vernichtungsnachweis ist Sache des Betriebs.
- Auflage 11: Der Löschlauf nach dem Zurückspielen hängt an der Anbindung durch jedes Modul (Glossary/Registry noch nicht umgestellt).
- ext-sodium nur als Hinweis (suggest) im `composer.json`.
- Nach der Umsetzung ist laut Plan ein erneutes Urteil des privacy-reviewer nötig; ein Nachweis dazu wurde nicht gefunden.
