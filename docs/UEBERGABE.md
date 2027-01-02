# Übergabe an einen neuen Chat – EduKSX-Core

Stand: **02.01.2027** – Version 0.21.0 «Datenschutz im Betrieb» veröffentlicht; 0.22.0 gebaut, noch nicht veröffentlicht. Dazu gebaut: #676, #677, #679 bis #681 und #686 (unten).
[PROJEKTSTAND.md](PROJEKTSTAND.md) (aktuell), [PROJEKTSTAND-ARCHIV.md](PROJEKTSTAND-ARCHIV.md) (Verlauf). Konzept liegt im
Repo EduKSX-Architektur (`docs/KONZEPT-CORE.md`). Bei jeder Übergabe nachführen, spätestens wenn in einem Chat oder Thread alles erledigt ist –
danach wird er geschlossen.

## Planung der nächsten Versionen (28.12.2026)

Auftrag von Markus vom 28.12.2026. Die Zuordnung zu einer Version ist keine Freigabe: Issues mit `triage` vor dem Bau vorlegen.

| Version | Issues | Voraussetzung | Status |
| --- | --- | --- | --- |
| 0.14.0 – Erhöhter Schutz und Rechteverwaltung | #296, #297, #365, #389, #398, #429, #525, #529, #538, #552 | alle freigegeben (28.12.2026, unten; #552 per eigener Kachel); #365 Punkt 3: zuerst EduKSX-Architektur | Erledigt |
| 0.15.0 – Anbindung an Ident und Module | #86, #426, #484, #494, #496, #514, #515, #516, #522, #528, #530, #531, #549, #554, #555, #559, #560, #561, #562, #563, #566, #567, #568, #608 | alle freigegeben (30. und 31.12.2026) | Erledigt |
| 0.16.0 – Protokoll, Administrationsseiten und Passkey-Pflicht | #298, #299, #300, #301, #385, #390, #436, #523, #556, #557, #558, #600 bis #606, #616, #424 (Punkte 1 und 2) | alle freigegeben; gemeinsame Version per Kachel von Markus vom 31.12.2026 statt einer kleinen 0.16.0 nur mit der Passkey-Pflicht (PR #624, geschlossen) | Erledigt |
| 0.17.0 – Prüfungen auf test und Nacharbeiten | #613, #617, #618, #619, #623, #625, #626, #627, #630, #631, #632, #633 | alle freigegeben (31.12.2026, unten) | Erledigt |
| 0.18.0 – Passkey-Pflicht für alle Konten | #98, #424 (Punkte 3 und 4), #437, #573, #594, #638, #639, #640, #641 | alle freigegeben (01.01.2027, unten) | Erledigt |
| 0.19.0 – Gemeinsame Bausteine | #591, #592, #593, #595, #596, #597, #598, #609, #644, #645 | alle freigegeben (01.01.2027, unten) | Erledigt |
| 0.20.0 – Zugang ohne Konto, Tabellen, KI | #570, #571, #572, #576, #652, #664 | alle freigegeben (01.01.2027, unten) | Erledigt |
| 0.21.0 – Datenschutz im Betrieb | #648, #649, #653, #654, #656, #657, #658, #659, #662, #666, #667, #669, #672 | alle freigegeben (01.01.2027, unten); umfasst die frühere 0.22.0 «Papierkorb, Auskunft und Inhaltsregeln»; per Kacheln von Markus vom 01.01.2027 | Erledigt |
| 0.22.0 – Bausteine für Module und kleine Punkte | #650, #651, #655, #678, #682, #683, #684, #695, dazu #422 (Beurteilung der Fachperson) und #585 (Versuche auf test) | freigegeben (02.01.2027, unten); #422 und #585 ohne Bau | Im Test |
| 0.23.0 – Anmeldung und Referenzlisten | #676, #677, #686, #687, #690 | #676, #677, #686 und #690 freigegeben und gebaut (02.01.2027, unten); #687 noch `triage` | In Arbeit |
| 0.24.0 – Adminseiten | #679, #680, #681 | freigegeben und gebaut (02.01.2027, unten) | Im Test |

### Folge-Issues aus der Architektur (02.01.2027)

Auftrag von Markus vom 02.01.2027: «Alle Issue bei denen keine Dritte braucht freigeben und ausführen». Ein gemeinsamer Pull Request, ein Commit je Issue; Merge und Schliessen der Issues
brauchen je eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #676 | Referenzlisten und `eduksx:referenzdaten`, eine Migration; das Datenpaket baut EduKSX-Suite | Im Test |
| #677 | `Accounts\StudentPasswords`, eine Migration, je Klasse, ab Werk aus | Im Test |
| #679 | Seiten Konten, Rollenanträge, Servicekonten, Einstellungen, eine Migration; per Kachel «Mit fester Auswahl für den Grund» und «30 Tage, Grund sofort weg» | Im Test |
| #680 | Seiten Sicherungen, Mail, Sicherheitsprotokoll, Warteschlange, Laufzeit; per Kachel «90 Tage» | Im Test |
| #681 | Seiten Auskunft, Archivangebote, Papierkorb, Löschfristen, eine Migration, **Bruch**; sechs Kacheln, darunter «Ansehen und Wiederherstellen trennen» und «Monat und Jahr, ab 5 Personen» | Im Test |
| #686 | `Accounts\ProfileRefresh`, eine Migration | Im Test |
| #696 | Fehler aus EduKSX-Registry: Konten als UUID unter PostgreSQL; die übrigen Vergleiche mit `lower()` betreffen Tabellen, die nur der Core anlegt | Im Test |
| #690 | Rückseite ohne Konto lesen und drucken (F151), per Kachel «Ja, freigeben» | Im Test |

| Offener Punkt | Status |
| --- | --- |
| Beurteilung durch die Fachperson: O64 bis O66, Fristen nach PP11 und FA9 (EduKSX-Architektur #22) | Offen |
| Auskunft für eine Vertretung auf der Seite (F150 e): braucht Sperren gegenüber der Vertretung vom Modul | Offen |
| Module: «Im Modul» im CHANGELOG; Oberflächen der Seiten mit `@eduksx/ui` | Offen |

#678, #682 und #683 sind mit 0.22.0 gebaut (unten); dieser Pull Request kürzt die Frist entschiedener Rollenanträge auf 30 Tage (F150 a) und ergänzt Tests.

Nummern: vergeben sind Rollenkonzept 1.80, E132, F151, Risiken bis 78, AS28, O67, PROJEKTSTAND 127. Nächste: 1.81, E133, F152, Risiko 79, AS29, O68, PROJEKTSTAND 128.

### Mit Microsoft anmelden (02.01.2027)

Auftrag von Markus vom 02.01.2027: erfassen und direkt umsetzen, mit Zustimmung des Admins im selben Ablauf. Per Kachel vom 02.01.2027 in 0.22.0, veröffentlicht ohne Versuch mit einem echten Microsoft-Konto (Kachel vom selben Tag); er steht in #585.

| Punkt | Status |
| --- | --- |
| #695: Anmeldung des Versandkontos, Zustimmung, Erneuerung, Ablauf, Trennen; eine Migration | Im Test |
| Mit echtem Mandanten ausprobieren (Anmeldung, Zustimmung, Widerruf); bisher nur automatische Tests mit einer Attrappe; #585 | Offen |
| App-Registrierung zentral oder je Schule: Der Core kann beides, der Betrieb wählt | Offen |
| Knopf in EduKSX-UI und Einbau in den Modulen, zuerst Registry | Offen |
| Seite «Mail» der Administrationsseiten (#680) um Anmelden und Trennen ergänzen | Offen |
| Microsoft als Bearbeiter im Auftrag: Vertrag je Schule | Offen |

### Freigabe für 0.22.0 (02.01.2027)

Auftrag von Markus vom 02.01.2027: Planung erneuern, Anliegen anderer Module und solche mit geringem Aufwand vorziehen, die nächste Version freigeben und starten. Ein gemeinsamer Pull Request, ein
Commit je Issue. Merge, Abhaken der Issues und Release brauchen je eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #655 | Wiederholte API-Anfragen, per Kachel «Ganze Antwort, verschlüsselt» (F149 c). Eine Migration | Im Test |
| #651 | Grundgerüst für MCP-Server, nur lesend (F149 d); Paket `laravel/mcp` optional | Im Test |
| #650 | PDF lesen, per Kachel «Text lesen und Scan erkennen»; die Texterkennung ist #687 (0.23.0) | Im Test |
| #678 | Fristen der Rollenanträge (F149 a) | Im Test |
| #682 | War schon mit #549 eingebaut, nichts zu bauen | Im Test |
| #683 | Löschdatum beim Export des Plattformprotokolls (F149 b) | Im Test |
| #684 | Speichergrenze für Tests; die Wirkung im Mutationstest für Mail zeigt erst der nächste Nachtlauf | Im Test |

| Offener Punkt | Status |
| --- | --- |
| Module: eigene Lösungen durch die neuen Bausteine ersetzen, siehe «Im Modul» im CHANGELOG | Offen |
| MCP: Anmeldung von Personen und schreibende Werkzeuge, je eigener Entscheid | Offen |
| Betrieb: `poppler-utils` in die Images der Module aufnehmen, die PDF lesen | Offen |
| EduKSX-Architektur: Status von API B3 und D5, PP11 und Notausgang bei doppeltem Ausfall (#682) nachführen | Offen |

Nummern: vergeben sind Rollenkonzept 1.78, E130, F149, Risiken 75 bis 77, PROJEKTSTAND 124. Nächste: 1.79, E131, F150, Risiko 78, O64, PROJEKTSTAND 125.

### Nacharbeiten in 0.21.0 (01.01.2027)

Freigabe von Markus per Kachel vom 01.01.2027 («#666, #667 und #669 in 0.21.0»). Ein gemeinsamer Pull Request, ein Commit je Issue; der Merge braucht eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #666 | `StrictSchema::makeStrict()` und eine Migration; ein Test prüft alle Tabellen des Core | Erledigt |
| #667 | Warnung und Abweisung in der Produktion, per Kachel «Abweisen» (F148 a) | Erledigt |
| #669 | `Days::period()` für Filter und Halte (F148 b) | Erledigt |
| #672 | Meldung zum Stichtag der Plattformrollen, per Auftrag «kleine Issues mitnehmen» (F148 a); eigener Pull Request | Erledigt |

Nummern: vergeben sind Rollenkonzept 1.77, F148, PROJEKTSTAND 123. Nächste: 1.78, E130, F149, Risiko 75, O64, PROJEKTSTAND 124.

### Papierkorb, Auskunft und Inhaltsregeln, auch in 0.21.0 (01.01.2027)

Freigabe von Markus vom 01.01.2027 im Chat, zuerst als 0.22.0. Danach per Kachel «Zusammenlegen als 0.21.0» in dieselbe Version genommen, damit Module nur einmal aktualisieren. Ein
gemeinsamer Pull Request (671), ein Commit je Issue. Die Veröffentlichung braucht das Zeichen von Markus.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #657 | `Trash\Trash`, endgültiges Löschen im Löschlauf, keine Migration (F147 e) | Erledigt |
| #658 | `Disclosure\PersonalData`, per Kachel «Gemeldete Felder, Test meldet Lücken» (F147 a bis d). Neue Tabelle im Core mit Personenbezug: in `CoreSections` melden, sonst schlägt `CoreSectionsTest` fehl | Erledigt |
| #659 | Ganze Content Security Policy, per Kacheln «Nein, Module entfernen ihre Adresse» und «Jetzt, ab Werk nur melden» (F147 f) | Erledigt |

| Offener Punkt | Status |
| --- | --- |
| Module: Abschnitte der Auskunft melden, eigene Exporte und eigene Inhaltsregeln ablösen; Seiten «Papierkorb» und «Auskunft» baut die Etappe 4 der Administrationsseiten | Offen |
| Glossary braucht für die Inhaltsregeln `style_attributes` und die Regeln von Trusted Types aus seinem Service Worker und dompurify | Offen |
| EduKSX-Architektur: Status von B3, B8 und B2b AS1 bis AS6 nachführen | Offen |
| Zulässigkeit des stillen Zurückhaltens und zuständige Stelle (O62, O63) | Offen |

Nummern: vergeben sind Rollenkonzept 1.76, E129, F147, Risiken 70 bis 74, O62 und O63, PROJEKTSTAND 120.

### Freigabe für 0.21.0 (01.01.2027)

Freigabe von Markus per Kachel vom 01.01.2027 («0.21.0 bauen und Ident umstellen»). Ein gemeinsamer Pull Request, ein Commit je Issue. Gemergt wird erst nach dem Release 0.20.0,
mit eigener Kachel; das Release braucht ebenfalls eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #648 | Umleitung auf dev und test, per Kachel «Ja, von selbst» (F146 e) | Erledigt |
| #649 | Ausnahmen ohne Text, per Kachel «Nur Art und Stelle, Text befristet» (F146 d) | Erledigt |
| #653 | Wächter über das Löschregister und Notfallweg, eine Migration (E128, F146 a, b) | Erledigt |
| #654 | `Data\Days`; bestehende Enden per Kachel «Stehen lassen» (F146 c) | Erledigt |
| #656 | `no-store` für angemeldete Seiten, per Kachel «Ja, ab Werk» (F146 f) | Erledigt |
| #662 | Tests der Anmeldung: Mutationswert Auth 76,5 Prozent statt 72,5 (Lauf 53141565011); die Grenze steigt von 73 auf 75 | Erledigt |

| Offener Punkt | Status |
| --- | --- |
| Module mit Löschregister: beim Update einmal `--anwenden`, siehe «Im Modul» im CHANGELOG | Offen |
| Glossary, Portal und Codex: eigene Middleware für `no-store` entfernen, Verlauf von Inertia verschlüsseln | Offen |
| Betrieb: `EDUKSX_MAIL_REDIRECT_TO` auf dev und test eintragen, Zugang und Frist des Postfachs regeln (O60) | Offen |
| EduKSX-Architektur #518: KONZEPT-PROTOKOLLIERUNG §5 und §6 nachführen | Offen |
| Filter in Protokoll und Halt in Schweizer Zeit (#669) | Erledigt |
| Tabelle auf SQLite nicht STRICT (#666), Meldungen zu heiklen Befehlen ohne Mailversand (#667) | Erledigt |

Nummern: vergeben sind Rollenkonzept 1.75, E128, F146, Risiken 65 bis 69, O58 bis O61 und PROJEKTSTAND 119. Nächste: 1.76, E129, F147, Risiko 70, O62, PROJEKTSTAND 120.

### Freigabe für 0.20.0 (01.01.2027)

Auftrag von Markus vom 01.01.2027: alle Issues in 0.20.0 freigeben und umsetzen. Ein gemeinsamer Pull Request, ein Commit je Issue. Gemergt wird erst nach dem Release
0.19.0, mit eigener Kachel; das Release braucht ebenfalls eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #570 | Zugang ohne Konto, sieben Punkte, dazu Eltern ohne Brief und die Ausnahme nach UT9; Nr. 4 per Kachel «Nur Versuche aus der Anmeldung» (Rollenkonzept 1.74, E127, F145). Eine Migration, **Bruch** | Erledigt |
| #571 | Excel und CSV lesen: `table()`, `sheets()`, weitere Grenzen | Erledigt |
| #572 | Tabellen nur im Arbeitsspeicher, `singleLine` für CSV | Erledigt |
| #576 | Bereich `Ai`; `anthropic-ai/sdk` optional (Apache-2.0, regelmässige Releases, geprüft 01.01.2027) | Erledigt |
| #652 | Bereich `Fetch`, per Kachel «Nur #652 freigeben» vom 01.01.2027; eine Adressregel mit `SmtpHost`; #653 und #654 in 0.21.0 | Erledigt |

| Offener Punkt | Status |
| --- | --- |
| Erfassung nach UT9 mit echten Daten erst nach der Beurteilung (O55) | Offen |
| Module: Glossary, Codex und EduKSX-AI auf `Ai` umstellen, Registry auf `GuestAccess`; siehe «Im Modul» im CHANGELOG | Offen |
| Ident und EduKSX-AI: eigene `UrlGuard` durch `Fetch\SafeFetch` ersetzen; Punkt «Ident läuft mit dem Baustein» aus #652 ist erst danach prüfbar | Offen |
| Ident muss diesen Core nutzen, bevor ein Modul `guest_entry` im Manifest verwendet; ältere Versionen weisen das Feld ab | Offen |
| In EduKSX-Architektur nachführen: Status zu UT9, RO21 c, E103 c und KONZEPT-CORE 4.3a | Offen |
| KI-Aufrufe wurden nur mit nachgestellten Antworten getestet, nicht mit einem echten Anbieter | Offen |

Nummern: vergeben sind Rollenkonzept 1.74, E127, F145, Risiken 60 bis 64, O55 bis O57 und PROJEKTSTAND 118; AS22 ist frei. Der nächste PROJEKTSTAND ist 119.

### Freigabe für 0.19.0 (01.01.2027)

Auftrag von Markus vom 01.01.2027: alle Issues in 0.19.0 freigeben und umsetzen. Ein gemeinsamer Pull Request, ein Commit je Issue. Merge und Release brauchen je
eine eigene Kachel. Nächste freie Nummern: Rollenkonzept 1.74, E127, F145, Risiko 60, AS22, O55, PROJEKTSTAND 117.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #591 | Ausgang für S4-Ereignisse, eine Migration (F144 a) | Erledigt |
| #592 | Trennung der Organisationen in Modellen und Aufträgen (F144 b) | Erledigt |
| #593 | `AppVersion` und `version.json`; Versionshinweise bleiben in den Modulen | Erledigt |
| #595 | Löschlauf mit Vorschau und Nachweis (F144 c) | Erledigt |
| #596 | Umzug nach PostgreSQL und Beenden aller Sitzungen (F144 d, e) | Erledigt |
| #597 | Vorgaben zum Erscheinungsbild, für die ganze Installation | Erledigt |
| #598, #609 | Grund bei der Testmail, eine Adressregel für SMTP-Server (F144 f) | Erledigt |
| #644 | Systemübersicht im Testhost. Für Anmeldung, Konten, Rechte, Einstellungen und Protokoll liefert er bewusst keine Daten | Erledigt |
| #645 | Notausgang nach AU4, eine Migration; F142 g ist damit entschieden (F144 g) | Erledigt |
| #422, #585 | nichts zu bauen: Fachperson, Versuche auf test; heute 0.22.0 | Offen |
| #652 | nach der Freigabe erfasst; in 0.20.0 gebaut | Erledigt |
| #653, #654 | nach der Freigabe erfasst; in 0.21.0 | Offen |

| Folgearbeit | Status |
| --- | --- |
| Auflagen der unabhängigen Datenschutzprüfung vom 01.01.2027 (26 Befunde), Verlauf in der Folgenabschätzung | Erledigt |
| Module: Migrationen und Anpassungen nach «Im Modul» im CHANGELOG | Offen |
| Der Testhost wird mit dem Paket ausgeliefert, läuft in Modulen aber nicht; ausschliessen (`export-ignore`) prüfen | Offen |
| Umzug nach PostgreSQL mit einer Kopie der echten Datenbank auf test üben (#585) | Offen |

### Freigabe für 0.18.0 (01.01.2027)

Auftrag von Markus vom 01.01.2027: alle Issues in 0.18.0 freigeben, umsetzen und mit einem gemeinsamen Pull Request mergen. Ein Commit je Issue. Das Release braucht
eine eigene Kachel.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #98 | Nur für Selbst-Hosting, ab Werk aus (Kachel). Der Core legt den Auftrag ab; der Update-Dienst gehört in die EduKSX-Suite und fehlt noch (F143 g) | Erledigt |
| #424 | Punkte 3 und 4: Verknüpfen mit Passkey, Pflicht für Lernende, eine Migration (E125, F143 a bis e) | Erledigt |
| #437 | Protokoll gelöschter Schulen, zwei Migrationen (F143 f) | Erledigt |
| #573 | Einstiegsseiten nie umleiten | Erledigt |
| #594 | `TwoFactor`, `PurposeConfirmation` (F143 h) | Erledigt |
| #638 | Rückweg von Ident gemessen: rund 10 Millisekunden je Konto, 6000 Konten in einer Minute | Erledigt |
| #639 | Composer-Baustein des Blueprints, eigene Action gelöscht; in 0.18.0 enthalten, das Issue hat Markus nach 0.19.0 verschoben | Erledigt |
| #640 | Werte wie in den Modulen; `docs/DATENSCHUTZ.md` ist nur ein Wegweiser | Erledigt |
| #641 | Anmeldemodus bei gleicher Zeit, eigener Pull Request #642 | Erledigt |
| #422, #585 | nichts zu bauen: Fachperson, Versuche auf test; per Kachel vom 01.01.2027 auf 0.19.0 verschoben | Offen |

**Im Modul nötig (0.18.0):** `StudentPasskeyAccounts` nur, wenn Lernende die Pflicht erhalten; `eduksx.auth.entry_paths` für Zugangslinks (#573); Migrationen
`eduksx-security-migrations` und `eduksx-access-assignment-migrations` (#437). Wer einen eigenen Ablauf für den zweiten Faktor hat, kann auf `TwoFactor` umstellen.

**Noch nachzuführen in EduKSX-Architektur (Offen):** Status zu PP8, PL1 bis PL13, AI8 und Selbst-Hosting; privilegierte Konten von Lernenden ausgenommen (F143 b).

### Freigabe für 0.17.0 (31.12.2026)

Auftrag von Markus vom 31.12.2026: alle Issues auf Versionen verteilen, jene in 0.17.0 freigeben und umsetzen. Ein gemeinsamer Pull Request, ein Commit je Issue.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #617 | Alle vier Befehle zu zweit (Kachel) | Erledigt |
| #618 | Sperren von Konten aus Ident bleibt, wie es ist (Kachel); nur Doku (F137 j) | Erledigt |
| #619 | PgBouncer in der CI, Lasttest. Fand einen Fehler im Sicherheitsprotokoll auf PostgreSQL, behoben | Erledigt |
| #623 | Bestandsabgleich bei `unknown`, eine Migration (F142 d) | Erledigt |
| #625 | Lizenzübersicht | Erledigt |
| #626 | Prüfweg ab Rang 2 (F142 a) | Erledigt |
| #627 | Meldung bei Ausfall des Anmeldedienstes (F142 b) | Erledigt |
| #630 | Zuerst nur abweisen (Kachel); die Ausnahme kommt mit #570 (F142 c) | Erledigt |
| #631 | Testmatrix für jede Route (F142 h) | Erledigt |
| #632 | Rückweg von Ident, eine Migration (F142 f, g). Offen: `anmeldemodus local` in Modulen ohne Rückweg in EduKSX-Architektur nachführen; Dauer gemessen mit #638 | Erledigt |
| #633 | Keine Übergabe ohne Schule beim Konto (F142 e) | Erledigt |
| #422, #585 | nichts zu bauen: Fachperson, Versuche auf test; per Kachel vom 01.01.2027 auf 0.18.0 verschoben | Offen |
| #613 | Seite angesehen, per Kachel vom 31.12.2026 geschlossen | Erledigt |

**Im Modul nötig (0.17.0):** `RequestCheck` übergeben (#626), `hasOtherLogin()` mit `AuthMode::returnsToLocal()` (#632), zwei Migrationen (#623, #632),
Testmatrix anlegen (#631), `EDUKSX_SIGN_IN_SUPPORT` setzen (#627).

### Freigabe für 0.16.0 (31.12.2026)

Elf Issues sind je mit eigener Kachel von Markus freigegeben und stehen auf `_1 bereit`; die Entscheide stehen im Issue unter «Freigabe vom
31.12.2026». Gebaut wird nach dem Release von 0.15.0, in der Reihenfolge der Tabelle. Die Fachperson Datenschutz ist noch nicht bestimmt, Fristen und
Schwellen gelten darum vorläufig (EduKSX-Architektur #22).

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #557 | Eintrag zur gelösten Verknüpfung höchstens 5 statt 10 Jahre, auch für bestehende Einträge | Erledigt |
| #390 | Empfänger im Mail-Protokoll nur mit eigenem Recht; Name des Rechts zuerst in EduKSX-Architektur (MV3): `mail_recipients.read` | Erledigt |
| #300 | Bei erhöhtem Schutz genügt die Zweckkategorie des Rechts; im Rollenkonzept festhalten | Erledigt |
| #301, #558 | zusammen bauen: Protokoll der Servicekonten vor dem Löschen schützen, Frist nach DT7, Einsicht der Schule. Das Festhalten der Zugriffe besteht schon (#446) | Erledigt |
| #436 | Zweck und Geschäftsnummer beim Lesen, bei der Auskunft und beim Export der Schule | Erledigt |
| #299 | nach #436: Auskunft nach Datensatz-Referenz, ohne Inhalt | Erledigt |
| #556 | Teil im Core; der Knopf kommt aus EduKSX-UI #391. Enthält den Zweck bei besonders schützenswerten Feldern (GW3) | Erledigt |
| #523 | Löschung wartet bei eingeschränkter Bearbeitung, Nachfrist, Überprüfung (EB6 a bis g) | Erledigt |
| #298, #385 | umgesetzt (Rollenkonzept F141 g bis i), eine Migration, ab Werk aus. Entscheide vom 31.12.2026 per Kachel: Schwellen wie vorgeschlagen; ungewohnte Umgebung an Merkmal und Land; 10 Fehlanmeldungen sperren das Passwort 15 Minuten. Die Kontosperre gilt auch ohne `EDUKSX_ALERTS`. Offen: Beurteilung der Schwellen (EduKSX-Architektur #22), Alarme auf test auslösen, beides in #585 | Erledigt |
| #600 bis #606 | Administrationsseiten Etappe 1 umgesetzt, ab Werk aus. Die Oberfläche folgt mit EduKSX-UI #479 bis #482 | Erledigt |
| #616 | Kontoverwaltung mit eigener Tabelle `role_requests`; seit PR #620 in `main`, erscheint mit 0.16.0 | Erledigt |

**Im Modul nötig (0.16.0):** `AuditPurpose` bei Abfragen des Protokolls (#436), Recht `mail_recipients.read` (#390), `ServiceAccessLog::records()` bei besonders
schützenswerten Scopes (#301, #558), `RestrictedDeletions::check()` vor jedem Löschen und ein Grund bei `ProcessingRestrictions::review()` (#523), Konto-ID bei
`LoginThrottle::hit()` (#385). Einzelheiten im CHANGELOG. Der Job «module» lief vor dem Release: kein
neuer Fehler im Core.

### Modulliste und Dependabot (#664, 01.01.2027)

| Punkt | Status |
| --- | --- |
| `.github/module.json` und `site/module.html` nennen alle 13 Module; die Versionsübersicht versteht auch Vorabversionen | Im Test |
| Nachtlauf weiterhin nur mit Glossary, Ident und Registry (`"nachtlauf": true`); weitere Module dort und in der Matrix von `tests-nacht.yml` eintragen | Im Test |
| Texte nennen Dependabot statt Renovate, die Anleitung keine feste Version mehr | Im Test |

### Seite «Was Core mitbringt» (31.12.2026)

| Punkt | Umfang und Entscheid | Status |
| --- | --- | --- |
| #613 | Seite `site/bausteine.html` mit PR #615 veröffentlicht, Meilenstein 0.17.0. Labels (Pflicht, Pflicht wenn, Freiwillig) von Markus bestätigt; sie sind aus einzelnen Regeln der Konzepte abgeleitet. Neuer Bereich: `angebot` in `tests/bausteine.php` ergänzen, bei eigener Oberfläche eine Vorschau in `site/bausteine.html`, dann `composer bereiche`. Per Kachel abgehakt und geschlossen | Erledigt |
| EduKSX-UI #484 | Bausteine des Core auf der Testseite bedienbar machen: sieben Seiten sind live. Acht Karten der Übersicht verlinken dorthin (`test_ui` in `tests/bausteine.php`). Per Kachel abgehakt und geschlossen | Erledigt |
| EduKSX-UI #489 | Core-Seiten der Testseite auch mit dem Core-Testhost bedienen; `triage` | Offen |

### Freigabe für 0.14.0 (28.12.2026)

Die zehn Issues mit `triage` sind per Kachel von Markus freigegeben und stehen auf `_1 bereit`; #86 war schon in Arbeit. Die Entscheide stehen in
den Issues unter «Freigabe vom 28.12.2026». Reihenfolge für den Bau: wie in der Tabelle.

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #429 | mit PR #551 in `main`, Einzelheiten unten; geschlossen auf Entscheid von Markus, durch automatische Tests belegt, nicht auf test ausprobiert | Erledigt |
| #529 | umgesetzt; bestehende Einträge bleiben ohne Organisation. Module setzen `OrganizationContext` vor der Anmeldung mit Passkey | Erledigt |
| #538 | umgesetzt: neue Anmeldung bei jedem Ablauf, auch am eigenen Gerät und über Nacht (Plan OIDC AM35). Module nennen das Cookie `eduksx_open_login` im Datenschutzhinweis | Erledigt |
| #525 | umgesetzt: Middleware `eduksx.throttle` je Funktion, auch für Module; der Core räumt die Tabelle `cache` täglich selbst auf. Module ersetzen `throttle:N,1` | Erledigt |
| #398 | umgesetzt: Kennung ersetzt, Servicekonto gemeldet, keine erzwungene Neubesetzung (Rollenkonzept 1.63, F127). Module hören auf `ServiceAccountResponsibleLost`; mit eigener Liste `eduksx.system.checks` ergänzen sie `service_accounts` | Erledigt |
| #389 | umgesetzt: `assertAccessManifestConforms()` für Module. Glossary (`9a9298b`) und Registry (`edf7560`) am 28.12.2026 geprüft, beide Manifeste nach Schema 2 ohne Abweichung. In EduKSX-Architektur RO18 nachführen | Erledigt |
| #296 | umgesetzt: Eigenschaft `export` im Manifest, Pflicht bei `elevated` und jeder Aktion ausser Lesen und Schreiben (Rollenkonzept 1.64, F128). Glossary hat kein solches Recht, Registry zwei: `student_languages.export_protected` und `student_origins.export_protected`, beide mit `export: true` (Registry #1020) | Erledigt |
| #365 | Rest umgesetzt (Rollenkonzept 1.65, F129): Auskunft mit Plattformrollen und Vorschlägen, Mustertext, Referenz ohne Leerzeichen, Prüfpunkte für Module. Punkt 3 in #563 (0.15.0), Punkt 8 in #298 (0.16.0) | Erledigt |
| #422 | Seite «Schulpräsidium» umgesetzt (Rollenkonzept 1.66, F130). Die Beurteilung der Fachperson (Frage 20) ist offen; das Issue bleibt bis dahin offen | Im Test |
| #297 | umgesetzt für den lokalen Betrieb (Rollenkonzept 1.67, F131): Meldung vor der Freigabe, Delegationen enden. Mit Ident wäre es Aufgabe von EduKSX-Ident | Erledigt |

### Freigabe für 0.15.0 (30.12.2026)

Alle Issues sind je mit eigener Kachel von Markus freigegeben; die Entscheide stehen im Issue unter «Freigabe vom 30.12.2026».
Reihenfolge für den Bau: wie in der Tabelle. Bis #426 je Issue ein Pull Request, die übrigen gemeinsam mit einem oder zwei Commits je Issue
(Wunsch von Markus vom 31.12.2026).

| Issue | Umfang und Entscheid | Status |
| --- | --- | --- |
| #515 | umgesetzt: Filter `actor_type`. EduKSX-Ident ersetzt damit die eigene Abfrage (`AuditController::operator()`) | Erledigt |
| #522 | umgesetzt: `EDUKSX_MODULES` als JSON, Systemprüfung `modules`. EduKSX-Suite setzt die Variable (EduKSX-Suite #25) | Erledigt |
| #608 | umgesetzt: Anzeige der Umgebung verbirgt Zugangsdaten in Adressen immer; unabhängig von #604. Glossary und Intranet erhalten es mit dem nächsten Core-Update | Erledigt |
| #531, #562 | umgesetzt: `microphone_paths` und `geolocation_paths`, Vorgabe gesperrt, Systemprüfung `browser_permissions`. EduKSX-AI und EduKSX-Time nennen ihre Seiten selbst | Erledigt |
| #567 | umgesetzt; am Probe-Modul (Laravel 13, SQLite) sind alle 12 Prüfungen direkt nach dem Befehl grün. In EduKSX-Architektur KONZEPT-MODULVORLAGE §4.4a nachführen | Erledigt |
| #494 | umgesetzt: Anzahl nach 60 Tagen in Systemprüfung und Lauf, einstellbar, kein Löschen; Folgenabschätzung O39 ergänzt | Erledigt |
| #426 | umgesetzt (AM36): neue Anmeldung bei jedem ersten Verknüpfen; bei Google wählt die Person das Konto ausdrücklich (Entscheid vom 31.12.2026) | Erledigt |
| #514 | umgesetzt (AM37): `Federation::receive()`; EduKSX-Ident ersetzt damit `PortalLogin::finish()` | Erledigt |
| #530 | umgesetzt: `EDUKSX_SCRIPT_POLICY`, ab Werk nur melden; jedes Modul stellt selbst auf `enforce` um | Erledigt |
| #549 | geprüft: Der doppelte Ausfall stand bisher nur im Anwendungsprotokoll, ohne eingerichtetes Sicherheitsprotokoll gar nirgends. Umgesetzt (AM38): Systemprüfung, Kennzahl, eigener Eintrag | Erledigt |
| #560 | umgesetzt (Rollenkonzept 1.68, F132), eine Migration für Module mit Servicekonten. Module melden den Beginn einer automatischen Sperre selbst und nennen `sensitive_scopes`; Sperren aus Ident wirken weiter sofort | Erledigt |
| #559 | Kürzen umgesetzt (Rollenkonzept F133), keine Migration. Betriebe mit lokalen Rollen neben Ident setzen `EDUKSX_REST_REGISTER_BACKUP_DAYS`. Zwei Personen für `--alles-ruhen`: #555 | Erledigt |
| #561 | umgesetzt (Rollenkonzept F134), Schemas auf Stand EduKSX-Architektur 0.9.0. EduKSX-Ident #230 liefert solche Einträge nur an Module mit `standards.core` ab 0.15.0; Module nennen `pupil` bzw. `relation` des Objekts | Erledigt |
| #528 | umgesetzt (Rollenkonzept F135), keine Migration, ab Werk aus. Vor dem Einschalten je Schule: Voraussetzungen nach UE13 (Fachperson, #22), eigenes Dienst-Token, Freigabe in Ident; auf test mit erfundenen Daten erproben | Erledigt |
| #484, #496 | umgesetzt nach EduKSX-Architektur BA19 und BA20, eine Migration (zwei Zahlen je Lauf). Registry und Glossary setzen die Bausteine bei Bedarf um; Höchstdauer für nicht gesperrte Konten offen (O46). In EduKSX-Architektur BA20 nachführen: Eine Ablehnung zählt nicht für die Notbremse, und Schritt 2 entfällt für das ganze Konto | Erledigt |
| #555 | umgesetzt (Rollenkonzept F136), eine Migration. Betriebe setzen `EDUKSX_COMMAND_CONTACT`, Module nehmen `operator_role` und `grant_ability` ins Manifest. §8o meint auch `anmeldemodus`, `passkey-durchsetzung`, `verknuepfungen-pruefen` und `bestandsabgleich` (F136 i, #617) | Erledigt |
| #554 | umgesetzt (Rollenkonzept F137), keine Migration. Module stellen `compareRights()` **und** `ManagedAccount::$privileged` auf `AccountRank` um; vorher erkennt der Core Rang 2 aus Rechten, die nur das Modul kennt, nicht sicher. Zu klären: Sperren von Konten aus Ident mit mehreren Organisationen (F137 j). EduKSX-Registry #532 wartet auf 0.15.0 | Erledigt |
| #516, Schritt 1 | umgesetzt (Rollenkonzept F138), keine Migration. Module mit überschriebener Ansicht `access.assignments` passen sie an. EduKSX-Ident #193 setzt `AssignmentDesk` um | Erledigt |
| #516, Schritt 2 | umgesetzt (F138 i), keine Migration. Module mit überschriebener Ansicht `access.reviews` passen sie an | Erledigt |
| #563, Schritt 1 | umgesetzt (Rollenkonzept F139), keine Migration. Module hören auf `PlatformRoleRested` und `ServicePlatformRoleEnding` | Erledigt |
| #563, Schritt 2 | umgesetzt (F139 i bis o), eine Migration (`access_platform_cutover_marks`). Module zeigen drei neue Gründe beim Moduswechsel an und passen eine überschriebene Ansicht `access.platform` an. EduKSX-Ident muss im Token `valid_from` der Plattformrolle nennen, sonst kann niemand bestätigen | Erledigt |
| #566 | umgesetzt ([Anleitung](ANLEITUNG-MANDANTENTRENNUNG.md)), nichts von selbst eingeschaltet, keine Migration. Vier Tabellen des Core bleiben ohne Richtlinie (Entscheid vom 31.12.2026). Offen: Lasttest vor dem ersten Einsatz, PgBouncer in der CI (Workflows starten ihn nicht, `PgBouncerTest` dort übersprungen) | Erledigt |
| #568 | umgesetzt mit #561: verkürzte und volle Form einer beendeten Zuweisung geben kein Recht, Suchtreffer und Profil «escola-dossier» 1.1 übernommen. Darum nicht mehr von EduKSX-Ident #230 abhängig | Erledigt |
| #585 | offene Belege auf test aus 0.14.0 und 0.15.0 (#514, #516, #530), per Kachel vom 31.12.2026 auf 0.16.0 verschoben, heute 0.22.0 | Offen |

### Zuweisungen (#429, 28.12.2026)

| Punkt | Status |
| --- | --- |
| Eigene Rollen folgen bei Enddatum und Funktionstrennung ihrer Elternkette, die Überprüfung zählt ab Beginn, Verstösse im Bestand meldet der tägliche Lauf (Rollenkonzept 1.61, F125). Keine Migration | Erledigt |
| Entscheid von Markus per Kachel: Eine vor dem 1. Juni erfasste Zuweisung, die danach beginnt, ist noch im selben Durchgang zu bestätigen; gesperrt wird sie frühestens 30 Tage nach ihrem Beginn (F125 a) | Erledigt |
| #552: Eigene Rollen unter der Systemadministration erhalten das Recht für die eingeschränkte Bearbeitung nie über die Zuordnung, Verstösse im Bestand meldet der tägliche Lauf (Rollenkonzept 1.62, F126). Freigegeben per Kachel vom 28.12.2026 (PR 564, geschlossen am 28.12.2026) | Erledigt |
| Module: auf das Ereignis `AssignmentRuleViolated` hören und die Rechteverwaltung der Schule benachrichtigen. Wer `AssignmentRules` direkt aufruft (EduKSX-Ident), gibt die eigenen Rollen als `$parents` mit, sonst bleibt die Lücke dort. Dasselbe gilt für `MappingRuleViolated` (#552). Issues mit `triage`: [Registry #728](https://github.com/MarkusKeller8200/EduKSX-Registry/issues/728), [Glossary #950](https://github.com/MarkusKeller8200/EduKSX-Glossary/issues/950), [Ident #233](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/233) | Offen |

### Passkey-Pflicht für lokale Konten (#424, 28.12.2026)

Vorgezogen per Kachel von Markus vom 28.12.2026, weil EduKSX-Time 0.2.0 darauf wartet. Merge per Kachel vom 31.12.2026.

| Punkt | Status |
| --- | --- |
| Punkte 1 und 2 des Issues: Pflicht mit Fristen, Einrichten, Wiederherstellen, Ausnahmen (Rollenkonzept 1.69, E124, F140) | Im Test |
| Version: gemeinsame 0.16.0 (Kachel vom 31.12.2026) | Erledigt |
| Module: `Accounts\PasskeyAccounts` umsetzen und binden (README, «Passkey-Pflicht für lokale Konten»); nicht mit einem echten Gerät und nicht in einem Modul erprobt | Offen |
| Punkte 3 und 4: Verknüpfen mit Passkey (PP8), Lernende (PL1 bis PL13), siehe «Freigabe für 0.18.0» | Im Test |
| Nachtrag zu PP10 in EduKSX-Architektur: Beginn der Frist und Beleg beim ersten Einrichten (F140 b, c) | Offen |
| Nach dem Release den Thread von EduKSX-Time informieren | Offen |

## Stand 0.21.0, Übergabe vom 01.01.2027

Gebaut in PR #670, #671, #673 und #675, gemergt und Issues geschlossen per Kacheln von Markus vom 01.01.2027. Nächste freie Nummern: siehe «Nacharbeiten in 0.21.0».

| Punkt | Status |
| --- | --- |
| Alle dreizehn Issues: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert (#585) | Erledigt |
| Job «module» vor dem Release: das Ergebnis steht im Pull Request «Version 0.21.0» | Erledigt |
| Module anpassen: siehe «Bruch» und «Im Modul» im CHANGELOG zu 0.21.0; mit eingerichtetem Löschregister einmal `eduksx:loeschregister --anwenden` im Wartungsmodus | Offen |
| Inhaltsregeln in einem echten Browser und in einem Modul prüfen, bevor sie blockieren | Offen |
| Regelung im Betrieb: Löschregister, Testpostfach, Debug, Auskunft (O58 bis O63) | Offen |

## Stand 0.20.0, Übergabe vom 01.01.2027

Gebaut in PR #661 (dazu #665), gemergt per Kachel und Release freigegeben von Markus am 01.01.2027. Nächste freie Nummern: siehe «Freigabe für 0.20.0».

| Punkt | Status |
| --- | --- |
| Niedrigste erlaubte Paketversionen: Untergrenze für `php-http/discovery` ergänzt (#576) | Erledigt |
| Alle Issues der Tabelle «Freigabe für 0.20.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert (#585) | Erledigt |
| Job «module» vor dem Release: in Glossary (16) und Ident (132) dieselben Fehlschläge wie mit 0.19.0; das Ergebnis der Registry steht im Pull Request «Version 0.20.0» | Erledigt |
| Module anpassen: siehe «Bruch» und «Im Modul» im CHANGELOG zu 0.20.0 | Offen |
| Erfassung besonders schützenswerter Angaben ohne Konto erst nach der Beurteilung einschalten (O55) | Offen |

## Stand 0.19.0, Übergabe vom 01.01.2027

Gebaut in PR #660, Issues geschlossen und Release freigegeben per Kacheln vom 01.01.2027. Nächste freie Nummern: siehe «Freigabe für 0.19.0».

| Punkt | Status |
| --- | --- |
| Alle Issues der Tabelle «Freigabe für 0.19.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert (#585) | Erledigt |
| Job «module» vor dem Release: in Glossary (16), Ident (132) und Registry (216) dieselben Fehlschläge wie mit 0.18.0, keine neuen | Erledigt |
| Nachtlauf: Mutationstest im Bereich Auth unter der Grenze (#662, für 0.21.0); nach 0.19.0 neu prüfen | Offen |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.19.0 | Offen |
| Senden von Ereignissen und Löschlauf erst einschalten, wenn Bekanntgaben und Fristen beurteilt sind (O51, O52) | Offen |
| Dateien des Testhosts aus dem ausgelieferten Paket nehmen (#585) | Offen |

## Stand 0.18.0, Übergabe vom 01.01.2027

Gebaut in PR #643 und #642, Issues geschlossen und Release freigegeben per Kachel vom 01.01.2027. Nächste freie Nummern: Rollenkonzept 1.73, E126, F144,
Risiko 55, AS21, O51, PROJEKTSTAND 115 (Stand 0.18.0, aktuell siehe «Freigabe für 0.19.0»).

| Punkt | Status |
| --- | --- |
| Alle Issues der Tabelle «Freigabe für 0.18.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert (#585) | Erledigt |
| Job «module» vor dem Release: in Glossary (16), Ident (132) und Registry (216) gleich viele und dieselben Fehlschläge wie vor 0.17.0, keine neuen | Erledigt |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.18.0 | Offen |
| Update-Dienst der EduKSX-Suite zu #98 | Offen |
| In EduKSX-Architektur nachführen: Status zu PP8, PL1 bis PL13, AI8 und Selbst-Hosting; privilegierte Konten von Lernenden ausgenommen (F143 b) | Offen |
| Passkey-Pflicht für Lernende erst einschalten, wenn die Fachperson Datenschutz geurteilt hat (O50) | Offen |

## Stand 0.17.0, Übergabe vom 01.01.2027

Gebaut in PR #635, Issues geschlossen und Release freigegeben per Kachel vom 01.01.2027. Nächste freie Nummern: Rollenkonzept 1.72, E125, F143, Risiko 54,
O50, PROJEKTSTAND 113.

| Punkt | Status |
| --- | --- |
| Alle Issues der Tabelle «Freigabe für 0.17.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert | Erledigt |
| Job «module» vor dem Release: in Glossary und Ident keine neuen Fehlschläge, in Registry 14: elf wegen des Prüfwegs (#626), einer wegen der neuen Störungsmeldung (#627), zwei vom Jahreswechsel in den Testdaten von Registry. Kein Fehler im Core | Erledigt |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.17.0 | Offen |
| In EduKSX-Architektur nachführen: AU4, `anmeldemodus local` in Modulen ohne Rückweg (F142 g) | Offen |
| Dauer des Rückwegs bei sehr vielen Konten gemessen (#638) | Erledigt |

## Stand 0.16.0, Übergabe vom 31.12.2026

Gebaut in PR #622 und #574, Issues geschlossen und Release freigegeben per Kachel vom 31.12.2026. Nächste freie Nummern
stehen beim Stand 0.17.0.

| Punkt | Status |
| --- | --- |
| Alle Issues der Tabelle «Freigabe für 0.16.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert | Erledigt |
| #385: Alarme auf test auslösen und Urteil der Fachperson Datenschutz (#585). Bis dahin schaltet kein Modul `EDUKSX_ALERTS` ein | Offen |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.16.0 | Offen |
| EduKSX-Glossary: `compareRights()` auf `AccountRank` umstellen (seit 0.15.0), Ansicht des Mail-Protokolls ohne `an` | Offen |
| EduKSX-Ident: eigenen Löschlauf für `ServiceAccountAudit` entfernen (`ModuleInstances`) | Offen |

## Stand 0.15.0, Übergabe vom 31.12.2026

Alle Pull Requests für 0.15.0 sind auf Auftrag von Markus gemergt, der Release ist per Kachel vom 31.12.2026 freigegeben. Nächste freie Nummern
stehen beim Stand 0.16.0.

| Punkt | Status |
| --- | --- |
| Alle Issues der Tabelle «Freigabe für 0.15.0»: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert | Erledigt |
| Fehlende Belege auf test, auch zu #514, #516 und #530: #585 (0.22.0) | Offen |
| #422: Seite «Schulpräsidium» ist enthalten; die Beurteilung der Fachperson (Frage 20) fehlt, das Issue steht in 0.22.0 | Offen |
| Weitere Befehle nach §8o (F136 i): #617; Sperren von Konten aus Ident mit mehreren Organisationen (F137 j): #618; beide in 0.17.0 umgesetzt | Erledigt |
| #566: Lasttest vor dem ersten Einsatz, PgBouncer in der CI: #619 | Offen |
| #616: Kontoverwaltung scheitert in EduKSX-Glossary (eigene Tabelle `role_requests`), gefunden im Nachtlauf nach dem Release. Korrektur mit PR #620, ausgeliefert mit 0.16.0 (Entscheid von Markus per Kachel vom 31.12.2026, kein 0.15.1) | Erledigt |
| EduKSX-Glossary überspringt 0.15.0 und wartet mit dem Update auf 0.16.0 (#616) | Offen |
| EduKSX-Ident prüft vor der Übernahme von 0.15.0 seine Antwort zur Herkunft: Beendete Zuweisungen (`expired`, `revoked`) gelten nur noch in der verkürzten Form (IA16), sonst antwortet Ident mit 404 | Offen |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.15.0; Registry stellt `compareRights()` und `ManagedAccount::$privileged` auf `AccountRank` um (Registry #532) | Offen |
| In EduKSX-Architektur nachführen: KONZEPT-MODULVORLAGE §4.4a (#567), BA20 (#496): [Architektur #502](https://github.com/MarkusKeller8200/EduKSX-Architektur/issues/502) | Offen |

## Stand 0.14.0, Übergabe vom 30.12.2026

Alle Pull Requests für 0.14.0 sind auf Auftrag von Markus vom 30.12.2026 gemergt. Nächste freie Nummern: Rollenkonzept 1.68, E124, F132,
PROJEKTSTAND 105.

| Punkt | Status |
| --- | --- |
| #296, #297, #365, #389, #398, #525, #529, #538: umgesetzt und durch automatische Tests belegt, nicht auf test ausprobiert | Erledigt |
| Fehlende Belege auf test: #585 (0.15.0) | Offen |
| Registry vor der Übernahme von 0.14.0: `export: true` bei den zwei Exportrechten im Manifest angeben (#296), sonst ist das Manifest ungültig: [Registry #1020](https://github.com/MarkusKeller8200/EduKSX-Registry/issues/1020) | Offen |
| #422: Seite «Schulpräsidium» ist enthalten; die Beurteilung der Fachperson (Frage 20) fehlt, das Issue steht in 0.15.0 | Offen |
| #86, #549, #554, #555 auf 0.15.0 verschoben | Offen |
| Module anpassen: siehe «Im Modul» im CHANGELOG zu 0.14.0 | Offen |
| Nachtrag zu RO18 in EduKSX-Architektur (#389) | Offen |

## Stand 0.13.0, Übergabe vom 26.12.2026

0.13.0 ist abgeschlossen, die nächste Version ist 0.14.0 «Erhöhter Schutz und Rechteverwaltung». Jede Beta und jeder Merge brauchen eine
eigene Kachel.

| Punkt | Status |
| --- | --- |
| Alle Issues im Test abhaken und schliessen, neue Version anlegen, Rest verschieben (Auftrag von Markus vom 26.12.2026) | Erledigt |
| Vor der fertigen 0.13.0 noch umgesetzt: #544 (Notfallkonten ohne Ident), #545 (Zugang aus dem Modul), #535 (Doku) | Erledigt |
| Fehlende Belege auf test: #546 (0.13.0), #532 (0.12.0), #465 (0.11.0), am 28.12.2026 ohne Beleg abgehakt und geschlossen (Kachel). Die Punkte sind dort als «ohne Beleg auf test» vermerkt; zeigt sich ein Fehler, eigenes Issue anlegen | Erledigt |
| 33 offene Issues auf 0.14.0 bis 0.17.0 verteilt (28.12.2026, oben); jene mit `triage` zur Freigabe vorlegen, vorher nicht bauen. 0.14.0 bis 0.16.0 sind freigegeben, 0.17.0 noch nicht | Offen |
| #528 bauen (Ident 0.4.0 seit 28.12.2026 veröffentlicht), siehe oben | Im Test |
| Passkey-Pflicht (#396) mit echtem Ident auf test erproben (Versuche in #546, ohne Beleg geschlossen); lokale Konten und Lernende in #424 | Offen |
| Glossary: `Service\ReportsModuleAccess` umsetzen (EduKSX-Glossary #821); eigene Absicherung in `CoreAccess::mayHold` ist mit #544 nicht mehr nötig | Offen |
| Nachtrag zu MX10 in EduKSX-Architektur: Notfallkonten auch ohne Ident ohne Zuweisung (F124 c) | Offen |
| #544 und #545 ohne unabhängige Datenschutzprüfung umgesetzt; beide verengen bzw. melden nur Zugang, es entstehen keine neuen Daten | Offen |

## Vorbereitung 0.12.0 (23.12.2026)

| Punkt | Status |
| --- | --- |
| Vorabversion 0.12.0-beta.1 mit #396 (Teil Ident), #413, #442, #447, #455; Freigabe per Kachel vom 23.12.2026, gilt auch für weitere Betas von 0.12.0, nicht für die fertige Version | Erledigt |
| Vorabversion 0.12.0-beta.2: Manifeststand nur für lokale Claims (F108 t), Angaben für den eigenen Abschluss (#414), beides Befunde aus dem Glossary | Erledigt |
| Vorabversion 0.12.0-beta.3: #473, #474, #475, #478, #479, freigegeben per Kachel vom 23.12.2026; auf test zu prüfen | Erledigt |
| #470: Zugangsrolle ohne Rechte (Architektur RO27, Rollenkonzept 1.47), freigegeben per Kachel vom 23.12.2026; Ruhen und Löschen führt das Modul | Erledigt |
| #481: Feste Rolle der Notfallkonten gibt ihr Recht frei (F108 p), freigegeben per Kachel vom 23.12.2026; Seite «Notfallkonto» der Registry auf test prüfen | Erledigt |
| Vorabversion 0.12.0-beta.4 mit #470 und #481 | Erledigt |
| Vorabversion 0.12.0-beta.5 mit #472, #476, #477, #485 (Rollenkonzept 1.48) und dem Abmelden nach FA8; freigegeben per Kacheln vom 23.12.2026. Zwei Migrationen sind Pflicht (`triggered_by_ids`, `resumed_at`) | Erledigt |
| Vorabversion 0.12.0-beta.6 (veröffentlicht 23.12.2026) mit #487 und #489; freigegeben per Kachel vom 23.12.2026. Module ohne Rollen aus Ident setzen `EDUKSX_FEDERATION_LOGIN_ONLY` | Erledigt |
| #489: Name und Adresse in einer zweiten Anfrage (FA8, Plan OIDC AM24); Registry und Glossary #826 setzen `OffersAccount` um | Erledigt |
| #487: Token ohne Rolle nur bei «nur Anmeldung», Ende der Sitzung bei gewechselter Organisation (OA5, OA6, AM25) | Erledigt |
| Vorabversion 0.12.0-beta.7 (veröffentlicht 23.12.2026) mit #468 und #488; freigegeben per Kacheln vom 23.12.2026. Migration `2026_12_23_000200_add_released_rights_to_access_states` ist Pflicht; Module mit Rollen aus Ident brauchen Ident ab 0.4.0-beta.5 | Erledigt |
| #488: Abgleich je Konto ohne Organisation (BA17); Glossary #820 setzt `RestsAccounts` um | Erledigt |
| #468: Rechte aus Ident nur nach der Freigabe der Schule (Rollenkonzept 1.49, E113); auf test mit einem Update des Glossary prüfen | Erledigt |
| Vorabversion 0.12.0-beta.8 (veröffentlicht 23.12.2026) mit #493 und #495; freigegeben per Kacheln vom 23.12.2026. Reihenfolge auf test: zuerst Ident, dann das Glossary mit `access_role` | Erledigt |
| #493: Zugangsrolle mit `access_role` gekennzeichnet (GR1, Rollenkonzept 1.50, E114); Ident #180 | Erledigt |
| #495: Bestandsabgleich weckt ruhende Konten bei `active` auch ohne Vermerk (`RestsAccounts::wakeResting()`) | Erledigt |
| Vorabversion 0.12.0-beta.9 (veröffentlicht 23.12.2026) mit #497; freigegeben per Kachel vom 23.12.2026. Zwei Migrationen sind Pflicht (`identity_link_block_identities`, `confirmed_by_ids`) | Erledigt |
| #497: Sperre je Identität und weitere Anlässe nach VK14 (Rollenkonzept 1.51, E115); Glossary #834, Registry | Erledigt |
| #497: nach der Freigabe nur das bisherige Konto (Architektur VK4 a, Rollenkonzept 1.52, E116) | Erledigt |
| Vorabversion 0.12.0-beta.11 (veröffentlicht 23.12.2026) mit #502: Bestandsabgleich weckt nach Schritt 2 gesperrte Konten bei `active` (`WakesMemberships`, GR11); freigegeben per Kachel vom 23.12.2026; die Registry setzt die Schnittstelle um | Erledigt |
| #504: eigene Meldung, wenn Ident kein Token ausstellt (`token_refused`, gleicher Text wie OA8) | Erledigt |
| Vorabversion 0.12.0-beta.10 (veröffentlicht 23.12.2026) mit #497 (E116) und #500; freigegeben per Kacheln vom 23.12.2026. Migration `identity_link_requests` ist Pflicht | Erledigt |
| #500: Zugang nach dem Lösen über die Kontoverwaltung, falsch verknüpftes Konto (VK4 b und d, Rollenkonzept 1.53, E117); Glossary und Registry bauen die Seite | Erledigt |
| #435, #441, #460, #462, #463, #464: kleine Punkte der 0.12.0, umgesetzt nach dem Auftrag von Markus vom 23.12.2026 («alles selber entscheiden»); auf test prüfen | Erledigt |
| #441, Schreibweise der Ziele: bleibt klein geschrieben. Kontokennungen sind UUIDs oder Zahlen (Ident), Unterschiede nur in der Schreibweise kommen nicht vor | Erledigt |
| #484: Das Modul auch bei «removed» fragen weicht von BA10 ab; nach 0.13.0 verschoben, zuerst Nachtrag in EduKSX-Architektur (`triage`) | Offen |
| #445, #446, #449, #454: Dienste mit Token von Ident (Rollenkonzept 1.54, E118); umgesetzt nach demselben Auftrag. Ab Werk aus; vor dem Einschalten in einem Modul auf test mit Ident erproben | Erledigt |
| #446 wirkt auch auf bestehende Servicekonten: Module ohne Manifest nach Schema 2 nennen ihre technischen Scopes in `technical_scopes`, sonst steht jeder Aufruf einzeln im Protokoll (betrifft Ident: Abruf des Sperrstands) | Offen |
| Vorabversion 0.12.0-beta.12 (23.12.2026) mit #435, #441, #445, #446, #449, #454, #460, #462, #463, #464; eine empfohlene Migration (Index im Protokoll der Servicekonten). Betas der 0.12.0 sind per Kachel vom 23.12.2026 freigegeben | Erledigt |
| #524: Sitzungen enden beim Zurückspielen vor Löschregister und Schritten des Moduls; Ausnahme für das ID-Token (AB1) in AM29 festgehalten. Freigegeben per Kachel vom 24.12.2026 für 0.12.0 | Erledigt |
| Vorabversion 0.12.0-beta.13 mit #524; keine Migration, keine Anpassung im Modul nötig | Erledigt |
| #494, #496: ungeklärt ruhende Konten melden; Pflichtlauf bei absichtlich nicht gesperrtem Konto (0.13.0, `triage`) | Offen |
| Glossary übernimmt die Beta (Etappe 2, #808) und prüft auf test; Migrationen von #442 sind Pflicht | Offen |
| 34 Issues geschlossen, Release 0.12.0 (Freigabe per Kachel vom 25.12.2026) | Erledigt |
| Auf test noch nicht nachgewiesene Punkte zu #454, #455, #481, #500, #502, #524, gesammelt in #532, am 28.12.2026 ohne Beleg abgehakt und geschlossen (Kachel) | Erledigt |
| #396 (Passkey-Pflicht) und #465 nach 0.13.0 verschoben; #465 seit dem 26.12.2026 in 0.14.0 | Erledigt |
| Übernahme in den Modulen: Glossary 0.24.0, Registry, Ident 0.4.0 | Offen |
| #506: Rechteübersicht der Person (Rollenkonzept 1.55, E119), Vorbau für 0.13.0; danach je Modul Texte und Seite (Issues legt der Koordinator an), Ident muss `overview_roles` kennen, bevor ein Modul ihn nennt | Erledigt |
| #508: «Mit einem anderen Konto anmelden» (Plan OIDC AM31), Vorbau für 0.13.0; auf test erproben, ob Zitadel und die Brücke `prompt=select_account` umsetzen, danach Link in den Modulen | Erledigt |
| #507: Einstieg in die Rechteverwaltung, leichte Stufe auf der Seite «Plattformbetrieb» (Rollenkonzept 1.56, E120), Vorbau für 0.13.0; auf test prüfen | Erledigt |
| #509: Rollen im Modul vergeben (Rollenkonzept 1.57, E121), Vorbau für 0.13.0; mit Ident #183 auf test erproben (Zugriffstoken als JWT, Rückkehr, Ausgänge) | Erledigt |
| #509, offene Punkte nach F121 j: Stelle «Verwaltung des Moduls» in der Rechteübersicht (EduKSX-UI #267), zweiter Faktor für die Ansicht | Offen |
| #512: Schalter aus der Umgebung lesen `off` und `no` als aus, Vorbau für 0.13.0; Freigabe bestätigt per Kachel vom 25.12.2026 | Erledigt |
| #517: Bestätigung von Schritt 2 des Bestandsabgleichs im Sicherheitsprotokoll (Plan OIDC AM32, VK4 h), Vorbau für 0.13.0; Freigabe wie #512 | Erledigt |
| #352: zwei Notfallkonten mit `eduksx:notfallkonto`, Meldung und Systemprüfung (Plan OIDC AM33, NK1 bis NK6), Vorbau für 0.13.0; auf test mit einem Modul prüfen | Erledigt |
| #352, Übernahme: Registry löst ihren eigenen Ablauf (`registry:notfallkonto`) durch den des Core ab, Glossary #202 setzt `EmergencyAccounts` um; Module mit eigener Liste `eduksx.system.checks` ergänzen `emergency_accounts` | Offen |
| #352: Bei gestörtem Protokoll geht die Notfallanmeldung ohne Eintrag, aber mit Meldung (AM33), bestätigt per Kachel vom 25.12.2026; Nachtrag zu NK4 in EduKSX-Architektur #448 | Offen |
| #352, zu klären: je Schule Personenkreis hinter den Funktionsadressen und für das Siegel | Offen |
| #95: Benutzerverwaltung (Rollenkonzept 1.58, E122), Vorbau für 0.13.0; eine Migration nur für Module, die den Zusatz nutzen; auf test mit einem Modul prüfen | Erledigt |
| #95, Übernahme: Glossary und Registry setzen `ManagedAccounts` um, fragen `mustUseLink()` bei jeder Anmeldung und `mayChangeCredentials()` vor jeder Änderung von Adresse oder Passwort, bauen Seite und Oberfläche | Offen |
| #95: F122 b bis h bestätigt per Kachel vom 25.12.2026 | Erledigt |
| #95, zu klären: je Schule Verwaltung der Postfächer und Zurücksetzen trennen (DSFA O43) | Offen |
| #518: neue Anmeldung nach unvollständiger Abmeldung (AM34), Vorbau für 0.13.0; mit echtem Ident auf test prüfen | Erledigt |
| #519: Einträge zum Lösen durch den Bestandsabgleich bleiben bis zum Ende der Sperre, höchstens zehn Jahre wie bei der Rechteverwaltung (VK4 h), Vorbau für 0.13.0; seit #557 höchstens fünf Jahre | Erledigt |
| #520, #521: Links der Registrierung aus `APP_URL`; Suchmaschinen bei nicht lesbaren Einstellungen gesperrt, Vorbau für 0.13.0 | Erledigt |
| #519: Obergrenze von zehn Jahren, weil die Sperre selbst nicht abläuft, bestätigt per Kachel vom 25.12.2026; Beurteilung der Fachperson offen (DSFA O37, O40) | Offen |
| #517 bis #521: Freigabe bestätigt per Kachel vom 25.12.2026 | Erledigt |
| #527: Rollenkonzept 1.59 (E123, F123) zum Übertritt, freigegeben per Kachel vom 24.12.2026, samt Geltungsbereich `transition_case` für Fall C; Schemas auf dem Stand EduKSX-Architektur 3e0dea9 | Erledigt |
| #528: Übergabe lokaler Rollen an Ident (Architektur §8n), freigegeben per Kachel vom 24.12.2026; Schema liegt vor (`access-proposals`), gebaut mit 0.15.0 | Im Test |
| PR 513 (Vorbau 0.13.0) gemergt am 25.12.2026 | Erledigt |
| Vorabversion 0.13.0-beta.1 (veröffentlicht 25.12.2026; Freigabe per Kachel, gilt nur für diese Beta) | Erledigt |
| #536: Composer in der CI wiederholt gedrosselte Downloads und nutzt einen Zwischenspeicher (`.github/actions/abhaengigkeiten`), freigegeben per Kachel vom 25.12.2026. Scheitert `tests` auf `main` doch an einem Download: Lauf neu starten, danach auch `release` | Erledigt |
| #386: Nachtlauf teilt die Mutationstests nach gemessener Laufzeit, je Mutation laufen nur die Tests, die ihre Zeile abdecken (`docs/TESTEN.md`), freigegeben per Kachel vom 25.12.2026 | Erledigt |
| 0.13.0-beta.1 in den Modulen übernehmen: Glossary und Registry umgestellt (25.12.2026), Ident folgt nach der fertigen 0.4.0 | Offen |

## #455: Ident-Konto beim Verknüpfen anzeigen (23.12.2026, für 0.12.0)

| Punkt | Status |
| --- | --- |
| `eduksx.federation.link_label`, `FederatedLogin::pendingLabel()` und `cancel()`, Plan OIDC §11 AM18 | Im Test |
| Auf test prüfen: Zitadel nennt die Adresse nur mit «User Info inside ID Token»; was der Schalter sonst ins Token legt | Offen |
| Glossary #808: Einstellung, Anzeige auf der eigenen Seite, Zweck in der Datenschutzangabe | Offen |

## Lokale Zuweisungen neben Ident: #442 (23.12.2026)

Freigabe Markus per Kachel vom 22.12.2026. Rollenkonzept 1.45 und 1.46 (E108, F108), EduKSX-Architektur §8h (RO25). Plan:
[PLAN-442](plan/PLAN-442-LOKAL-NEBEN-IDENT-2026-12.md). Version 0.12.0.

| Punkt | Status |
| --- | --- |
| Erster Teil: Quelle je Sitzung, Stand je Quelle, Ruhen, Übergang, Vergabe, Seiten «Rechte» | Erledigt |
| Merge nach der fertigen 0.11.0 und PR 423 (beide auf main), freigegeben per Kachel vom 23.12.2026; danach Glossary informieren (Paket A) | Erledigt |
| Zweiter Teil (F108 m bis s, PR 450): Ruheregister, feste Rolle der Notfallkonten, Rechteverwaltung über Ident, verantwortliche Person der Servicekonten | Erledigt |
| Entwicklungsdatenbanken: Die Migration `2026_12_23_000200` ist seit 0.12.0 veröffentlicht und unverändert. Nur eine Datenbank mit einem Stand von PR 450 vor dem Merge ist neu aufzubauen | Erledigt |
| Aufbewahrung und Kürzen des Ruheregisters (F109, DSFA O35): umgesetzt mit #559, Frist ZU PRÜFEN | Im Test |
| Sperre verfügt oder automatisch (F110, EduKSX-Architektur #337, `triage`) | Offen |
| #447: Hinweis im Rollenkonzept zu `administration.clerk` und Daten von Lernenden (Architektur MX20), freigegeben am 22.12.2026 | Erledigt |

## #396 (Teil Ident) und #413 (22.12.2026, für 0.12.0)

Plan, Entscheide und Prüfung: [PLAN-396](plan/PLAN-396-passkey-pflicht-2026-12.md). Branch `claude/project-thread-nbx0br`.
Gemergt mit PR 423.

| Punkt | Status |
| --- | --- |
| #396 Teil Ident: Durchsetzung mit Stand `off`, `ready`, `on` (PM1 bis PM8), ab Werk aus | Im Test |
| #413: Stand im Steckbrief, Rückfall nach 7 Tagen, 503 bei Lesefehler (PD1 bis PD3, PD10, PD12) | Erledigt |
| SP17: Quellrolle bei Servicekonten, Schemas nachgeführt | Im Test |
| Erprobung mit dem Anmeldedienst (EduKSX-Ident #118: T1, T2, T8; #402: G1), vorher ausserhalb von test nicht einschalten | Offen |
| #424: lokale Konten (PP2 bis PP11), Verknüpfung mit Passkey (PP8) und Lernende (PL1 bis PL13) umgesetzt | Im Test |
| Module: Glossary #800, Registry #435 (Resolver, Listener, Anzeige, Migration); Konzept: EduKSX-Architektur #317 (PM7) | Offen |

## Vorbereitung 0.11.0 (22.12.2026)

| Punkt | Status |
| --- | --- |
| #418: abgekündigte Unix-Zeit beim zweiten Faktor entfernt (F100 e), PR 420 gemergt | Erledigt |
| #352, #95, #86, #365, #386, #98 in den Meilenstein «0.13.0 – Notfallkonten und Benutzerverwaltung» verschoben (Kachel 22.12.2026); Glossary #202 wartet auf #352 | Erledigt |
| Vorabversion 0.11.0-beta.1 (Freigabe Markus, Kachel 22.12.2026) | Erledigt |
| #404 abgehakt und geschlossen (Kachel 22.12.2026) | Erledigt |
| Vorabversion 0.11.0-beta.2 mit #414, #415, #417, #419 (Freigabe Markus, Kachel 22.12.2026) | Erledigt |
| #428 (Halt erfasst Anmeldungen über Ident): Einträge tragen die Organisation; ohne Organisation kein Halt einer Schule (Kachel 22.12.2026). Nachtrag im Konzept: EduKSX-Architektur #322 | Erledigt |
| #427 (eigener zweiter Faktor, `eduksx.step_up.own_factor`), PR 433; #434 (Auskunft nennt den Umfang), PR 440, O31 bestätigt die Fachperson Datenschutz | Erledigt |
| Vorabversion 0.11.0-beta.3 mit #379, #427, #428, #431, #434 (Freigabe per Kachel 22.12.2026) | Erledigt |
| #439 (Organisation bei der Anmeldung anfordern oder fest vorgeben), Plan OIDC §11 AM11/AM12; Registry #432 wartet darauf. Grenze bei Personen mit mehreren Organisationen: AM12, Weg klärt EduKSX-Architektur | Erledigt |
| #453 (höchstens eine Verknüpfung je Konto und Anbieter; Lösen und Freigeben), Plan OIDC §11 AM13 bis AM16; vor der fertigen 0.11.0. Seite zum Lösen liefert das Modul | Erledigt |
| #456 (Abmelden bei Ident ohne Rückfrage), Plan OIDC §11 AM17 | Erledigt |
| #458 (Maskierung auch für Ausnahmen im Kontext) | Erledigt |
| #459 (gescheiterte Bestätigung nur einmal im Protokoll) | Erledigt |
| Vorabversion 0.11.0-beta.4 mit #439 (Freigabe per Kachel 22.12.2026) | Erledigt |
| Vorabversion 0.11.0-beta.5 mit #453, #456, #458, #459 (Freigabe per Kachel 23.12.2026) | Erledigt |
| Glossary auf test mit 0.11.0-beta.5 geprüft: #401, #402, #405, #415, #456 belegt | Erledigt |
| 17 Issues geschlossen, Release 0.11.0 (Freigabe per Kachel 23.12.2026) | Erledigt |
| Auf test noch nicht nachgewiesene Punkte, gesammelt in #465, am 28.12.2026 ohne Beleg abgehakt und geschlossen (Kachel) | Erledigt |
| Übernahme in den Modulen: Glossary #778, Registry #420; PR 423 (#396) und PR 450 (#442) sind auf main | Im Test |
| Weitere Folgepunkte: #455 (Name des Ident-Kontos, freigegeben), #460 (Zustände nach Wiederherstellung), #464 (Organisation für die Anzeige), #445, #446, #449, #454 | Offen |

## Protokollmenge bei fachlichen Plattformrechten: #379 (22.12.2026)

Entscheid Markus per Kachel vom 22.12.2026: «Alle fachlichen Plattformrechte». Rollenkonzept 1.42 (E105, F105),
EduKSX-Architektur #321 (RO23). Plan: [PLAN-379](plan/PLAN-379-protokollmenge-2026-12.md).

| Punkt | Status |
| --- | --- |
| Gleiche erlaubte Zugriffe je Person und Recht 60 Minuten zusammenfassen (`Access\AllowedRepeats`) | Erledigt |
| Zähler verfallen auch beim Löschen von Kennungen aus Ident | Erledigt |
| Prüfungen nur für die Anzeige getrennt (#431): `AccessGates::shows()`, Rollenkonzept 1.44 (E107, F107), PR 438 gemergt | Erledigt |
| Module: Knöpfe und Menüpunkte auf `shows()` umstellen (Glossary #804, Registry #437, `triage`) | Offen |
| #379 und #431 abhaken und schliessen, sobald ein Modul die nächste Beta auf test nutzt (Kachel 22.12.2026) | Offen |
| Rollenkonzept 1.43 (E106, F106) zu #428, EduKSX-Architektur #322 (RO24, geschlossen) | Erledigt |
| Folge-Issues: Zweck beim Lesen durch die Schule (#436, umgesetzt für 0.16.0), Protokoll einer gelöschten Organisation (#437, umgesetzt für 0.18.0) | Im Test |
| Glossary: Auflage 79 abschliessen, dann Rollenmodell auf test einschalten (Glossary #682) | Offen |

## Ident-Anbindung der Module: #414, #415, #417, #419 (22.12.2026)

Auftrag Markus vom 22.12.2026 (Core vollständig umsetzen). Datenschutzprüfung in zwei Durchgängen, Auflagen eingearbeitet;
Plan und Entscheide in [PLAN-OIDC-CLIENT-2026-12.md](PLAN-OIDC-CLIENT-2026-12.md) §11.

| Punkt | Status |
| --- | --- |
| #419: `Federation::startLink()` und `start(…, freshLogin: true)` | Erledigt |
| #414: `ProvisionsWithProfile` mit Zuweisung, unbestätigte E-Mail-Adresse kommt nicht an | Erledigt |
| #415: Back-Channel-Logout, Schalter ab Werk aus | Erledigt |
| #417: Zugriffstoken von Ident für Dienste, Schalter ab Werk aus | Erledigt |
| Ident: Brücke stellt für Dienste `scope` und `actor` = `service` aus, Back-Channel-Adresse je Modul eintragen | Offen |
| Auf test mit Zitadel erproben, bevor ein Modul `backchannel_logout` oder `service_accounts.ident` einschaltet | Offen |

## #409 und #410 (22.12.2026, Freigabe Markus)

PR 416 gemergt, beide Issues geschlossen.

| Punkt | Status |
| --- | --- |
| #409: Claim-Zustand entsteht nach dem Abmelden während einer Erneuerung nicht neu; jedes nicht verwendete Refresh-Token wird widerrufen, auch aus einer Antwort ohne ID-Token und bei unerwarteten Fehlern | Erledigt |
| #409 Punkt 3: Bei Sperre oder Löschung über Ident löscht der Core nur den Zustand, die Ungültigkeit des Tokens ist Sache von Ident (`docs/PLAN-OIDC-CLIENT-2026-12.md` §10, P221-9) | Erledigt |
| #410: Ein zweiter Halt übernimmt die Vormerkung; beim Aufheben geht sie auf die verbleibenden Halte über | Erledigt |
| Auf test prüfen, ob Zitadel nach Sperre und Löschung keine Tokens mehr ausstellt (P221-9, Ident `docs/BETRIEB.md` §13) | Offen |

## #404 und #405 (22.12.2026, Freigabe Markus)

Branch `claude/project-thread-1kvfoy`. Datenschutzprüfung des Codes: «mit Auflagen», nichts Blockierendes.

| Punkt | Status |
| --- | --- |
| #404: Migration `2026_12_22_000100` ergänzt `clear_erasable`, `target_salt` und den Index auf das Ziel; `000500` und `000800` legen sie bei anderer Reihenfolge selbst an; Leeren ohne `erased_at` bricht nicht ab | Erledigt |
| #405: Refresh-Token, das der Core nicht behält, wird widerrufen (Bestätigung, Anmeldung, Erneuerung) | Erledigt |
| Widerruf auch in Randfällen (gleichzeitiges Abmelden, Antwort ohne ID-Token), Verhalten von Ident bei Sperre: #409 | Erledigt |
| Vormerkung zum Leeren geht bei einem zweiten Halt verloren: #410 | Erledigt |
| Auf test prüfen, ob der Widerruf bei Zitadel nur das neue Token trifft (Testliste #405) | Offen |

## #402 (22.12.2026, Freigabe Markus)

Plan und Prüfung: [PLAN-402](plan/PLAN-402-faktor-ueber-amr-2026-12.md). Branch `claude/project-thread-csltam`.

| Punkt | Status |
| --- | --- |
| Zweiter Faktor von Ident über `amr` statt `acr`, im Claim-Zustand nur das Ergebnis; `ProviderFactor::passkey()` als Beleg für #396 | Erledigt |
| Erprobung auf test: `amr` und `auth_time` im Token (T1), neue Sitzung bei `prompt=login` (G1); vorher `second_factor` für Ident ausserhalb von test nicht einschalten | Offen |
| Merkmal «unter der Pflicht» (PP-O6): Nachtrag in EduKSX-Architektur, danach #396 | Offen |

## #401 (22.12.2026, Freigabe Markus)

| Punkt | Status |
| --- | --- |
| Zeitplan übergibt Schalter im Befehl (`eduksx:mailprotokoll --prune`) statt als `['--prune' => true]`; elf Einträge, darunter alle Löschläufe | Erledigt |
| `tests/Feature/Console/ZeitplanTest.php`: alle geplanten Befehle nehmen ihre Angaben an; fällige Einträge (Mail-Protokoll, Protokollpakete, Zwischenstände von Sicherungen) werden entfernt | Erledigt |
| Log des Zeitplans auf test ansehen, sobald ein Modul Core 0.11.0 nutzt | Offen |
| Brücke in `routes/console.php` des Glossary entfernen, mit dem Umstieg auf Core 0.11.0 (Glossary #778) | Offen |

## #380, #393, #394, #395 (22.12.2026, Freigabe Markus)

| Punkt | Status |
| --- | --- |
| #380: `SpamGuard` behandelt das leere Honeypot-Feld als leer, auch wenn Laravel es in `null` umwandelt | Erledigt |
| #394: Abschnitt «Kommt als Nächstes» in `site/versionen.html`, ergänzt mit PR #399 | Erledigt |
| #395: Nachtlauf vom 21.12. rot nur wegen #394; Nachtlauf vom 22.12. auf `30bd1ba` grün | Erledigt |
| #393: Release-Meilenstein 0.11.0 trägt einen Kurztext, Nachprüfung ohne Abweichung | Erledigt |
| Glossary mit Core aus `main`: Kontolöschung verlangt die Migration `2026_12_21_000200` des Sicherheitsprotokolls; beim Umstieg auf Core 0.11.0 veröffentlichen (Job `module` im Nachtlauf rot, hält den Lauf nicht auf) | Offen (Glossary #778) |

## #391 und #397 (21.12.2026, Freigabe Markus)

Rollenkonzept 1.41 (E103, E104, F104). Branch `claude/project-thread-qmho7t`.

| Punkt | Status |
| --- | --- |
| #391: Zugangscode aus dem Brief nur mit Einmalcode je Sitzung (`verifyAccessCode()`, `redeem(..., $challenge)`, Migration `2026_12_21_000100`), Sperre für beide Codes, Musterinformation Variante B, Folgenabschätzung Risiko 6/O6 | Im Test |
| #391 Punkt 1: zweiter Kanal E-Mail oder SMS (Kachel 21.12.2026), `SECOND_FACTOR_CHANNELS` eingeengt | Im Test |
| #391 Punkt 2: eine Adresse je Zugang, nur im Modul, gelöscht mit dem Ende des Zugangs (E103 e, Kachel 21.12.2026) | Im Test |
| #391 Punkt 3: ohne E-Mail und SMS Einmalcode der Verwaltung persönlich oder am Telefon (`handoverCode()`, `redeemHandover()`, E103 f) | Im Test |
| #391: Registry #322 über den Bruch informieren (zwei Schritte statt Zugangscode allein) | Offen |
| #397: `Access\AccountReferences` (Ersatzreferenz in der Rechteverwaltung), Referenzen im Sicherheitsprotokoll mit Salz (Migration `2026_12_21_000200`); F39, F57, O4, O11, Risiko 17 nachgeführt | Im Test |
| F104 c: physische Löschung in Sicherungen und Replikaten; Kontokennungen in Tabellen der Module; übrige Core-Tabellen mit #398 umgesetzt | Offen |

## Version 0.9.0 in Arbeit (17.12.2026, Auftrag Markus)

Alle offenen Issues liegen im Meilenstein 0.9.0. Freigegeben sind die Etappen des Rollenkonzepts (#148, #156, #157,
#149, #152–#154), #86 und seit 17.12.2026 per Kachel #173, #159, #191, #178, #146. Die übrigen zwölf `triage`-Issues
(#93–#98, #176, #184, #185, #187–#189) bleiben ohne Freigabe; solange sie im Meilenstein offen sind, legt `release.yml`
kein 0.9.0 an.

| Punkt | Status |
| --- | --- |
| #343 (Architektur RO16, PP1–PP12): `Access\PlatformAudit`, feste Rechte `access.platform_audit.*`, Rolle `platform_information_security`, Zweck und Geschäftsnummer, Karenz 12 Monate, Auskunft zu zweit, Meldung `PlatformAuditReported`, Merkmal `organization_invalid`, Auskunft mit Plattformrollen; ab Werk aus (`EDUKSX_PLATFORM_AUDIT_ENABLED`). Offen: Folgenabschätzung Risiken 37, 38, 40 im Test, O27, O28; Rollenkonzept Version 1.34 (F96, Sammel-PR 364) | Im Test |
| #310: Bestandsabgleich mit Ident (`eduksx:bestandsabgleich`, `Events\IdentReconciliation`, `Federation\AccountReconciliation`), zwei Schritte, Notbremse, Stand-Kennung, Pflichtlauf nach dem Zurückspielen, Systemprüfung, Kennzahlen; ab Werk aus. Offen: Löschung bei `unknown` (`delete_unknown`) erst nach Klärung der Stabilität der Subjekte in Zitadel (Konzept §4.4, Auflage C10); Module müssen `AccountReconciliation` umsetzen und `isSuspended()`/`loginBlocked()` bei Sitzung und «Angemeldet bleiben» prüfen; Ident #91/#84 vor dem Einschalten | Im Test |
| #317 (F89, Version 1.29 nach Merge von 1.28): `Security\Disclosures`, Pflichtangaben je Bekanntgabe; Plan und Auflagen P1–P8 in der Datenschutzprüfung. Offen: Durchsetzung über Manifest `audit` (Etappe 2c), Auskunft nach Referenz (O15, #299) | Im Test (PR 328) |
| #326 (E87–E89, F88): fachliche Plattformrolle mit leichter Stufe der Vergabe (`functional_platform_roles`, `PlatformAssignments::grant()`/`sight()`, Ereignis `PlatformRoleGranted`, Migration `2026_12_18_002000`, `StrictSchema::replaceChecks()`). Grundrechte des Kontos und selbst gegründete Organisation stehen nur im Konzept (E89; Umsetzung im Modul). Offen: F88 a–h | Im Test |
| #314 (E80): `GuestAccess` weist Rollen von Lernenden ab, Bestand wird im täglichen Lauf widerrufen. #315 (E81): erlaubte Zugriffe mit `sensitive`-Rechten als `access.decision.sensitive`, 5 Jahre. Status von E80/E81 in KONZEPT-ROLLEN «Entscheide 1.24» nachführen (Nummern über den Koordinator) | Im Test (PR 322) |
| #316: Notfallzugriff im neuen Rollenmodell (`Access\EmergencyGrants`, `AccessCheck::decideEmergency()`, Recht `access.emergency.review`, Tabelle `access_emergency_grants`, Ereignis `EmergencyGrantChanged`); altes `EmergencyAccess` veraltet. Datenschutzprüfung des Codes «unbedenklich mit Auflagen», Code-Auflagen A1–A4, A6–A8 eingearbeitet (Index für einen laufenden Zugriff, Entzug der Startrolle im Minutenlauf, Export in jedem Teil des Namens, Protokoll bei abgewiesenem Ende). Offen: Ersatz, wenn das Präsidium nicht besetzt ist (Q11, **OFFEN**); optionaler Geltungsbereich im Umfang (Q6); `access.emergency.review` nie zusammen mit Vergaberechten auch bei eigenen Rollen (Q1); Befristung des alten `EmergencyAccess` und Ausschluss beider Wege (Q14, A5); Sichtung mit Ident prüft das Modul (`$authorized`, Step-up?); Seite für die Sichtung; Rollenkonzept 1.30 (E90, F90 a–h) | In Arbeit |
| #195: Schlussprüfung des Rollenkonzepts (Stand 1.22) durch den `privacy-reviewer`, Urteil «unbedenklich mit Auflagen»; eingearbeitet als Version 1.24 (E79–E81), offene Punkte mit Status im Abschnitt «Entscheide 1.24». #293: E77 d, m, q, r verweisen auf DB-Standard B2b. #303: Recht `<ressource>.restrict_processing` für die eingeschränkte Bearbeitung (E84) | Im Test |
| #282: Eigenschaft `elevated` im Code (Manifest, Zugriffsprüfung, Gate mit `AccessRecord`, Protokoll mit Referenzen der Datensätze, Matrix, Inspektor). Offen: E77 p (Wechsel der Einstufung, Meldung an die Organisation) und s (auffällige Zugriffe, **ZU PRÜFEN**); Status in KONZEPT-ROLLEN «Entscheide 1.22» nachführen | In Arbeit |
| #211: Feldgruppe «erhöhter Schutz» im Rollenkonzept (Version 1.22, E77): Eigenschaft `elevated`, nicht vererbbar, Delegation ab Werk aus. Umsetzung im Code: #282 (`triage`). Vorgaben an die Module (Sperrvermerke, Ressourcenschnitt): EduKSX-Architektur #247 (`triage`). Danach #195: Schlussprüfung des ganzen Konzepts durch den `privacy-reviewer` | Im Test |
| #173: Etappen-Issues (Core 148, 156, 157, 149, Ident 36, Registry 322) tragen den Abschnitt «Ergänzung Rollenkonzept 1.3 bis 1.6» | Im Test |
| #146: Nachtlauf «module» rot, weil Registry (`SitemapTest`, Registry #381) und Glossary (`EDUKSX_EVENTS_SOURCES`, Glossary #717) 0.9.0 noch nicht übernommen haben; im Core nichts zu korrigieren | In Arbeit |
| #178: `tests.yml` überspringt reine Doku-Änderungen | Im Test |
| #241 und #243: `docs/VORLAGE-RECHTSGRUNDLAGENANALYSE.md` und `docs/MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md` (Vorabkontrolle O3, O6); #242 `docs/MUSTERINFORMATION-PROTOKOLLIERUNG.md` nach #157 (Zugriffsprotokoll R43) | Im Test |
| #148, erster Teil: `RoleCatalog`, `ScopeTypes`, `AccessManifest` (Schema 2 prüfen, noch nicht durchsetzen), Festlegungen F1–F8 im Konzept | Im Test |
| #148, zweiter Teil: Claim `eduksx_roles` v2 lesen und prüfen (`RoleClaim`, `ClaimEntry`, `InvalidRoleClaim`); noch nicht an die Zugriffsprüfung angeschlossen | Im Test |
| #148, vierter Teil: Verträge für Einzelprüfung, Abfrageeinschränkung und Erklärung (`AccessCheck`, `AccessRequest`, `AccessDecision`), Quelle der Geltungsbereiche, Auflösung mit Vererbung je Recht (`AccessResolver`), Claim und Sperrstand angeschlossen | Im Test |
| #148, fünfter Teil: Gates von Laravel für Schema 2 (`AccessGates`, `AccessScoped`, F8) | Im Test |
| Plattformkontext festgelegt (Kacheln 18.12.2026, Konzept 1.11): eigener Claim `eduksx_platform` (E61), eigener Sperrstand der Plattform (E62); Schemas in `spec/v2` (Architektur #218); im Core `PlatformClaim`, `AccessCheck::decidePlatform()`, Sperrstand unter `AccessState::PLATFORM`, Gates (F9) | Im Test |
| Token nur mit Plattformrollen (E63, Kachel «Schema lockern»): Schema über EduKSX-Architektur #225 gelockert und im Core übernommen (`RoleClaim` weist ein Token ohne `eduksx_roles` ab) | Im Test |
| Datenschutzprüfung des Plattformkontexts («unbedenklich mit Auflagen»): Code-Auflagen behoben (F9, F10, Konzept 1.12) | Im Test |
| Plattformkontext: keine Gäste (E64), Plattformrechte mindestens privilegiert mit Step-up, Servicekonten ausgenommen (E65); Konzept 1.13 | Im Test |
| Protokoll der Plattformzugriffe (mit dem Zugriffsprotokoll der Etappe 2c, #157) | Offen |
| #148/#159: Zwischenspeicher der Herkunft (E53), `Access\AccessOrigin`; Auflagen der Datenschutzprüfung im Code behoben (nur Geltungsbereiche vorgehalten, erneute Prüfung je Treffer, Gastsitzung, eigener Cache-Store) | Im Test |
| Herkunft bei veraltetem Sperrstand: keine Herkunft (E66, Konzept 1.14) | Im Test |
| Zuweisung, die im Claim nur als Verweis steht; vorgehaltene Geltungsbereiche im Abrufprotokoll von Ident | Offen |
| #148: Freigabe nur bei der Zuweisung (E67); Protokollpflicht in der Prüfung, `Access\AccessAudit` (E68, Konzept 1.15) | Im Test |
| Abschlussprüfung 2a durch den privacy-reviewer: «unbedenklich mit Auflagen»; Auflagen im Code behoben (Protokolleintrag mit Referenzen, frühe Ablehnungen im Protokoll) | Im Test |
| Vertrag des Protokollschreibers, Exporte immer `audit`, Sichtbarkeitsprüfungen (mit 2c, #157) | Offen |
| #176: Folgenabschätzung zum Rollenmodell (`docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md`, 23 Risiken, offene Punkte O1–O11 für Fachperson und Datenschutzbeauftragte) | Im Test |
| #244: Unterlagen für die Vorabkontrolle als Entwurf (`docs/vorabkontrolle/`: Formular, ISDS-Konzept, Fragen F1–F3), ein Paket mit Ident | Im Test |
| #244: offen bleiben das Original des Formulars (Aufbau vergleichen), die Abschnitte für Betrieb und Organ im ISDS-Konzept, die Folgenabschätzung von Ident (Ident #68) und die Ausserbetriebnahme im Konzept | Offen |
| #149 (Etappe 5): Zugang ohne Konto, `Access\GuestAccess` und `Access\GuestSession`; Code auf Anforderung (E70) und Zugangscode (E71), Konzept 1.17 (EduKSX-Architektur #233) | Im Test |
| #149: Umstellung von Registry auf den Baustein (Registry #322); Claim eines Gastes im lokalen Betrieb (`LocalClaim::forGuest()`, #156) | Offen |
| #156 (Etappe 2b), erster Teil: `Access\Assignment`, `Access\AssignmentRules` (reine Regeln der Vergabe, F11–F13) | Im Test |
| #156, zweiter Teil: `Access\Assignments` (Tabelle `access_assignments`; erfassen, genehmigen, sperren, entziehen; letzter Organisations-Admin beim Entzug geschützt; F14–F16) | Im Test |
| #156: Der letzte Organisations-Admin lässt sich sofort sperren, mit Meldung (E69, Konzept 1.16; Ereignis `LastOrgAdminSuspended`) | Im Test |
| #156, dritter Teil: Vergabebefugnis (`Access\AccessAdministration`, `Access\GrantAuthority`; R26, E26, E27, E36), Befehl `eduksx:erster-admin` (F18–F21) | Im Test |
| #156: Sind alle Organisations-Admins gesperrt, entsperrt das Schulpräsidium, sonst der Betrieb mit `eduksx:admin-entsperren` und Auftragsreferenz (E72) | Im Test |
| #156, vierter Teil: `Access\LocalClaim` (lokaler Claim aus Zuweisungen, Gastsitzungen über `forGuest()`; F23) | Im Test |
| #156, fünfter Teil: Rollen und Konten sperren (`Access\AccessLocks`, R37), Überprüfung zum Schuljahreswechsel (`Assignments::review()`, `Access\AssignmentReview`, Befehl `eduksx:zuweisungen-pruefen`; E28, E37, E48; F25–F29) | Im Test |
| #156 / Ident #36: Mit Ident sperrt der Core nur die Rollen, die Ident im Sperrstand nennt; die Rollen unter einer gesperrten Rolle muss Ident mitnennen (F26) | Offen |
| #156: lokal noch ohne Wirkung sind Zuweisungen mit `pupil`/`relation` und Servicekonten (F24; Quellrolle für Servicekonten über EduKSX-Architektur klären) | Offen |
| #156, sechster Teil: sensibel aus dem Manifest (`AssignmentRules::sensitive()`, E43), Delegation (`Assignments::delegate()`; E30, R36; F30–F32) | Im Test |
| #156: E73 (Delegation erst nach Bestätigung durch eine zweite Person mit `access.delegations.manage`) ist umgesetzt und von Markus am 18.12.2026 per Kachel bestätigt | Erledigt 🟢 |
| #156, siebter Teil: lokale Herkunft (`LocalClaim::origin()`, `AccessOrigin` im lokalen Betrieb; F33) | Im Test |
| #157 (Etappe 2c), erster Teil: `Access\RoleMapping` (reine Regeln der anpassbaren Zuordnung, Wirkungsanalyse; F40, F41) | Im Test |
| #157, zweiter Teil: `Access\RoleMappings` (Versionen der Anpassung je Organisation, Freigabe, Veröffentlichung; Tabelle `access_mappings`; F42–F44) | Im Test |
| #157, dritter Teil: Lebenszyklus des Moduls (`Access\ManifestRelease`, `Access\ManifestReleases`, Befehl `eduksx:manifest-freigeben`, Tabelle `access_manifest_releases`; R28, R29, E39, E46; F45–F47) | Im Test |
| #188, erster Teil (K1, K2, K7): `SecurityLog::step()` mit Ziel und Ergebnis, Hash-Version 2, `Actor::console()`; Plan K1–K8 mit fünf offenen Entscheiden liegt als Kachel bei Markus | Im Test |
| #188, zweiter Teil (K4, K5, K8; Entscheide 18.12.2026): Fristen je Kategorie, leere Hülle (DB-Standard A7a, EduKSX-Architektur #238), Halt auf Auswahl (`Security\SecurityHolds`), Vergessen, Löschnachweis; F76–F80. Datenschutzprüfung «unbedenklich mit Auflagen», Code-Auflagen eingearbeitet. Merge erst nach dem Nachtrag in EduKSX-Architektur | Im Test |
| #188, dritter Teil (K3, K6): `Security\SecurityLogReader`, `Access\AuditLog` (Lesen, Auskunft, Export mit `access.audit.export`, E75), `AccessAudit::toSecurityLog()` (R43); F81. `2c` steht in `umgesetzt` | Im Test |
| #188, Seite «Protokoll» der Rechteverwaltung (`Http\Controllers\AccessAuditController`, Ansicht `access/audit`, Adresse `protokoll`): Liste, Auskunft zu einem Konto, Export mit zweitem Faktor; F82 | Im Test |
| #188, Entscheide 18.12.2026: Halt endet nach 5 Jahren und wird nach 30 Tagen Überfälligkeit gemeldet (`SecurityHolds::expire()/escalate()`, Ereignis `SecurityHoldOverdue`); gleiche Ablehnungen je Stunde ein Eintrag (`AccessAudit::flushDenied()`); F78 b, F81 d | Im Test |
| #188, letzter Teil: Halt mit eigenem Recht `access.audit.hold` und Bestätigung durch eine zweite Person (`Access\AuditHolds`, Tabelle `security_hold_requests`, Seite «Halt» unter `protokoll/halt`); E76, F83, Konzept 1.21 | Im Test |
| #287 und EduKSX-Architektur #250: Frist ab dem Ende für Zuordnung, Stand des Manifests und eigene Rolle; Einträge zum Halt bis zu dessen Ende und danach 12 Monate (Kategorie `holds`); F77 b, F83 b und d | Im Test |
| #292 und EduKSX-Architektur #254: Plattformrollen ohne Ident (`Access\PlatformAssignments`, `LocalClaim::forPlatform()`, Befehl `eduksx:plattformbetrieb`), Übernahme bestehender Rollen als Vorschlag (`Access\RoleProposals`, Befehl `eduksx:rollen-uebernehmen`), `docs/ANLEITUNG-ROLLENMODELL.md`. Datenschutzprüfung: «unbedenklich mit Auflagen», zehn Code-Auflagen eingearbeitet. Seite: siehe #321. Offen: Auskunft und Löschung je Konto in beiden Tabellen (Abfrage nach `subject` und den `*_by_id`-Feldern); Auftragsreferenz von `eduksx:erster-admin` lässt noch Leerzeichen zu (`RoleRequest::REFERENCE_PATTERN`); Folgenabschätzung nennt die neuen Tabellen noch nicht; Nachtrag im Rollenkonzept (Version 1.25, E82, E83) | Im Test |
| #321: Seiten «Plattformbetrieb» (`Http\Controllers\AccessPlatformController`, Adresse `plattform`) und «Vorschläge» (`AccessProposalsController`, Adresse `vorschlaege`) der gemeinsamen Rechteverwaltung; der Core prüft den frischen zweiten Faktor selbst. Rollenkonzept Version 1.27 (F86). Offen: F86 a–e, F84 b–d und F85 a, b als Kacheln | Im Test |
| #334: Seite «Plattformbetrieb» ohne Organisation (`AccessAdmin::account()`), gleiche abgewiesene Aufrufe je Zeitfenster ein Eintrag mit Anzahl (`AccessAudit::deniedOnce()`); Seite «Vorschläge» bleibt ohne frischen zweiten Faktor (Entscheide 18.12.2026 zu F86 b, d, e). Rollenkonzept Version 1.31 (E91, F91). Offen: F91 a–c, F86 a, c | Im Test |
| #330: Offene Punkte der eingeschränkten Bearbeitung entschieden (E93, Rollenkonzept 1.32): Reihenfolge der Prüfung, gestufte Fristen, Schulpräsidium mit Ident (EduKSX-Architektur DB-E30, RO15); F87 a und b umgesetzt (PR 342); Folgenabschätzung ergänzt (Risiken 29 bis 34, O20 bis O22). Offen: Umsetzung in #338 (nach 0.9.0), #339 und EduKSX-Ident #102 (nach Ident #36), Rest zu F87 b in #340 | Im Test |
| #340: Sperrfrist des Schulpräsidiums erkennt weitere Entzugswege (`Access\RestrictionWithdrawals`, Tabelle `processing_restriction_watch`, Spalte `superseded_at`): Manifest-Freigabe, Schalter der Zuordnung, Änderung der Rechte im Manifest, Ablauf einer Zuweisung; Unix-Zeit für den zweiten Faktor abgekündigt (entfällt mit 0.11.0); F100, Rollenkonzept 1.37, Risiken 30 und 31 | Im Test |
| #346: Konformitätstest der eingeschränkten Bearbeitung geschärft (Kopfzeilen, «nur Schreibrecht», Sammelaufruf je Element; F101); Entscheide per Kachel vom 18.12.2026: Konto nur mit Schreibrecht erhält `processing_restricted`, Datensatz-Referenz im Protokoll wird beim Löschen geleert, der Core protokolliert abgewiesene Schreibversuche (E101, Rollenkonzept 1.38; EduKSX-Architektur DB-E31 bis DB-E33). Offen: Umsetzung in #372 (zuerst Nachtrag zu DB-Standard A7a) und #373 | Im Test |
| #320, #339: Halt und eingeschränkte Bearbeitung im Betrieb mit Ident (E102, F102, Rollenkonzept 1.39): `Access\ClaimAuthority` (intern), `IdentAccessClient::staffing()`, `AuditHolds::confirmAsApprovingAuthority()`; Ident braucht für das Modul den Scope `ident:access.staffing`. Warnung in `eduksx:anmeldung-pruefen` (E102 h). Offen: O29 (Abweichung §8a), O30 | Im Test |
| #333: Plattformrecht für das Sicherheitsprotokoll ohne Organisation entschieden (E95, Rollenkonzept 1.33; EduKSX-Architektur RO16, §8d): drei feste Rechte, Rolle «Informationssicherheit der Plattform», Trennung vom Betrieb mit Karenz, Auskunft zu zweit, `organization_invalid`, Auskunft zu Plattformrollen; Folgenabschätzung ergänzt (Risiken 35 bis 40, O23 bis O25). Offen: Umsetzung in #343; vor produktivem Lesen Klärung mit der Fachperson (Frage 21) | Im Test |
| #292 und EduKSX-Architektur #254: Plattformrollen ohne Ident (`Access\PlatformAssignments`, `LocalClaim::forPlatform()`, Befehl `eduksx:plattformbetrieb`), Übernahme bestehender Rollen als Vorschlag (`Access\RoleProposals`, Befehl `eduksx:rollen-uebernehmen`), `docs/ANLEITUNG-ROLLENMODELL.md`. Datenschutzprüfung: «unbedenklich mit Auflagen», zehn Code-Auflagen eingearbeitet. Offen: Seite für Plattformbetrieb und Vorschläge (bis dahin übergibt das Modul `StepUp::isFresh()`; vorher kein produktiver Einsatz lokaler Plattformrollen); Auskunft und Löschung je Konto in beiden Tabellen (Abfrage nach `subject` und den `*_by_id`-Feldern); Auftragsreferenz von `eduksx:erster-admin` lässt noch Leerzeichen zu (`RoleRequest::REFERENCE_PATTERN`); Folgenabschätzung nennt die neuen Tabellen noch nicht; Nachtrag im Rollenkonzept (Version 1.25, E82, E83) | Im Test |
| #318: Eingeschränkte Bearbeitung (`Access\ProcessingRestrictions`, Tabelle `processing_restrictions`, Fehlercode `processing_restricted`), Schulpräsidium nur lokal (E84 h); F87, Rollenkonzept 1.26 | Im Test |
| #188, offen aus F80, F81, F82 und F83: Abgleich der Hüllen, Folgenabschätzung, Umfang der Auskunft, Exportdatei, Weg zur Bestätigung mit dem zweiten Faktor | Offen |
| #157, vierter Teil: eigene Rollen der Schule (`Access\CustomRole`, `Access\CustomRoles`, Tabelle `access_custom_roles`; R4, R24; F48–F51) | Im Test |
| #157, fünfter Teil: Rollen-Rechte-Matrix (`Access\RoleMatrix`, `Access\MatrixExport`; R10) und Deaktivierung des Moduls je Organisation (`AccessLocks::suspendModule()`; R28); F52, F53 | Im Test |
| #157, sechster Teil: geerbte Rechte eines Updates warten auf die Freigabe (Vorlage und Elternrollen im freigegebenen Stand; R11, E74, F54). E74 von Markus am 18.12.2026 per Kachel bestätigt | Erledigt 🟢 |
| #157: Datenschutzprüfung der Etappe 2c («unbedenklich mit Auflagen»); Auflagen im Code eingearbeitet (F55) | Im Test |
| #157: offene Punkte aus der Datenschutzprüfung, brauchen einen Entscheid: Aufbewahrung der drei Tabellen (F56), Kontolöschung (F57, mit Architektur #235), Freigabe des Manifests durch Begünstigte (F58), `system`-Modulrolle vor Freigabe der Vorlage (F59), Schlüssel und Anzeigename ohne Personenbezug (F60) | Offen |
| #152: Rechte-Inspektor und Vorschau der betroffenen Konten im lokalen Betrieb (`Access\AccessInspector`, F61); die Gegenstelle mit Ident (E53) folgt mit Ident #36 | Im Test |
| #152: offene Punkte der Datenschutzprüfung zum Inspektor (F62: Bindung der Vorschau, Einsicht der Applikationsverantwortung, Begründung und Information, zweiter Faktor) | Offen |
| #153: Lebenszyklus eigener Rollen (Entwurf, Ablösen, geführte Migration, Wirkung vor dem Aufheben einer Sperre) und vorbereitete Kombinationsverbote (F63) | Im Test |
| #153: offene Punkte (F64: zweite Person beim Aufheben einer Rollensperre, Kombinationsverbote je Schule, Lebenszyklus der Katalogrollen, Migration mit mehr Rechten, Entwurf als Pflicht) | Offen |
| #154: gemeinsame Rechteverwaltung, erster Teil: Seiten für Matrix und Zuordnung aus dem Core (`Access\AccessAdmin`, F65) | Im Test |
| #154: gemeinsame Rechteverwaltung, zweiter Teil: Seiten für die eigenen Rollen der Schule (F67) | Im Test |
| #154: gemeinsame Rechteverwaltung, dritter Teil: Seite für Zuweisungen (`Assignments::listFor()`, `pending()`, F68) | Im Test |
| #154: gemeinsame Rechteverwaltung, vierter Teil: Seite «Rechte-Inspektor» und Kontosperre (F70) | Im Test |
| #154: offene Punkte zur Seite für Zuweisungen (F69: Werte der Geltungsbereiche bei offenen Anträgen, Grundlage als Freitext oder Auswahl) | Offen |
| #154: gemeinsame Rechteverwaltung, fünfter Teil: Seite «Jährliche Überprüfung» und Export der Matrix (F72) | Im Test |
| #154: offene Punkte zu Inspektor und Kontosperre (F71: Entsperren durch das Schulpräsidium über die Seite, Kontosperre an das Leserecht binden) | Offen |
| #154: offener Punkt zur jährlichen Überprüfung (F73: Liste der Konten mit Geltungsbereichen) | Offen |
| #154: Schlussprüfung der Oberfläche eingearbeitet (F74: Bestätigung endgültiger Schritte, Navigation nach Rechten) | Im Test |
| #154: offene Punkte der Oberfläche (F75: Meldungen der Bausteine übersetzen, Fehler am Feld, leere Zustände) | Offen |
| #154: weitere Seiten (Delegation, Protokoll), Gestaltung mit EduKSX-UI, Einbindung in Ident (F66) | Offen |
| #157, Abschluss: Zugriffsprotokoll angeschlossen (R43, #188 dritter Teil), `2c` in `umgesetzt`; geführte Migration beim Archivieren kam mit Etappe 9 (R24) | Im Test |
| #156, achter Teil: Auflagen der Datenschutzprüfung zum Abschluss (ohne Sicherheitsprotokoll kein Schritt, `eduksx:erster-admin --auftrag`, Delegation gibt keine Rechte der Rechteverwaltung, letzter Organisations-Admin nur für die ganze Organisation, gesperrte Rolle ohne neue Zuweisungen, `Assignments::prune()` nach E40; F34–F38); Etappe 2b im Regelnachweis als umgesetzt | Im Test |
| #156: Löschung eines Kontos im lokalen Betrieb (Zuweisungen, Kontoreferenzen in Protokolleinträgen; F39) wartet auf das Konzept in EduKSX-Architektur (#235) und auf das Protokoll der Etappe 2c | Offen |
| #156: Aufbewahrungsfrist der Zuweisungen (5 Jahre nach E40) ist eine Vorgabe ab Werk; die Organisation passt sie vor dem Produktivbetrieb an | Offen |
| #156, weitere Teile: Austauschformat für die Übernahme nach Ident (R44; EduKSX-Architektur #236), Quellrolle für Servicekonten (F24; EduKSX-Architektur #237) | Offen |
| #148, weitere Teile: Claim aus der Anmeldung an die Gates übergeben (#162, eigene Issues); lokale Herkunft (2b); Protokoll anschliessen (2c, #157) | Offen |
| #148, sechster Teil: Nachweis «jede Regel hat einen Test» (R35): `tests/regeln-rollen.php`, `RegelnachweisTest`; neue Regel im Konzept braucht dort eine Etappe | Im Test |
| #159, erster Teil: Schemas `spec/v2` aus EduKSX-Architektur übernommen (`Schemas::VERSIONS`, Aufruf mit `'v2'`) | Im Test |
| #148, dritter Teil: lokaler Sperr- und Sicherheitsversionsstand (`AccessState`: Meldung, Antwort des Abgleichs, lokaler Betrieb, veraltet nach 2 Minuten oder bei Lücke) | Im Test |
| #159, zweiter Teil: Abruf bei Ident (`IdentAccessClient`, `AccessState::sync()`, Befehl `eduksx:zugriffsstand` jede Minute, Herkunftsabfrage E53); Gegenstelle in Ident fehlt noch (Ident #36), Zwischenspeicher der Herkunft noch nicht gebaut | Im Test |
| Schema `oidc-claims` v2 lässt `pupil` und `relation` zu (Architektur #215, triage); der Core weist sie selbst ab | Offen |
| #191: Glossary als Etappe 6b im Umsetzungsplan, unabhängig von der Registry (E51, Kachel 17.12.2026); Konzept Version 1.7 | Im Test |
| Abgrenzung Ident und Core (Vorgabe Markus: zuerst definieren, dann weiterbauen): Konzept 1.8 mit E52–E55, alle per Kachel wie empfohlen | Im Test |
| Schemas `ident.access.changed`, `access-state`, `access-assignment` in EduKSX-Architektur `spec/v2` (Architektur #213, PR 214 gemergt) | Im Test |
| Prüfung durch den privacy-reviewer zu Claim, Sperrstand und Abruf (18.12.2026): unbedenklich mit Auflagen; im Code behobene Auflagen | Im Test |
| Auflagen, die das Konzept betreffen: per Kachel entschieden (18.12.2026), Konzept Version 1.9 mit E56 (Gastsitzung, Konfigurationsversion), E57 (Bereinigung), E58 (Schreibweise der IDs); im Core umgesetzt | Im Test |
| Erneute Prüfung durch den privacy-reviewer nach dem Anschluss an die Zugriffsprüfung (18.12.2026): unbedenklich mit Auflagen; im Code behoben: Step-up aus dem Token, `scopes()` mit den Typen des Moduls, Entscheid als JSON nur «erlaubt/verweigert», `forLog()` | Im Test |
| Lokaler Betrieb in Produktion nur mit eigener Bestätigung (E59, Kachel 18.12.2026, Konzept 1.10): `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION` | Im Test |
| Art des Akteurs aus dem Token (E60, Kachel 18.12.2026; Schema aus Architektur #216 übernommen, `RoleClaim->actor`, `AccessRequest` ohne `actor`) | Im Test |
| Auflagen daraus, die das Konzept betreffen: Auswertung von `approval` und `audit`, Inhalt und Aufbewahrung des Zugriffsprotokolls | Offen |

PHP 8.5 fehlt in der Cloud-Umgebung, PHPUnit und Pint lassen sich dort nicht installieren; massgebend ist die CI.

- `eduksx/core` ist auf Packagist veröffentlicht, Aktualisierung automatisch. Status: 🟢 Erledigt.
- Registry, Glossary, Ident und die Testplattform der Connectors beziehen das Paket von dort. Status: Im Test.

## Registrierung mit Einladung (18.12.2026, #354)

Grundlage: EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3b (RG1–RG11, AN9, PR 271), Plan «Anmeldung Stufe 2»
Paket E. Freigabe Markus (Meilenstein 0.9.0). Rechte `accounts.invite`, `accounts.approve` (Rollenkonzept 1.36, E100).

| Punkt | Festlegung | Status |
| --- | --- | --- |
| Einladung mit Vier-Augen-Rolle (RG1) | keine Anfrage in `role_requests` (dort braucht es ein Konto), sondern Status `pending_approval`: eine zweite Person mit `accounts.approve` bestätigt, erst dann geht die Mail hinaus | Im Test |
| Rolle bei der Freigabe einer Registrierung | Rollen mit Vier-Augen-Pflicht sind dort gesperrt; sie folgen nach der Aktivierung über einen Rollenantrag | Im Test |
| Stufe `open` (RG4) | `confirm()` gibt den Aktivierungs-Token zurück, das Modul leitet direkt weiter; keine zweite Mail | Im Test |
| Bestehendes Konto, offene Anfrage, fremde Domäne bei der Registrierung (RG7) | keine Mail, kein Eintrag; die Antwort an die Person ist dieselbe | Im Test |
| Konto kann bei der Annahme nicht entstehen | Anfrage endet als `revoked` (Protokoll `failed`), Meldung wie bei einem ungültigen Link | Im Test |
| Frist der Links | eine Spalte `expires_at` je Schritt statt `token_expires_at` aus dem Plan | Im Test |
| Heikle Aktion «Freigeben» | Step-up über die Middleware `eduksx.step-up` an der Route des Moduls (keine Prüfung im Dienst) | Offen |
| Gleiche Antwortzeit (Auflage P1) | mit Warteschlange `sync` gilt höchstens die Stufe `invitation`; Selbstregistrierung erst mit echter Warteschlange | Im Test |
| Spam-Schutz (RG2) | Pflicht: mit `eduksx.spam.provider = none` weist `register()` ab | Im Test |
| Organisation bei der Selbstregistrierung (P2) | `AccountProvisioning::acceptsRegistration()`; sonst still verworfen | Im Test |
| Verfall (P3) | `eduksx:kontoanfragen` lässt Anfragen auch ohne Bindung des Moduls verfallen, je Zeile gesperrt | Im Test |
| Einsicht | wer nur `accounts.invite` hat, sieht nur die eigenen Einladungen | Im Test |
| Begrenzung je Adresse (P4) | gilt über alle Organisationen (Schutz vor Mailmissbrauch); die Meldung «Zu viele Einladungen» nennt keine Adresse, kann aber verraten, dass dieselbe Adresse anderswo eingeladen wurde – bewusst hingenommen | Im Test |
| Fehlgeschlagene Aufträge (P5) | enthalten die Adresse verschlüsselt; Modul plant `queue:prune-failed --hours=720` | Offen (je Modul) |
| Abschalten der Registrierung (P6) | offene Anfragen bleiben bis zum Verfall (höchstens 30 Tage), Annahme und Freigabe sind gesperrt | Im Test |
| Rollen über `Access\Assignments` (Plan §3) | die Rolle setzt das Modul in `AccountProvisioning::create()`; Vier-Augen-Pflicht nach RG1 als Anfrage `pending_approval` (Wortlaut Konzept: «Antrag, den eine zweite Person bestätigt») | Im Test |
| Texte | Mails und Meldungen nur Deutsch | Offen |
| Masken (Einladen, Registrieren, Bestätigen, Aktivieren, Freigabeliste) | baut das Modul bzw. später `@eduksx/ui` | Offen |
## Passkeys (18.12.2026, #351)

Paket B aus dem Plan zu Core 86 (Projektdateien `core-86/plan-86.md`), Regeln KONZEPT-ANMELDUNG §3a PK1–PK8.

| Punkt | Stand | Status |
| --- | --- | --- |
| Bibliothek `web-auth/webauthn-lib` 5.3.19 unter PHP 8.5 | löst auf, Unit-Tests der Kapsel laufen unter PHP 8.5.14; 17 weitere Pakete, alle MIT; `suggest` und `conflict <5.3.18`, in `require-dev` für die Tests | Im Test |
| Tabelle `auth_passkeys` (R2) | Feldliste nach PK2, Zweck je Spalte in `DataClasses` und `CoreDescriptions`; kein `backup_state` (keine Regel wertet ihn aus) | Im Test |
| Anmeldung, zweiter Faktor, Step-up (PK1, PK6) | ohne Liste bei der Anmeldung ohne Passwort; Benutzerverifikation überall Pflicht; Prüfung «Konto aktiv» durch das Modul vor `login.succeeded`; Aufgabe einmal, 5 Minuten, je Schritt und Konto | Im Test |
| Löschen mit dem Konto (R3, PK7) | `Passkeys::forgetAccount()`, zusätzlich Schritt in `SecurityLog::forget` | Im Test |
| Nichts von Gerät und Attestation (R4, PK8) | nur `none`, AAGUID/Trust-Path nie gespeichert (Tests), kein Metadatendienst; Text `passkey_biometrics_hint` für die Information | Im Test |
| Protokoll (R12) | `passkey.added/removed`, `login.*` und `mfa.step_up` mit `method: passkey`; Präfix `passkey.` in `SecurityRetention` (1 Jahr) | Im Test |
| Notfallkonten nur gerätegebunden (Q6, NK3) | `registrationOptions(…, deviceBoundOnly: true)`, `count(…, deviceBoundOnly: true)`; Anschluss in Paket C (#352). «Gerätegebunden» meldet das Gerät selbst und lässt sich ohne Attestation nicht nachprüfen (Restrisiko, in KONZEPT-ANMELDUNG und DSFA festhalten) | Offen |
| DSFA und Information (R13, Urteil privacy-reviewer S2/S3) | DSFA um `auth_passkeys`, `passkey.*` und `method: passkey` ergänzen; Name und Anzeigename gehen bei synchronisierten Passkeys an den Plattformanbieter, deshalb nur Anmeldename übergeben; gehört zu Paket A (Architektur #270) | Offen |
| Module: Routen mit Drosselung und `->block()` | Begrenzung der Versuche und Sitzungssperre liegen beim Modul; bei der Umstellung prüfen | Offen |
| Masken in `@eduksx/ui`, Umstellung der Module | später, nicht 0.9.0 | Offen |

Hinweis: Lokal fehlte `orchestra/testbench` (Download gesperrt); die Feature-Tests liefen deshalb nur in der CI.

## Datensicherung, erster Block (18.12.2026, #276, #277, #278)

Grundlage: EduKSX-Architektur `docs/KONZEPT-DATENSICHERUNG.md` (SI1–SI21, BESCHLOSSEN). Freigabe Markus per Kachel
«Erster Block». PR #285 gemergt (Squash 9985d43), Betrieb in MarKusSX-Operation PR 210. reviewer und privacy-reviewer:
«unbedenklich mit Auflagen», Code-Auflagen behoben. Rollenkonzept Version 1.23 mit E78 (Rechte `backups.*`).

| Punkt | Status |
| --- | --- |
| #276 Löschregister `Erasure\ErasureRegister`, Befehl `eduksx:loeschregister`, Systemprüfung `erasure` | Im Test |
| #277 Liste, Schalter je Modul, Seite «Sicherungen» (`eduksx.backups.routes`), Systemprüfung `backup` | Im Test |
| #278 verschlüsselter Dump `BackupWriter`/`BackupCipher`/`BackupArchive`, Befehle `eduksx:sicherung`, `eduksx:sicherungen` | Im Test |
| Rechte `backups.read`, `backups.create`, `backups.download` im Rollenkonzept (E78) | 🟢 Erledigt |
| Rechte im Manifest der Module eintragen (Modus `hybrid`, E78 a) | Offen |
| Ablage des Löschregisters: eigenes Volume `*_eduksx-loeschregister`, eigene restic-Sicherung (MarKusSX-Operation #211, PR 213 gemergt) | Im Test |
| Kette erkennt fehlende letzte Zeilen nicht; Schutz nur über die getrennte Ablage (Operation #211), Objektsperre noch offen | Offen |
| Ereignisname für abgelehnte Sicherungen mit KONZEPT-PROTOKOLLIERUNG abgleichen (E78 d, ZU PRÜFEN) | Offen |
| Zweiter Block (#279–#281) siehe unten; Registry #389 und Glossary #741 laufen in eigenen Threads | In Arbeit |
| #94 (Plan) geschlossen; Punkt 3 lebt in Registry #389 und Glossary #741 | 🟢 Erledigt |

## Datensicherung, zweiter Block (18.12.2026, #279, #280, #281)

Freigabe Markus per Kachel «Alle fünf freigeben». PR #319 gemergt (Squash c8bc195), Betrieb MarKusSX-Operation PR 213
(#211). reviewer und privacy-reviewer: «unbedenklich mit Auflagen», blockierende Auflagen behoben (Wartungsmodus bleibt
nach Fehlern an, Umzug nur mit `--umzug` und nur in ein leeres System).

| Punkt | Status |
| --- | --- |
| #279 Nachtrag DSFA (Risiken 24–28, O13, O14), ISDS M20–M22, Frage F4, `docs/DATENSICHERUNG-KOPIEN.md` (K1–K8) | Im Test |
| #281 `Backup\BackupRestore`, Befehl `eduksx:wiederherstellen` (Schalter `restore_command`, ab Werk aus) | Im Test |
| #280 `Backup\BackupDownload`, Download nur für den Umzug (Schalter `download`, ab Werk aus, `download_middleware` Pflicht) | Im Test |
| Alarm bei Abweisung eines Downloads durch die Middleware (ISDS M22) | Offen |
| Abgleich Sperrstand und Löschlauf je Modul über `BackupRestore::after()` (Pflicht je Modul) | Offen |
| Tabellenpräfix beim Zurücksetzen der PostgreSQL-Sequenzen | Offen |
| Vorabkontrolle F4 bei der Datenschutzstelle; Download auf Produktion bleibt bis dahin aus | Offen |

## Kleine Bausteine aus dem Glossary (18.12.2026, #96, #97, #93)

Aus dem Glossary herausgelöst, ohne neue Abhängigkeit (KONZEPT-CORE 4.3; openspout aus dem Vorschlag in #96 nicht
übernommen). reviewer und privacy-reviewer: alle drei «unbedenklich mit Auflagen», Code-Auflagen behoben.

| Punkt | Status |
| --- | --- |
| #96 Excel und CSV: Bereich `Spreadsheet` (Reader, Writer, Download, Ereignis `TableExported`), PR #224 | Im Test |
| Exporte protokollieren: Entscheid Kachel «mit Zugriffsprotokoll 2c»; bis dahin nur `TableExported` (vermerkt auf #157) | Offen |
| #97 Spam-Schutz: Bereich `Spam` (`SpamGuard`, Vorgabe Honeypot ohne externen Dienst), PR #227 | Im Test |
| Turnstile: Entscheid Kachel «behalten, nur mit Freigabe je Instanz» und Hinweis in der Datenschutzerklärung | 🟢 Erledigt |
| #93 Systemseite: Bereich `System` (`SystemChecks`, `EnvironmentOverview`, `UpdateCheck`, `SystemOverview`), PR #233 | Im Test |
| Prüfung auf neuere Versionen: Entscheid Kachel «Opt-in je Instanz» (`EDUKSX_UPDATE_CHECK=true` und `EDUKSX_UPDATE_REPO`) | 🟢 Erledigt |
| Glossary und Registry auf die Bausteine umstellen (je eigenes Issue, Testliste der Issues) | Offen |
| Anzeige in `@eduksx/ui` (Spam-Felder, Systemseite) | Offen |

## Plan OIDC-Client (17.12.2026, #162)

- [PLAN-OIDC-CLIENT-2026-12.md](PLAN-OIDC-CLIENT-2026-12.md): Baustein `Federation`, fünf Etappen. Status: Offen.
- Entscheide A bis E (§5 im Plan) am 17.12.2026 gefallen, alle wie empfohlen. Status: 🟢 Erledigt.
- Die Umsetzung der Etappen braucht je ein eigenes, freigegebenes Issue: #216 bis #220, freigegeben 18.12.2026. Status: 🟢 Erledigt.
- Etappe 1 (#216): Gerüst `Federation`, Tabelle `identity_links`, Konfiguration. Status: In Arbeit.
- Aus der Datenschutzprüfung zu Etappe 1 (18.12.2026, «unbedenklich mit Auflagen», Code-Auflagen behoben): Einstellung
  `federation.{anbieter}.client_secret` (Typ `secret`) samt Test «Geheimnis nie in Protokoll oder Fehlermeldung» in #218;
  Löschpflicht der Verknüpfung als Pflichtmethode im `AccountResolver` mit Test in #219; Begründung für `profile`/`email`
  dokumentiert das Modul. Status: Offen.
- Aus der Datenschutzprüfung zu Etappe 2 (18.12.2026, «unbedenklich mit Auflagen», Code-Auflagen behoben: Token und
  `nonce` als `#[\SensitiveParameter]`, Sperrfrist nach misslungenem Abruf, Antworten höchstens 64 KB und 50 Schlüssel):
  im Protokoll (#220) nur `FederationFailed::$reason`, nie `getPrevious()`, nie `subject`, `sid`, `amr`; in #218 die
  `Identity` nicht ganz in die Sitzung legen, `acr`/`amr` nur mit `second_factor`; Adressen aus der Discovery (SSRF) im
  Konzept festhalten. Status: Offen.
- Aus der Datenschutzprüfung zu Etappe 3 (18.12.2026, «mit Auflagen», Code-Auflagen behoben: Test «Geheimnis, Code und
  Prüfwert nie in Protokoll, Antwort oder Sitzung», `acr`/`amr` nur mit `second_factor`, Hinweis zur Sitzung an
  `completeUsing`, `Referrer-Policy: no-referrer`): Für den Betrieb festhalten, dass Zugriffsprotokolle von Webserver
  und Proxy die Adressen `*/rueck` (mit `code` und `state`) nicht aufzeichnen und Debug-Werkzeuge (Telescope, Debugbar,
  Pulse) den Token-Endpunkt nicht mitschreiben (Operation). Status: Offen.
- Aus der Datenschutzprüfung zu Etappe 4 (18.12.2026, «mit Auflagen», Code-Auflagen behoben: Ratenbegrenzung zusätzlich
  je Anmeldekennung und je Identität, wartende Verknüpfung verschlüsselt in der Sitzung, Pflicht für `provision()` im
  Docblock, wartender Eintrag nach Ablehnung entfernt, Code nie als alte Eingabe). Offen: Befehl, der verwaiste
  Verknüpfungen entfernt (P5, Löschkonzept der Module); `identity.linked` und `identity.link_refused` im Protokoll (#220,
  nur interne Konto-ID); Meldung an die Person bei neuer Verknüpfung, Übersicht und Lösen im Konto, Prüfung der
  Verknüpfungen beim Zurücksetzen des Passworts (Konzept, Architektur). Status: Offen.
- Etappe 5 (#220): Das Anmeldeprotokoll folgt der Frist des Sicherheitsprotokolls (1 Jahr, DB-E15). Eine eigene Frist
  nach KONZEPT-ANMELDUNG AN6 entscheidet die projektverantwortliche Person. Status: Offen.
- Aus der Datenschutzprüfung zu Etappe 5 (18.12.2026, «mit Auflagen», Code-Auflagen behoben: Guard des Moduls beim
  Abmelden (`eduksx.federation.guard`), Ratenbegrenzung beim Abmelden, `after_logout` nur als Pfad, Fehler auf der
  Bestätigungsseite als `login.failed`). Offen: Abmelden protokollieren (nicht in Regel 10)? Back-Channel-Logout
  (R18, R38, Core #184); Kopie im Anwendungsprotokoll mit gleicher Frist und gleichem Schutz (Operation). Status: Offen.
- Auflagen P1 bis P9 der Datenschutzsichtung gelten für jede Etappe. Status: Offen.
- Moduswechsel (#189, Plan §8): Datenschutzprüfung des Plans «mit Auflagen», A1 bis A12 im Code; fünf Entscheide per
  Kachel am 18.12.2026 (Notfallkonto fehlt → abweisen; Sitzungen sofort beenden; Deaktivierung von Hand; Core stösst
  an, Modul informiert; Tabelle 1 Jahr). Offen: Rechtsgrundlage und Information durch die Schule, Löschfrist
  deaktivierter Konten im Modul, Umsetzung von `ModeAccounts` und `attemptLocal()` in den Modulen. Status: Offen.
- Aus der Datenschutzprüfung zum Code von #189 (18.12.2026, «mit Auflagen», behoben: Wechsel nur durch das angemeldete
  Konto selbst, Erinnerung einmal ab 7 Tagen vor Fristende auch nach Ausfall des Zeitplans, Ersatz-Hash mit dem
  Verfahren des Moduls, Test «gesperrt wie unbekannt», `eduksx:anmeldung-pruefen` meldet Modus und Resolver). Offen:
  Konto-IDs in Ereignissen der Warteschlange (`jobs`, `failed_jobs`) – Aufbewahrung festlegen; Notfallweg im
  Betriebshandbuch, falls der Resolver fehlt; Prüfung der Verknüpfung je Anbieter bei der Probe. Status: Offen.

- Mail-Protokoll (#214, 18.12.2026): Datenschutzprüfung des Plans «mit Auflagen». Umgesetzt: feste Fehlerschlüssel
  statt Fehlertext, Altbestand beim Lesen bereinigt (Fehler und Adressen), Frist 90 Tage (täglich 02:30 im Zeitplan
  von Core; Glossary zusätzlich über `ApplyRetention`). Status: Im Test. Offen: Domain-Anteil der maskierten Adresse
  (private Domains), Frist und Rechte für `failed_jobs` (volle Meldung und Payload), Backups nicht geprüft; Freigabe
  der begründeten Ausnahme «keine Rohprotokolle auf Systemseiten» durch Projektverantwortliche:r. Status: Offen.

## Öffentliche Schnittstelle (17.12.2026, #164)

- Stufe je Klasse im Docblock (`@api`, `@experimental`, `@internal`), Prüfung `bin/schnittstelle.php` gegen den letzten
  Release-Tag, Ausnahmen in `tests/schnittstelle-ausnahmen.php`, Regeln im README «Öffentliche Schnittstelle».
- Die Zuteilung der Stufen ist ein Vorschlag: stabil ist, was die Module heute nutzen oder was als fester Baustein gilt;
  `Access` ist experimentell, weil Etappe 2a (#148) das Modell ablöst. Status: Im Test.
- Offen: Der Lauf mit den niedrigsten Abhängigkeiten (`tests-nacht`, Job «niedrigste Abhängigkeiten») ist neu; schlägt er
  fehl, sind die Untergrenzen in `composer.json` anzuheben. Status: Offen.
- Nicht geprüft werden Routen, Konfigurationsschlüssel, Tabellen und Befehle.

## Kern und Zusatz (17.12.2026, #165)

| Punkt | Status |
| --- | --- |
| Zusatzbereiche in README gekennzeichnet, Test `ZusatzbereicheTest` (kein geändertes Verhalten) | Im Test |
| `eduksx-events-prune` beachtet `eduksx.schedule = false` nicht | Offen |
| Eigene Pakete je Zusatz prüfen | Offen – erst mit Core 1.0 |

## Dienst-Tokens wechseln (17.12.2026, #163)

| Punkt | Status |
| --- | --- |
| `ServiceAccounts::rotateToken()` und `expiringTokens()` (PR 181) | Im Test |
| Module bieten den Wechsel in ihrer Oberfläche an und weisen auf ablaufende Tokens hin | Offen |
| JWT über JWKS als Zusatz, sobald Ident Tokens ausstellt | Offen |

## /metrics in Core (17.12.2026, #161)

| Punkt | Status |
| --- | --- |
| `GET /metrics` mit festen Namen, Token `EDUKSX_METRICS_TOKEN`, Middleware `CountRequests`, `Metrics::gauge()` (PR 180) | Im Test |
| Glossary hat eine eigene Route `/metrics`: Sie überschreibt die von Core; `CountRequests` zählt dort zusätzlich, sobald `EDUKSX_METRICS_TOKEN` gesetzt ist. Glossary stellt mit dem Core-Update auf Core um | Offen |
| Übrige Module übernehmen `/metrics` mit dem Core-Update (Token setzen, `manifest.urls.metrics`, eigene Bestandszahlen nach README-Regeln) | Offen |
| Vorgaben an den Betrieb (TLS, Betriebsnetz, Token je Instanz, Aufbewahrung der Zeitreihen) in MarKusSX-Operation festlegen | Offen |

## Blueprint 0.17.0 (01.01.2027)

Core steht auf Blueprint 0.17.0 (vorher 0.16.0). Grundlage ist der automatische Update-PR #575, auf den aktuellen `main` gebracht.
Die Version des Blueprints hat nichts mit der Version 0.17.0 von Core zu tun.

| Punkt | Status |
| --- | --- |
| Skripte, «Einstellungen anwenden» und `pages.yml` (zwei Jobs) aktualisiert; gemeinsame Skills nennen EduKSX-Core statt EduKSX-Registry | Erledigt ✅ |
| `docs/GITHUB-ABLAUF.md` mit der Vorlage 0.17.0 zusammengeführt | Erledigt ✅ |
| `[lokal] aktiv = false`: Core ist eine Bibliothek ohne eigenen Container, `docker/lokal.sh` entfällt | Erledigt ✅ |
| Prüfung der geschützten Pfade bleibt aus (`[geschuetzte_pfade] aktiv = false`), die Korrektur dazu betrifft Core nicht | Erledigt ✅ |
| Eigene Action `.github/actions/abhaengigkeiten` (#536) durch den Composer-Baustein des Blueprints ersetzen; `apply.py --aufraeumen` meldet sie fälschlich als Ballast, vorher nicht ausführen | Im Test (#639) |
| `[datenschutz]` in `.github/blueprint.toml` ist leer, darum nennt der Datenschutz-Skill «noch festzulegen» | Im Test (#640) |

## Blueprint 0.13.0 (17.12.2026, #177)

Core steht auf Blueprint 0.13.0 (vorher 0.11.0), ausgelöst über den Workflow «Blueprint aktualisieren». Geänderte
Vorlagen (PR-Vorlage mit Punkt zum Architekturkonzept, `docs/GITHUB-ABLAUF.md`, diese Datei) sind nachgetragen.
«Einstellungen anwenden» grün, Konformität 39/0 (Hinweis: `tests.yml` ohne `nur-doku`). Neu: Skill
`.claude/skills/github-ablauf/`, CLAUDE.md-Abschnitt «Arbeitsweise», Pages-Unterseite «Repository-Einstellungen».

| Punkt | Status |
| --- | --- |
| Neue Einstellungen mit Vorgabewerten (Entscheid Markus): `arbeitsweise = true`, `pages.einstellungen = true`, `workflows_als = "kopie"`, `[test_ausrollen]` und `[container]` aus | Erledigt ✅ |
| Veralteter Update-PR 151 (0.11.1) geschlossen; Branch `blueprint/0.11.1` löscht «Branch aufräumen» bzw. Markus | Erledigt ✅ |
| «Preserve this repository» (Archive Program) war schon an, in `von_hand_erledigt` eingetragen | Erledigt ✅ |
| Gemeinsame Skills aus EduKSX-Registry fehlen in Core: `apply.py` überspringt sie (gleich benannt wie Blueprint-Skills), Blueprint #185 | Offen |
| `tests.yml`: reine Doku-Änderungen mit `ci_plan.py nur-doku` überspringen, #178 | Im Test |

## Rollenkonzept 1.6 (17.12.2026, #172)

Die Auflagen aus der Datenschutzprüfung zu Version 1.4 sind als E42–E50 eingearbeitet (Auftrag Markus). Für die Etappen
wichtig: `sensitive` erzwingt im Manifest `approval` und `audit` und schliesst Vererbung und Delegation aus (E43, #148);
Geltungsbereiche `pupil` und `relation` stehen nie im Token (E45, #148, Ident #36); Gäste erhalten nie privilegierte
oder besonders schützenswerte Rechte (E44, #149); `governance.*` nie zusammen mit `org_admin` oder `ict.system_admin`
(E47, #156); Pflichtfeld Grundlage auch bei `external`, `partner`, `transition` (E49). Offen: erneute Prüfung durch den
privacy-reviewer und die Folgenabschätzung vor dem Produktivbetrieb. Nur Doku.

## Rollenkonzept 1.5 (17.12.2026, #171)

Version 1.5 schliesst die Reste der Zweitmeinung: Vorgaben ab Werk für Aufbewahrung und Löschung je Protokollkategorie
(E40), Regeln für Plattformrollen (E41) und der Stand des IDG (Totalrevision am 23.03.2026 verabschiedet, Inkrafttreten
offen, deshalb keine Paragrafennummern). Das Urteil des privacy-reviewer zu 1.4 lautet «unbedenklich mit Auflagen»; die
Auflagen stehen als Stichworte in #172, zwei gelten vor dem Produktivbetrieb. Das Claim-Schema `v2` liegt im
Architektur-Repo (EduKSX-Architektur #199). Nur Doku.

## Rollenkonzept 1.4 (17.12.2026, #147)

Zweitmeinung zu Version 1.3 (Claude Doc «Zweitmeinung Rollenkonzept 1.3 (Core #147)»). Markus hat alle neun
Empfehlungen beschlossen; sie stehen als E31–E39 in `docs/KONZEPT-ROLLEN.md` (Abschnitt «Entscheide 1.4»). Für Etappe 2a
(#148) wichtig: drei Schlüssel enden neu auf `_member` (E31); das Manifest nennt `access.schema`, ohne Angabe gilt das
bisherige Modell mit RO1 weiter (E32); Wertelisten für `category`, `actors`, `protection` und Schlüssel der
Geltungsbereiche mit `site` und `unit` getrennt (E34); Vertrag «Quelle der Geltungsbereiche» (E35); Claim-Eintrag mit
`delegated` (E38). Was eine Etappe noch festlegen muss, steht unter «Offen je Etappe». Die Widersprüche zum
Architektur-Repo (RO1, Claim-Schema, `eduksx_orgs.role`, Tokenlaufzeit, Typen der Geltungsbereiche) werden dort
nachgeführt. Das Urteil des privacy-reviewer zu 1.4 liegt vor (#172). Nur Doku.

## Rollenkonzept 1.3 (17.12.2026, #147)

Review von Version 1.2 (Claude Doc «Review Rollenkonzept 1.2 (Core #147)»). Markus hat alle zehn Empfehlungen
beschlossen; sie stehen als E21–E30 in `docs/KONZEPT-ROLLEN.md` (Abschnitt «Entscheide 1.3»). Für Etappe 2a (#148)
wichtig: RO1 (Standardrollen `reader`/`editor`/`admin`) entfällt, die Manifest-Validierung ersetzt
`assertRolesConform()` (E21); Manifest-Felder `scope_types`, `label`, `protection` statt `class`; Vorlage der
`access.*`-Rechte (E27). `AbilityMatrix` verweist noch auf «KONZEPT-ROLLEN §8» und RO1–RO3 (Architektur) und wird mit
#148 umgestellt. Nur Doku.

## Ereignisempfang (17.12.2026, #158)

Aus der Architekturbewertung (EduKSX-Architektur `docs/ARCHITEKTURBEWERTUNG-2026-12.md`, Phase 1), Auftrag Markus
«mergen und umsetzen». `EDUKSX_EVENTS_SOURCES` ist Pflicht (leer = kein Absender, `*` = ausdrücklich alle), zu kurze
Schlüssel weisen beim Prüfen mit `weak_key` ab. Verhalten ändert sich: Module, die Ereignisse empfangen, setzen beim
nächsten Core-Update den Absender in `.env` und in ihren Tests (`SendsPlatformEvents::PLATFORM_EVENT_SOURCE`).
Lokal nicht ausgeführt (PHP 8.5 fehlt in der Umgebung); massgebend ist die CI.

## Rollenkonzept (16.12.2026)

`docs/KONZEPT-ROLLEN.md` (#147) liegt neu als Version 1.2 vor: beschlossenes Grundkonzept mit technischen Präzisierungen im Auftrag von Markus
(Regeln R1–R45, Rollenkatalog unverändert). Etappen 2–10
sind freigegeben (#148, #149, #152–#154, #156, #157; Etappe 2 aufgeteilt in 2a–2c, Ident #36–#38, Registry #322). Begriff ist «Funktionsrolle», nicht «Schulrolle». Schlüssel nur nach Schema S1–S10 (`bereich.rolle`, eigene
Rollen `org.…`). Die Zuordnung Funktionsrolle → Modulrollen ist eine Vorlage des Moduls, die Schule passt sie an (E17).
Zugang ohne Konto gehört in den Core (#149). V1.2: Zielmandant und Plattformkontext getrennt, Claim mit Quellrolle und
Mandant, fünf Minuten reguläre Entzugsfrist, Sperren sofort per Meldung von Ident in einen lokalen Sperrstand (Abgleich
jede Minute; ist er älter als 2 Minuten, werden nur privilegierte und sensible Rechte verweigert, R38), getrennte autorisierte Vergabe und Delegation, versionsgebundene Freigaben, Abfrage- und
Audit-Sicherheit. Sicherheitsgrundlogik in Etappen 2/3; spätere Etappen erweitern die Bedienung. Noch kein Code.

## Start nächster Chat (Übergabe 07.12.2026, Meilenstein 0.7.0)

**Stand:** Meilenstein #9 «0.7.0 – E-Mail-Versand» umgesetzt und in main gemergt: #85 aufgeteilt in #88–#92 (Freigabe
Markus 07.12.2026 für Punkte 0–2 der Planung). Der Fix aus PR 84 (#63) kommt mit 0.7.0, kein eigenes 0.6.1.
**Kein Release ohne Rückmeldung von Markus.**

**Entscheide 07.12.2026 (offene Punkte aus #85)**
- Datenmodell: eigene Tabelle `mail_connections` (A3a, Hauptobjekt Plattform), kein JSON in `settings`.
- Formular: Core liefert Logik, Speicherung und JSON-Endpunkte; das gemeinsame Formular in `@eduksx/ui` ist ein
  Folge-Issue (Punkt 3 der Planung, noch nicht freigegeben).
- Datenschutz (Einschätzung, Prüfung durch privacy-reviewer bei Bedarf): Zugangsdaten nur verschlüsselt, nie in
  Antworten, Konfiguration oder Historie; OAuth mit minimalem Bereich (`Mail.Send` auf ein Postfach, `gmail.send`);
  keine weiteren Versanddienste; Testmail-Empfänger wird nicht gespeichert (Mail-Protokoll maskiert).

**Hinweise**
- PHPStan lokal: `phpstan/phpstan` als Klon braucht ein 2.1.x-Tag (z. B. 2.1.56); der Hauptzweig passt nicht zu Larastan.
- Graph- und Gmail-Versand sind mit `Http::fake` und gegen die WireMock-Attrappe getestet (#99), nicht gegen echte
  Mandanten: Testliste in #91/#92 abhaken; der Nachtlauf `tests-nacht` prüft echt, sobald `test-extern` Testkonten hat.
- Testsuite (#99, `docs/TESTEN.md`): Tests liegen in `tests/<Suite>/<Bereich>/`, neue Bausteine brauchen eine Zeile in
  `tests/bausteine.php`. Lokal in der Cloud: `sudo dockerd &`, `docker compose -f compose.test.yaml up -d` (Images mit
  `--pull never`, wenn Docker Hub drosselt), Tests mit `docker run --network host … php:8.5-cli`. pcov lässt sich
  lokal nicht bauen: Abdeckung je Bereich misst nur die CI.
- Test-UI (#108, EduKSX-UI #129): `bash tests/dienste/testplattform.sh ui`, dann in EduKSX-UI `./start.sh`, Seite
  «Core › E-Mail-Versand». #109 (Testmail auch über inaktive Verbindungen) umgesetzt.
- Nächste Schritte: Beta-Test (#88–#92), Release 0.7.0 nach Freigabe; Folge-Issues UI, Glossary, Registry nach Freigabe.

## Übergabe 06.12.2026 (Meilenstein 0.6.0)

**Stand:** Release 0.5.0 veröffentlicht. Meilenstein 0.6.0 «Standards und Qualität» umgesetzt und gemergt (PR #75–#81),
Issues #61, #62, #63, #66 erledigt; noch nicht veröffentlicht (Release nur nach Freigabe). Entscheide 06.12.2026:
PHPStan Stufe 8, Abdeckung 80 %; Notfallzugriff höchstens 60 Minuten je Organisation, nur Super-Admin mit Step-up und
Grund, Meldung an die Admins (Ereignis), keine zweite Person.

**Hinweise**
- Core setzt DB-Standard 1.5 um, ein Modul arbeitet aber nach der Version in `eduksx.manifest.standards` (ohne Angabe
  1.2.1, `Module::BASELINE`). Neue Prüfungen greifen erst nach der Übernahme (E5) – ein Core-Update bricht kein Modul.
- Tabellen von Core erfüllen A3a noch nicht (`TableKinds::CORE` ausgenommen); nur `archive_offers` ist nach A3a.
- Lokal in der Cloud: Composer lädt Pakete von `api.github.com` nicht (403); `--prefer-source` geht, `phpstan/phpstan`
  hat aber keine Quelle (Klon von github.com/phpstan/phpstan als `path`-Repository). Kein pcov: Abdeckung misst nur die CI.
- Nach dem Update in den Modulen `php artisan eduksx:rollen-rechte` neu erzeugen (Text zum Notfallzugriff).
- Nächste Schritte: Release 0.6.0 nach Freigabe; Glossary und Registry auf DB-Standard 1.5 und die neuen Bausteine
  umstellen; `eduksx:module-init` mit dem ersten neuen Modul ausprobieren.

## Übergabe 06.12.2026 (Meilenstein 0.5.0)

**Stand:** Meilenstein 0.5.0 «Konten und Zugang» ist umgesetzt und gemergt (PR #64, #65, #67–#70), Issues #49–#53, #55
geschlossen; noch nicht veröffentlicht (Release nur nach Freigabe). #28 aufgeteilt in #61–#63 (`triage`), Notfallzugriff
aus #52 als #66 (`triage`).

**Hinweise**
- Lokal in der Cloud: nur PHP 8.3 installiert; Tests mit `docker run … php:8.5-cli` (SQLite). PostgreSQL prüft die CI –
  Tests mit absichtlich fehlschlagendem Insert brauchen eine eigene `DB::transaction()`, sonst bricht PostgreSQL die
  Testtransaktion ab.
- Neue Bausteine bewusst generisch: Konten bleiben im Modul (Brücke `RoleRequestAccounts`, Hooks `denyTokensUsing`,
  `manageUsing`, `StepUp::verifyUsing`, `RoleRequests::denyUsing`).
- Nächste Schritte: Release 0.5.0 ankündigen; Glossary (Servicekonten, Mail-Protokoll) und Registry (alle sechs
  Bausteine) umstellen.

## Übergabe 26.11.2026

**Zuerst lesen:** CLAUDE.md → AGENTS.md → dieser Abschnitt → PROJEKTSTAND.md → KONZEPT-CORE.md (Architektur-Repo).

**Stand Code und CI**
- Gemergt seit 0.2.1: Stack PHP 8.5 (#29), Einstellungen (#31, PR #32), Protokollierung (#33, PR #34), Debug je
  Organisation, Protokollpaket und Sicherheitsprotokoll (#35, #36, PR #37).
- Lokal läuft nur PHP 8.3 – Tests (Symfony 8 braucht PHP ≥ 8.4) laufen in der CI (`tests`, SQLite und PostgreSQL 18).
- 0.3.0 im Chat freigegeben und veröffentlicht (26.11.2026); Korrekturen aus dem Beta-Test als 0.3.x.
- 0.4.0 (Freigabe im Chat 26.11.2026): Rechte und Rollen (#39, PR #40), Anmeldung Stufe 1 (#41, PR #42), Text mit Muster (#44, PR #45).
- Glossary nutzt Core 0.3 (Protokollformat, Glossary #521); Einstellungen auf Core 0.4 (Glossary #523).

**Offene Issues und ihr Status**

| Issue | Status | Inhalt |
|---|---|---|
| #22, #24, #27, #29, #31, #33, #35, #36, #39, #41, #44 | `_3 Beta-Test` | Abnahme durch Projektverantwortliche:n |
| #28 | `triage` | Abgleich 0.4.0; erledigt bis Anmeldung Stufe 1, offen: ci:check (QUALITAET), DB 1.4/1.5, module-init |

**Hinweise für die Arbeit**
- Nur herauslösen, was im Glossary erprobt ist (API G3); Glossary-Bezüge entfernen, Modulschlüssel aus `eduksx.module`.
- Tests immer mit SQLite **und** PostgreSQL.

**Arbeitsregeln** (siehe AGENTS.md)
- Jedes Thema aus dem Chat → Issue mit Testliste; Releases nur nach ausdrücklicher Freigabe; Löschen nur nach Rückfrage.

## Sitzungen

### Sitzung 14.11.2026 – Core 0.2

- #13 Steckbrief und /health, #14 Empfang S4 (Signer, CloudEvent, Idempotenz), #15 Historie data_changes, #16 Schemas
  aus `spec/` (Architektur v0.3.0) mit `opis/json-schema`; Konformitätstest erweitert. 105 Tests, SQLite und PostgreSQL.
- Release 0.2.0 freigegeben und veröffentlicht (PR #18, #19); #11, #13–#16 und Meilenstein 0.2.0 geschlossen.
- Lizenz von `spec/` geklärt: zusätzlich MIT (Architektur PR #56).

### Sitzung 13.11.2026 (17:05–17:45) – Start

- Blueprint angewendet (MIT, öffentlich, eigener Workflow `tests`), Issues #2–#6 im Meilenstein 0.1.0.
- Grundgerüst, HTTP-Basis und DB-Basis umgesetzt (aus dem Glossary übernommen), Tests SQLite/PostgreSQL grün.

## Entscheide

- Entscheid 13.11.2026: Eigenes Repo, MIT, PHP 8.4 / Laravel 13 (KONZEPT-CORE C2–C4).
- Entscheid 13.11.2026: Eigener Workflow `tests` statt «pruefungen» (PHP 8.4 und PostgreSQL nötig).
- Entscheid 17.12.2026: Blueprint 0.13.0 mit Vorgabewerten, Workflows weiter als Kopie (#177).
