# Changelog – EduKSX-Core

Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/), Versionen nach
[Semantic Versioning](https://semver.org/lang/de/) (MAJOR.MINOR.PATCH). Neue Einträge kommen laufend unter
**Unveröffentlicht**; `python3 .github/blueprint/release.py set X.Y.Z --commit` macht daraus eine Version.

## [Unveröffentlicht]

## [0.22.0] – 2027-01-02

### Hinzugefügt
- **Wiederholte API-Anfragen (#655):** Mit der Middleware `eduksx.idempotency` läuft eine Anfrage mit der Kopfzeile `Idempotency-Key` höchstens einmal; die Wiederholung erhält 24 Stunden lang
  dieselbe Antwort. Der Core bewahrt sie verschlüsselt auf. Antworten mit besonders schützenswertem Scope nie, andere auf Wunsch nicht (`IdempotencyKeys::withoutAnswer()`).
  **Migration:** Tag `eduksx-idempotency-migrations`. **Im Modul:** Middleware nach Anmeldung und Rechten einreihen, auch nach dem Recht auf den einzelnen Datensatz; eigene Lösung entfernen.
- **Grundgerüst für MCP-Server (#651):** `Mcp\McpServer` und `Mcp\ReadTool` geben KI-Assistenten lesenden Zugriff, ab Werk aus, mit Begrenzung und Schalter in den Einstellungen. Personendaten nur mit
  Scope und je Werkzeug freigegeben, besonders schützenswerte nie. Noch nicht enthalten: Anmeldung von Personen und Werkzeuge, die schreiben. **Im Modul:** `laravel/mcp` ab 1.2 selbst installieren.
- **PDF lesen (#650):** `Pdf\PdfText` liefert Text und Lage der Wörter je Seite und erkennt Scans, mit festen Grenzen und Meldungen. Texterkennung ist nicht enthalten (#687).
  **Im Betrieb:** Paket `poppler-utils` installieren; die Systemseite meldet, wenn es fehlt.
- **Mit Microsoft anmelden (#695):** Das Versandkonto bei Microsoft 365 meldet sich einmal an, danach darf die Verbindung nur als dieses Konto senden. Die Zustimmung eines Microsoft-Admins geht im
  selben Ablauf. Läuft die Anmeldung ab, warnt die Systemseite. Der Weg mit Client-Secret bleibt. **Migration:** Tag `eduksx-mail-connection-migrations`.
  **Im Modul:** Knopf einbauen und `eduksx.mail.microsoft_return_path` setzen. **Im Betrieb:** App-Registrierung in Microsoft Entra ID anlegen.
- **Referenzlisten (#676):** Länder, Sprachen, Kantone, Gemeinden und Ortschaften als Tabellen; `eduksx:referenzdaten` liest das Datenpaket der Suite ein. Eigene Einträge und die
  Aktivierung je Organisation bleiben, gelöscht wird nichts. **Migration:** Tag `eduksx-reference-migrations`, nur für Module, die eine Liste brauchen. Führt das Modul schon eine
  Tabelle mit einem dieser Namen, zuerst die Übernahme planen.
- **Vergessene Passwörter von Lernenden (#677):** Die Lehrperson gibt das Zurücksetzen am Gerät mit einer Kennzahl frei, das Kind setzt das neue Passwort selbst
  (`Accounts\StudentPasswords`). Je Klasse, ab Werk aus. **Migration:** Tag `eduksx-student-password-migrations`. **Im Modul:** Rechte `accounts.student_password_switch` und
  `accounts.student_password_confirm`, Seiten am Gerät und für die Lehrperson, vorher die Folgenabschätzung nachführen.
- **Geänderte Namen und Adressen aus Ident (#686):** Meldet Ident eine Änderung, zeigt der Core der Person nach der nächsten Anmeldung bisher und neu; sie übernimmt oder wählt «Später»
  (`Accounts\ProfileRefresh`). Eine neue Adresse stellt den Zugang erst nach 7 Tagen wieder her, die bisherige erhält eine Nachricht. Nur mit `Federation\RefreshesProfile`, sonst
  ändert sich nichts. **Migration:** Tag `eduksx-federation-migrations`. **Im Modul:** eigene Änderungen melden und vor Links zur Wiederherstellung `mayRecover()` fragen (README).
- **Administrationsseiten, Etappe 2 (#679):** «Benutzer und Konten», «Rollenanträge», «Servicekonten» und «Einstellungen» als gemeinsame Seiten mit Schritten, ab Werk aus
  (`eduksx.admin_pages`, README). Ein Rollenantrag nennt dort einen Grund aus fester Auswahl; er ist mit dem Entscheid gelöscht. **Migration:** Tag
  `eduksx-role-request-migrations`.
- **Administrationsseiten, Etappe 3 (#680):** «Sicherungen», «Mail», «Sicherheitsprotokoll», «Warteschlange» und «Laufzeit», ab Werk aus. **Im Modul, sobald «Warteschlange» an
  ist:** wiederholbare Aufträge sowie Lösch- und Sperraufträge mit `Admin\FailedJobs` melden.
- **Administrationsseiten, Etappe 4 (#681):** «Auskunft», «Archivangebote», «Papierkorb» und «Löschfristen», ab Werk aus. Die Auskunft prüft Identität und zweite Person, entsteht
  nur in der Antwort und wird ohne Namen gemeldet. **Migration:** Tag `eduksx-disclosure-migrations`. **Im Modul:** Leserecht je Archivart mit `ArchiveOffers::readUsing()` melden und
  in `RetentionItem` die Person nennen (`personId`), sonst bleiben Angebote und Datum verborgen.
- **Rückseite ohne Konto lesen und drucken (#690):** Rechte mit `guest_entry` dürfen neu auch auf `read_class` und `print_class` enden: Angaben der abgebenden Lehrpersonen derselben
  Klasse, je Kind. Es gelten dieselben Bedingungen wie beim Erfassen. **Im Modul:** Rechte anlegen, bestehende Freigaben beenden und neu beantragen und die Pflichten bei `GuestEntries` einhalten. Ident muss
  zuerst denselben Core nutzen; ältere Versionen weisen diese Rechte ab.

### Geändert
- **Papierkorb (#681), Bruch:** Wiederherstellen verlangt neu zusätzlich das Recht aus `eduksx.trash.restore_ability`, auch in der API. **Im Modul:** Recht mit `sensitive` in einer
  eigenen Rolle anlegen, die keine Vorlage vergibt. Ohne diese Angabe bricht `Trash::restore()` ab, und die Systemprüfung `trash` warnt.
- **Auskunft durch die Administration (#681), Bruch:** `PersonalData::forAdministration()` ist gesperrt, bis `eduksx.disclosure.assessed_on` das Datum der nachgeführten
  Folgenabschätzung nennt. **Im Modul:** Folgenabschätzung nachführen, dann das Datum eintragen. Eigene Liste `eduksx.system.checks` mit `admin_pages` ergänzen.
- **Mail-Protokoll (#680):** höchstens 90 Tage, auch wenn `eduksx.mail_log.retention_days` mehr nennt.
- **Entschiedene Rollenanträge (#679):** Sie werden neu nach 30 Tagen gelöscht statt nach einem Jahr; `eduksx.role_requests.retention_days` ist auf 30 begrenzt. Der Nachweis bleibt im
  Sicherheitsprotokoll.
- **Rollenanträge (#678):** Offene Anträge verfallen nach 30 statt 7 Tagen, verfallene löscht der Zeitplan nach weiteren 30 Tagen (`eduksx.role_requests.expired_retention_days`). Mehr als 30 Tage gelten nie.
  **Im Modul:** Wer die Konfiguration veröffentlicht hat, behält den alten Wert und ändert `valid_days` selbst.
- **Export des Plattformprotokolls (#683):** `AuditLog::platformExport()` nennt in `delete_by`, bis wann die Datei gelöscht sein muss (7 Tage). **Im Modul:** Datum beim Herunterladen anzeigen.

### Behoben
- **Kontoverwaltung unter PostgreSQL (#696):** Sie bricht nicht mehr ab, wenn das Modul die Konten in `role_requests` oder `account_requests` als UUID führt. **Im Modul:** Eine eigene
  Funktion `lower(uuid)` als Übergang kann weg.
- **Tests mit Speichergrenze (#684):** Eine Endlosschleife im Mutationstest bricht jetzt selbst ab und füllt nicht mehr den Runner.

## [0.21.0] – 2027-01-01

### Hinzugefügt
- **Zurückgespielte Datenbank erkennen (#653):** Kennt die Datenbank die letzten Löschungen im Löschregister nicht, hält das Modul an: `/health` und alle Anfragen
  antworten mit 503, Zeitplan und Warteschlange warten, bis `eduksx:loeschregister --anwenden` gelaufen ist. Dazu `--probelauf` (nur zählen) und der Notfallweg
  `--notfall=<Geschäftsnummer>` bei fehlendem oder beschädigtem Register. **Migration:** Tag `eduksx-erasure-migrations`. **Im Modul, sobald ein Löschregister
  eingerichtet ist:** im Wartungsmodus aktualisieren, migrieren, `eduksx:loeschregister --anwenden --probelauf` prüfen, `--anwenden` ausführen, erst dann öffnen. Ohne
  diesen Schritt antwortet das Modul mit 503, wenn das Register schon Einträge hat. Ausnahmen unter `eduksx.erasure_guard`.
- **Mails auf dev und test umleiten (#648):** Ausserhalb der Produktion gehen Mails nur an `.example` und an erlaubte Domains (`EDUKSX_MAIL_ALLOWED_DOMAINS`), alle andern
  an `EDUKSX_MAIL_REDIRECT_TO`. Von selbst ein; ohne Adresse entfallen die Mails. **Im Betrieb von dev und test:** Adresse eintragen. **Im Modul:** nach der
  Umleitung keine Empfänger mehr ergänzen (eigene Listener auf `MessageSending`).
- **Tage in Schweizer Zeit (#654):** `Data\Days` rechnet «gültig ab» und «bis und mit» in der Zeitzone der Schule (`EDUKSX_TIMEZONE`, Vorgabe Europe/Zurich). **Im Modul:** eigene
  Umrechnung ersetzen. `Days::period()` liefert den Zeitraum «von … bis und mit …» für einen Filter (#669).
- **Papierkorb (#657):** `Trash\Trash` zeigt Gelöschtes mehrerer Tabellen in einer Liste und stellt es wieder her; nach 30 Tagen (`EDUKSX_TRASH_DAYS`) löscht der Löschlauf endgültig.
  **Im Modul:** Trait `Trashable`, je Art eine `TrashKind`, Spalte `deleted_by_id`; `eduksx.retention.enabled` einschalten.
- **Auskunft «alle Daten einer Person» (#658):** `Disclosure\PersonalData` stellt alle Daten zu einem Konto zusammen, für die Person selbst oder durch die Administration auf ein Gesuch. Der
  Core liefert seine eigenen Tabellen. **Im Modul:** eigene Abschnitte melden, Rechte mit `authorizeUsing()` festlegen, `assertPersonalDataComplete()` in den Konformitätstest
  aufnehmen, eigene Abfragen auf Tabellen des Core entfernen.

### Geändert
- **Inhaltsregeln des Browsers (#659), Bruch:** Core setzt die ganze Content Security Policy, dazu Trusted Types und Seiten, die andere Websites einbetten dürfen. Ab Werk nur gemeldet.
  `EDUKSX_SCRIPT_POLICY` heisst neu `EDUKSX_CONTENT_POLICY` und gilt für alle Regeln; stand er auf `enforce`, bleiben fremde Skripte blockiert. Die Systemprüfung `script_policy` heisst
  `content_policy`. **Im Modul:** eigene Kopfzeile und Meldeadresse entfernen, fremde Quellen unter `eduksx.security_headers` nennen, eigene Liste `eduksx.system.checks` anpassen.
- **Ausnahmen im Protokoll (#649):** Es stehen nur Art, Code und Stelle da, nicht der Text, denn er kann Namen enthalten. Solange befristetes Debug für die Organisation läuft,
  kommt der Text maskiert und gekürzt dazu. **Im Modul:** beim Protokollieren immer die Ausnahme selbst mitgeben (`['exception' => $e]`), nie nur ihren Text.
  `Masking::array()` hat dafür eine weitere optionale Angabe; bestehende Aufrufe laufen unverändert.
- **Angemeldete Seiten nicht aufbewahren (#656):** Antworten der Gruppe `web` tragen mit Anmeldung oder in der Sitzung ohne Konto `Cache-Control: no-store`. Abschalten mit
  `eduksx.security_headers.no_store_when_authenticated`. **Im Modul:** eigene Middleware dafür entfernen; mit Inertia zusätzlich `history.encrypt` einschalten und beim
  Abmelden `Inertia::clearHistory()` aufrufen.
- **Zuweisungen (#654):** Beginn und Ende gelten in Schweizer Zeit statt in UTC. Bestehende Enden um 23:59:59 UTC bleiben und gelten als ganzer Tag.
- **Protokoll und Halt (#669):** Filter und Zeitraum eines Halts zählen Tage in Schweizer Zeit statt in UTC. Bestehende Halte behalten ihre Einträge; die Zeitpunkte in Listen und
  Export bleiben in UTC.
- **Heikle Befehle ohne Mailversand (#667):** Gibt der Versandweg nichts hinaus (`MAIL_MAILER=array` oder `log`), warnen Befehl und Systemseite. Schritte mit zwei Personen
  werden in der Produktion dann abgewiesen, wie ohne Funktionsadresse. Das gilt auch für `passkey-pflicht off` und `anmeldemodus local`. **Im Betrieb:** Mailversand einrichten, bevor solche Befehle nötig werden. **Im Modul:** Tests, die solche
  Befehle als Produktion laufen lassen, setzen `mail.default` auf `smtp` und `Mail::fake()`. Auch die Meldung zum Stichtag der Plattformrollen gilt dann als nicht gesendet; der nächste Lauf versucht
  es nochmals (#672).

### Behoben
- **Tabelle auf SQLite nicht STRICT (#666):** `service_account_audit_holds` besteht jetzt den Konformitätstest, auch wenn sie schon Einträge hat. **Migration:** Tag
  `eduksx-service-account-migrations`. Für eigene Tabellen gibt es `StrictSchema::makeStrict()`.

## [0.20.0] – 2027-01-01

### Hinzugefügt
- **Zugang ohne Konto (#570, KONZEPT-ROLLEN F145):** Link tauschen, ohne dass der Brief neu verschickt werden muss (`replaceLink()`); auf Wunsch der Eltern ohne
  Zugangscode weiter (`endAccessCode()`); Fristen und Grenzen je Zweck (`eduksx.guest_access.purposes`); zusätzlicher Code in der laufenden Sitzung
  (`Access\GuestStep`); Tippfehler im Zugangscode erkennen (`typo()`); handelnde Person im Protokoll. **Migration:** Tag `eduksx-guest-access-migrations`.
- **Besonders schützenswerte Angaben durch abgebende Lehrpersonen (#570, KONZEPT-IDENT UT9):** `Access\GuestEntries`, ab Werk aus
  (`EDUKSX_GUEST_SENSITIVE_ENTRY`). Zwei Personen schalten die Erfassung je Klasse ein, je Kind und nur mit frischem Code über einen zweiten Kanal. **Im Modul:** Rechte mit
  `guest_entry` kennzeichnen, Recht `guest_access.sensitive_entry` ins Manifest aufnehmen, Urheberschaft prüfen; mit Ident erst, wenn Ident diesen Core nutzt. **Mit
  echten Daten erst nach der Beurteilung durch die Fachperson.**
- **KI-Aufrufe (#576, KONZEPT-CORE 4.3a):** `Ai\ModelCall` ruft Claude oder einen OpenAI-kompatiblen Dienst mit festem Antwortformat auf. Texte mit Anzeichen für
  Personendaten gehen nie hinaus. Dazu `Ai\ForeignText` und `Ai\PersonalHints`. Ohne Aufruf geschieht nichts; für Claude
  installiert das Modul `anthropic-ai/sdk` ab 1.25.
- **Sicherer Abruf fremder Adressen (#652, API-Standard G3):** `Fetch\SafeFetch` ruft Adressen ab, die jemand erfasst hat, ohne dass ein Aufruf im internen Netz landet; `options()` für eigene
  Aufrufe, Ausnahmen mit `EDUKSX_FETCH_INTERNAL_HOSTS`, Proxy mit `EDUKSX_FETCH_PROXY`. Ereignisse an erfasste Adressen mit `EventRecipient(…, entered: true)`. **Im Modul:** eigene
  Prüfung (`UrlGuard`) ersetzen.
- **Excel und CSV lesen (#571):** `SpreadsheetReader::table()` liefert Datum, Zeilennummern und ein wählbares sichtbares Blatt, `sheets()` die Namen der Blätter.

### Geändert
- **Zugang ohne Konto (#570), Bruch:** `requestCode()` und `verifyAccessCode()` liefern keinen Code mehr, sondern `code_id`; der Code entsteht erst beim Senden mit
  `GuestAccess::draw()`. Zugangscodes haben 13 statt 12 Zeichen; **schon verschickte Zugangscodes gelten nicht mehr**, das Modul stellt neue Briefe aus. Für die Sperre
  zählen nur noch Versuche aus einer begonnenen Anmeldung, alle andern bleiben im Protokoll. Zwischen zwei Codes liegen mindestens 30 Sekunden.
- **Tabellen herunterladen (#572):** PHP erzeugt Dateien nur noch im Arbeitsspeicher, nie auf der Platte. Mit `singleLine: true` ersetzt CSV Zeilenumbrüche durch Leerzeichen.
- **Mailserver (#652), Bruch:** Es gilt dieselbe Adressregel wie beim sicheren Abruf. `SmtpHost::isPublic()` heisst neu `Fetch\Addresses::isPublic()`. Link-lokale Adressen und Metadatendienste
  bleiben auch mit `EDUKSX_MAIL_SMTP_PRIVATE_HOSTS` gesperrt.
- **Excel lesen (#571):** weitere Grenzen gegen präparierte Dateien (Packverhältnis, Textmenge).

## [0.19.0] – 2027-01-01

### Hinzugefügt
- **Ereignisse an andere Module senden (#591):** `Events\EventOutbox` legt ein Ereignis mit der Änderung zusammen ab und stellt es signiert zu, der Reihe nach und
  mit Wiederholung. Nur Kennungen, keine Inhalte; ab Werk aus. **Migration:** Tag `eduksx-outbox-migrations`. **Im Modul:** Empfänger in `eduksx.outbox` eintragen.
- **Trennung der Organisationen im Modell (#592):** Trait `Eloquent\BelongsToOrganization`, auch für Aufträge in der Warteschlange. `Testing\AssertsOrganizationScope`
  findet Modelle ohne Trennung. **Im Modul:** eigenen Trait ersetzen, Schritte in `docs/ANLEITUNG-MANDANTENTRENNUNG.md`.
- **Löschlauf nach Fristen (#595):** `Retention\RetentionRun` zählt zuerst, prüft Sperren und Frist und hält den Nachweis fest; `eduksx:loeschlauf`, ab Werk aus.
  **Im Modul:** je Art eine `RetentionCategory` anmelden.
- **Umzug nach PostgreSQL (#596):** `eduksx:datenbank-umziehen` kopiert eine SQLite-Datei vollständig oder gar nicht, mit Probelauf.
- **Alle Sitzungen beenden (#596):** `eduksx:sitzungen-beenden` zählt zuerst und beendet erst mit `--ausfuehren`. **Im Modul:** eigene Sitzungen mit
  `AllSessions::alsoEnd()` anmelden.
- **Laufende Version anzeigen (#593):** `Platform\AppVersion` liefert Version, Stufe und Build; `eduksx:version-json` schreibt sie für die Oberfläche.
- **Erscheinungsbild der Schule (#597):** Die Administration gibt Stil, Theme, Dichte und wählbare Themes vor; die eigene Wahl bleibt im Browser. Ab Werk aus,
  Schalter `eduksx.appearance.enabled`.

### Geändert
- **Bruch für den Betrieb: Notausgang `anmeldemodus local` (#645, KONZEPT-ANMELDUNG AU4):** Module, die den Rückweg von Ident nicht gehen können, brauchen dafür die Feststellung des
  Betriebs und einen Ausfall von fünf Arbeitstagen oder die Einstellung. Danach sind alle mit Ident verknüpften Konten gesperrt, auch für Passkeys, bis zwei Personen
  sie mit `--freigeben` einzeln freigeben. **Migration:** Tag `eduksx-federation-migrations`.
- **Testmail (#598):** Scheitert sie, nennt die Meldung den Grund: Verbindung, Verschlüsselung, Anmeldung, Absender oder Empfänger.
- **SMTP-Server (#609):** Server und Port prüft der Core schon beim Speichern, mit Meldung am Feld. `EDUKSX_MAIL_SMTP_NAMES_ONLY=true` verlangt Servernamen statt
  IP-Adressen. Ein Tippfehler in `EDUKSX_MAIL_SMTP_PRIVATE_HOSTS` öffnet interne Adressen nicht mehr; 6to4-Adressen sind gesperrt.
- **Testhost (#644):** zeigt die Systemübersicht; Anleitung in `docs/TESTEN.md`.

## [0.18.0] – 2027-01-01

### Hinzugefügt
- **Passkey-Pflicht für Lernende (#424, KONZEPT-ANMELDUNG §3e):** je Organisation oder Klasse einschaltbar, ab Werk aus. Die Lehrperson bestätigt die erste
  Einrichtung und das Zurücksetzen mit einer Kennzahl am Gerät; die Schule erhält täglich eine Zusammenfassung. **Migration:** Tag
  `eduksx-student-passkey-migrations`. **Im Modul:** `StudentPasskeyAccounts` binden und die Rechte `accounts.student_passkey_duty` und
  `accounts.student_passkey_confirm` ins Manifest aufnehmen.
- **Konto mit Passkey verknüpfen (#424, PP8):** Unter der Pflicht bestätigt die Person das Verknüpfen mit einem Anbieter mit dem Passkey statt mit dem Passwort.
- **Ablauf des zweiten Faktors (#594):** `Auth\TwoFactor` richtet den Einmalcode ein, prüft ihn bei der Anmeldung, erneuert Wiederherstellungscodes und schaltet aus.
- **Bestätigung für einen Abruf (#594):** `Auth\PurposeConfirmation` gilt für genau einen Zweck und ein Ziel, einmal und 2 Minuten.
- **Protokoll einer gelöschten Schule (#437, KONZEPT-ROLLEN AI8):** `eduksx:schulprotokoll` hält die Weisung der Schule fest, schliesst das Protokoll und gibt
  es heraus oder löscht es, zu zweit. Ohne Weisung liest es niemand mehr; Auskunft und Herausgabe gehen mit `Access\AuditSuccession` zu zweit. **Migrationen:**
  Tags `eduksx-security-migrations` und `eduksx-access-assignment-migrations`.
- **Update aus der Administration anstossen (#98):** nur beim Selbst-Hosting, ab Werk aus. Der Core legt einen Auftrag ab, das Update macht der Update-Dienst der
  EduKSX-Suite. Umgebung: `EDUKSX_UPDATE_JOBS`, `EDUKSX_UPDATE_JOBS_PATH`; Recht `system.update`.

### Geändert
- **Einstiegsseiten (#573):** Seiten aus `eduksx.auth.entry_paths` leitet der Core bei abgelaufener Sitzung nie um; ein Zugangslink bleibt erhalten. **Im Modul:**
  eigene Einstiegsseiten eintragen.
- **Erster Passkey von Lernenden unter der Pflicht (#424):** `Passkeys::registrationOptions()` lehnt ihn ohne Bestätigung der Lehrperson ab (`confirmation_required`).
- **CI (#639):** Composer-Baustein des Blueprints statt der eigenen Action.
- **Doku:** Dauer und Abbruch beim Rückweg von Ident (#638), Datenschutzangaben im Blueprint und Wegweiser `docs/DATENSCHUTZ.md` (#640).

### Behoben
- **Anmeldemodus (#641):** Bei zwei Wechseln zur selben Zeit gilt immer der zuletzt gespeicherte; bisher entschied der Zufall.

## [0.17.0] – 2027-01-01

### Hinzugefügt
- **Bausteine ausprobieren (#613):** Acht Karten auf «Was Core mitbringt» führen mit «Ausprobieren» zur bedienbaren Seite in der Test-UI von
  EduKSX-UI. Keine Anpassung im Modul.
- **Testmatrix für jede Route (#631):** `Testing\AssertsRouteMatrix` und `RouteMatrix` prüfen jede Route ohne Anmeldung, mit zu tiefer Rolle und mit
  fremder Kennung; eine neue Route ohne Angabe lässt den Test scheitern. **Im Modul:** einen Test mit `assertRouteMatrix()` anlegen.
- **Rückweg von EduKSX-Ident (#632, KONZEPT-ANMELDUNG AU4):** `eduksx:ident-rueckweg` führt eine Organisation nach einem dauerhaften Ausfall auf die lokale
  Anmeldung zurück, zu zweit. Alle ihre Konten bleiben gesperrt, bis die Schule sie abgeglichen hat. **Migration:** Tag
  `eduksx-access-assignment-migrations`. **Im Modul:** `hasOtherLogin()` berücksichtigt `AuthMode::returnsToLocal()`. Anleitung: ANLEITUNG-ROLLENMODELL.
- **Meldung bei Ausfall des Anmeldedienstes (#627):** eigener, verständlicher Text; `EDUKSX_SIGN_IN_SUPPORT` nennt die Stelle der Schule.
- **PgBouncer in der CI und Lasttest (#619):** Die Trennung in PostgreSQL wird bei jedem Lauf auch hinter PgBouncer geprüft. Lasttest mit `EDUKSX_TEST_LAST=1`.

### Geändert
- **Bruch: Prüfweg bei geschützten Konten (#626):** `AccountManagement::resetFactor()` und `unlock()` verlangen ab Rang 2 einen `RequestCheck`. **Im Modul:**
  Auswahl auf der Seite ergänzen und übergeben, vor eigenen Änderungen `requestChecked()` aufrufen.
- **Bruch für den Betrieb: weitere Befehle nur zu zweit (#617):** `anmeldemodus local`, `passkey-durchsetzung off`, `passkey-pflicht off`,
  `verknuepfungen-pruefen --loesen` und `--geklaert` und die Entscheide in `bestandsabgleich` verlangen Auftrag, Kürzel und zwei Personen.
- **`anmeldemodus local` nicht mehr, solange Ident eine Organisation führt (#632):** Dafür gibt es `eduksx:ident-rueckweg`. Module, die ihn nicht gehen können,
  behalten den bisherigen Weg.
- **Bestandsabgleich (#623):** Bei `unknown` bleibt auf Wunsch des Moduls nur das letzte Konto der Verwaltung offen. **Migration:** Tag
  `eduksx-ident-reconciliation-migrations`.
- **Übergabe von Rollen an Ident (#633):** nicht mehr in Modulen ohne Schule beim Konto; dort steht ein Hinweis auf «Zuweisungen».
- **Zugang ohne Konto (#630):** Privilegierte, besonders schützenswerte und erhöht geschützte Rechte weist der Core immer ab, auch bei falschem Manifest.
- **Lizenzübersicht (#625):** Scalar und Swagger UI ergänzt.

### Behoben
- **Sicherheitsprotokoll unter Last (#619):** Auf PostgreSQL konnten viele gleichzeitige Einträge scheitern. Sie entstehen jetzt nacheinander.

## [0.16.0] – 2026-12-31

### Hinzugefügt
- **Passkey-Pflicht für lokale Konten (#424, Teil 1; KONZEPT-ANMELDUNG §3d; Rollenkonzept 1.69, E124, F140):** Lokale Konten richten innert 30 Tagen
  einen Passkey ein, privilegierte innert 7. Danach öffnet das Passwort allein keine Sitzung mehr, nach weiteren 90 Tagen wird das Konto
  gesperrt. Dazu gehören Einrichten, Wiederherstellen bei verlorenem Gerät und befristete Ausnahmen mit dem neuen Recht
  `accounts.passkey_exception`. Lernende, selbst registrierte Externe und Notfallkonten sind ausgenommen. **Migration, nur wer den Zusatz nutzt:** Tag
  `eduksx-account-passkey-migrations`. **Im Modul:** `Accounts\PasskeyAccounts` umsetzen und binden; ohne das ändert sich nichts. Mit der
  Bindung schaltet sich die Pflicht ein, sobald alles bereit ist, ausser mit `EDUKSX_PASSKEY_REQUIRED=false`. Anleitung: README,
  «Passkey-Pflicht für lokale Konten».
- **Neue Passkeys nur mit Prüfung der Person (#424):** Ein Gerät, das weder PIN noch Fingerabdruck oder Gesicht prüft, wird schon beim Einrichten
  abgewiesen. Bisher fiel das erst bei der Anmeldung auf.
- **Seite «Was Core mitbringt» (#613):** `site/bausteine.html` auf GitHub Pages zeigt alle Bausteine mit Kurzbeschreibung und der Angabe, ob sie
  für ein Modul Pflicht sind, die meisten mit Vorschau. Texte und Labels stehen je Bereich unter `angebot` in `tests/bausteine.php`. Keine Anpassung im Modul.
- **Seiten für Administration, System und Entwickler aus dem Core (#600 bis #606):** Navigation, Rollen und Rechte, Sitemap, Systemzustand,
  Umgebungsvariablen, Datenbankschema und API-Beschreibung (Scalar und Swagger UI). Der Core liefert Route, Recht und Daten, das Modul die Ansicht;
  jede Seite ist einzeln einzuschalten und verlangt ein eigenes Recht. **Im Modul:** `eduksx.admin_pages` einrichten,
  `AdminPages::renderUsing()` setzen, eigene Einträge mit `Navigation::add()` und Seiten ohne Menü mit `Sitemap::page()` nennen, dazu die Tests
  `assertAdminPagesConform()` und `assertSitemapComplete()`. Geheimnisse erscheinen nie, auch nicht maskiert; `DB_USERNAME` gilt neu als
  geheim. Die Seite mit den Umgebungsvariablen verlangt eine frische Bestätigung und hinterlässt je Aufruf einen Eintrag im Sicherheitsprotokoll.
  Ohne Anmeldung zeigen `/api/docs`, `/api/swagger`, `/api/openapi.json` und `/api/postman.json` nur öffentliche Operationen: Was in der
  OpenAPI-Datei `x-eduksx-internal: true` trägt, fehlt dort. Beide Darstellungen richten sich mit `resources/js/api-console.js` ein und sprechen
  nur mit dem eigenen Server. Keine Migration.
- **Zugriffe von Diensten für die Schule (#558):** Die Seite «Protokoll» zeigt, welche Dienste wann auf die Daten der eigenen Schule zugegriffen
  haben, und exportiert sie (`AuditLog::services()`, `exportServices()`). Die Migration von #301 genügt.
- **Auskunft zu einem Datensatz (#299):** `AuditLog::record()` und die Seite «Protokoll» nennen zu einer internen Referenz die Zugriffe auf Felder mit
  erhöhtem Schutz, die Bekanntgaben und die Zugriffe von Diensten, ohne Inhalt und ohne handelnde Person. Keine Migration.
- **Geschützte Werte einzeln anzeigen (#556):** `Access\ProtectedValues` zeigt einen Wert erst nach dem Klick, nach geprüftem Recht und mit genau einem
  Eintrag im Sicherheitsprotokoll, der den Wert nie nennt. **Im Modul:** Felder und Zwecke in `eduksx.protected_values` eintragen, eine Route mit
  POST ohne Kennung in der Adresse anlegen, `assertProtectedValuesConform()` aufnehmen. Keine Migration.
- **Auffällige Zugriffe und Angriffe melden (#298, #385):** Mit `EDUKSX_ALERTS=true` meldet der Core viele Fehlanmeldungen, viele geschützte Datensätze in kurzer
  Zeit, viele abgelehnte Zugriffe und jede neue Zuweisung mit erhöhten Rechten an eine Funktionsadresse, höchstens einmal je Stunde, Muster und
  Konto. Der Text nennt keine Person, keine Adresse und keinen Datensatz. Eine Anmeldung in einem neuen Browser oder Land meldet er der Person
  selbst. Ab Werk aus; zuerst die Schule informieren. **Im Betrieb:** `EDUKSX_ALERT_CONTACTS` setzen, für das Land
  `EDUKSX_ALERT_COUNTRY_HEADER`. **Migration:** `php artisan vendor:publish --tag=eduksx-sign-in-environment-migrations`, dann `migrate`. **Im Modul:**
  `Alerts::schoolUsing()`, `SignInNotices::addressUsing()` und nach einer Anmeldung mit Passwort `SignInEnvironment::succeeded()`.

### Geändert
- **Kontosperre (#385):** Nach 10 Fehlanmeldungen in 15 Minuten nimmt `LoginThrottle` für dieses Konto 15 Minuten lang kein Passwort an, egal von welcher
  Adresse; Passkey und EduKSX-Ident bleiben offen, Notfallkonten sind ausgenommen (`eduksx.auth.lock`). Gilt auch ohne `EDUKSX_ALERTS`. **Im Modul:**
  `LoginThrottle::hit()` die Konto-ID als drittes Argument geben, wenn das Konto besteht, und `blockedFor()` nur vor der Prüfung eines
  Passworts fragen. Keine Migration.
- **Zusammengefasste Ablehnungen (#298):** Bei erhöhtem Schutz nennt der Eintrag auch, wie viele verschiedene Datensätze betroffen waren
  (`records_distinct`), und höchstens 100 Referenzen. Keine Anpassung im Modul.
- **Gelöste Verknüpfung (#557):** Der Eintrag im Sicherheitsprotokoll bleibt bis zum Ende der Sperre, neu höchstens 5 statt 10 Jahre ab dem Lösen, auch
  bei bestehenden Einträgen. Ein Halt geht vor. Keine Migration, keine Anpassung im Modul.
- **Mail-Protokoll (#390):** `MailLog::overview()` liefert den maskierten Empfänger (`an`) nur noch mit dem eigenen Recht `mail_recipients.read`, sonst fehlt
  das Feld und `empfaenger` ist `false`. **Im Modul:** Recht im Berechtigungsmanifest aufnehmen und vergeben, die Ansicht ohne `an` vertragen.
- **Protokoll der Schule nur mit Zweck (#436):** Liste, Auskunft und Export verlangen eine feste Zweckkategorie und eine Geschäftsnummer; beides steht im
  Eintrag der Abfrage. Der Export enthält An- und Abmeldungen nur auf ausdrückliche Wahl. Die Seite «Protokoll» fragt beides ab und merkt es sich
  eine Stunde. **Im Modul:** `Security\AuditPurpose` übergeben: `AuditLog::entries($org, $wer, $zweck, …)`, `subject($org, $konto, $wer, $zweck)`,
  `export($org, $wer, $zweck, …)` und mit Ident `SecurityLogReader::page()`, `all()` und `subject()` mit `$zweck` an zweiter Stelle. Eine
  überschriebene Ansicht `access.audit` anpassen. Keine Migration.
- **Protokoll der Servicekonten (#301, #558):** Einträge lassen sich nicht mehr von Hand ändern oder löschen, haben feste Fristen und beachten einen Halt.
  **Migration:** `php artisan vendor:publish --tag=eduksx-service-account-migrations`, dann `migrate`. **Im Modul:** Endpunkte mit besonders
  schützenswerten Scopes rufen vor der Antwort `ServiceAccessLog::records()` auf, sonst antwortet die API mit 500; eigene Fristen für eigene Aktionen
  in `eduksx.service_accounts.audit_months`; prüfen mit `assertServiceAccountsConform()`. Wer `ServiceAccountAudit` bisher in einem eigenen Lauf löscht,
  entfernt diesen (**Bruch**); das Löschen löst sonst einen Fehler aus.
- **Eingeschränkte Bearbeitung (#523):** Solange sie gilt, wartet die Löschung; war die Löschfrist abgelaufen, folgt nach dem Aufheben einmal eine
  Nachfrist von 30 Tagen. Nach Fristablauf liegt die Überprüfung höchstens 90 Tage voraus und jede Verlängerung braucht eine zweite Person.
  **Migration:** `php artisan vendor:publish --tag=eduksx-processing-restriction-migrations`, dann `migrate`. **Im Modul:** vor jedem Löschen
  `Access\RestrictedDeletions::check()` fragen; `ProcessingRestrictions::review()` verlangt neu einen Grund aus `REVIEW_REASONS` und meldet mit `false`,
  dass eine zweite Person bestätigen muss (`confirmReview()`); auf `DeletionGraceStarted` hören und der Person das Datum mitteilen.

### Behoben
- **Kontoverwaltung mit eigener Tabelle `role_requests` (#616):** Sperren, Entsperren und Zurücksetzen scheiterten seit 0.15.0 mit dem Fehler 500, wenn
  ein Modul unter diesem Namen eine eigene Tabelle hat (EduKSX-Glossary). Der Rang eines Kontos liest Rollenanträge jetzt nur aus einer Tabelle mit
  dem Aufbau des Core und beachtet `eduksx.role_requests.table`. Keine Migration, keine Anpassung im Modul.

## [0.15.0] – 2026-12-31

### Geändert
- **Trennung der Organisationen in der Datenbank (#566):** Module können ihre Tabellen in PostgreSQL mit Row-Level Security schützen
  (`Database\RowSecurity`, Middleware `eduksx.organization`, `Database\OrganizationJob`). Vergisst der Code einen Filter, liefert die Datenbank
  trotzdem nur Zeilen der eigenen Organisation. Dazu `eduksx:datenbank-zugaenge` (SQL für getrennte Zugänge), `eduksx:trennung-pruefen`,
  `Security\AcrossOrganizations` (protokollierte Abfrage über alle Organisationen) und `assertRowSecurityConforms()`. Nichts davon ist von
  selbst eingeschaltet, keine Migration. **Im Modul:** `docs/ANLEITUNG-MANDANTENTRENNUNG.md`. Mit geschützten Tabellen brauchen Sicherung und
  Zurückspielen eigene Zugänge (`EDUKSX_BACKUP_CONNECTION`, `EDUKSX_RESTORE_CONNECTION`). Rückrufe von `ErasureRegister` und
  `BackupRestore::after()` erhalten zusätzlich den Namen der Verbindung; bestehende laufen unverändert.
- **Passwortliste:** Eine geänderte Einstellung `eduksx.auth.password_blocklist` gilt sofort, auch in einem Prozess, der die Liste schon gelesen hat.
  Keine Anpassung im Modul.
- **Plattformrollen beim Anschluss an EduKSX-Ident, Schritt 2 (#563):** Der Wechsel des Anmeldemodus zu Ident braucht eine Freigabe. Zuerst
  bestätigen zwei Personen auf der Seite «Plattformbetrieb» ihre Betriebsrolle aus Ident, dann geben zwei Personen mit `eduksx:ident-wechsel` frei;
  beides gilt höchstens 7 Tage. Ein Konto mit lokaler Betriebsrolle verknüpft sich erst, wenn Ident ihm die Rolle auch gibt. Bis zum Stichtag setzt
  `eduksx:plattformbetrieb` die Betriebsrolle weiterhin, solange weniger als zwei wirken. **Migration:**
  `php artisan vendor:publish --tag=eduksx-access-assignment-migrations`, dann `migrate`; ohne sie ist der Wechsel gesperrt. **Im Modul:** Texte für
  die Gründe `release_missing`, `operators_missing` und `services_unannounced` von `AuthModeRefused` ergänzen; eine überschriebene Ansicht
  `access.platform` anpassen (Abschnitt `cutover`).
- **Plattformrollen beim Anschluss an EduKSX-Ident, Schritt 1 (#563):** Mit dem Wechsel des Anmeldemodus, spätestens 30 Tage nach dem Eintragen von
  Ident, ruhen alle lokalen Plattformrollen ausser den fachlichen und jenen der Notfallkonten. Neu gilt das auch für Servicekonten: Ihre
  Plattformrolle ruht, und ihre bisherigen Tokens enden, frühestens 14 Tage nach der Ankündigung. Offene Anträge und Vorschläge verfallen. Der
  Betrieb erhält ab dem 20. Tag täglich eine Meldung. Die Karenz der Funktionstrennung beginnt mit dem Ruhen und gilt auch für die Betriebsrolle aus
  Ident. Keine Migration. **Im Modul:** auf `Access\PlatformRoleRested` (Meldung an die Person) und `Service\ServicePlatformRoleEnding` (Meldung an
  die verantwortliche Person eines Servicekontos) hören. **Betrieb:** Instanzen, die schon länger als 30 Tage an Ident angeschlossen sind, prüfen vor
  dem Update, ob ein Servicekonto eine lokale Plattformrolle hat: Sie ruht mit dem ersten täglichen Lauf.
- **Rechteverwaltung mit eigener Datenhaltung, Schritt 2 (#516):** Auch die Seite der jährlichen Überprüfung spricht neu mit einem Vertrag,
  `Access\ReviewDesk`, mit gemeinsamen Tests in `Testing\AssertsReviewDesk`. Wer `AssignmentDesk` selbst umsetzt, setzt auch diesen um. Keine
  Migration. **Im Modul:** nichts zu tun, ausser bei überschriebener Ansicht `access.reviews`: Einträge sind Objekte (`ReviewEntry`), und das Formular
  schickt `stand` mit.
- **Rechteverwaltung mit eigener Datenhaltung, Schritt 1 (#516):** Die Seiten für Zuweisungen und Anträge sprechen neu mit dem Vertrag
  `Access\AssignmentDesk`. Ab Werk gelten die Tabellen des Core; EduKSX-Ident kann eine eigene Umsetzung anschliessen und prüft sie mit
  `Testing\AssertsAssignmentDesk`. Neu fällt auf, wenn jemand anderes einen Eintrag seit der Anzeige geändert hat, und Abweisungen erscheinen in der
  Sprache der Person. Keine Migration. **Im Modul:** nichts zu tun, ausser bei überschriebener Ansicht `access.assignments`: Einträge sind Objekte
  (`AssignmentEntry`), und jedes Formular schickt `stand` und `konto` mit.
- **Sperren und Zurücksetzen nach Rang (#554):** Die Kontoverwaltung sperrt und entsperrt Konten jetzt auch ohne eigene Fachrechte, zum Beispiel jenes
  einer Schulleitung. Massgebend ist der Rang des Kontos (`Accounts\AccountRank`), nicht mehr, wer mehr Rechte hat. Den zweiten Faktor eines
  geschützten Kontos setzen zwei Personen zurück, immer mit Link und Code. Konten der Verwaltung und der Plattform sowie solche mit Rechten in mehreren
  Organisationen setzt nur der Betrieb zurück. Neu ist `eduksx:konto-sperre` für Sperren, die in der Benutzerverwaltung nicht gehen. Die Person erhält beim
  Sperren und Entsperren eine Mail. Keine Migration. **Im Modul:** `compareRights()` und `ManagedAccount::$privileged` mit `AccountRank::of()` umsetzen und bei `confirmReset()` die
  Angabe `withCode` entfernen (Bruch); der Code kommt immer zurück und gehört auf den Bildschirm der zweiten Person.
- **Heikle Befehle auf dem Server brauchen Kürzel und zweite Person (#555):** Neben `--auftrag` ist `--kuerzel` Pflicht. Wo ein Befehl Rechte gibt oder
  Zugang öffnet, beantragt eine Person, und eine zweite führt ihn innert 7 Tagen mit `--bestaetigen` aus; nur die erste Einrichtung in Entwicklung und
  Test geht allein. Jeder Lauf, auch der abgewiesene, steht im Sicherheitsprotokoll und geht an die Funktionsadresse. `operator_role` und
  `grant_ability` gehören neu ins Manifest. **Eine Migration** (`--tag=eduksx-security-migrations`). **Im Betrieb:** `EDUKSX_COMMAND_CONTACT` setzen und
  eigene Skripte anpassen. **Im Modul:** beide Angaben ins Manifest übernehmen, bei eigener Liste `eduksx.system.checks` die Prüfung `commands`
  ergänzen und auf `Access\CommandRun` hören, wo die Schule informiert werden muss.
- **Zuweisung zu einem einzelnen Kind (#561, #568):** Der Core versteht Einträge im Token, deren Geltungsbereich Ident nur als Verweis nennt
  (`scopes_by_reference`). Er löst den Verweis bei Ident auf, sobald eine Prüfung ihn braucht; bis dahin und bei jedem Fehler gibt der Eintrag kein
  Recht. Vorgehaltene Geltungsbereiche sind jetzt verschlüsselt und werden stündlich aufgeräumt. Schemas der Plattform nachgeführt; eine beendete
  Zuweisung nennt nur noch Zustand und Ende. Keine Migration. **Im Modul:** bei `AccessRequest` das Kind (`pupil`) bzw. die Beziehung (`relation`) des
  Objekts nennen und beide Typen in `scope_types` aufnehmen, wo sie gelten sollen. Ident liefert solche Einträge nur an Module, deren Steckbrief
  unter `standards.core` mindestens 0.15.0 nennt.
- **Ruheregister wird gekürzt (#559):** Der Betrieb trägt mit `EDUKSX_REST_REGISTER_BACKUP_DAYS` ein, wie alt seine älteste Sicherung ist, die
  sich noch zurückspielen lässt. Danach, frühestens nach 30 Tagen, entfernt der tägliche Lauf alte Einträge und abgelöste Register; was noch
  gilt, bleibt. Die neue Systemprüfung `rest_register` zeigt den Stand. **Im Betrieb:** Angabe **vor** dem Update setzen. Ohne sie wird nichts gekürzt,
  und ausserhalb von Entwicklung und Test wirken neben Ident keine lokalen Rollen, auch nicht jene der Notfallkonten. Keine Migration. **Im Modul:** bei eigener Liste `eduksx.system.checks` die
  Prüfung ergänzen.
- **Neue Anmeldung vor jedem ersten Verknüpfen (#426):** Bevor jemand ein bestehendes Konto bestätigt, verlangt Core beim Anbieter eine neue
  Anmeldung, auch auf dem Weg über die Anmeldeseite. Wer sich dort eben erst angemeldet hat, merkt nichts; schon verknüpfte und neue Konten sind
  nicht betroffen. Bei Google wählt die Person das Konto ausdrücklich, eine erzwungene Anmeldung gibt es dort nicht. Keine Migration. **Im
  Modul:** bei Entra ID den optionalen Claim `auth_time` eintragen, sonst scheitert das erste Verknüpfen mit `login_not_fresh`; eigene Tests
  übergeben `Identity(…, freshFactor: true)`, wenn sie direkt zur Bestätigung wollen.

### Hinzugefügt
- **Bestandsabgleich: Ausnahmen des Moduls (#484, #496):** Ein Modul kann Zugehörigkeiten nennen, für die ein Austritt in Ident nicht zählt
  (`Federation\IgnoresDepartures`), und das Sperren einzelner Konten absichtlich ablehnen (`Federation\SuspensionDeclined`), etwa beim letzten Konto der
  Verwaltung. Nach dem Zurückspielen einer Sicherung blockiert ein solches Konto die Anmeldung nicht mehr. Systemprüfung und Lauf nennen die Anzahl. **Eine
  Migration**, nur für Module mit Bestandsabgleich (`--tag=eduksx-ident-reconciliation-migrations`). **Im Modul:** nur bei Bedarf umsetzen und dokumentieren, welche Konten es sind.
- **Lokale Rollen an Ident übergeben (#528):** Führt neu Ident eine Schule, schlägt die Rechteverwaltung die bisherigen Rollen des Moduls dort mit
  wenigen Klicks vor, statt sie neu zu erfassen. Die Seite `rechte/uebergabe` zeigt vorher, was übergeben wird und was nicht; bestätigt wird in
  Ident, danach entscheidet die Schule je Rolle. Ab Werk aus. Keine Migration. **Im Modul:** `RoleHandover::using()` mit den Namen der Mitarbeitenden aufrufen,
  `EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS` und `EDUKSX_IDENT_HANDOVER_TOKEN` setzen, `form-action` für Ident öffnen; erst nach den
  Voraussetzungen in der Anleitung. Eine eigene Ansicht `access.layout` um den Eintrag ergänzen.
- **Servicekonten: kurze Sperre der verantwortlichen Person hält den Dienst nicht mehr an (#560):** Meldet das Modul eine Sperre als automatisch
  und vorübergehend (`Service\ReportsTemporaryLock`), läuft ein gewöhnliches Servicekonto weiter. Nach 24 Stunden oder bei einer Wiederholung
  innert 7 Tagen ruht es und läuft danach von selbst weiter. Mit heiklen Scopes oder ohne Organisation ruht es sofort, ausser eine
  Stellvertretung ist wirksam (`proposeDeputy()`). Jede andere Sperre wirkt wie bisher. **Eine Migration**, nur für Module mit Servicekonten
  (`--tag=eduksx-service-account-migrations`). **Im Modul:** Schnittstelle am `AccountResolver` umsetzen, `ServiceResponsibles::lockChanged()` aufrufen, `sensitive_scopes` festlegen, auf
  `ServiceAccountResponsibleLocked` hören; ohne diese Schritte bleibt alles wie bisher.
- **Notfallkonto: gleichzeitiger Ausfall von Protokoll und Meldung erkennbar (#549):** Hält weder das Sicherheitsprotokoll noch eine Meldung ein
  Ereignis fest, zeigen es das Anwendungsprotokoll, die Systemprüfung `emergency_accounts` und die Kennzahl `emergency_unnoticed`. Die
  Anmeldung geht trotzdem. Keine Migration.
- **Fremde Skripte erkennen und blockieren (#530):** Der Browser meldet Skripte, die weder vom Modul stammen noch den Einmalwert der Antwort
  tragen, vorerst nur in seiner Konsole. `EDUKSX_SCRIPT_POLICY=enforce` blockiert sie. Die neue Systemprüfung `script_policy` zeigt den Stand.
  Keine Migration. **Im Modul:** Seiten nach README «Erlaubte Skripte» prüfen, danach auf `enforce` stellen; bei eigener Liste
  `eduksx.system.checks` die Prüfung ergänzen.
- **Anmeldung über einen Anbieter ohne lokales Konto (#514):** `Federation::receive()` wertet den Rücksprung aus und liefert Identität,
  Passkey-Beleg, Zeitpunkt der Anmeldung und ID-Token, ohne ein Konto zu suchen. Die gewöhnliche Anmeldung baut auf demselben Schritt auf und
  ändert sich nicht. Keine Migration. **In EduKSX-Ident:** `PortalLogin::finish()` durch diesen Aufruf ersetzen.
- **Ungeklärt gesperrte Konten werden gemeldet (#494):** Kennt Ident ein verknüpftes Konto seit mehr als 60 Tagen nicht, nennen Systemprüfung,
  Lauf und `eduksx:bestandsabgleich --status` die Anzahl, ohne Kennungen. Gelöscht wird nichts; die Frist setzt
  `EDUKSX_IDENT_RECONCILIATION_UNRESOLVED_DAYS`. Keine Migration.
- **Neues Modul ohne Handarbeit (#567):** `eduksx:module-init` macht ein neues Laravel-Projekt so weit fertig, dass der Konformitätstest direkt
  danach grün ist: Fehlerformat, Maskierung im Protokoll, Tabelle `users` nach DB-Standard, Datenklassen, Steckbrief und erste
  Rollen-Rechte-Matrix. In bestehenden Modulen bleibt `users` unberührt, offene Schritte werden genannt. Keine Migration.
- **Mikrofon und Standort für einzelne Seiten (#531, #562):** Beides bleibt ab Werk überall gesperrt. Ein Modul nennt unter
  `eduksx.security_headers.microphone_paths` und `geolocation_paths` einzelne Seiten; freigegeben wird nur für die eigene Herkunft, die Kamera
  bleibt gesperrt. Die neue Systemprüfung `browser_permissions` zeigt die geöffneten Seiten. Keine Migration. **Im Modul:** die Seite mit einem
  vollständigen Laden öffnen (README, «Mikrofon und Standort»); bei eigener Liste `eduksx.system.checks` die Prüfung ergänzen.
- **Modulliste über die Umgebung (#522):** `EDUKSX_MODULES` setzt die Module für den Modulwechsel als JSON und ersetzt `eduksx.modules`. http ist
  nur für `localhost` erlaubt; Adressen mit Zugangsdaten sind ungültig. Fehler zeigt die neue Systemprüfung `modules`. Keine Migration.
  **Im Modul:** bei eigener Liste `eduksx.system.checks` die Prüfung ergänzen.
- **Sicherheitsprotokoll nach Art der handelnden Stelle filtern (#515):** `SecurityLogReader` und `AuditLog` nehmen den Filter `actor_type` mit
  fester Liste an, zum Beispiel `operator` für die Handlungen des Betriebs. Unbekannte Werte werden abgewiesen. Keine Migration. **Im Modul:**
  eigene Abfragen auf die Tabelle ersetzen.

### Behoben
- **Zugangsdaten in Adressen immer verborgen (#608):** Die Anzeige der Umgebung (`EnvironmentOverview`, `SystemOverview`) verbirgt Zugangsdaten,
  Werte der Abfrage und Anker. Adressen, die sich nicht eindeutig lesen lassen, erscheinen nur als «gesetzt». Keine Migration, keine Anpassung im Modul.

## [0.14.0] – 2026-12-30

### Hinzugefügt
- **Meldung bestehender Zuweisungen, die gegen eine Regel verstossen (#429):** Der tägliche Lauf `eduksx:zuweisungen-pruefen` meldet je
  Zuweisung und Grund einmal, wenn ein nötiges Enddatum fehlt oder Rollen unzulässig zusammentreffen: im Sicherheitsprotokoll und mit dem
  Ereignis `Access\AssignmentRuleViolated`. Geändert oder gesperrt wird nichts; `Assignments::violations()` nennt den aktuellen Stand. Keine
  Migration. **Im Modul:** auf das Ereignis hören und die Rechteverwaltung der Schule benachrichtigen.

- **Meldung unzulässiger Zuordnungen (#552):** Gibt eine schon veröffentlichte Zuordnung einer Rolle der Verwaltung das Recht für die
  eingeschränkte Bearbeitung, meldet das derselbe tägliche Lauf je Version einmal, mit dem Ereignis `Access\MappingRuleViolated`. Geändert wird
  nichts. Keine Migration. **Im Modul:** auf das Ereignis hören und die Rechteverwaltung der Schule benachrichtigen.
- **Drosselung je Funktion, auch für Module (#525):** Die Middleware `eduksx.throttle:<name>,<je Minute>` führt je Funktion einen eigenen Zähler
  mit pseudonymem Schlüssel. Grenzen lassen sich unter `eduksx.rate_limit.functions` anpassen. **Im Modul:** `throttle:N,1` auf eigenen Routen
  ersetzen. Anleitung: README, «Drosselung je Funktion».
- **Tägliches Aufräumen der Tabelle `cache` (#525):** Liegt der Zwischenspeicher in der Datenbank, entfernt der Zeitplan `eduksx-cache-prune`
  abgelaufene Zeilen. Module können einen eigenen Lauf dafür entfernen.
- **Konformitätstest für das Berechtigungsmanifest (#389):** `assertAccessManifestConforms()` prüft im Modul das Manifest nach Schema 2, auch dass
  keine Modulrolle Fachrechte mit Rechten der Technik oder der Rechteverwaltung mischt. Die Meldung nennt neu Rolle und Rechte. **Im Modul:** in
  den Konformitätstest aufnehmen, vor dem Umschalten mit dem vorbereiteten Manifest als Argument.
- **Kontolöschung in den übrigen Tabellen des Core (#398; Rollenkonzept 1.63, F127):** Beim Vergessen eines Kontos verschwindet seine Kennung auch
  aus Archivangeboten, Einstellungen, Mail-Verbindungen, Servicekonten und deren Protokoll. Ein aktives Servicekonto ohne verantwortliche
  Person meldet das Ereignis `ServiceAccountResponsibleLost` und die neue Systemprüfung `service_accounts`; es läuft weiter. Keine Migration.
  **Im Modul:** auf das Ereignis hören; bei eigener Liste `eduksx.system.checks` die Prüfung ergänzen.
- **Wechsel der Einstufung wird gemeldet (#297; Rollenkonzept 1.67, F131):** Wechselt ein Recht mit einem Update von `*_protected` zu
  `*_sensitive`, nennt das neue Ereignis `Access\RightsReclassified` die betroffenen Rollen, bevor das neue Recht wirkt; mit der Freigabe enden
  die Delegationen dieser Rollen, Zuweisungen bleiben. Vorschau: `ManifestReleases::reclassified()`. Nur im lokalen Betrieb, keine Migration.
  **Im Modul:** Das Ereignis den Personen mit `access.mappings.update` melden.
- **Seite «Schulpräsidium» in der gemeinsamen Rechteverwaltung (#422; Rollenkonzept 1.66, F130):** Das Schulpräsidium bestätigt dort einen Halt
  und das Aufheben der eingeschränkten Bearbeitung, wenn es keine zweite Person mit dem Recht gibt, und entsperrt lokal den einzigen
  Organisations-Admin (Eingabe der Kennung, neutrale Antwort). Keine Migration. **Im Modul:** Mit Ident die Seite selbst verlinken
  (`route('eduksx.access.authority')`); `AccessLocks::resumeAccount()` verlangt jetzt immer `access.assignments.suspend`; wer die Ansicht `access.layout` überschreibt, ergänzt den Eintrag `authority`.
- **Auskunft mit Plattformrollen und Vorschlägen (#365; Rollenkonzept 1.65, F129):** Die Auskunft zu einem Konto nennt neu seine Vorschläge
  (`proposals`) und auf der Plattform seine Rollen (`platform_roles`), ohne Angaben zu Dritten. Dazu ein Mustertext für die Information vor der
  Übernahme bisheriger Rollen und zwei Prüfpunkte für Module in `docs/ANLEITUNG-ROLLENMODELL.md`. Keine Migration. **Im Modul:** Wer die
  Ansicht `access.audit` überschreibt, ergänzt die Tabelle der Vorschläge.

### Geändert
- **Auftragsreferenz von `eduksx:erster-admin` ohne Leerzeichen (#365):** Sie braucht mindestens eine Ziffer, damit kein Name hineinpasst.
- **Exportrechte mit erhöhtem Schutz sind im Manifest gekennzeichnet (#296; Rollenkonzept 1.64, F128):** Ein Recht mit `elevated`, das nicht
  `read_protected` oder `write_protected` heisst, nennt neu `export` (true oder false). Mit `true` verlangt es `step_up` und steht 5 Jahre als
  Export im Protokoll, gleich wie es heisst. **Bruch im Modul:** Ohne die Angabe ist ein solches Manifest ungültig. Ident braucht zuerst
  dieselbe Version des Core. Glossary ist nicht betroffen, Registry schon: `student_languages.export_protected` und
  `student_origins.export_protected` brauchen `export: true` (berichtigt am 30.12.2026).
- **Eigene Zähler für jede Funktion des Core (#525):** Rechteverwaltung, Bestätigung, Testmail und Sicherungen teilen sich keinen Zähler mehr. Die
  Grenzen je Minute bleiben gleich.
- **Neue Anmeldung nach dem Ablauf einer Sitzung über Ident (#538; Plan OIDC AM35):** Endet eine über Ident angemeldete Sitzung, ohne dass Ident
  die Abmeldung bestätigt hat, verlangt die nächste Anmeldung im selben Browser die Angaben dort neu, auch am eigenen Gerät und nach einer
  Pause über Nacht. Neu ist dafür das technische Cookie `eduksx_open_login` (nur der Name des Anbieters, 30 Tage). Andere Anbieter und lokale
  Sitzungen bleiben unverändert. **Im Modul:** Cookie im Datenschutzhinweis nennen.

### Behoben
- **Eingeschränkte Bearbeitung nie für die Systemadministration (#552):** Auch eine eigene Rolle unter der Systemadministration erhält dieses Recht nicht
  mehr über die angepasste Zuordnung. Offene Entwürfe mit einer solchen Zuordnung lassen sich nicht mehr veröffentlichen.
- **Eigene Rollen folgen den Regeln ihrer Grundrolle (#429):** Eine eigene Rolle der Schule verlangt ein Enddatum, wenn ihre Grundrolle es
  verlangt, und lässt sich unter der Systemadministration nicht mehr mit einer Kontrollrolle verbinden. Unter der Rolle für Auskunftsbegehren setzt
  sie ebenfalls eine Rolle der Schulverwaltung voraus. Offene Anträge ohne nötiges Enddatum lassen sich nicht mehr genehmigen, sondern sind neu
  zu stellen. Wer `AssignmentRules` direkt aufruft, gibt die eigenen Rollen als `$parents` mit, sonst bleibt es dort beim bisherigen Verhalten.
- **Jährliche Überprüfung erst ab Beginn (#429):** Eine früh erfasste Zuweisung erscheint nicht mehr vor ihrem Beginn in der Überprüfung und wird
  vorher nicht gesperrt. Ab ihrem Beginn ist sie noch im selben Durchgang zu bestätigen, mit mindestens 30 Tagen Frist. `AssignmentReviewsDue`
  nennt die nächste Frist der Organisation.
- **Einträge zu Passkeys mit Organisation (#529):** Anmeldung, Bestätigung, Hinzufügen und Entfernen eines Passkeys stehen neu mit der
  Organisation des Kontos im Sicherheitsprotokoll. Bestehende Einträge bleiben unverändert. **Im Modul:** Vor der Anmeldung kennt nur das Modul
  die Organisation; es setzt sie mit `OrganizationContext::set()` in `$active` bei `Passkeys::login()` und vor `verifySecondFactor()`. Beim
  angemeldeten Konto genügt sein Feld `organization_id`.

## [0.13.0] – 2026-12-26

**Umstieg für Module in Kürze:** Version einspielen. Eine Migration braucht nur, wer die Benutzerverwaltung nutzt
(`eduksx-account-management-migrations`). Vor dem Umschalten auf `federated` oder `mixed` zwei Notfallkonten nach README, «Notfallkonten»,
einrichten. Trägt ein Notfallkonto heute gewöhnliche Rollen, wirken sie nicht mehr (#544). Schalter mit `off` oder `no` in der Umgebung
durchsehen (#512). Die Passkey-Pflicht (#396) bleibt ab Werk aus. Was auf test noch zu prüfen ist, steht in #546.

### Hinzugefügt
- **Zugang aus dem Modul für verantwortliche Personen (#545):** Entsteht Zugang im Modul ohne Zuweisung im Core, etwa für Admins aus der
  Mitgliedschaft, meldet ihn der `AccountResolver` mit `Service\ReportsModuleAccess`. Das Servicekonto wird dann nicht mehr zu Unrecht gesperrt.
  Sperren und Notfallkonten gehen vor; ohne die Schnittstelle bleibt alles gleich. Keine Migration.
- **Geltungsbereich für einen einzelnen Schulwechsel (#527; Rollenkonzept 1.59, E123, F123; Architektur UT7):** `transition_case` mit einer
  zufälligen Kennung der Registry. Er steht nur im Token von Ident, nie auf den Seiten der Rechteverwaltung (`ScopeTypes::HIDDEN`), und
  verlangt ein Enddatum. Schemas auf dem Stand EduKSX-Architektur 3e0dea9. Keine Migration.
- **Benutzerverwaltung (#95; Rollenkonzept 1.58, E122; KONZEPT-ANMELDUNG ZF1 bis ZF7, PP6):** `Accounts\AccountManagement` zeigt die Konten der eigenen
  Organisation, sperrt und entsperrt sie und setzt den zweiten Faktor zurück; bei privilegierten Konten bestätigt eine zweite Person. Die
  Person richtet den neuen Faktor über einen Link ein, zusammen mit ihrem Passwort oder einem persönlich übergebenen Code. Für Konten mit den
  höchsten Rechten gibt es auf dem Server `eduksx:zweiter-faktor`. Neue Rechte
  `accounts.view`, `accounts.lock` und `accounts.reset_factor`. **Migration, nur wer den Zusatz nutzt:** Tag
  `eduksx-account-management-migrations` (Tabelle `account_factor_resets`). **Im Modul:** `Accounts\ManagedAccounts` umsetzen und binden,
  `EDUKSX_ACCOUNT_CONTACT` setzen, bei jeder Anmeldung `mustUseLink()` und vor jeder Änderung von Adresse oder Passwort
  `mayChangeCredentials()` fragen. Anleitung: README, «Benutzerverwaltung».
- **Zwei Notfallkonten mit Befehl und Meldung (#352; Plan OIDC AM33; Architektur NK1 bis NK6):** `eduksx:notfallkonto` legt die zwei Notfallkonten auf dem
  Server an, setzt sie zurück, sperrt und entfernt sie, mit schriftlichem Auftrag. Jede Änderung und jede Anmeldung steht im Sicherheitsprotokoll
  und geht an zwei Funktionsadressen (`EDUKSX_EMERGENCY_CONTACTS`). Die Systemprüfung `emergency_accounts` zeigt den Stand und Fehler beim
  Versand; Module mit eigener Liste `eduksx.system.checks` ergänzen sie. Keine Migration. **Im Modul:** `Federation\EmergencyAccounts` umsetzen und
  bei falschem zweitem Faktor `EmergencyAccess::codeFailed()` aufrufen. Anleitung: README, «Notfallkonten».
- **Umschalten auf `federated` oder `mixed` verlangt zwei bereite Notfallkonten (#352, NK1), bisher genügte eines:** Der Core muss sie zählen
  können. **Übernahme nötig**, bevor ein Modul umschaltet: `Federation\EmergencyAccounts` oder `PasskeyEnforcementAccounts::readyEmergencyAccounts()`
  umsetzen, sonst scheitert das Umschalten mit `emergency_missing`. Ein schon umgeschaltetes Modul bleibt im geltenden Modus.
- **Bestandsabgleich: Bestätigung im Sicherheitsprotokoll (#517; Plan OIDC AM32):** Löst der Abgleich eine Verknüpfung, steht am Eintrag, ob der
  Folgelauf von selbst oder eine Person bestätigt hat (`confirmation`), und je Person ein Eintrag `identity.unlink_confirmed`.
  `LinkManagement::mayDecide()` sagt, ob die angemeldete Person anstelle der anderen entscheiden darf; ist die Bestätigung nicht feststellbar,
  darf es niemand. Keine Migration. **Im Modul:** Knöpfe damit ein- oder ausblenden, allenfalls Texte für das neue Ereignis ergänzen.
- **Rollen im Modul vergeben (#509; Rollenkonzept 1.57, E121; Architektur §8m):** An einer Schule, die Ident führt, kann die Verwaltung eines Moduls
  freigegebene Rollen geben, entziehen und befristet aussetzen, auf der Seite `rechte/rollen-vergeben` oder mit `Access\ModuleRoles` in einer
  eigenen Oberfläche. Bestätigt und gespeichert wird in Ident. Neu sind der freiwillige Schlüssel `assignable_roles` im Manifest, die Herkunft
  `module` und die Liste `suspended` in `RightsOverview::current()`. Keine Migration. **Im Modul:** `Access\ListsModulePeople` umsetzen und
  `form-action` für Ident öffnen; den Schlüssel erst ergänzen, wenn Ident ihn kennt. Anleitung: `docs/ANLEITUNG-ROLLENMODELL.md`.
- **Mit einem anderen Konto anmelden (#508; Plan OIDC AM31):** Gilt das Konto beim Anmeldedienst nicht für diese Anwendung, liegt neben dem
  Hinweis eine Adresse in der Sitzung (`Federation::OTHER_ACCOUNT`), die beim Anmeldedienst die Kontoauswahl verlangt. **Im Modul:** Link auf
  der Anmeldeseite anzeigen, Text `eduksx::auth.federation_other_account`. Vor dem Einsatz mit Ident auf test erproben.
- **Einstieg in die Rechteverwaltung (#507; Rollenkonzept 1.56, E120):** `/rechte` führt auf die erste Seite, die das Konto öffnen darf, statt auf
  403. «Plattformbetrieb» öffnet auch, wer nur fachliche Plattformrollen vergeben darf (`grant_ability`): vergeben ohne zweite Person,
  überprüfen und entziehen, ohne die übrigen Plattformrollen zu sehen. Der Plattformbetrieb bestätigt dort, dass er eine Vergabe gesichtet hat.
  Module mit eigener Fassung der Ansicht `access/platform.blade.php` ergänzen Formular und Schritte.
- **Rechteübersicht der Person (#506; Rollenkonzept 1.55, E119; Architektur RO29):** `RightsOverview::current()` liefert die eigenen Rollen
  der Sitzung mit Herkunft, Gültigkeit und wirksamen Rechten, getrennt davon ruhende, abgelaufene und noch nicht gültige lokale Rollen, dazu
  für Mitarbeitende ausgegraut die Rollen aus dem neuen freiwilligen Schlüssel `overview_roles` im Manifest. Keine Migration. **Im Modul:** Texte mit
  `Access\DescribesRights` liefern und den Baustein `RightsOverview` aus EduKSX-UI einbauen; `overview_roles` erst ergänzen, wenn Ident den Schlüssel
  kennt. Anleitung: `docs/ANLEITUNG-ROLLENMODELL.md`.

### Geändert
- **Notfallkonten erhalten auch ohne Ident keine Zuweisung (#544; Rollenkonzept 1.60, F124):** Bisher galt das nur neben Ident. Neue Zuweisungen
  weist der Core ab, in der Organisation und auf der Plattform; bestehende wirken nicht mehr, zählen nicht als letzter Admin und lassen sich
  entziehen. Es wirkt nur die feste Rolle (`eduksx:notfallkonto-rolle`). **Übernahme nötig**, wenn ein Modul ohne Ident seinen Notfallkonten
  gewöhnliche Rollen gegeben hat: vor dem Einspielen `emergency_role` eintragen und je Konto setzen. Keine Migration.
- **Zweitmeinung zum Rollenkonzept:** Status je Punkt auf den 25.12.2026 nachgeführt; reine Dokumentation (#541)
- **`eduksx-msi` teilt die Mutationstests nach gemessener Laufzeit (#386):** `gruppen` kennt `--dauer` und `--sekunden` und teilt eine schwere Datei
  nach Mutatoren (neue Felder `mutatoren` und `ohne` je Gruppe, neuer Aufruf `konfiguration`). Ohne diese Angaben bleibt die Aufteilung wie bisher.
- **Neue Anmeldung nach unvollständiger Abmeldung (#518; Plan OIDC AM34; KONZEPT-ANMELDUNG AB7):** Nimmt Ident die Abmeldung nicht an, verlangt die
  nächste Anmeldung im selben Browser `prompt=login`, bis sie gelingt. Das gilt auch, wenn das Modul `Federation::start()` selbst aufruft.
  **Im Modul:** Eine eigene Abmeldung verwirft die Sitzung mit `Federation::invalidate()` statt `invalidate()`, sonst geht der Vermerk verloren.
- **Protokoll zum Lösen bis zum Ende der Sperre (#519; VK4 h):** Hat der Bestandsabgleich gelöst, bleiben die Einträge dazu, solange das
  Konto beim Anbieter gesperrt ist, höchstens zehn Jahre. Keine Migration.
- **Links in Registrierungs-Mails aus `APP_URL` (#520):** nicht mehr aus der Adresse der Anfrage. Module mit mehreren Adressen verschicken damit
  immer die aus `APP_URL`.
- **Suchmaschinen bei Störung gesperrt (#521):** Sind die Einstellungen nicht lesbar, gilt nicht mehr die Vorgabe. Neu sagt `Settings::isReadable()`, ob
  ein Wert bekannt ist. Wer den Schalter `eduksx.search_index.setting` ohne Tabelle `settings` nutzt, setzt ihn über die Umgebung.
- **Schalter lesen `off` und `no` als aus (#512):** Alle Schalter in `config/eduksx.php` verstehen `off`, `no`, `0`, `false` und leer als aus. Andere
  Texte, die sich nicht lesen lassen, gelten wie bisher als ein, damit kein Schutz still wegfällt. **Im Betrieb:** Steht irgendwo `off` oder `no`,
  war der Schalter bisher ein und ist es nun nicht mehr.

## [0.12.0] – 2026-12-25

**Umstieg für Module in Kürze:** Version einspielen und zusammen mit dem Update die Migrationen übernehmen und ausführen, je nach Nutzung:
`vendor:publish` mit `--tag=eduksx-access-state-migrations`, `eduksx-access-assignment-migrations`, `eduksx-federation-migrations`,
`eduksx-ident-reconciliation-migrations` und `eduksx-service-account-migrations`. Module mit Rollen aus Ident brauchen ein Ident ab
0.4.0-beta.8. Module, die Ident nur zum Anmelden nutzen, setzen `EDUKSX_FEDERATION_LOGIN_ONLY` und lassen ihre Anwendung in Ident
entsprechend eintragen. Die Passkey-Pflicht (#396) ist ab Werk aus und noch nicht mit echtem Ident erprobt. Was auf test noch zu prüfen
ist, steht in #532.

### Hinzugefügt
- **Dienste mit Token von Ident: Organisation, Sperre, Form (#445, #449, #454; Rollenkonzept 1.54, E118; Architektur RO26):** Weiterhin ab Werk
  aus. Ein Token gilt nur für die Organisationen der Instanz (`EDUKSX_IDENT_SERVICE_ORGANIZATIONS` oder
  `IdentServiceTokens::organizationsUsing()`), ohne Angabe gilt keines. Wird ein Dienst in Ident gesperrt, endet der Zugang sofort; ohne
  aktuellen Sperrstand antwortet die API mit 503. Tokens mit Rollen, zwei Kontexten oder Angaben zu einer Person werden abgewiesen.
  `eduksx:anmeldung-pruefen` meldet, was fehlt. Keine Migration.
- **Zugriffe von Diensten mit Fachrechten einzeln im Protokoll (#446; Rollenkonzept E33, F118 d):** Gilt auch für die Servicekonten eines Moduls:
  Jeder Zugriff mit einem Fachrecht steht neu als `service.access` in `service_account_audit`, technische Zugriffe einmal je Stunde. Nach 12
  Monaten entfernt sie der Core, mit besonders schützenswerten Rechten nach 5 Jahren (`service.access_sensitive`). Empfohlen, keine Pflicht: Migration
  `2026_12_23_000600_add_action_index_to_service_account_audit` (`--tag=eduksx-service-account-migrations`). **Im Modul:** Wer kein Manifest nach Schema 2 hat, nennt seine technischen Scopes in
  `eduksx.service_accounts.technical_scopes`; sonst gilt jeder Scope als Fachrecht. Tests, die Einträge zählen, anpassen.
- **Organisation der Sitzung für die Anzeige (#464; Architektur OA9):** `IdentClaims::sessionOrganization($request)` nennt die Kennung aus
  dem geprüften Token, ohne dass das Modul den Anbieter kennen muss. In einer lokalen Sitzung und ohne gültigen Zustand gibt es null
  zurück. Den Namen zeigt das Modul aus seinen eigenen Daten. Anleitung: `docs/ANLEITUNG-ROLLENMODELL.md`.
- **Alle melden sich nach dem Zurückspielen neu an (#460, #524; Architektur AB10):** Sitzungen und Cache stehen in keiner Sicherung mehr, auch wenn
  ihre Tabellen anders heissen als üblich, und kommen auch aus einer älteren nicht zurück. `eduksx:wiederherstellen` beendet danach alle Sitzungen
  in der Datenbank oder in Dateien. Bei einer anderen Ablage (zum Beispiel Redis) sagt es der Befehl: Sitzungen dann selbst beenden.
  Die Sitzungen enden vor Löschregister und Schritten des Moduls; scheitert einer davon, nennt die Meldung ihren Stand. Module mit
  «Angemeldet bleiben» leeren zusätzlich `remember_token` (`BackupRestore::after()`).
- **Klare Meldung, wenn Ident kein Token ausstellt (#504; Architektur OA8):** Wer für die Anwendung keine Rolle hat, liest nach der Anmeldung über
  Ident, dass die Anmeldung für diese Anwendung nicht gilt und an wen man sich wendet, statt «Bitte nochmals versuchen». Im
  Sicherheitsprotokoll steht neu `token_refused`. Bei Ausfall oder falschem Client-Geheimnis bleibt es bei `token_failed`. Im Modul ist nichts zu tun.
- **Gesperrte Konten bei `active` wecken (#502; Architektur GR11):** Module, die ein Konto nach dem Ende der Zugehörigkeit sperren und bis zur Prüfung
  aufbewahren, nennen es dem Bestandsabgleich mit der neuen optionalen Schnittstelle `Federation\WakesMemberships`. Der Lauf fragt es mit
  an und weckt es, sobald Ident die Person wieder als zugewiesen meldet. `unassigned` und `removed` ändern dort nichts und zählen nicht zur
  Notbremse; `unknown` wirkt wie bei jedem Konto. Ohne die Schnittstelle bleibt alles wie bisher. Keine Migration im Core.
- **Zugang nach dem Lösen über die Kontoverwaltung (#500; Rollenkonzept 1.53, E117, F117; Architektur VK4 b und d):** Kann eine Person ihr
  bisheriges Konto nach der Freigabe nicht selbst bestätigen, fordert sie auf der Bestätigungsseite einen Code an. Eine weitere Person der
  Kontoverwaltung bestätigt damit das Konto (`LinkManagement::confirmLink()`) oder gibt ein neues frei (`allowNewAccount()`). War die
  Identität irrtümlich mit dem falschen Konto verknüpft, nennt die Freigabe das richtige (`releaseTo()`, `agreeToTarget()`). Wer gelöst oder
  freigegeben hat, entscheidet nicht. Ab Werk aus: `eduksx.federation.link_requests` erst mit der Seite der Kontoverwaltung einschalten. **Übernahme nötig, zusammen mit dem Update:** Migration
  `2026_12_23_000500_create_identity_link_requests_table` (`--tag=eduksx-federation-migrations`). **Im Modul:** Seite der Kontoverwaltung mit
  Eingabe des Codes, für ein neues Konto `Federation\RetiresAccounts`, für ein anderes `Federation\RedirectsLinks`; `linkChanged()` kennt neu
  `confirmed`, `new_account`, `corrected` und `target`. Ein eigener Abschluss, der Konten anlegt, verknüpft mit
  `IdentityLinks::linkNewAccount()`. `blocksOf()` nennt neu `decision`. Anleitung: `docs/ANLEITUNG-ROLLENMODELL.md`.
- **Nach der Freigabe nur das bisherige Konto (#497; Rollenkonzept 1.52, E116; Architektur VK4 a):** Hat die Kontoverwaltung eine neue
  Verknüpfung freigegeben, führt die Anmeldung zur Bestätigung des bisherigen Kontos, ohne Hinweisseite und ohne Wahl. Eine gesperrte
  Identität lässt sich mit keinem anderen Konto verknüpfen (`identity_blocked`). `IdentityLinks::assertMayOpenAccount()` weist darum auch
  nach der Freigabe ab. Keine Migration. Wer am bisherigen Konto kein Passwort hat, geht über die Kontoverwaltung (#500).
- **Kein neues Konto für eine gelöste Identität (#497; Rollenkonzept 1.51, E115, F115; Architektur VK4, VK5, VK14, GR5):** Hat die
  Kontoverwaltung eine Verknüpfung gelöst, entsteht für diese Identität bis zur Freigabe auch kein neues Konto. Der Core speichert dafür
  nur einen HMAC, höchstens 12 Monate. Neue Anlässe für `LinkManagement::unlinkAfterChange()`: `password_login` (Umstellen auf
  Passwort, mit Geschäftsnummer in `reference`), `kept` (Konto behalten, das Ident als gelöscht meldet) und in der Registry
  `municipality_changed` und `primary_administration_changed`. Löst der Bestandsabgleich, gelten dieselbe Sperre und eine Nachricht über
  `linkChanged()`; wer gehaltene Läufe freigegeben hat, gibt das neue Verknüpfen nicht frei. **Übernahme nötig, zusammen mit dem Update:**
  Migrationen `2026_12_23_000400_create_identity_link_block_identities_table` (`--tag=eduksx-federation-migrations`) und
  `2026_12_23_000400_add_confirmed_by_to_ident_reconciliation_marks` (`--tag=eduksx-ident-reconciliation-migrations`); ohne sie löst die
  Kontoverwaltung nicht. **Im Modul:** `unlinkFor()` weist ein Konto ohne anderen zulässigen Anmeldeweg ab (`unlink_no_other_login`):
  zuerst auf Passwort umstellen. Der Abgleich je Konto verlangt jetzt immer `ManagesIdentityLinks`. Ein eigener Abschluss, der Konten
  anlegt, ruft vorher `IdentityLinks::assertMayOpenAccount()` auf. `hasLocalAssignment()` zählt ruhende Zuweisungen nicht. `IdentityLinks::blocksOf()` gehört in die
  Auskunft. Beim Wechsel des App-Schlüssels den bisherigen in `APP_PREVIOUS_KEYS` eintragen.
- **Zugangsrolle im Manifest gekennzeichnet (#493; Rollenkonzept 1.50, E114, F114; Architektur GR1):** Zugangsrolle ist nur noch die
  Modulrolle, die das Manifest mit `'access_role' => '…'` nennt. Jede andere Modulrolle ohne Rechte ist nur für Funktionen der Governance
  zulässig und begründet für sich kein neues Konto. **Im Modul:** Wer eine Zugangsrolle führt (heute das Glossary mit `member`), ergänzt die Angabe zusammen mit dem Update, sonst
  ist das Manifest ungültig und die Gates lassen sich nicht registrieren. Zuerst Ident auf eine Version mit diesem Core heben: Eine ältere kennt die Angabe nicht.
- **Ruhende Konten wecken (#495):** Der Bestandsabgleich je Konto weckt auch Konten, die nach einem Ereignis von Ident ohne Vermerk ruhen,
  sobald Ident sie als `active` bestätigt, etwa nach dem Ende an einer von zwei Schulen. **Im Modul:** `Federation\RestsAccounts` verlangt
  neu `wakeResting()` und dafür den Zeitpunkt des letzten Anlasses zum Ruhen. Keine Migration im Core.
- **Rechte aus Ident nur nach der Freigabe der Schule (#468; Rollenkonzept 1.49, E113, F113; Architektur RO28):** Bringt ein Update des
  Moduls einer bestehenden Rolle ein neues oder geändertes Recht, wirkt es mit Rollen aus Ident erst, wenn die Schule es in Ident
  freigegeben hat; bei Plattformrollen genehmigt es der Plattformbetrieb. Der Core holt den freigegebenen Stand mit dem Sperrstand,
  nur bei einer neuen Version. Abweisungen nennen den Grund `not_released`. **Übernahme nötig:** Migration
  `2026_12_23_000200_add_released_rights_to_access_states` mit `vendor:publish --tag=eduksx-access-state-migrations`, dann `migrate`,
  zusammen mit dem Update. **Voraussetzung:** Ident ab 0.4.0-beta.5 mit freigegebenem Manifest des Moduls. **Ohne Stand gibt keine
  Rolle aus Ident ein Recht.** Nach dem Update `eduksx:zugriffsstand` starten und mit `--status` prüfen. Tests des Moduls, die
  `AccessState::applyState()` nutzen, ergänzen `'released' => ReleasedState::of()` (`EduKSX\Core\Testing\ReleasedState`).
- **Bestandsabgleich je Konto (#488; Architektur BA17):** Module, die die Schule nicht beim Konto speichern, fragen Ident ohne
  Organisation: `eduksx.ident_reconciliation.per_account` = `true` im Modul und Kontomodell mit `Federation\RestsAccounts`. Ohne
  Zuweisung oder Zugehörigkeit ruht das Konto sofort; nach 30 Tagen mit bestätigtem Stand löscht das Modul ein aus Ident
  entstandenes Konto. Bei einem vorbestehenden enden die Sitzungen aus Ident sofort (`ManagesIdentityLinks::endingLink()` oder
  `backchannel_logout`), nach der Frist verliert es nur die Verknüpfung. Meldet sich die Person vorher mit einer Rolle an, wacht
  es auf. Ident erlaubt die Form je Modul; sonst meldet die Systemprüfung `form_not_allowed`. Keine Migration.
- **Konto erst nach einem Hinweis, Name und Adresse in einer zweiten Anfrage (#489; Plan OIDC AM24, Architektur FA8, GR5, GR6):** Die
  gewöhnliche Anmeldung über Ident verlangt weder Name noch E-Mail-Adresse. Gibt es kein Konto und darf eines entstehen, zeigt
  Core die Seite `eduksx.federation.account` (Arten der Angaben, Zweck, wer sie sieht, Frist, Auskunft, Datenschutzhinweis der
  Schule). Erst nach der Bestätigung fordert er die Angaben an, legt das Konto an und zeigt, was übernommen wurde. Abbrechen,
  Ablauf nach 10 Minuten oder eine andere Person oder Organisation: kein Konto. Das Token mit den Angaben wird nie aufbewahrt.
  **Im Modul:** Kontomodell mit `Federation\OffersAccount` (`accountNotice()`, `accountProfile()`), `profile_claims` setzen und
  beim Anbieter die Scopes `profile` und `email` entfernen. Stehen sie dort, kommen die Angaben wie bisher bei jeder Anmeldung;
  das ist bei der Art `ident` nur auf test erlaubt, in Produktion scheitert die Anmeldung mit `not_configured`. Ohne die Scopes
  läuft `syncProfile()` nicht. Eine `form-action` in der Content-Security-Policy muss die Adresse von Ident zulassen.
- **Installation «nur Anmeldung» (#487; AM25, Architektur OA4 c, OA5):** `EDUKSX_FEDERATION_LOGIN_ONLY=true` für Module, die Ident nur zum
  Anmelden und Verknüpfen bestehender Konten nutzen. Rollen aus dem Token gelten dann nie, die Sitzung ist an keine Organisation gebunden, und es entsteht nie ein Konto. Ein eigener Block
  `federation` in der Konfiguration des Moduls ergänzt `login_only`, sonst wirkt die Variable nicht. Ident führt die Anwendung
  ebenfalls als «nur Anmeldung».
- **Reservierter Schlüssel:** Ein Anbieter kann nicht `konto` heissen (Pfad der Hinweisseite).
- **Wartefrist der zweiten Person mit Ident (#485; Rollenkonzept 1.48, E111, Architektur MX22):** `RoleClaim::heldFor()` und
  `PlatformClaim::heldFor()` prüfen für eine erteilte Entscheidung, ob das Recht seit mindestens der genannten Zahl Tage (1 bis 29)
  ununterbrochen gilt. Ident nennt dazu im Token den Tag `valid_from`; lokal gilt der späteste Zeitpunkt aus Beginn, Bestätigung und
  letztem Entsperren. **Übernahme nötig:** Migration `2026_12_23_000400` (`resumed_at`) mit
  `vendor:publish --tag=eduksx-access-assignment-migrations`, dann `migrate`, zusammen mit dem Update.
  Fehlt der Tag oder liegt er in der Zukunft, gilt die Frist als nicht erfüllt. **Im Modul:** Der Übergang «ab der
  Verknüpfung zählen» gilt nur auf test und endet, sobald Ident den Tag liefert. Den Tag weder speichern noch protokollieren.
- **Verknüpfung nach einer Änderung am Konto lösen (#477; E112, Architektur VK14):** `LinkManagement::unlinkAfterChange()` löst alle
  Verknüpfungen eines Kontos, wenn eine andere Person die E-Mail-Adresse ändert oder den zweiten Faktor zurücksetzt, und sperrt
  das neue Verknüpfen bis zur Freigabe. Offene Freigaben verfallen. Wer das Konto geändert hat, gibt nicht frei
  (`release_by_other`). **Übernahme nötig:** Migration `2026_12_23_000300_add_triggered_by_to_identity_link_blocks` mit
  `vendor:publish --tag=eduksx-federation-migrations`, dann `migrate`, zusammen mit dem Update. **Im Modul:** nach jeder solchen Änderung aufrufen,
  auch ohne bestehende Verknüpfung, in derselben Transaktion; die Nachricht an die bisherige Adresse verschickt das Modul.
- **Zugangsrolle ohne Rechte (#470; Rollenkonzept 1.47, E109, F111; Architektur RO27):** `AccessManifest::problems()` lässt höchstens
  eine Modulrolle ohne Rechte zu und nur an Funktionsrollen der Mitarbeitenden; dasselbe gilt für die Zuordnung einer Schule.
  Rollen ohne Rechte allein für die Governance bleiben erlaubt. Neu: `Access\AccessRole::name()`. **Im Modul:** Vor
  dem Update `AccessManifest::problems()` prüfen. Neu ungültig ist ein Manifest mit mehreren leeren Rollen oder mit einer leeren
  Rolle an einer Funktionsrolle ausserhalb der Mitarbeitenden, z. B. `org_admin` oder `board.president`; die Gates lassen sich
  dann nicht registrieren.
- **Grund `factor_missing` (#479, KONZEPT-ANMELDUNG FA2):** Ein Modul, das in `Federation::completeUsing()` eine Anmeldung ohne belegten
  zweiten Faktor abweist, wirft `FederationFailed::because('factor_missing')`. Die Person liest, dass sie den Faktor beim
  Anmeldedienst einrichten muss; das Sicherheitsprotokoll nennt den Grund. Bei Ident beginnt der nächste Versuch mit einer
  neuen Anmeldung.
- **Ident-Konto vor dem Verknüpfen anzeigen (#455):** Mit `eduksx.federation.link_label` = `email` (ab Werk aus) sieht die Person,
  mit welchem Konto bei EduKSX-Ident sie verknüpft, und kann abbrechen. Core fordert die bestätigte Adresse nur beim Verknüpfen
  an (`Federation::startLink()` oder `start(…, linkLabel: true)`), hält sie höchstens 10 Minuten verschlüsselt in der Sitzung und
  speichert sie nie. Eigene Seiten nutzen `FederatedLogin::pendingLabel()` und `cancel()`. Veröffentlichte Ansichten
  `federation-link` ergänzen `$label` und `$cancel`. Keine Migration. **Im Modul:** Zweck in der
  `DATENSCHUTZ.md` nennen; ein eigener Block `federation` in der Konfiguration ergänzt `link_label`.
- **Lokale Zuweisungen neben Ident (#442; Rollenkonzept 1.45 und 1.46, E108, F108; Architektur RO25, AN15):** Mit
  `EDUKSX_ACCESS_STATE_LOCAL_WITH_IDENT=true` (ab Werk aus, im Betrieb nur mit den Bedingungen aus F108 q) behalten lokale Konten ihre Rollen,
  wenn Ident angeschlossen ist. Je Sitzung gilt genau eine Quelle; ein veralteter Stand von Ident sperrt nur Rechte aus
  Ident. Beim Verknüpfen und in Organisationen, die Ident führt, ruhen lokale Zuweisungen; zurück kommen sie nur als neue
  Vergabe durch eine andere Person. Neu: `Access\AccessSession`, `LocalStanding`, `DormantAssignments`, `IdentTransitions`,
  `Federation\ExternalPrivileges`, `AuthMode::requiresSecondFactor()`.
  Neuer Befehl `eduksx:sperre-aufheben` für im Modul gespeicherte Sperren.
  **Übernahme nötig, auch ohne den Schalter:** Migrationen `2026_12_23_000100` (Sperrstand je Quelle) und `2026_12_23_000200` (Ruhen) mit
  `vendor:publish --tag=eduksx-access-state-migrations` und `--tag=eduksx-access-assignment-migrations`, dann `migrate`,
  zusammen mit dem Update: Ohne sie scheitert jede Zugriffsprüfung. Pflichten der Module: `docs/ANLEITUNG-ROLLENMODELL.md`.
- **Ruheregister (#442, F108 m bis F108 o):** Register ausserhalb der Datenbank, damit eine zurückgespielte Sicherung keine
  ruhende Zuweisung weckt und keine gelöste Verknüpfung zurückbringt. Bis zum Pflichtlauf wirken lokal nur Notfallkonten. Neu:
  `Access\RestRegister`, Befehl `eduksx:ruheregister`, `EDUKSX_REST_REGISTER_KEY`, `EDUKSX_REST_REGISTER_PATH`.
- **Feste Rolle der Notfallkonten (#442, F108 p):** Befehl `eduksx:notfallkonto-rolle`, `eduksx.access_platform.emergency_role`.
  Neben Ident wirkt für Notfallkonten nur diese Rolle.
- **Rechteverwaltung aus einer Sitzung über Ident (#442, F108 r):** Die Seiten «Rechte» zählen für Schritte an Zuweisungen
  die Rechte aus dem Token, nur mit zweitem Faktor.
- **Verantwortliche Person der Servicekonten (#442, F108 s):** `Service\ServiceResponsibles` sperrt ein Servicekonto 30 bzw. 7 Tage
  nach dem Verlust der verantwortlichen Person; `ServiceAccounts::proposeResponsible()` und `acceptResponsibility()` für den
  Wechsel, Ereignis `ServiceAccountResponsibleLost`. Ab Werk aus (`EDUKSX_SERVICE_ACCOUNTS_CHECK_RESPONSIBLE`). Migration
  `2026_12_23_000300` mit `vendor:publish --tag=eduksx-service-account-migrations`.
- **Rollenkonzept (#447; E108 b, Architektur MX20):** Rollen mit AHV-Nummer oder besonderen Angaben von Lernenden hängen an
  `administration.pupils`, nie an `administration.clerk`. Reine Dokumentation.
- **Passkey-Pflicht für Konten aus Ident durchsetzen (#396, #413; KONZEPT-ANMELDUNG §3d PM1 bis PM8, PD1 bis PD12), ab
  Werk aus:** `Federation\PasskeyEnforcement` weist bei Stand `on` eine Anmeldung oder Bestätigung über Ident ab, wenn das
  Konto unter der Pflicht steht (`eduksx_passkey_required` im ID-Token) und der Passkey-Beleg fehlt. Fehlt das Merkmal,
  sieht die Person eine Störungsmeldung. Der Steckbrief nennt den Stand als `auth.passkey_enforcement` (`off`, `ready`,
  `on`). Lokale Konten und Lernende folgen später.
  **Übernahme nötig:** `php artisan vendor:publish --tag=eduksx-federation-migrations`, dann `migrate` (neue Tabelle
  `auth_passkey_enforcement_changes`; ohne sie bleibt die Durchsetzung aus). **Zum Einschalten** braucht das Modul
  `Federation\PasskeyEnforcementAccounts` (mindestens zwei bereite Notfallkonten), Listener für
  `PasskeyEnforcementChanged` und `PasskeyEnforcementDisrupted` (Meldung an die Funktionsadresse),
  `EDUKSX_PASSKEY_SETUP_URL` und eine Anzeige in der Administration. Ausserhalb von test erst nach der Erprobung
  einschalten (PM7). Notfall: `php artisan eduksx:passkey-durchsetzung off --konto=<id>`.
- `StepUp::isFreshWithPasskey()` und `StepUp::confirmed($request, passkey: true)` halten fest, ob die Bestätigung mit einem
  Passkey geschah. `Testing\FakeIdent` kennt neu `$passkeyRequired`.

### Geändert
- **Betriebsumgebung überall gleich erkannt (#463):** `APP_ENV=production` und `APP_ENV=prod` gelten in allen Prüfungen als Betrieb
  (`Module::isProduction()`). Wer `prod` verwendet, bestätigt lokale Zuweisungen jetzt auch dort mit
  `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION` (E59), und die Seiten für Suchmaschinen verhalten sich wie im Betrieb.
- **Auskunft verspricht nur, was es gibt (#441):** Ist das Protokoll der Plattform ausgeschaltet, sagt die Auskunft, dass Einträge ohne Organisation
  fehlen, statt eine Zulieferung zu nennen. Bei zu vielen Einträgen steht ein Text, der zur Auskunft passt. Eigene Übersetzungen
  ergänzen `audit_scope_platform_off` und `audit_disclosure_incomplete`.
- **Bruch, Anmeldung nur mit einer Rolle (#487; AM25, Architektur OA5):** Core weist ein Token von Ident ohne Rolle für dieses Modul mit
  `no_assignment` ab, ebenso eines, dessen `eduksx_orgs` und `eduksx_roles` nicht dieselbe Organisation nennen. **Im Modul:** Wer noch keine
  Rollen aus Ident übernimmt, setzt `EDUKSX_FEDERATION_LOGIN_ONLY=true`; wer sie übernimmt, trägt `access_state.ident_url` ein.
  `eduksx:anmeldung-pruefen` nennt widersprüchliche Einstellungen. `FakeIdent` stellt ab Werk ein Token mit einer unbekannten Rolle aus und liefert
  Name und Adresse nur mit dem passenden Scope.
- **Organisation gewechselt (#487; Architektur OA6, OA8):** Nennt das erneuerte Token eine andere Organisation, endet die Sitzung sofort,
  und die Person liest auf der Anmeldeseite den Grund, ohne Namen von Organisationen. Schnittstellen antworten mit 401. Jedes
  solche Ende steht im Sicherheitsprotokoll, ohne die abweichende Organisation. Auch die übrigen Abweisungen wegen der Organisation nennen jetzt
  den Weg zur Klärung statt nur «hat nicht geklappt».
- **Ohne Adresse von Ident gilt nichts aus Ident (#476; E110, Architektur MX21) – Bruch:** Ist der Sperrstand eingeschaltet, aber
  `EDUKSX_IDENT_URL` leer, übernimmt der Core keine Meldungen zu Sperren und Zuweisungen und wendet keine Rollen aus Token von
  Ident an. Bestehende Sperren gelten weiter. Nach dem Wiedereintragen gelten Rollen aus Ident und die lokale Anmeldung
  verknüpfter Konten (ohne Notfallkonten) erst nach dem vollständigen Abgleich. `eduksx:sperre-aufheben` hebt stehen gebliebene
  Sperren aus Ident auf, mit `--durch` und `--bestaetigt-durch`. **Im Modul:** Tests mit Token von Ident setzen
  `eduksx.access_state.ident_url`; wer Rollen aus Ident nutzt, trägt die Adresse ein.
- **Token für Dienste (Architektur DT1) – Bruch:** Ein Token von Ident für einen Dienst trägt nur noch `scope` und keine
  Modulrollen. `RoleClaim::read()` und `PlatformClaim::read()` weisen eines mit Rollen ab; lokale Servicekonten bleiben, wie sie sind. Ein Token
  nennt höchstens eine Organisation. Schemas auf dem Stand von EduKSX-Architektur 94ac229.
- **Organisation in Einträgen zu Verknüpfungen (#472, Architektur AI10):** Bei einer Installation mit fester Organisation
  (`Federation::organizationUsing()`) nennen «gelöst», «Lösen abgewiesen», «Freigabe» und «lokale Anmeldung eines verknüpften
  Kontos» diese Organisation und fallen unter ihren Halt. Sonst bleiben sie ohne. Bestehende Einträge ändern sich nicht.
- **Abmelden (Architektur FA8):** Ein ID-Token mit Name, Adresse oder einer anderen Angabe zur Person hebt der Core nie auf, auch
  nicht verschlüsselt. Das Abmelden führt dann über die Seite mit Hinweis.
- **Abgewiesene Anmeldung (#396):** Auch bei fehlendem Passkey-Beleg nennt der Eintrag im Sicherheitsprotokoll keine Organisation
  (Architektur AI2).
- **Eigener Abschluss der Anmeldung (#414):** `Federation::completeUsing()` übergibt zusätzlich die freigegebenen Profilangaben
  und die Zuweisung zum Modul, damit auch Module mit eigenem Abschluss Konten mit `ProvisionsWithProfile` anlegen. Der Abschluss
  reicht beides nur an `FederatedLogin::complete()` weiter. Bestehende Abschlüsse mit zwei Werten bleiben gültig.
- **Freigegebener Stand des Manifests neben Ident (#442, F108 t):** Der je Organisation freigegebene Stand gilt nur für lokale
  Claims. Rechte aus Ident hängen nicht mehr daran, wie im Betrieb nur mit Ident.
- **Bestätigungsseite bei eingeschalteter Passkey-Durchsetzung (#396):** Wer über Ident angemeldet ist, bestätigt heikle
  Aktionen bei Ident; der lokale Code genügt dort nicht. Module mit eigener Bestätigungsseite fragen
  `PasskeyEnforcement::stepUpProvider($request)` ab. Ohne Durchsetzung ändert sich nichts.
- **Steckbrief (#413):** Abruf auf 60 je Minute und Adresse begrenzt, `X-Robots-Tag: noindex`; ist der Stand der
  Durchsetzung nicht lesbar, antwortet er mit 503 statt mit einem falschen Stand.

### Behoben
- **Bestätigung mit zweitem Faktor gilt nur für das eigene Konto (#435):** `Auth\StepUp` merkt sich, wer bestätigt hat, und verwirft die
  Bestätigung beim Abmelden und beim Anmelden einer anderen Person, auch wenn das Modul die Sitzung nicht leert. Module brauchen
  nichts zu ändern. Neu nimmt `StepUp::confirmed()` freiwillig die Konto-ID an.
- **Fristen der Verknüpfungen in der Zeitzone des Moduls (#462):** Freigaben zum neuen Verknüpfen, Anfragen und der Zeitraum mit mehreren
  Verknüpfungen im Protokoll wichen in Modulen mit `Europe/Zurich` um eine bis zwei Stunden ab.
- **Feste Rolle der Notfallkonten wirkt (#481, F108 p):** Ihr Ende im Jahr 2999 überschritt die Grenze von 12 Monaten für Plattformrollen
  (E41), darum wies der Core die Plattformrechte des Kontos ganz ab; ohne Ident fielen auch seine übrigen Plattformrollen aus. Der lokale Claim nennt für sie jetzt sein eigenes Ende; für alle anderen Rollen gilt die Grenze
  unverändert. `PlatformAssignments::effective()` nennt zusätzlich `fixed`. **Im Modul:** Eine eigene Kürzung der Laufzeit entfällt.
- **Halt neben Ident (#478, Architektur MX2 bis MX4):** Wer lokal angemeldet ist und lokal das Recht `access.audit.hold` hat, kann
  den Halt auf den Seiten «Rechte» bedienen. In einer Sitzung über Ident zählt weiter nur das Token.
- **Eingeschränkte Bearbeitung neben Ident (#478):** Dieselbe Person bestätigt ihren Antrag auf Aufhebung auch dann nicht, wenn sie
  inzwischen über Ident angemeldet ist. Einen lokal gestellten Antrag bestätigt über Ident niemand, auch das Schulpräsidium
  nicht: ablehnen und neu stellen. Ein lokal gesetzter Halt erfasst bei verknüpften Personen auch die Einträge unter der Kennung aus Ident.
- **Ruhende Zuweisungen neu vergeben (#473):** Der Schritt auf den Seiten «Zuweisungen» und «Plattformbetrieb» führt nicht mehr zu 404.
- **Ungültig eingetragener Anbieter (#474):** Sperren, Lösen und Löschen gehen weiter, bestehende Sperren gelten auch für verknüpfte
  Konten, und deren lokale Rollen bleiben ruhend. Das Betriebsprotokoll meldet `eduksx.federation.provider_invalid`; Anmeldung und
  Ruheregister verlangen weiter gültige Einstellungen.
- **Datenklasse für `access_rest_register.pending_reason` (#475):** Die Prüfung der Einstufung im Modul ist wieder vollständig.

## [0.11.0] – 2026-12-23

**Umstieg für Module in Kürze:** Version einspielen, alle Sitzungen und «Angemeldet bleiben» beenden, dann die Migrationen
mit `vendor:publish --tag=eduksx-security-migrations` und, je nach Nutzung, `--tag=eduksx-federation-migrations` sowie jene für
den Zugang ohne Konto übernehmen und ausführen. Brüche: Zugangscode aus dem Brief (#391), Unix-Zeit für den zweiten
Faktor (#418). Was auf test noch zu prüfen ist, steht in #465.

### Hinzugefügt
- **Abmelden bei EduKSX-Ident ohne Rückfrage (#456, KONZEPT-ANMELDUNG §4c):** Das Abmelden im Modul beendet auch die Sitzung bei
  EduKSX-Ident. Der Core bewahrt dafür das zuletzt erhaltene ID-Token verschlüsselt mit der Sitzung auf und sendet es beim
  Abmelden direkt an EduKSX-Ident, nie über den Browser. Gelingt das nicht, führt eine Seite mit Hinweis dorthin
  (`eduksx::federation-logout`, eigene Ansicht mit `eduksx.federation.logout_view`). Bestehende Sitzungen melden sich bis zur
  nächsten Anmeldung oder Erneuerung wie bisher ab. Keine Migration. **Im Modul:** Die Seite nach dem Abmelden zeigt die
  Meldung `status` aus der Sitzung an.
- **Maskierung im Protokoll auch für Ausnahmen und andere Objekte im Kontext (#458):** Klasse, Datei und Zeile bleiben erhalten.
- **Eine gescheiterte Bestätigung über EduKSX-Ident steht nur noch einmal im Sicherheitsprotokoll (#459).**
- **Höchstens eine Verknüpfung je Konto und Anbieter (#453, KONZEPT-ANMELDUNG §4a):** Ein zweites Verknüpfen wird abgewiesen,
  nach der Bestätigung mit Grund; die bestehende Verknüpfung bleibt.
  Notfallkonten lassen sich nicht verknüpfen. **Migrationen nötig** (`--tag=eduksx-federation-migrations`). Reihenfolge:
  1. Version einspielen und danach **alle Sitzungen und «Angemeldet bleiben» beenden**; der Core beendet laufende Sitzungen betroffener Konten nicht.
  2. Migrationen starten. Die zweite bricht ab, wenn ein Konto schon mehrere Verknüpfungen zum selben Anbieter hat. Deren
     Anmeldung über den Anbieter ruht bis zur Klärung, auch ohne die Migrationen.
  3. `eduksx:verknuepfungen-pruefen` nennt die Konten. Nach der Klärung mit der Person die falsche Verknüpfung mit `--loesen=…`
     lösen, dann die Migration nochmals starten. Hat der Anbieter eine der Identitäten gelöscht, ruht das Konto weiter, bis
     die verbliebene mit `--geklaert=…` bestätigt ist.
- **Verknüpfungen lösen (#453):** `Access\LinkManagement` für die Person selbst und für die Kontoverwaltung, mit Freigabe zum neuen
  Verknüpfen. Das Modul setzt dafür `Federation\ManagesIdentityLinks` um und liefert die Seite.
- **Erwartete Organisation bei der Anmeldung über Ident (#439):** `Federation::start()` und `startLink()` nehmen eine
  Organisations-ID an und fordern sie bei Ident an. Ein Modul
  mit fest zugeordneter Organisation gibt sie mit `Federation::organizationUsing()` für jede Anmeldung vor. Nennt das Token
  eine andere oder keine, scheitert die Anmeldung mit `organization_mismatch`, bevor ein Konto angelegt, verknüpft oder
  angemeldet wird. Bestätigung und Erneuerung behalten die Organisation. Ohne Angabe ändert sich nichts.
  Nach dem Setzen oder Ändern der festen Vorgabe alle Sitzungen beenden, laufende bleiben sonst bestehen.
  **Grenze:** Nach dem Quelltext von Zitadel 4.22.1 erreicht die Anforderung die Brücke von Ident noch nicht (auf test noch zu
  prüfen). Personen mit Rollen in mehreren Organisationen erhalten darum weiterhin keine Rollen; mit angeforderter oder fester
  Organisation wird ihre Anmeldung abgewiesen. Personen mit einer Organisation sind nicht betroffen.
- **Prüfung nur für die Anzeige (#431; Rollenkonzept 1.44, E107, F107):** `AccessGates::shows()` sagt, ob ein Knopf oder
  Menüpunkt sichtbar sein soll, ohne Eintrag im Sicherheitsprotokoll. Sie gibt nie einen Zugriff frei; vor der Aktion
  prüft weiter das Gate. Module stellen `Gate::allows()` und `@can` für die Anzeige darauf um.
- **Kontolöschung mit nicht rückführbarer Referenz (#397; Rollenkonzept 1.41, E104, F104; Architektur RO22):**
  `Access\AccountReferences::forget()` ersetzt die Kennung eines vergessenen Kontos in allen Tabellen der
  Rechteverwaltung durch eine zufällige Ersatzreferenz und beendet, was noch läuft; lokal über `SecurityLog::forget()`,
  mit Ident über `IdentAccountEvents::forgetSubject()`. F39 und F57 sind damit umgesetzt.
- **Migration `2026_12_21_000200` (Sicherheitsprotokoll):** Spalten `actor_salt` und `target_salt`; `actor_ref` und
  `target_ref` sind ab dann mit einem Salz je Eintrag gebildet, das beim Vergessen mit der Kennung geleert wird. Ältere
  Einträge, die das vergessene Konto nennen, werden zur leeren Hülle. Mit `vendor:publish --tag=eduksx-security-migrations`.
- **Migration `2026_12_21_000100` (Zugang ohne Konto):** Spalte `guest_access_codes.challenge_hash`. Ohne sie stellt
  `GuestAccess::accessCode()` keinen Zugangscode mehr aus.
- **Zweitmeinung zum Rollenkonzept als gekürzte Fassung (#387):** `docs/ZWEITMEINUNG-ROLLENKONZEPT-2026-12.md` hält
  die Begründung zu den Entscheiden E31 ff. fest, mit Status je Punkt (Stand 20.12.2026). Reine Dokumentation.

- **Migration `2026_12_22_000100` (Sicherheitsprotokoll, #404):** ergänzt Spalten und einen Index, die fehlen, wenn ein
  Modul die Migrationen einzeln und in anderer Reihenfolge übernommen hat (`security_hold_entries.clear_erasable`,
  `security_events.target_salt`, `security_events_target_index`). Bei vollständigem Stand ändert sie nichts.
  **Übernahme nötig:** `php artisan vendor:publish --tag=eduksx-security-migrations`, dann `migrate`. **Reihenfolge:** immer
  den ganzen Tag veröffentlichen und alle Dateien zusammen ausführen, nie einzelne auswählen; Laravel führt sie nach
  Dateiname in der richtigen Reihenfolge aus.
- **Verknüpfen aus «Mein Konto», neue Anmeldung beim Anbieter (#419):** `Federation::startLink()` verknüpft das
  angemeldete Konto und verlangt bei Ident immer eine neue Anmeldung; es entsteht nie ein neues Konto, und die Person
  wechselt nie. `Federation::start(…, freshLogin: true)` verlangt die neue Anmeldung ohne angemeldetes Konto.
- **Konto mit Profilangaben anlegen (#414):** optionale Schnittstelle `Federation\ProvisionsWithProfile` mit den
  freigegebenen Angaben und der Zuweisung (`Federation\ModuleAssignment`). Ohne Zuweisung zum Modul entsteht kein
  Datensatz. Bestehende Resolver laufen unverändert weiter.
- **Abmeldung vom Anbieter, Back-Channel-Logout (#415):** `eduksx.federation.backchannel_logout` (ab Werk aus) beendet
  Sitzungen, die Ident abmeldet. **Migration** `2026_12_22_000200` mit `vendor:publish --tag=eduksx-federation-migrations`
  nötig, bevor der Schalter gesetzt wird. Beim Einschalten enden bestehende Sitzungen über den Anbieter einmal.
- **Zugriffstoken von Ident für Dienste (#417):** `eduksx.service_accounts.ident` (ab Werk aus) nimmt neben Servicekonten
  auch Tokens aus Client Credentials an, mit denselben Scopes. Wer aufruft, nennt `Service\ServiceCaller` bei beiden Arten.
  Ident muss dafür `actor` = `service` und den Claim `scope` ausstellen.
- **Eigener zweiter Faktor trotz Bestätigung beim Anbieter (#427):** `eduksx.step_up.own_factor` (ab Werk aus). Eingeschaltet
  verlangt das Modul nach einer Bestätigung bei Ident oder einem anderen Anbieter zusätzlich den eigenen Faktor, wenn das
  Konto einen hat; eigene Ablage mit `StepUp::ownFactorUsing()`. Prüfungen am Token von Ident (Rechte mit `step_up`,
  Halt, Notfallzugriff u. a.) ändert sie nicht. Ohne Einstellung ändert sich nichts.
- `Testing\FakeIdent`: `logoutToken()`, `serviceToken()`, `$sid`, `$freshLogin`, `$extraClaims`.

### Geändert
- **Weniger Einträge im Sicherheitsprotokoll bei fachlichen Plattformrechten (#379; Rollenkonzept 1.42, E105, F105;
  Architektur RO23):** Gleiche erlaubte Zugriffe einer Person mit einem Plattformrecht der Kategorie `functional` stehen je
  60 Minuten einmal im Protokoll, die Wiederholungen als ein Eintrag mit Anzahl
  (`eduksx.security_log.allowed_window_minutes`, 0 = einzeln). Alle übrigen Zugriffe bleiben unverändert. Auskunft und
  Protokoll der Plattform nennen Anzahl und Zeitraum. Der Eintrag für `AccessAudit::using()` trägt dafür neu `combine`.
- **Zugangscode aus dem Brief nur mit Einmalcode je Sitzung (#391; Rollenkonzept 1.41, E103, ändert E71; Architektur
  RO21 b):** `GuestAccess::redeem()` löst keinen Zugangscode mehr allein ein. Neu prüft `verifyAccessCode($token,
  $zugangscode, $kanal)` den Zugangscode und stellt einen Einmalcode für einen zweiten Kanal (nie Brief, nie der Kanal
  des Zugangscodes, höchstens 10 Minuten) mit einer Bestätigung aus; `redeem($token, $einmalcode, $challenge)` beginnt
  die Sitzung. Zweiter Kanal nur E-Mail oder SMS; für Eltern ohne beides erzeugt die Verwaltung mit `handoverCode()`
  einen Einmalcode (persönlich oder Telefon), eingelöst mit `redeemHandover($token, $zugangscode, $einmalcode)`.
  Fehlversuche beider Codes sperren den Zugang. **Bruch für Module, die den Zugangscode schon nutzen**
  (Registry #322): auf die zwei Schritte umstellen.
- **Zweiter Faktor in `RoleClaim` und `PlatformClaim` aus `amr` statt `acr` (#402):** Wer `read()` mit eigenen Claims
  aufruft (Tests), setzt `amr` = `['mfa']`. `Testing\FakeIdent` stellt `amr` wie Zitadel aus (`$mfa`, neu `$amr`).

- **Unbestätigte E-Mail-Adresse beim Profilabgleich (#414):** Nennt Ident die Adresse nicht als bestätigt
  (`email_verified`), fehlt der Schlüssel `email` in `ProfileSync::syncProfile()`; das Modul lässt seine Adresse dann
  unverändert. Bisher kam sie ungeprüft an.

### Entfernt
- **Unix-Zeit für den zweiten Faktor (#418, F100 e):** `ProcessingRestrictions::confirmLiftAsApprovingAuthority()` nimmt
  nur noch die Anfrage mit der Sitzung der bestätigenden Person an (abgekündigt seit 0.10.0). **Bruch** für Module, die
  einen Zeitpunkt übergeben; Glossary, Registry und Ident nutzen die Funktion nicht.

### Behoben
- **Auskunft nennt ihren Umfang und findet beide Seiten (#434):** `AuditLog::subject()` und `platformSubject()` fragen Konto im
  Modul und Kennung aus Ident zusammen ab und geben `scope` zurück (`organization` bzw. `platform`); die Seite sagt, dass der
  Plattformbetrieb den Teil ohne Organisation zuliefert. Kennungen aus Ident gelten zeichengenau; fehlt
  die Verknüpfung, sagt es die Auskunft (`unlinked`). Wer
  `SecurityLogReader::subject()` selbst aufruft, übergibt die Kennungen aus `Federation\IdentAccounts::of()`.
  `AuditHolds::overview()` meldet je Antrag mit `unlinked`, wenn zur ausgewählten Person die Verknüpfung fehlt.
- **Bestätigung endet mit einem Personenwechsel (#427):** Meldet sich im selben Browser über einen Anbieter jemand anderes an,
  gilt die Bestätigung mit zweitem Faktor der vorigen Person nicht weiter.
- **Halt der Schule erfasst Anmeldungen über Ident (#428):** Anmelden, Abmelden, Verknüpfen und Bestätigen über Ident tragen
  im Sicherheitsprotokoll die Organisation aus dem geprüften Token, wo sie bekannt ist. Damit sehen sie auch Personen der
  Schule mit `access.audit.read`; die Liste der Plattform zeigt sie nicht mehr. Ein Halt auf die Kennung aus Ident findet sie
  über das verknüpfte Konto. Ohne bekannte Organisation (z. B. gescheiterte Anmeldung) bleibt ein Eintrag bei der Plattform
  und fällt unter keinen Halt einer Schule. Ältere Einträge ändern sich nicht. Schreibt ein Modul selbst mit
  `FederationAudit::record()`, übergibt es `organizationId`.
- **Kontolöschung mit Kennungen aus Ident (#379):** Offene Zähler zusammengefasster Ablehnungen verfallen jetzt auch hier;
  bisher konnte ihr Abschluss die gelöschte Kennung nochmals ins Sicherheitsprotokoll schreiben.
- **Token ohne Modulrollen, aber mit Plattformrollen (#414):** Der Core wies ein Token von Ident mit leerem `modules` als
  ungültig ab (`claims_invalid`); die Plattformrollen galten dann nicht.
- **Offene Verknüpfung endet mit der nächsten Anmeldung (#419):** Bisher liess sie sich in derselben Browsersitzung noch bis
  zu 10 Minuten bestätigen, auch wenn sich danach jemand anderes angemeldet hatte.
- **Leerbare Angabe leeren ohne Aufbewahrung (#404):** `SecurityLog::clearErasable()`, `clearErasableEndingWith()` und
  `ProcessingRestrictions::forgetRecord()` brachen ab, wenn die Spalte `erased_at` (Migration `2026_12_18_000800`)
  fehlte. Fehlt nur `clear_erasable`, geht ein Halt trotzdem vor; der Eintrag wird dann beim Aufheben ganz geleert.
  `2026_12_18_000500` und `2026_12_18_000800` legen abhängige Spalten jetzt auch bei anderer Reihenfolge selbst an.
- **Refresh-Token von Ident, das der Core nicht behält, wird widerrufen (#405):** nach gescheiterter Bestätigung,
  abgewiesener Anmeldung und abgewiesener Erneuerung. Die laufende Sitzung behält ihr eigenes Token.
- **Refresh-Token von Ident auch in Randfällen widerrufen (#409):** Endet die Sitzung, während eine zweite Anfrage das
  Token erneuert, entsteht der gelöschte Claim-Zustand nicht neu, und das neue Token wird widerrufen. Dasselbe gilt für
  ein Refresh-Token aus einer Antwort ohne ID-Token und bei unerwarteten Fehlern. `Testing\FakeIdent` kennt neu
  `$mode = 'no_id_token'`.
- **Vormerkung zum Leeren bleibt bei einem zweiten Halt erhalten (#410):** `SecurityHolds::place()` übernimmt, was ein
  laufender Halt auf demselben Eintrag nach einer Löschung vorgemerkt hat. Beim Aufheben geht die Vormerkung auf die
  verbleibenden Halte über; das hilft auch Halten, die vor dem Update gesetzt wurden, solange der erste noch läuft.
- **Zweiter Faktor über Ident (#402; KONZEPT-ANMELDUNG §4 «Belege je Anbieterart»):** Der Core erkennt ihn an `mfa` in
  `amr`; bisher verlangte er `acr` = `mfa`, das Zitadel nicht liefert. Im Claim-Zustand steht nur das Ergebnis, nie das
  verwendete Mittel. Die Bestätigung schickt kein `acr_values` mehr. Neu nennt `ProviderFactor::passkey()` den Beleg für
  eine Anmeldung mit Passkey; die Passkey-Pflicht selbst folgt mit #396. `second_factor` für Ident ausserhalb von test
  erst nach der Erprobung einschalten.
- **Spam-Schutz weist korrekt gesendete Formulare nicht mehr ab (#380):** Laravel macht aus dem leeren versteckten Feld
  `null` (`ConvertEmptyStringsToNull`); `SpamGuard` behandelt `null` jetzt wie ein leeres Feld. Ein gefülltes Feld wird
  weiter abgewiesen. Module, die das Feld selbst normalisieren (Glossary #739), können das entfernen.
- **Geplante Befehle mit Schalter brechen nicht mehr ab (#401):** Der Zeitplan übergab Schalter mit Wert
  (`--prune='1'`), und der Befehl endete mit einem Fehler. Betroffen waren alle geplanten Core-Befehle mit einem Schalter,
  auch die Löschläufe von Sicherheitsprotokoll, Mail-Protokoll, Protokollpaketen und Sicherungen. Beim ersten Lauf nach dem
  Update entfernen sie alles, was inzwischen fällig ist. Module, die den Aufruf selbst korrigieren (Glossary #760), können
  das entfernen.

## [0.10.0] – 2026-12-19

### Hinzugefügt
- **Eingeschränkte Bearbeitung: abgewiesene Schreibversuche im Protokoll (#373; DB-Standard B13 EB8, DB-E33):**
  `assertWritable()`, `assertWritableFor()` und `refusedForWrite()` schreiben `access.processing.write_refused`
  (`denied`, 12 Monate) nur im Zweig, der mit `processing_restricted` abweist: Akteur, Ressource, Einschränkung als Ziel,
  Recht, Datensatz-Referenz (Sammelaufruf: nur Anzahl). Gleiche Versuche je Zeitfenster einmal (`AccessAudit::deniedOnce()`,
  Schlüssel neu mit Ressource und Einschränkung). `assertWritableFor()` und `refusedForWrite()` nehmen optional
  `?Actor $actor` und `?string $ability`.
- **Leerbare Angabe im Sicherheitsprotokoll (#372; DB-Standard A7a Regel 10, DB-E34):** `SecurityLog::step()` nimmt
  optional `$erasable` (Name und Wert); in der Kette steht nur `HMAC-SHA256(Salz, Name | Wert)`, Wert und Salz in den
  neuen Spalten `erasable_value` und `erasable_salt`. `SecurityLog::clearErasable()` leert sie, Einträge unter einem Halt
  beim Aufheben (`security_hold_entries.clear_erasable`); `verify()` rechnet den Verweis nach und meldet `cleared`,
  Nachweis `security_log.erasable_cleared`. `ErasureRegister::apply()` holt das Leeren nach einer Wiederherstellung nach.
  `ProcessingRestrictions::forgetRecord()` leert die Datensatz-Referenz in allen `access.processing.*`-Einträgen, auch
  ohne aktive Einschränkung; ältere Einträge mit der Referenz im verketteten Inhalt werden zur Hülle. **Übernahme nötig:**
  `php artisan vendor:publish --tag=eduksx-security-migrations` und Migration `2026_12_19_000100` ausführen.
- **Halt und eingeschränkte Bearbeitung im Betrieb mit Ident (#320, #339; Rollenkonzept 1.39, E102, F102;
  EduKSX-Architektur §8a RO11 und §8c RO15):** `Access\AuditHolds` und `Access\ProcessingRestrictions` nehmen den
  geprüften Claim der Anfrage (`RoleClaim`); das Recht `access.audit.hold` gilt mit Ident nur aus einem Eintrag nach der
  Vorlage E27 für die ganze Organisation, nicht geerbt, nicht delegiert. Kennung `sub` zeichengenau, auch in der
  Auswahl eines Halts. Ein offener Antrag merkt sich Zuweisung, Quellrolle, Version und Ablauf der antragstellenden
  Person. Neu bestätigt das Schulpräsidium einen Halt, wenn ausser der antragstellenden Person niemand das Recht hat
  (`AuditHolds::confirmAsApprovingAuthority()`, `openForAuthority()`, lokal und mit Ident). Mit Ident fragt der Core die
  Besetzung als Stufe bei Ident ab (`IdentAccessClient::staffing()`, `POST access/staffing`, Scope
  `ident:access.staffing`, KONZEPT-IDENT IA8) und verweigert bei jeder anderen Antwort. Die Seite «Halt» nimmt mit Ident
  den Claim der Anfrage. Die Löschung eines Kontos in Ident vergisst die Kennung auch ohne lokale Verknüpfung.
  Die Zuweisung einer Rolle mit `access.audit.hold` oder `*.restrict_processing` braucht lokal eine zweite Person.

### Geändert
- **Nachtlauf: nur Geändertes neu mutieren (#382, Architektur 273 Variante B):** Schlüssel je Bereich aus Quellen,
  Abhängigkeiten, Tests der nutzenden Bereiche, Testhilfen und Versionen; unveränderte Bereiche übernimmt der Vorlauf
  aus dem Speicher im Actions-Cache. `bin/eduksx-msi gruppen --ausgabe= --speicher= --extra=`, Schlussbericht mit
  `--dazu=`, `--matrix=`, `--schluessel=`, `--speichern=`. Sonntags und mit der Eingabe `voll` ohne Speicher.
- **Mutationstests: Access und Events über der MSI-Grenze (#377):** zusätzliche Tests für `IdentReconciliation`,
  `Signer`, `IdentAccountStatusClient`, `IdentAccountEvents`, `CloudEvent`, `ReceivedEvent`, `AccessManifest`,
  `AccessAudit` und `Abilities`. Grenzen unverändert (Access 72 %, Events 63 %).
- **CodeQL-Workflow auf Blueprint-Stand 0.15.0-beta.1 (#348):** `codeql-erweitert.yml` übernimmt die Sparregeln
  (#201 im Blueprint: `concurrency`, Lauf erst bei «Bereit zur Prüfung») und behält die neuere CodeQL-Action 4.39.7
  (Dependabot). Die Datei steht neu in `[aktualisieren] eigene_dateien`; die Konformität meldet sie nicht mehr als offen.
- **Sperrfrist des Schulpräsidiums erkennt weitere Entzugswege (#340; E84 h, F87 b, F100):**
  `ProcessingRestrictions::confirmLiftAsApprovingAuthority()` sperrt den Weg über das Schulpräsidium 30 Tage auch nach
  einem abgelösten Stand der Manifest-Freigabe, nach einem Wechsel von `eduksx.access_mappings.enabled` oder einer
  Änderung der Rechte `<ressource>.restrict_processing` im Manifest (Modul-Update) und nach dem Ablauf einer Zuweisung
  (`valid_until`); im Zweifel gesperrt. Neue interne Klasse `Access\RestrictionWithdrawals`; der tägliche Lauf
  `eduksx-processing-expire` beobachtet Schalter und Manifest. Die Meldung ist neutral; der technische Sperrgrund steht im
  Protokoll als `block` (`withdrawn`, `configuration_changed`, `unobserved`). `access_mappings` und `access_manifest_releases`
  erhalten `superseded_at`. **Übernahme nötig:** Migrationen neu veröffentlichen
  (`eduksx-access-assignment-migrations`, `eduksx-processing-restriction-migrations`) und ausführen; ohne die Tabelle
  `processing_restriction_watch` bleibt der Weg über das Schulpräsidium gesperrt.
- **Eingeschränkte Bearbeitung, Reihenfolge und Fristen (#338; DB-Standard B13 EB7, DB-E30; E84 g):**
  `ProcessingRestrictions::assertWritable()`, `assertWritableFor()` und `refusedForWrite()` geben die Reihenfolge vor:
  ohne Lese- und Schreibrecht nie `processing_restricted`, mit Leserecht oder nur Schreibrecht nie geschrieben, je
  Element im Sammelaufruf. Konformitätstest `assertProcessingRestrictionOrderConforms()`. `SecurityRetention` stuft
  `access.processing.*`: abgewiesene Versuche, Erinnerungen und `authority_viewed` 12 Monate, die Schritte 5 Jahre
  (`category()` nimmt das Ergebnis). `access.processing.removed` nennt den gelöschten Datensatz nicht mehr. Der
  Problemcode bleibt `processing_restricted` (snake_case wie alle Codes).
- **Konformitätstest der eingeschränkten Bearbeitung geschärft (#346 a; DB-Standard B13 EB7):**
  `assertProcessingRestrictionOrderConforms()` vergleicht ohne Lese- und Schreibrecht auch alle Kopfzeilen (`ETag`,
  `Location` usw.; Ausnahmen wie `Date` und `X-Request-Id` in `processingRestrictionVolatileHeaders()`) und verlangt,
  dass eine Abweisung weder `ETag` noch `Location` und nur die Felder des Fehlerformats trägt. Neu, freiwillig: `$writeOnly` (nur Schreibrecht ohne Leserecht: `403 processing_restricted`) und `$bulk`
  (Sammelaufruf: je Element zählt das Leserecht). Bestehende Aufrufe mit zwei Angaben laufen unverändert weiter.
- **Nachtlauf: Mutationstests in Teilen (#370, Architektur 273 Variante A):** `tests-nacht` misst die Abdeckung einmal
  (`mutation (Vorlauf)`), startet Infection je Bereichsgruppe als eigenen Job (`fail-fast` aus, MSI-Grenze je Teil) und
  fasst die Teilberichte im Job `mutation (MSI je Bereich)` zusammen. Ein roter Teil lässt sich einzeln wiederholen.
  `bin/eduksx-msi` liest mehrere Berichte, kennt `--pruefen=`, `--vollstaendig` und `gruppen` (Gruppen aus
  `tests/bausteine.php`, gewichtet nach Testlaufzeit über die abgedeckten Zeilen, schwere Bereiche nach Dateien
  geteilt). Infection fest auf 0.35.16 (auch `mutation-pr`). Der
  Sprung der Laufzeit (21 auf 86 Minuten) kam vom Wachstum des Codes (10 000 auf 25 000 Zeilen), nicht von Infection.

### Abgekündigt
- `ProcessingRestrictions::confirmLiftAsApprovingAuthority()` mit Unix-Zeit für den zweiten Faktor (F100 e): entfällt
  mit 0.11.0; bitte die Anfrage mit Sitzung übergeben.

### Doku

- Rollenkonzept 1.38 (#346): E101 (Konto nur mit Schreibrecht erhält `processing_restricted`; Datensatz-Referenz im
  Protokoll wird beim Löschen geleert; der Core protokolliert abgewiesene Schreibversuche) und F101 (geschärfter
  Konformitätstest). Folgenabschätzung: Risiko 29 und O20 nachgeführt. Umsetzung von E101 b und c in #372 und #373.
- Rollenkonzept: E73 (Delegation erst nach Bestätigung durch eine zweite Person) und E74 (geerbte Rechte eines
  Updates warten auf die Freigabe) sind von der Projektverantwortung bestätigt; Status in `docs/KONZEPT-ROLLEN.md`,
  `docs/UEBERGABE.md` und `docs/PROJEKTSTAND.md` nachgeführt. Kein Wechsel der Konzeptversion, keine Änderung am Code.

## [0.9.0] – 2026-12-18

### Hinzugefügt
- **Sicherheitsprotokoll der Plattform: feste Rechte, Zweck, Funktionstrennung (#343; Architektur KONZEPT-ROLLEN §8d,
  RO16 PP1–PP12):** Neue Klasse `Access\PlatformAudit` mit den festen Rechten `access.platform_audit.read`, `.disclose`,
  `.export` und der Plattformrolle `platform_information_security` («Informationssicherheit der Plattform»): nur
  Personen, frischer zweiter Faktor, nie vererbt oder delegiert, immer im Protokoll, immer mit zweiter Person vergeben
  (E41). Sie ist in jedem Modul im Modus `platform`/`hybrid` eine Plattformrolle; definiert das Manifest sie selbst,
  ist es ungültig. Jede Abfrage nennt Zweckkategorie (`incident`, `subject_access`, `supervision`) und Geschäftsnummer
  ohne Namen. Liste und Export ohne Suche nach Personen, nur technische IDs und Angaben aus einer festen Liste.
  Funktionstrennung je Konto mit Karenz 12 Monate bei Antrag, Bestätigung, Installation und Zugriff; wer die Rolle hat,
  vergibt keine fachlichen Plattformrollen (FP3). Ohne dritte Person Auskunft zu zweit durch den Plattformbetrieb
  (`requestDisclosure()`, `confirmDisclosure()`, `rejectDisclosure()`; Tabelle `access_platform_audit_requests`,
  Migration `2026_12_18_003000`, höchstens 24 Stunden, stündlich gelöscht). Ereignis `PlatformAuditReported` (Art,
  Zweck, Anzahl) nach jedem Export und jeder Auskunft, `PlatformAudit::accesses()` für die Überprüfung. Die Auskunft
  nimmt die Schritte zu den eigenen Plattformrollen dazu (Rolle `subject`, PP9). Abgelehnte Entscheide mit ungültiger
  Organisation tragen `organization_invalid` (PP8). Neue Aktionen `access.audit.disclosure_*` mit Frist 5 Jahre.
  Systemprüfung `platform_audit`. **Ab Werk aus** (`EDUKSX_PLATFORM_AUDIT_ENABLED`, PP12): erst nach Klärung von Aufgabe
  und Grundlage und nachgeführter Folgenabschätzung einschalten. Datenschutz: privacy-reviewer Auflagen G1–G9 (Plan) und
  H1–H3 (Code).
  **Bruch (`@experimental`):** `AuditLog::platformEntries()`, `platformSubject()` und `platformExport()` nehmen statt
  eines Rechts des Moduls Zweck und Geschäftsnummer; die Filter `actor_id` und `target` entfallen. **Übernahme nötig:**
  Module mit Plattformkontext registrieren einen Empfänger für `PlatformAuditReported` (Meldung an Plattformbetrieb und
  auftraggebende Stelle), legen eine Frist für Exportdateien fest (PP11) und entfernen eigene Leserechte für das
  Protokoll der Plattform aus dem Manifest.
- **Token von Ident an die Zugriffsprüfung (#221; KONZEPT-ROLLEN R7, R18, R38, E56; PLAN-OIDC §10):** Anbieterart
  `ident` (`Federation\ProviderKind::Ident`, verlangt `offline_access`), `Access\IdentClaims` mit Middleware
  `Http\Middleware\ResolveIdentClaims` (Alias `eduksx.ident-claims`) und `AccessGates::registerFromRequest()`: Claims
  `eduksx_roles`/`eduksx_platform` je Anfrage, Erneuerung über das Refresh-Token vor Ablauf und bei neuer
  Konfigurationsversion, Step-up beim Anbieter (`GET {präfix}/{anbieter}/bestaetigen`). Refresh-Token und Claims liegen
  verschlüsselt im Cache, in der Sitzung nur ein Griff (Ausnahme P3a, Entscheid 18.12.2026, Auflagen P221). Test-Anbieter
  `Testing\FakeIdent`.
- **Registrierung mit Einladung und Freigabe (#354, KONZEPT-ANMELDUNG §3b, RG1–RG10):** Neuer Bereich `Accounts` mit
  `Accounts\AccountRequests` und Tabelle `account_requests` (Tag `eduksx-account-request-migrations`). Stufe über die
  Einstellung `auth.registration` (`off` ab Werk, `invitation`, `approval`, `open`); wirkt nur mit hinterlegter Version
  des Datenschutzhinweises (`auth.privacy_notice_version`, RG8). Einladung mit `accounts.invite` (Link einmal gültig,
  7 Tage, höchstens 14; Rolle mit Vier-Augen-Pflicht geht erst nach Bestätigung durch eine zweite Person mit
  `accounts.approve` hinaus). Selbstregistrierung nur mit Opt-in (24 Stunden) und Spam-Schutz; `register()` antwortet
  immer gleich und prüft Domäne, bestehendes Konto und offene Anfrage im Hintergrund (`ProcessRegistration`,
  verschlüsselt in der Warteschlange). Freigabe bzw. Ablehnung mit `accounts.approve` (neutrale Mail, keine Sperre,
  Q8). Das Konto entsteht erst mit `accept()` über die neue Schnittstelle `Accounts\AccountProvisioning`; das Passwort
  setzt das Modul im Rückruf. Adresse und Name liegen verschlüsselt, mit dem Abschluss werden sie samt Hashes geleert;
  unbestätigte Anfragen verschwinden mit dem Verfall, die übrigen Zeilen nach 30 Tagen (`eduksx:kontoanfragen
  --prune`, stündlich). Begrenzung je Adresse, Herkunft, einladender Person und Organisation (pseudonyme Schlüssel).
  Sicherheitsprotokoll `accounts.invited`, `accounts.request_approved`, `accounts.request_rejected` (5 Jahre),
  `accounts.request_revoked`, `accounts.request_expired`, `accounts.created`, ohne Adresse, Hash oder Token.
  Mails ohne Freitext und Namen (`mail/account-request.blade.php`). Datenschutz: privacy-reviewer, Auflagen R7–R10,
  R12. Masken baut das Modul; die Benutzerverwaltung folgt mit #95.
- **Passkeys (#351, KONZEPT-ANMELDUNG §3a PK1–PK8, Plan Core 86 Paket B):** `Auth\Passkeys` richtet Passkeys ein und
  prüft sie zur Anmeldung ohne Passwort (nur mit Benutzerverifikation, gilt als beide Faktoren, ohne Liste der
  Passkeys; das Modul prüft mit einer Funktion, ob das Konto aktiv ist), als zweiten Faktor nach dem Passwort und
  für Step-up (`StepUp::confirmed`), jeweils nur mit Benutzerverifikation. Die Aufgabe liegt nur in der
  Sitzung, gilt einmal, 5 Minuten und für genau einen Schritt. Tabelle `auth_passkeys` (Tag
  `eduksx-passkey-migrations`) mit abschliessender Feldliste: Konto, zufällige Benutzerkennung, Kennung, öffentlicher
  Schlüssel, Zähler, Transportwege, «synchronisierbar», Bezeichnung (höchstens 40 Zeichen), Datum der Einrichtung
  und der letzten Nutzung; kein AAGUID, keine Attestation, kein User-Agent. Nur Attestation `none`, kein Metadatendienst.
  Gerätegebundene Passkeys für Notfallkonten erzwingbar (`deviceBoundOnly`, NK3). Die letzte Nutzung gibt nur
  `forOwner()` heraus, die Verwaltung erhält nur `count()`. Der letzte Faktor bei Pflicht zum zweiten Faktor lässt
  sich nicht entfernen. Passkeys gehen mit dem Konto (`forgetAccount()`, auch über `SecurityLog::forget`).
  Sicherheitsprotokoll `passkey.added`, `passkey.removed`, Anmeldung als `login.succeeded`/`login.failed` und Step-up
  als `mfa.step_up` mit `method: passkey`, nie Kennung, Benutzerkennung oder Bezeichnung (Frist 1 Jahr). Bibliothek
  `web-auth/webauthn-lib` ab 5.3.18 als optionale Abhängigkeit (`suggest`, `conflict` mit älteren Ständen, 17 weitere
  Pakete, alle MIT, unter PHP 8.5 geprüft); Texte `passkey_*` in vier Sprachen.
- **Notfallzugriff im neuen Rollenmodell mit Meldung und Sichtung (#316; Rollenkonzept R8, E42, E79, F90):**
  `Access\EmergencyGrants` mit `start()` (Plattformrolle aus `eduksx.emergency.start_roles`, ab Werk die Betriebsrolle;
  frischer zweiter Faktor; 1–60 Minuten; Anlass aus festem Satz; Auftragsreferenz ohne Leerzeichen; einzelne Rechte mit
  `sensitive` oder `elevated`, nie Exporte; keine Verlängerung), `end()`, `expire()` (jede Minute, auch Entzug bei
  gesperrtem Plattformkonto), `review()` und `overview()` mit dem neuen Recht `access.emergency.review` (ab Werk ISV
  und Datenschutz, nie das auslösende Konto), `escalate()` (täglich 07:45, überfällige Sichtung ans Präsidium),
  `prune()` (5 Jahre nach Ende, nicht bei laufendem Halt). `AccessCheck::decideEmergency()` prüft jede Nutzung und
  protokolliert sie mit den Referenzen der Datensätze (`access.emergency_used`); ohne Eintrag kein Zugriff. Ereignis
  `EmergencyGrantChanged` mit Empfängerrollen und nicht besetzten Rollen. Tabelle `access_emergency_grants`
  (`eduksx-access-assignment-migrations`), Einstellungen `eduksx.emergency.*`.
- **Google, Entra und Faktor des Anbieters (#353, Teil von #86; KONZEPT-ANMELDUNG §4 FA1–FA7):** Anbieterart
  `google` mit festem Aussteller `https://accounts.google.com` und Pflichtliste `domains`; das ID-Token braucht `hd` aus
  dieser Liste (nur geprüft, nie gespeichert; die E-Mail-Adresse zählt nicht). `Federation\ProviderFactor` wertet
  `amr` aus, wenn `second_factor` für den Anbieter eingeschaltet ist (ab Werk aus): Entra und allgemeines OIDC mit
  `mfa` in `amr` (bei Entra v2.0 `amr` als optionalen Claim eintragen), Google nie, `acr` zählt nicht. In der Sitzung
  steht nur das Ergebnis (`Federation::providerFactor($request)`); ohne Beleg verlangt das Modul seinen eigenen Faktor.
  Frische Bestätigung über den Anbieter: Route `GET {präfix}/{anbieter}/bestaetigen` (`eduksx.federation.step-up`,
  `prompt=login`, `max_age=0`), gültig nur mit `mfa`, `auth_time` nach dem Start und demselben Konto; danach gilt
  `Auth\StepUp` als bestätigt. Sicherheitsprotokoll: `logout.succeeded`, `step_up.succeeded`, `step_up.failed`, Zusatzangabe
  `factor: provider` bei `login.succeeded`. **Bruch (experimentell):** `Identity` trägt statt `acr`/`amr` die Felder
  `providerFactor` und `freshFactor`.
- **Folgenabschätzung: Nachtrag Anmeldung Stufe 2 (#86, #95):** Abschnitt 7a nennt die neuen Bestände (Passkeys,
  offene Einladungen und Registrierungen), die Risiken AS1 bis AS8 mit Massnahmen aus KONZEPT-ANMELDUNG AN7 bis AN11 und
  die offenen Punkte AO1 bis AO5. Das Zurücksetzen des zweiten Faktors durch eine einzelne Person ist als bewusst
  getragenes Restrisiko ausgewiesen. Noch kein Code; der Status wird mit #351 bis #354 und #95 nachgeführt.
- **Bestandsabgleich mit Ident (#310, KONZEPT-BESTANDSABGLEICH BA1–BA16):** Befehl `eduksx:bestandsabgleich` und
  `Events\IdentReconciliation` holen verpasste Löschungen und Entzüge nach. Neue Schnittstelle
  `Federation\AccountReconciliation` (erweitert `AccountLifecycle`: `memberships()`, `hasLocalAssignment()`,
  `suspend()`, `release()`). Der Lauf fragt `POST /api/v1/accounts/status` (`spec/v2/account-status`, übernommen aus
  EduKSX-Architektur #258) in Blöcken zu 500 Paaren, prüft Aussteller, Stand-Kennung und Vollständigkeit und ändert bei
  einer ungültigen Antwort nichts. Schritt 1 sofort (Konto gesperrt bzw. Zugehörigkeit ruhend, Vermerk in
  `ident_reconciliation_marks`), Schritt 2 frühestens 24 Stunden später mit gleicher Stand-Kennung über denselben Weg
  wie die Ereignisse (`account.deleted_by_ident` bzw. `membership.removed_by_ident` mit `origin: reconciliation`).
  Notbremse (nur neue Abweichungen, `unknown` strenger) mit Freigabe und Verwerfen durch den Betrieb (Person als UUID,
  Grund, Zahlen je Organisation in `--status`), Schwellen bis zum Vierfachen. Wechsel der Stand-Kennung: nichts
  anwenden, Bestätigungen neu. Pflichtlauf nach dem Zurückspielen (`BackupRestore::after`), bis dahin verweigert
  `FederatedLogin` die Anmeldung über Ident; ebenso bei Vermerk `unknown`. Zeitplan alle 15 Minuten
  `--falls-faellig` (täglich ab fester Zeit je Instanz 01:00–05:00, `hourly` für Instanzen ohne eingehende
  Verbindungen). Systemprüfung `ident_reconciliation` (3 bzw. 7 Tage ohne Lauf, Notbremse 7 Tage, Token), Kennzahlen
  `ident_reconciliation_*`. Ab Werk aus (`EDUKSX_IDENT_RECONCILIATION`); Löschung bei `unknown` zusätzlich erst mit
  `EDUKSX_IDENT_RECONCILIATION_DELETE_UNKNOWN` (Auflage C10, Stabilität der Subjekte). Die Tabellen des Abgleichs
  kommen nie aus einer Sicherung (`BackupRestore::KEEP`). Entscheide nennen den Lauf (`--lauf`), danach werden die
  Zahlen je Organisation gelöscht; `--vermerke-aufheben` räumt nach dem Ausschalten auf. Datenschutz: privacy-reviewer,
  Auflagen C1–C11 (Plan) und D1–D5 (Code). **Übernahme nötig:** Module mit `eduksx.federation.ident_provider` zeigen
  in der Systemprüfung neu einen Fehler, bis der Bestandsabgleich eingerichtet ist (`AccountReconciliation`, Tabellen,
  Token) oder `ident_reconciliation` aus `eduksx.system.checks` genommen wird.
- **Helfer für `robots.txt` und `sitemap.xml` (#209; Architektur #177, KONZEPT-MODULVORLAGE §4.5 S5/S6):**
  `Http\SearchIndex` und Middleware `Http\Middleware\SearchIndexHeaders`, eingeschaltet mit
  `eduksx.search_index.enabled` (ab Werk aus). Nur in der Produktion mit einer `https`-Adresse in `APP_URL` stehen die
  öffentlichen Seiten aus `public_paths` in `sitemap.xml` und als `Allow` in `robots.txt` (dazu `asset_paths`, ab Werk
  `/build/`); sonst sperrt `robots.txt` alles und `sitemap.xml` antwortet 404. `X-Robots-Tag: noindex, nofollow`
  trägt ausserhalb der Produktion jede Antwort, **auch ohne eingeschalteten Helfer**; in der Produktion jede ausser
  erfolgreichen GET-Antworten ohne Parameter auf die öffentlichen Seiten. Pfade mit Platzhaltern, Parametern oder
  Endungen, Anmeldung, Zugänge, Demo, API, Administration, Downloads und die Seiten von Core weist der Helfer beim
  Start ab; zur Laufzeit fällt eine falsche Liste auf «alles gesperrt» zurück. Abschalten je Instanz über eine
  Einstellung vom Typ Wahr/Falsch (`setting`) oder eine Bedingung des Moduls (`SearchIndex::when()`); unlesbar heisst
  gesperrt. `SearchIndex::meta()` liefert den Wert für `<meta name="robots">`. Module löschen `public/robots.txt` des
  Laravel-Gerüsts. Übernommen aus der Registry (#238).
- **Bekanntgaben an Stellen ohne Anmeldung (#317, F89):** `Security\Disclosures::record()` hält eine Bekanntgabe vor
  der Herausgabe als `disclosure.made` fest: Kanal, Recht, Typ (`law`, `order`, `consent`, `contract`) und Verweis der
  Grundlage, Kategorie der empfangenden Stelle aus festem Katalog (Modul ergänzt nur unter `module.<modul>.…`,
  `eduksx.disclosures.recipient_categories`), Referenzen der Datensätze (1 bis 100) oder bei zusammengefassten Daten nur
  die Anzahl (mindestens 5). Grundlage als `<quelle>:<verweis>` (z. B. `zgb:314c`), nie ein Name oder eine Kennzahl
  einer Person. Ohne diese Angaben, mit weiteren Angaben oder mit Freitext weist der Baustein ab, `SecurityLog` auch beim direkten Schreiben.
  `failed()` vermerkt eine danach gescheiterte Herausgabe derselben Organisation. Konzept: F89 in Version 1.29 (folgt). Kategorie `sensitive` (ab Werk 5 Jahre).
- **Berechtigungsmanifest im Steckbrief (#344; Rollenkonzept E24, E32; Ident #36):** `Platform\Manifest` gibt ein
  gültiges Manifest nach Schema 2 (`eduksx.access`, `AccessManifest::problems()` leer) als `access` aus; Ident liest
  es als Register der Rechte. Ohne Schema 2 bleibt alles wie bisher; ein ungültiges oder anderes Schema erscheint
  nicht. Mit Schema 2 entfällt die alte Liste `abilities`, und `roles` kommt aus `access.roles`. Kopie von
  `spec/v1/module-manifest.schema.json` nachgeführt (EduKSX-Architektur #268); das Update bringt die noch
  ungenutzten Schemas `v2/account-status*` aus dem Architektur-Repository mit. `access` enthält nur die
  Werkseinstellung des Moduls, nie Werte einer Instanz oder Schule.
- **Sicherheitsprotokoll ohne Organisation (#329):** `SecurityLogReader::platformPage()`, `platformAll()` und
  `platformSubject()` lesen nur Einträge ohne Organisation (Plattformkontext), nie mehrere Organisationen zugleich.
  `AuditLog::platformEntries()`, `platformSubject()` und `platformExport()` verlangen ein Plattformrecht des Moduls
  über den Claim der Plattform (auch mit Ident), der Export zusätzlich einen frischen zweiten Faktor; jede Abfrage und
  jede Ablehnung steht ohne Organisation im Protokoll. Die Betriebsrolle, die Plattformrollen vergibt, liest das
  Protokoll nie (E47, je Person); der Export verlangt ein eigenes Recht mit der Aktion `export`.
- **Leichte Stufe der Vergabe für fachliche Plattformrollen (#326, E87, E88; Architektur RO13):** Das Manifest
  kennzeichnet Plattformrollen wie die Moderation mit `functional_platform_roles`; das Schema weist die Kennzeichnung
  ab, wenn ein Recht nicht fachlich ist oder `sensitive`, `elevated`, `approval` oder `system` trägt.
  `PlatformAssignments::grant()` vergibt eine solche Rolle ohne zweite Person durch eine Person mit dem Plattformrecht
  der Rechteverwaltung (`eduksx.access_platform.grant_ability`), mit zweitem Faktor, nie an sich selbst, nur an
  Personen und nicht durch jemanden mit einem Kontrollrecht; höchstens 12 Monate, jährliche Überprüfung, Sperre
  30 Tage danach. Ereignis `PlatformRoleGranted` meldet jede Vergabe dem Plattformbetrieb, der sie mit `sight()`
  sichtet; `overview()` nennt `tier` und `sighted`. Migration `2026_12_18_002000` ergänzt `tier`, `sighted_at`,
  `sighted_by_id` und lockert die Regel der zweiten Person nur für die leichte Stufe; dafür neu
  `StrictSchema::replaceChecks()` (SQLite baut die Tabelle neu auf). Alle übrigen Plattformrollen bleiben bei E41.
- **Seite «Plattformbetrieb» ohne Organisation, Ablehnungen zusammengefasst (#334, Entscheide zu F86 b und e):** Die
  Seite verlangt nur noch das angemeldete Konto (`AccessAdmin::account()`); das Modul darf im Kontext der
  Rechteverwaltung die Organisation leer lassen. Gleiche abgewiesene Aufrufe desselben Kontos stehen je Zeitfenster
  (`eduksx.security_log.denied_window_minutes`) einmal im Sicherheitsprotokoll, die Wiederholungen danach als ein
  Eintrag mit Anzahl, wie bei den Zugriffsentscheiden (F81 d). Rollenkonzept Version 1.31 (E91, F91).
- **Eingeschränkte Bearbeitung (#318; Rollenkonzept E84, DB-Standard B13):** `Access\ProcessingRestrictions` mit
  Setzen, Überprüfen, Aufheben auf Antrag mit zweiter Person, Einsicht mit Zweckkategorie und – ohne zweite Person,
  nur lokal – Bestätigung durch das Schulpräsidium (E84 h). Tabelle `processing_restrictions`
  (`eduksx-processing-restriction-migrations`), Ereignisse `ProcessingRestricted`, `ProcessingRestrictionLifted`,
  `ProcessingRestrictionReviewDue`, Fehlercode `processing_restricted` (403), Zeitplan 03:55 und 07:35, Protokoll
  `access.processing.*` (Kategorie `sensitive`, 5 Jahre). Das Manifest prüft die feste Kombination des Rechts
  `<ressource>.restrict_processing`; die Zuordnung gibt es nie `org_admin` oder `ict.system_admin`.
- **Lernende vorerst ohne Zugang ohne Konto (#314, E80):** `Access\GuestAccess::issue()` weist Funktionsrollen des
  Bereichs `pupil` ab (auch eigene Rollen `org.pupil.…`), mit Grund in der Meldung; ein bestehender Zugang mit einer
  solchen Rolle lässt sich nicht mehr einlösen, erhält keine Codes, und laufende Sitzungen gelten nicht mehr
  (`GuestAccess::excluded()`); `purge()` widerruft ihn und entfernt Rolle, Geltungsbereiche und Grundlage
  (`guest_access.excluded_revoked` mit Anzahl).
- **Zugriffe mit besonders schützenswerten Rechten 5 Jahre im Sicherheitsprotokoll (#315, E81):** Ein erlaubter
  Zugriff mit einem `sensitive`-Recht steht als `access.decision.sensitive` in der Kategorie `sensitive` (ab Werk
  5 Jahre); Ablehnungen und Zugriffe mit erhöhtem Schutz bleiben bei 12 Monaten. Neu `AccessManifest::sensitive()`.
- **Datensicherung, zweiter Block (#279, #280, #281):**
  - `Backup\BackupRestore` und Befehl `eduksx:wiederherstellen` (Schalter `restore_command`, ab Werk aus): Probelauf,
    Bestätigung mit der Kennung, Schlüsselpaar verdeckt oder über die Standardeingabe, Vorher-Sicherung, Wartungsmodus,
    Tabellen in einer Transaktion in der Reihenfolge der Fremdschlüssel; Sicherheitsprotokoll, Halte und Sperrstand
    bleiben im laufenden System (`eduksx.backups.keep_tables` ergänzt sie); danach Löschregister und Schritte der Module
    (`BackupRestore::after()`). Abgewiesen: anderer Migrationsstand, nicht anonymisierte Daten aus einer anderen
    Umgebung auf dev oder test, fehlendes Löschregister, Sicherung vor dem Stichtag, falscher Schlüssel, Prüfsumme.
  - `Backup\BackupDownload`: Download nur für den Umzug einer Instanz (Schalter `download`, ab Werk aus). Auftrag mit
    Zweck und Geschäftsnummer, einmaliger persönlicher Link für höchstens 1 Stunde, Kopie nach dem Versand gelöscht,
    Obergrenze je 24 Stunden (`download_limit`), jeder Versuch im Sicherheitsprotokoll und als Alarm. Routen nur mit
    `eduksx.backups.download_middleware` (Anmeldung, `can:`, `eduksx.step-up`).
  - Unterlagen: Nachtrag Folgenabschätzung (Risiken 24 bis 28, O13, O14), ISDS-Konzept (M20 bis M22), Frage F4 für die
    Vorabkontrolle, `docs/DATENSICHERUNG-KOPIEN.md` (Regel für heruntergeladene Kopien, Textbausteine).
- **Entzug der Zugehörigkeit aus Ident (#302, Folge von #184):** `ident.membership.removed` geht über `subject` an die
  neue Methode `Federation\AccountLifecycle::removeMembership($accountId, $organizationId)`: Zugehörigkeit und Rollen
  entfernen, Sitzungen in der Organisation beenden, ohne weitere Zugehörigkeit Konto sperren bis zur Löschfrist
  (30 Tage, K2/K6). Ereignis ohne `subject` oder mit unbekanntem Subjekt bleibt ohne Wirkung. Sicherheitsprotokoll
  `membership.removed_by_ident` mit Konto und Organisation. **Bruch für Module**, die `AccountLifecycle` schon umsetzen
  (Schnittstelle `@experimental`): Methode ergänzen. Vertrag EduKSX-Architektur PR 257.
- **Seiten «Plattformbetrieb» und «Vorschläge» der gemeinsamen Rechteverwaltung (#321, E82, E83):** Unter
  `rechte/plattform` beantragt, bestätigt, überprüft und entzieht der Plattformbetrieb Plattformrollen und bearbeitet
  Vorschläge für Plattformrollen; den frischen zweiten Faktor prüft der Core dabei selbst (`Auth\StepUp`), ohne ihn
  zeigt die Seite keine Daten. Unter `rechte/vorschlaege` bestätigt der Organisations-Admin Vorschläge aus der
  Übernahme mit Geltungsbereich und Frist oder lehnt sie ab; nur Vorschläge der eigenen Organisation. Navigation und
  Texte in vier Sprachen. Rollenkonzept Version 1.27 (F86).
- **Rollenkonzept Version 1.23 (E78):** Rechte der Datensicherung `backups.read`, `backups.create`, `backups.download`
  nur im Plattformkontext, privilegiert mit Step-up und Protokoll, nie vererbbar oder delegierbar, nie für Gäste,
  Servicekonten oder den Organisations-Admin (KONZEPT-DATENSICHERUNG SI11).
- **Datensicherung, erster Block (#276, #277, #278; KONZEPT-DATENSICHERUNG in EduKSX-Architektur):**
  - `Erasure\ErasureRegister`: Löschregister ausserhalb der Datenbank nach DB-Standard B3 – nur Art, ID, Zeitpunkt und
    Grund, nur anhängend in Monatsdateien, jede Zeile verschlüsselt (`EDUKSX_ERASURE_KEY`) und hash-verkettet;
    `apply()` löscht nach einer Wiederherstellung alle registrierten IDs aus den Zielen der Art und bricht ohne
    erreichbares Register oder bei einer Sicherung vor dem Stichtag ab. Konten, die Ident löscht, trägt der Core selbst
    ein. Ziele mit Bedingung («tabelle.spalte[spalte=wert]»), Löschen in einer Transaktion, eine Sperre für das ganze
    Register; die Kette erkennt keine fehlenden letzten Zeilen, davor schützt nur die getrennte Ablage. Eingebaute
    Systemprüfung `erasure`. Befehl `eduksx:loeschregister` (`--einrichten`, `--pruefen`, `--anwenden`, `--schluessel`).
  - `Backup\BackupFeatures`, `BackupStore`, `BackupEntry`, `BackupHealth`: Schalter je Modul (`list` an, `create`,
    `download`, `restore_command` aus; `download` bei besonders schützenswerten Daten nur mit zweitem Schalter, beim
    Selbst-Hosting nie), Liste aus Manifesten und dem Ordner des Betriebs (nur lesend, ohne Dateinamen und Pfade),
    Fristen 30 Tage bzw. Manifest 1 Jahr (`eduksx:sicherungen --prune`, stündlich, damit Kopien für den Download höchstens 1 Stunde liegen), Seite «Sicherungen»
    (`eduksx.backups.routes`, Middleware mit Rechteprüfung Pflicht) und eingebaute Systemprüfung `backup`.
  - `Backup\BackupWriter`, `BackupCipher`, `BackupArchive`: Dump von SQLite und PostgreSQL als JSON Lines, gepackt und
    mit dem öffentlichen Schlüssel des Betriebs verschlüsselt (libsodium, Strom); konsistenter Schnappschuss, Manifest
    mit Prüfsumme und Zeilen je Tabelle, ohne Akteur und Grund; ohne Schlüssel keine Sicherung. Befehl
    `eduksx:sicherung` (`--ausloeser`, `--grund` als Geschäftsnummer, `--schluesselpaar` nur ausserhalb von Servern).
    Herkunft im Manifest mit eigener Stufe `staging` (SI18); keine Sicherung in einer offenen Transaktion; Fristen auf
    30 Tage bzw. 365 Tage begrenzt; liegengebliebene Zwischenstände räumt `--prune` nach 1 Stunde weg. Vorgänge im Sicherheitsprotokoll
    (`backup.created`, `backup.deleted`, `erasure.applied`).
- **Plattformrollen ohne Ident, Übernahme bestehender Rollen, Anleitung (#292, EduKSX-Architektur #254):**
  `Access\PlatformAssignments` führt Plattformrollen im lokalen Betrieb nach den Regeln von E41 (Tabelle
  `access_platform_assignments`): Betriebsrolle per `php artisan eduksx:plattformbetrieb <konto> --auftrag=…`, solange
  weniger als zwei bestehen; jede weitere Vergabe als Antrag mit Bestätigung durch eine zweite Person, frischem zweitem
  Faktor, höchstens 12 Monaten und halbjährlicher Überprüfung (`eduksx.access_platform.operator_role`).
  `LocalClaim::forPlatform()` stellt daraus den Claim der Plattform aus, für `AccessGates::register()`.
  `Access\RoleProposals` übernimmt bestehende Rollen als Vorschläge (Tabelle `access_role_proposals`, Befehl
  `eduksx:rollen-uebernehmen`, Quelle `Access\RoleTakeoverSource`, `eduksx.access_takeover`): Wirksam wird nichts von
  selbst; wer bestätigt, wählt den Geltungsbereich. Neue Anleitung `docs/ANLEITUNG-ROLLENMODELL.md`.
  Rollenkonzept Version 1.25 (E82, E83; Festlegungen F84, F85).
- **Erhöhter Schutz im Berechtigungsmanifest (#282, E77, Konzept 1.22):** `Access\AccessManifest` kennt die freiwillige
  Eigenschaft `elevated` (Schema bleibt 2) und weist Widersprüche ab: ohne `privileged` oder `audit`, mit `sensitive`
  oder `inheritable`, Schlüssel auf `_protected` ohne `elevated` und umgekehrt, Servicekonten ohne Befristung, Export
  ohne `step_up`, Geltungsbereiche weiter als beim Grundrecht. Das Grundrecht ist `<ressource>.read` (für
  `read_protected`) bzw. `<ressource>.read_protected` (für alle übrigen) oder wird mit `base_ability` genannt (nur
  dieselbe Ressource).
  `Access\AccessCheck` und `AccessResolver` verlangen dafür die Anmeldung mit zweitem Faktor
  (`second_factor_required`), ein wirksames Grundrecht im selben Geltungsbereich (`base_not_effective`), bei Delegation
  ein Ende, und die Referenzen der Datensätze in `AccessRequest::$records` (nur UUID oder ULID, höchstens 100 je
  Prüfung, sonst `records_missing`); das Gate nimmt sie über die neue Schnittstelle `Access\AccessRecord`.
  `AccessCheck::scopes()` verweigert solche Rechte: Das Modul grenzt mit dem Grundrecht ein und prüft je Datensatz. Im Sicherheitsprotokoll stehen Merkmal,
  Zweckkategorie und Referenzen, nie Feldinhalte; ein Export ist `access.decision.exported` (Frist 5 Jahre).
  Rollen-Rechte-Matrix (Seite und Export), Seite der Zuordnungsversion und Inspektor zeigen «erhöhter Schutz» als
  eigenes Merkmal (Texte de, en, fr, it). Datenschutzprüfung: «unbedenklich mit Auflagen» (P1–P8).
- **Servicekonten für Module erweitert (#291, Glossary #697):** Eigene Modellklassen über
  `eduksx.service_accounts.models` (Unterklassen der Core-Modelle; eigener Änderungsverlauf und Beziehungen bleiben).
  Alte Scope-Namen (`legacy_scopes`) werden transitiv aufgelöst, mit Schutz gegen Zyklen. `stored_aliases`
  (neuer Name → bisheriger) speichert beim Anlegen und Ändern den alten Namen mit, damit eine Vorversion nach einem
  Rücksprung das Konto weiter versteht; die Anzeige (`current()`) blendet ihn aus. Ein Alias, der kein alter Name des
  Scopes ist oder mehr Rechte gäbe, ist ein Konfigurationsfehler (`LogicException`), ebenso ein angebotener Scope als
  Schlüssel in `legacy_scopes`. Die Prüfmethoden der Modelle sind `final`, die Regeln des Protokolls stehen im Trait
  `ServiceAccountAuditRules` (Auflagen privacy-reviewer).
- **Konten aus Ident, Etappe 2 (#184, F1, F2):** Profilabgleich bei jeder Anmeldung über den Ident-Anbieter mit der
  Freigabeliste `eduksx.federation.profile_claims` (Standard leer, Entscheid K4): `Federation\ProfileClaims`,
  `ProfileSync::syncProfile()` (eigene, optionale Schnittstelle), fehlende Claims als null, nie in Sitzung oder Protokoll; unpassende Scopes melden
  `eduksx:anmeldung-pruefen` und die Anmeldung. Bei der ersten Anmeldung nennt `Identity::$organizationId` die
  Zielorganisation (`eduksx_roles`). Auflage Q2.
- **Fristen ab dem Ende für weitere Ziele (#287, EduKSX-Architektur #250):** Die Protokolleinträge zu Zuordnung,
  Stand des Manifests und eigener Rolle tragen ihr Ziel; ihre Frist läuft ab dessen Ende (abgelehnt, archiviert oder
  abgelöst). Die Einträge zu einem Halt bilden die Kategorie `holds` und bleiben bis zu dessen Ende und danach
  12 Monate (DB-E25). Festlegungen F77 b, F83 b und d.
- **Modulliste aus Ident (#232, S7 Stufe 2):** `Platform\IdentModules` holt die Module bei der Anmeldung über den
  Ident-Anbieter einmal bei Ident (`eduksx.modules_from_ident`) und hält sie in der Sitzung; `ModuleList::build()`
  nimmt sie, sonst die Konfiguration (Stufe 1). Access-Token nur im Speicher (`Federation\TokenSet`), Organisation aus
  `eduksx_roles` (`Identity::$organizationId`). Entscheid 18.12.2026, Auflagen N1–N8 des privacy-reviewer.
- **Konten aus Ident, Etappe 1 (#184):** Neue optionale Schnittstelle `Federation\AccountLifecycle`. Mit
  `eduksx.federation.ident_provider` gibt Core Sperre (`ident.user.disabled`), Löschung (`ident.user.deleted`) und
  gelöschte Organisation (`ident.organization.deleted`) über S4 an das Kontomodell des Moduls weiter, entfernt nach
  einer Löschung Verknüpfung und Konto-ID im Sicherheitsprotokoll (Pseudonym bleibt) und protokolliert ohne Subjekt.
  Plan mit Auflagen Q1–Q8 des privacy-reviewer und Entscheiden K1–K7 vom 18.12.2026.
- **Halt mit eigenem Recht und zweiter Person (#188, letzter Teil):** Neues Recht `access.audit.hold` (E76, Konzept
  1.21; ab Werk nur Informationssicherheit und Datenschutz). `Access\AuditHolds` nimmt Anträge zum Setzen, Verschieben
  und Aufheben eines Halts entgegen; sie wirken erst nach Bestätigung durch eine zweite Person mit demselben Recht.
  Seite «Halt» der Rechteverwaltung unter `protokoll/halt`, Migration `security/2026_12_18_000900`
  (`security_hold_requests`). Festlegung F83.
- **Halt und Zugriffsentscheide (#188, Entscheide 18.12.2026):** Ein Halt endet spätestens nach 5 Jahren
  (`SecurityHolds::expire()`), ein 30 Tage überfälliger Halt wird einmal als Ereignis `Security\SecurityHoldOverdue`
  gemeldet (`escalate()`). Gleiche abgelehnte Zugriffe desselben Kontos sind je Stunde ein Eintrag mit Anzahl
  (`eduksx.security_log.denied_window_minutes`, `AccessAudit::flushDenied()`). Festlegungen F77 a, F78, F81 d.
- **Seite «Protokoll» der Rechteverwaltung (#188):** Unter `protokoll` zeigt die gemeinsame Rechteverwaltung das
  Sicherheitsprotokoll der eigenen Organisation (Filter nach Aktion, Ergebnis, Zeitraum), gibt Auskunft zu einem Konto
  und exportiert mit `access.audit.export`, Begründung und frischem zweitem Faktor. Festlegung F82.
- **Musterinformation Protokollierung (#242):** `docs/MUSTERINFORMATION-PROTOKOLLIERUNG.md` für Mitarbeitende (Umfang,
  Zweck, Fristen, Leserechte, Rechte der Betroffenen), abgeglichen mit dem Sicherheitsprotokoll.
- **Sicherheitsprotokoll lesen, Auskunft und Export (#188, dritter Teil; #157):** `Security\SecurityLogReader`
  (je Organisation, gefiltert, seitenweise), `Access\AuditLog` (`entries()`, `subject()` mit `access.audit.read`;
  `export()` mit dem neuen Recht `access.audit.export`, E75, Konzept 1.20) und `AccessAudit::toSecurityLog()` für die
  protokollpflichtigen Zugriffsentscheide (R43). Etappe 2c steht damit in `umgesetzt`. Festlegung F81.
- **Unterlagen für die Vorabkontrolle (#244):** Entwurf unter `docs/vorabkontrolle/` für Ident und Rollenmodell als ein
  Paket: Inhalte für das Formular «Datenschutz-Folgenabschätzung» der Datenschutzbeauftragten des Kantons Zürich,
  ISDS-Konzept (öffentliche Fassung ohne Einzelheiten zur Absicherung) und die drei Fragen an die
  Datenschutzbeauftragte (O2, O7, O8). Einreichen und rechtliche Wertung bleiben beim öffentlichen Organ.
- **Sicherheitsprotokoll, Aufbewahrung (#188, zweiter Teil):** Fristen je Kategorie (`Security\SecurityRetention`,
  Grundfrist 1 Jahr, Rechteverwaltung 5 Jahre, einstellbar unter `eduksx.security_log.retention`). Abgelaufene Einträge
  werden zur leeren Hülle (DB-Standard A7a), Hüllen am Anfang der Kette entfernt; jeder Lauf schreibt
  `security_log.pruned` mit der Anzahl je Kategorie. Neu `Security\SecurityHolds` (Halt auf einer Auswahl von
  Einträgen mit Geschäftsnummer und Überprüfung). `SecurityLog::forget()` leert auch Einträge mit dem Konto in den
  Angaben und schreibt `security_log.forgotten`. Neue Migration `2026_12_18_000800` (Tag
  `eduksx-security-migrations`). Festlegungen F76 bis F80.
- **Vorlagen für die Vorabkontrolle (#241, #243):** `docs/VORLAGE-RECHTSGRUNDLAGENANALYSE.md` (Rechtsgrundlagen je
  Bearbeitung, vom Organ auszufüllen) und `docs/MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md` (Information für Eltern und
  abgebende Lehrpersonen, abgeglichen mit `GuestAccess`).
- **Gemeinsame Rechteverwaltung, erster Teil (#154, Etappe 10):** Seiten für Matrix und Zuordnung aus dem Core
  (`Access\AccessAdmin`, Ansichten `eduksx::access.*`, Texte in vier Sprachen): Zuordnung ändern, Vorschau der
  Wirkung, einreichen, freigeben, veröffentlichen und auf die Vorlage zurücksetzen. Einschalten mit
  `eduksx.access_admin.enabled` und `AccessAdmin::using()`. Neu `RoleMappings::preview()` und `RoleMappings::open()`.
  Festlegung F65; weitere Teile in F66.
- **Gemeinsame Rechteverwaltung, zweiter Teil (#154):** Seiten für die eigenen Rollen der Schule (Liste, Entwurf und
  Freigabe, Ablösen, Migrieren, Archivieren, Sperren, je mit Wirkungsanzeige). Neu `AccessAdmin::require()` und
  `AccessLocks::lockedItself()`. Festlegung F67.
- **Gemeinsame Rechteverwaltung, dritter Teil (#154):** Seite für Zuweisungen (Konto nachschlagen, erfassen, genehmigen,
  ablehnen, sperren, entsperren, entziehen; offene Anträge). Keine Liste aller Konten, Kennung nie in der Adresse,
  jede Einsicht im Sicherheitsprotokoll. Neu `Assignments::listFor()` und `Assignments::pending()`. Festlegung F68.
- **Gemeinsame Rechteverwaltung, vierter Teil (#154):** Seite «Rechte-Inspektor» (warum hat ein Konto ein Recht, oder
  warum nicht) und Kontosperre auf der Seite für Zuweisungen. Festlegung F70.
- **Gemeinsame Rechteverwaltung, fünfter Teil (#154):** Seite «Jährliche Überprüfung» und Export der Matrix (CSV, XLSX).
  Neu `Assignments::reviewsDue()`. Festlegung F72.
- **Gemeinsame Rechteverwaltung, Schlussprüfung der Oberfläche (#154):** endgültige Schritte nur mit Bestätigung,
  Navigation nach Rechten (`AccessAdmin::navigation()`), Sperrstand des Kontos sichtbar. Festlegung F74; offen F75.
- **Lebenszyklus eigener Rollen (#153, Etappe 9):** `CustomRoles::draft()`/`activate()` (Entwurf, Freigabe durch eine
  zweite Person), `retire()`/`reinstate()` (abgelöst: keine neuen Zuweisungen und Ableitungen), `migrate()` (geführte
  Migration der Zuweisungen an eine Zielrolle vor dem Archivieren), `AccessLocks::resumeImpact()` (Wirkung vor dem
  Aufheben einer Rollensperre) und vorbereitete Kombinationsverbote (`eduksx.access_combinations`). Neue Migration im
  Ordner `access-assignments` (Spalten `draft`, `retired_at`, `retired_by_id`, `successor`). Festlegung F63; offene
  Punkte in F64.
- **Rechte-Inspektor (#152, Etappe 8):** `Access\AccessInspector::explain()` erklärt im lokalen Betrieb, warum ein
  Konto ein Recht hat oder nicht; `affected()` nennt vor einer Änderung die betroffenen Konten. Beides verlangt
  `access.inspector.use` und steht im Sicherheitsprotokoll, auch der abgewiesene Versuch. Frühere Zuweisungen
  erscheinen 90 Tage lang, Verweise auf einzelne Lernende nie. Festlegung F61; offene Punkte in F62.
- **Rollenmodell, Auflagen der Datenschutzprüfung zur Etappe 2c (#157):** `ManifestReleases::impact()` (Wirkung der
  Freigabe je Funktionsrolle), `ManifestRelease::complete()`; Schritte prüfen zuerst das Recht; ein älterer Stand wird
  mit zweiter Person nachgezogen; die Sperre einer zugewiesenen Rolle gilt auch für geerbte Einträge eines schon
  ausgestellten Claims. **Übernahme nötig (nur wer die Etappe 2c schon nutzt):** `RoleMappings::state()` und
  `ManifestReleases::state()` verlangen als ersten Parameter die Organisation. Festlegungen F55–F60 (F56–F60 offen).
- **Rollenmodell, geerbte Rechte nach einem Update (#157, Etappe 2c, sechster Teil):** Der freigegebene Stand je
  Organisation (`Access\ManifestReleases`) hält auch die Vorlage der Zuordnung und die Elternrollen des Katalogs
  fest. Gibt ein Update einer Funktionsrolle eine weitere Modulrolle oder einer Grundrolle eine andere Elternrolle,
  wartet das auf die Freigabe durch eine zweite Person (R11, E74, Konzept 1.19, F54). Neu `RoleCatalog::parents()`;
  `LocalClaim::entries()` nimmt als fünften Parameter die Grundrollen, über die hinaus noch nichts geerbt wird.
- **Rollenmodell, Matrix und Deaktivierung (#157, Etappe 2c, fünfter Teil):** `Access\MatrixExport::create()` erzeugt
  im lokalen Betrieb die Rollen-Rechte-Matrix der Organisation nach Schema 2 (`Access\RoleMatrix`: Rechte je
  Funktionsrolle, direkt oder geerbt; ohne Personen). `AccessLocks::suspendModule()` und `resumeModule()`
  deaktivieren das Modul für eine Organisation. Festlegungen F52, F53.
- **Rollenmodell, eigene Rollen der Schule (#157, Etappe 2c, vierter Teil):** `Access\CustomRoles` legt im lokalen
  Betrieb eigene Rollen `org.<bereich>.<rolle>` an (Tabelle `access_custom_roles`, Schalter `EDUKSX_ACCESS_MAPPINGS`),
  benennt sie um und archiviert sie; die Regeln stehen in `Access\CustomRole` (genau eine Elternrolle, höchstens drei
  eigene Ebenen, Bereich der Grundrolle). Eigene Rollen erben die vererbbaren Rechte ihrer Elternkette, erhalten
  eigene Modulrollen über die anpassbare Zuordnung, lassen sich sperren und zuweisen. `LocalClaim::entries()` nimmt
  dafür die Elternrollen als vierten Parameter. Festlegungen F48–F51.
- **Sicherheitsprotokoll, Ziel und Ergebnis (#188, erster Teil):** `SecurityLog::step()` hält zu einem Schritt das Ziel
  (Art und ID) und das Ergebnis (`ok`, `denied`, `failed`) fest; beide gehören zur Kette (Hash-Version 2). Neue
  Migration im Ordner `security` (fünf Spalten, alle optional); ohne sie stehen die Angaben in `details`.
  `SecurityLog::forget()` leert auch die Ziel-ID. Neu `Actor::console()`. `record()` bleibt unverändert.
- **Anmeldung, Moduswechsel (#189):** `Federation\AuthMode` führt den Anmeldemodus `local`, `federated` oder `mixed`
  (KONZEPT-ANMELDUNG §2) in der Hilfstabelle `auth_mode_changes` (ohne Konto-ID). Umschalten auf den Anbieter nur mit
  Probeanmeldung desselben Admin-Kontos, frischem zweitem Faktor und bereitem Notfallkonto; lokale Sitzungen normaler
  Konten enden sofort. Danach melden sich lokal nur Notfallkonten an (in `mixed` auch Externe ohne Verwaltungsrecht),
  mit gleicher Antwort und Antwortzeit wie bei falschem Passwort. Zurück auf `local` mit zweitem Faktor oder im Notfall
  per Befehl. Übergangsfrist nach AN5 mit Erinnerung 7 Tage vor Ende; Deaktivierung nicht verknüpfter Konten von Hand
  (`eduksx:anmeldemodus --deaktivieren --bestaetigt`). Neue Schnittstelle `Federation\ModeAccounts`, Ereignisse unter
  `Federation\Events`, Einträge `auth.mode_changed`, `auth.mode_refused`, `breakglass.login`, `auth.grace_ended`,
  `account.deactivated` im Sicherheitsprotokoll.
- **Rollenmodell, Etappe 5, Zugang ohne Konto (#149):** `Access\GuestAccess` stellt befristete Zugänge per Link und
  Einmalcode aus (R13, E38, E44): Funktionsrolle, Geltungsbereiche und Grundlage wie bei einer Zuweisung, höchstens
  90 Tage, Link und Code nur als Hash und nur über verschiedene Kanäle, Code einmal verwendbar und atomar verbraucht,
  über denselben Kanal nur auf Anforderung in der laufenden Anmeldung und für höchstens 10 Minuten (`requestCode()`,
  E70), dazu der mehrfach verwendbare Zugangscode per Brief oder persönlich (`accessCode()`, E71),
  Sperre nach Fehlversuchen, Sitzung mit Leerlauf und Höchstdauer (`Access\GuestSession`); Sperre, Widerruf und Ablauf
  beenden laufende Sitzungen; mit Widerruf und Ablauf fallen Geltungsbereiche und Grundlage weg, `forget()` löscht
  sofort. Der Baustein verschickt nichts und kennt keine Adresse; er braucht das Sicherheitsprotokoll. Zusatzbereich, aus bis
  `eduksx.guest_access.enabled`; Tabellen `guest_accesses`, `guest_access_codes`, `guest_access_sessions`
  (`vendor:publish --tag=eduksx-guest-access-migrations`). Der Claim eines Gastes im lokalen Betrieb folgt mit
  Etappe 2b; für Module ändert sich nichts.
- **Datenklassen aus dem Glossary (#187):** `DataClasses::FRAMEWORK` (Tabellen des Frameworks, auch von den
  Konformitätstests genutzt) und `Data\Purposes` (Zwecke festlegen, `of()`, `problems()`, `highestClass()`), beide
  `@experimental`. `PersonalData` und `Anonymizer` bleiben vorerst im Glossary (Frage an Markus offen).
- **Modulliste für die Kopfzeile (#185, S7 Stufe 1):** Konfiguration `eduksx.modules` und `Platform\ModuleList`
  (`build()`, `forSwitcher()`, `problems()`); Schema `me-modules` in `Schemas::NAMES`. Stufe 2 (Ident) folgt mit #162.
- **Anmeldung über OIDC, Etappe 1 (#216):** Gerüst des Bausteins `Federation` (`@experimental`): Anbieter als
  Wertobjekt `Federation\Provider` (Arten `entra` und `generic`, bei Entra feste Mandanten-ID, Scopes nur `openid`,
  `profile`, `email`, Geheimnis nur verschlüsselt in den Einstellungen), Konfiguration `eduksx.federation` (Vorgabe aus)
  und Tabelle `identity_links` mit abschliessender Feldliste (`vendor:publish --tag=eduksx-federation-migrations`).
  Für Module ändert sich nichts.
- **Excel und CSV (#96):** Neuer Bereich `Spreadsheet`, aus dem Glossary übernommen und ohne Zusatzpaket:
  `SpreadsheetReader` (erstes Blatt einer `.xlsx` oder CSV, nur verlangte Spalten, Grenzen für Zeilen, Grösse und
  ZIP-Inhalt), `SpreadsheetWriter` (CSV für Excel Schweiz mit Schutz gegen Formeln, `.xlsx` nur mit Texten),
  `Download` (Anhang mit `private, no-store`, bereinigter Dateiname) und das Ereignis `TableExported` zum
  Protokollieren im Modul. Für Excel braucht PHP die Erweiterung `zip` (in `composer.json` unter `suggest`).
- **Rollenmodell, Datenschutz-Folgenabschätzung (#176):** `docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md` beurteilt das
  Rollen- und Berechtigungsmodell (Daten des Modells, Verhältnismässigkeit, 23 Risiken mit Massnahmen, Merkmale für
  die Vorabkontrolle, offene Punkte für die Fachperson). Entwurf: Prüfung, Entscheid über die Vorabkontrolle und
  Einreichung liegen beim öffentlichen Organ. Nur Doku.
- **Anmeldung über OIDC, Etappe 5 (#220):** Abmelden (`POST {präfix}/abmelden`): Die Sitzung im Modul endet zuerst,
  danach folgt die Abmeldung beim Anbieter; antwortet er nicht, bleibt die Sitzung trotzdem beendet. Sicherheitsprotokoll
  mit fester Feldliste (`login.succeeded`, `login.failed`, `identity.linked`, `identity.unlinked`,
  `identity.link_refused`; Anbieter, interne Konto-ID, Fehlercode), nie Subjekt, E-Mail-Adresse oder Token. Befehl
  `eduksx:anmeldung-pruefen {anbieter}` für die Probeanmeldung. Das lokale Login bleibt unverändert.
- **Anmeldung über OIDC, Etappe 4 (#219):** Verknüpfung der Identität mit dem Konto des Moduls. Das Modul setzt
  `Federation\AccountResolver` um und bindet es mit `Federation::accountsUsing()` ein. Verknüpft wird nach Aussteller
  und Subjekt (bei Entra mit `tid`/`oid`), nie über die E-Mail-Adresse: Bestehende Konten bestätigen einmalig mit dem
  lokalen Passwort, Konten mit Verwaltungsrechten zusätzlich mit dem zweiten Faktor (Seite `{präfix}/verknuepfen`, 5
  Versuche in 5 Minuten, gleiche Antwort für jede Ablehnung). Gesperrte Konten melden sich nicht an. Beim Löschen eines
  Kontos ruft das Modul `IdentityLinks::forgetAccount()` auf.
- **Anmeldung über OIDC, Etappe 3 (#218):** Ablauf im Browser mit PKCE (S256), `state` und `nonce` nur in der Sitzung
  und einmalig, Code-Tausch als vertraulicher Client (Geheimnis verschlüsselt in den Einstellungen,
  `federation.{anbieter}.client_secret` bzw. `EDUKSX_FEDERATION_{ANBIETER}_SECRET`), Prüfung von Rücksprungadresse und
  `iss`, neue Sitzungs-ID nach der Anmeldung. Routen `eduksx.federation.redirect` und `.callback` unter
  `eduksx.federation.prefix`; was nach der Anmeldung geschieht, legt das Modul mit `Federation::completeUsing()` fest.
  Access- und Refresh-Token werden verworfen, nichts vom Token bleibt in Sitzung, Datenbank oder Protokoll. `Http\Middleware\SecurityHeaders`
  lässt eine strengere `Referrer-Policy` einer Route stehen (hier `no-referrer`).
- **Spam-Schutz (#97):** Neuer Bereich `Spam` mit `SpamGuard` für öffentliche Formulare. Vorgabe ist ein Honeypot mit
  Zeitprüfung ohne externen Dienst; Cloudflare Turnstile (aus dem Glossary) gilt nur mit beiden Schlüsseln, nur nach Freigabe je Instanz, und der Server sendet
  keine IP-Adresse mit. Einstellungen unter `eduksx.spam`, Text `eduksx::spam.failed` in vier Sprachen; die
  Sicherheitskopfzeilen erlauben das Turnstile-Widget von selbst, wenn es aktiv ist.
- **Anmeldung über OIDC, Etappe 2 (#217):** `Federation\Discovery`, `Federation\Jwks` und `Federation\IdTokenVerifier`
  prüfen das ID-Token: nur RS256 und ES256 (`none` und HS* abgewiesen), Schlüssel nur aus der Schlüsselmenge des
  Anbieters (Neuabruf bei Schlüsselwechsel mit Sperrfrist), Aussteller, Audience, `azp`, Zeit mit höchstens 60 Sekunden
  Toleranz, `nonce`, bei Entra der Mandant. Übrig bleibt nur `Federation\Identity`. Neue Abhängigkeit
  `firebase/php-jwt` (BSD-3-Clause, Entscheid A).
- **Systemseite (#93):** Neuer Bereich `System` mit den Daten für die Seite «System» der Administration, aus dem
  Glossary übernommen: `SystemChecks` (Prüfungen der Konfiguration samt `/health`, eigene Prüfungen des Moduls),
  `EnvironmentOverview` (Werte der Umgebung, Geheimnisse nur «gesetzt»), `UpdateCheck` (neuere Version auf GitHub,
  Opt-in je Instanz mit `EDUKSX_UPDATE_CHECK=true` und `EDUKSX_UPDATE_REPO`) und `SystemOverview::toArray()` für alles zusammen. Einstellungen unter
  `eduksx.system`.
- **Rollenmodell, Etappe 2a, erster Teil (#148):** Katalog der Funktionsrollen (`Access\RoleCatalog`, 101 Einträge,
  Schlüsselprüfung S1–S10, auch als `resources/access/function-roles.json`), Typen der Geltungsbereiche
  (`Access\ScopeTypes`) und Prüfung des Berechtigungsmanifests nach Schema 2 (`Access\AccessManifest`). Schema 2 wird
  geprüft, aber noch nicht durchgesetzt: Ohne `eduksx.access.schema` gilt das bisherige Modell unverändert (E32); mit
  `schema` registriert Core keine Gates und verweigert. README «Neues Rollenmodell». Für Module ändert sich nichts.
- **Rollenmodell, Etappe 2a, Claim (#148, #159):** `Access\RoleClaim` liest den Claim `eduksx_roles` nach Schema 2
  und weist im Zweifel ab (`InvalidRoleClaim`): Form, Empfänger, Zeit, Laufzeit bis 5 Minuten, Zielorganisation, nur
  das eigene Modul, `pupil` und `relation` nie im Token, gültige Quellrolle. Je Zuweisung ein `Access\ClaimEntry` mit
  Herkunft. Noch nicht an die Zugriffsprüfung angeschlossen; für Module ändert sich nichts.
- **Rollenmodell, Etappe 2a, Sperrstand (#148, #159):** `Access\AccessState` hält den Sperr- und
  Sicherheitsversionsstand lokal (R38, E52): Meldungen `ident.access.changed` und Antworten des Abgleichs werden
  übernommen, Sperren wirken sofort, der Stand geht nie zurück und gilt nach 2 Minuten ohne Abgleich oder bei einer
  Lücke als veraltet. Zusatzbereich, aus bis `eduksx.access_state.enabled`; Tabellen `access_states` und
  `access_state_entries` (`vendor:publish --tag=eduksx-access-state-migrations`). Der Abruf bei Ident folgt.
- **Rollenmodell, Etappe 2a, Abruf bei Ident (#159):** `Access\IdentAccessClient` holt mit dem Dienst-Token des
  Moduls den Sperrstand (`GET /api/v1/access/state`, E52) und die Herkunft einer Zuweisung
  (`GET /api/v1/access/assignments/{id}`, E53). `AccessState::sync()` gleicht ab, der Befehl `eduksx:zugriffsstand`
  läuft jede Minute, sobald `EDUKSX_IDENT_URL` (https) und `EDUKSX_IDENT_TOKEN` gesetzt sind; bei einer Lücke in den
  Meldungen sofort. Misslingt der Abruf, wird nichts freigegeben. Die Gegenstelle in Ident gibt es noch nicht.
- **Rollenmodell, Etappe 2a, Auflagen der Datenschutzprüfung (#148, #159):** Ein vollständiger Stand hebt keine
  neuere, schon gemeldete Sperre mehr auf; `AccessState::record()` gilt nur im lokalen Betrieb, und «lokal» nur ohne
  Adresse von Ident; alte oder vordatierte Antworten zählen nicht als Abgleich; der Empfang prüft
  `ident.access.changed` gegen `spec/v2`; Meldungen von `InvalidRoleClaim` und Protokolleinträge des Abgleichs
  nennen keine IDs mehr (`IdentAccessFailed`); `eduksx:zugriffsstand` endet mit Fehler, wenn Adresse oder Token fehlt.
- **Rollenkonzept Version 1.9 (#148, #159):** Entscheide E56–E58 aus der Datenschutzprüfung. Umgesetzt:
  `AccessState::allowed()` gibt nichts frei, wenn die Gastsitzung (`sid`) gesperrt ist oder die Version im Claim
  nicht der bekannten Konfigurationsversion entspricht (`versionMatches()`); aufgehobene Sperren und abgelöste
  Versionen werden gelöscht, Einträge gelöschter Konten und Organisationen nach 6 Minuten
  (`forgetAccount()`, `forgetOrganization()`, `purge()`); `eduksx:zugriffsstand --voll` holt täglich den vollständigen
  Stand. `RoleClaim` führt neu `sessionId`.
- **Rollenmodell, Etappe 2a, Zugriffsprüfung (#148):** `Access\AccessCheck` entscheidet aus Claim, Sperrstand und
  Manifest (Schema 2), ob ein vollständiger Weg zulässig ist: `decide()` für das einzelne Objekt, `scopes()` für die
  Einschränkung von Abfragen, beide deckungsgleich. Das Modul nennt mit `Access\AccessRequest` die Geltungsbereiche
  des Objekts («Quelle der Geltungsbereiche»); `Access\AccessDecision` erklärt den Entscheid mit Herkunft je Weg und
  Grund je verworfenem Weg (R27). Die reine Auswertung liegt in `Access\AccessResolver`. Im Zweifel wird verweigert.
  Noch nicht an die Gates und die Anmeldung angeschlossen; für Module ändert sich nichts.
- **Rollenmodell, Etappe 2a, Auflagen der zweiten Datenschutzprüfung (#148):** Step-up liest `AccessCheck` aus dem
  Token (`RoleClaim::hasFreshSecondFactor()`, zweiter Faktor höchstens 15 Minuten alt) statt aus einer Angabe des
  Moduls; `scopes()` verlangt die Typen, die das Modul in die Abfrage übersetzt; `AccessDecision` gibt als JSON nur
  den Entscheid aus und hat `forLog()` für das Protokoll; eigener Grund `state_disabled`.
- **Rollenkonzept Version 1.10 (#148):** Lokaler Betrieb ohne Ident gilt in Produktion nur mit eigener Bestätigung
  (`EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION`, E59); sonst verweigert `AccessCheck` alles (`local_not_confirmed`) und
  `eduksx:zugriffsstand` endet mit Fehler.
- **Rollenmodell, Etappe 2a, Akteur aus dem Token (#148, E60):** `RoleClaim` liest die Art des Akteurs (`actor`:
  `person`, `guest`, `service`) aus dem Claim; ein Gast ohne `sid` wird abgewiesen. `AccessRequest` hat kein Feld
  `actor` mehr, `AccessCheck` nimmt die Art aus dem Token. Schema `spec/v2/oidc-claims` aus EduKSX-Architektur
  übernommen (Pflichtfeld `eduksx_roles.actor`).
- **Rollenmodell, Etappe 2a, Gates (#148, F8):** `Access\AccessGates::register()` legt je Recht des Manifests nach
  Schema 2 ein Gate von Laravel an, das über `AccessCheck` entscheidet. Das Objekt nennt seine Geltungsbereiche über
  `Access\AccessScoped` oder als Liste; ohne Claim, ohne verständliches Objekt oder ohne gültiges Manifest wird
  verweigert. Kein Super-Admin an der Prüfung vorbei. Das bisherige Modell (`Abilities::registerGates()`) bleibt.
- **Rollenmodell, Nachweis je Regel (#148, R35):** `tests/regeln-rollen.php` ordnet jede Regel des Rollenkonzepts
  einer Etappe zu; `RegelnachweisTest` weist in der CI nach, dass jede Regel zugeordnet ist und jede Regel einer
  umgesetzten Etappe (heute 2a) mindestens einen Test hat, der sie nennt.
- **Rollenkonzept Version 1.11 (#148):** Plattformkontext festgelegt: Plattformrollen in einem eigenen Claim
  `eduksx_platform` (E61), eigener Sperrstand der Plattform je Modul (E62). Nur Konzept; die Umsetzung folgt.
- **Rollenmodell, Etappe 2a, Plattformkontext (#148, #159; R45, E61, E62):** `Access\PlatformClaim` liest den Claim
  `eduksx_platform`; `AccessCheck::decidePlatform()` prüft Rechte der Plattform nur gegen ihn, Rechte einer
  Organisation nur gegen `eduksx_roles` (Gründe `platform_context`, `organization_context`). `AccessState` führt den
  Sperrstand der Plattform je Modul unter `AccessState::PLATFORM` (Meldung und Abgleich mit `context: platform`,
  `IdentAccessClient::platformState()`); veraltet verweigert er alle Plattformrechte. `eduksx:zugriffsstand` gleicht
  ihn ab, sobald das Manifest Rechte der Plattform kennt; `AccessGates::register()` nimmt dafür einen zweiten Abruf
  des Claims. Schemas `spec/v2` aus EduKSX-Architektur übernommen (#218 dort). Festlegung F9 im Konzept.
- **Rollenmodell, Auflagen zum Plattformkontext (#148; Konzept 1.12, F9, F10, E63):** Die Null-UUID gilt nie als
  Organisation (Claim, `track()`); ein Modul ohne Rechte der Plattform führt deren Sperrstand nicht und löscht einen
  alten; ein Token nennt in beiden Claims dieselbe Art des Akteurs; Plattformrollen gelten höchstens 12 Monate ab
  jetzt (E41). Die Meldung von `InvalidRoleClaim` lautet neu «Claim abgewiesen.». Entscheid E63 (Token nur mit
  Plattformrollen) im Konzept; das Schema folgt über EduKSX-Architektur.
- **Rollenmodell, Plattformkontext geschärft (#148; Konzept 1.13, E64, E65):** Ein Recht der Plattform ist im Manifest
  nur gültig, wenn es mindestens `privileged` ist und `step_up` verlangt; Gäste sind damit nie Akteur, und
  `PlatformClaim` weist die Art `guest` ab. Personen brauchen den frischen zweiten Faktor, Servicekonten sind im
  Plattformkontext vom Step-up ausgenommen. **Übernahme nötig** für Module mit Plattformrechten im Manifest.
- **Token nur mit Plattformrollen (#148, E63):** Schema `spec/v2/oidc-claims` aus EduKSX-Architektur übernommen
  (`eduksx_roles` oder `eduksx_platform`; dazu `spec/v1/me-modules` und das Feld `icon` im Steckbrief). `PlatformClaim`
  liest ein Token ohne Organisation; `RoleClaim` weist ein Token ohne `eduksx_roles` ab.
- **Rollenmodell, Etappe 2a, Herkunft (#148, #159; E53):** `Access\AccessOrigin` holt die vollständige Herkunft einer
  Zuweisung aus dem Claim bei Ident und hält sie höchstens bis zum Ablauf des Tokens vor, getrennt nach Organisation,
  Konto und Zuweisung. Eine Sperre aus dem Sperrstand geht vor; ohne passende Antwort wird nichts freigegeben.
- **Rollenmodell, Protokollpflicht (#148; Konzept 1.15, E67, E68):** `Access\AccessAudit` kennzeichnet
  protokollpflichtige Entscheide (`AccessDecision->audit`, E33) und gibt sie an das mit `AccessAudit::using()`
  angeschlossene Protokoll. Ohne angeschlossenes Protokoll verweigert `AccessCheck` solche Zugriffe (Grund
  `audit_unavailable`). Die Freigabe (`approval`) wird nur bei der Zuweisung geprüft. Das Protokoll selbst folgt mit
  Etappe 2c (#157).
- **Rollenmodell, Etappe 2b, erster Teil (#156):** `Access\Assignment` (lokale Zuweisung als Wertobjekt) und
  `Access\AssignmentRules` (Regeln der Vergabe als reine Prüfung: zuweisbare Rolle, Geltungsbereiche, Enddatum
  Pflicht nach R9, Grundlage nach E49, Funktionstrennung nach E47, zweite Person nach E36 und R32). Festlegungen
  F11–F13 im Konzept. Noch ohne Speicherung; für Module ändert sich nichts.
- **Rollenmodell, Etappe 2b, zweiter Teil (#156):** `Access\Assignments` speichert lokale Zuweisungen für Module ohne
  Ident (Tabelle `access_assignments`, Tag `eduksx-access-assignment-migrations`): erfassen, genehmigen, ablehnen,
  sperren, entsperren, entziehen. Zuweisungen an die eigene Person, sensible Zuweisungen und Zuweisungen an
  Servicekonten werden erst mit einer unabhängigen zweiten Person wirksam; Funktionstrennung gegen den Bestand; der
  letzte wirksame Organisations-Admin lässt sich nicht entziehen; Sperre und Entzug stehen sofort im Sperrstand.
  Auch der letzte Organisations-Admin lässt sich sofort sperren; das löst `Access\LastOrgAdminSuspended` aus (E69,
  Konzept 1.16). Festlegungen F14–F17 im Konzept. Ob die handelnde Person den Schritt darf (R26), prüft vorerst der Aufrufer.
- **Rollenmodell, Etappe 2b, dritter Teil (#156):** Vergabebefugnis (R26). `Access\AccessAdministration` führt die
  Rechte der Rechteverwaltung und ihre Vorlage je Funktionsrolle (E27), `Access\GrantAuthority` prüft Recht und
  Befugnis für Organisation und Geltungsbereich. `Access\Assignments` verlangt sie neu bei jedem Schritt; den ersten
  Organisations-Admin setzt `php artisan eduksx:erster-admin` (E25, E54). Servicekonten erfasst nur die
  Systemadministration und gibt nur die ADV frei (E36). Sind alle Organisations-Admins gesperrt, entsperrt das
  Schulpräsidium, sonst der Betrieb mit `php artisan eduksx:admin-entsperren <zuweisung> --auftrag=<referenz>` (E72).
  Festlegungen F18–F22 im Konzept.
- **Rollenmodell, Etappe 2b, vierter Teil (#156):** `Access\LocalClaim` stellt im lokalen Betrieb aus den wirksamen
  Zuweisungen denselben Claim aus, den sonst Ident liefert (`forAccount()`, für Gastsitzungen `forGuest()`); die
  Zugriffsprüfung und die Gates arbeiten damit unverändert. Festlegungen F23 und F24 im Konzept.
- **Rollenmodell, Etappe 2c, dritter Teil (#157):** Lebenszyklus des Moduls im lokalen Betrieb (R28, R29, E39,
  E46): `Access\ManifestRelease` und `Access\ManifestReleases` halten je Organisation den freigegebenen Stand des
  Manifests fest (Tabelle `access_manifest_releases`). Mit `EDUKSX_ACCESS_MAPPINGS=true` gibt die Zugriffsprüfung
  nur freigegebene Rechte; neue oder geänderte Rechte eines Updates warten auf die Freigabe, entfernte sind sofort
  weg. Neuer Befehl `eduksx:manifest-freigeben`, Ereignis `ManifestRightsReleased`. Festlegungen F45–F47.
  **Beim Einschalten zu beachten:** Bestehende Organisationen brauchen einmal `eduksx:manifest-freigeben`, sonst
  gibt keine Modulrolle ein Recht.
- **Rollenmodell, Etappe 2c, zweiter Teil (#157):** `Access\RoleMappings` speichert die Anpassung der Zuordnung je
  Organisation als Versionen (Tabelle `access_mappings`, Tag `eduksx-access-assignment-migrations`) und
  veröffentlicht sie nach Wirkungsanalyse und, wo nötig, Freigabe durch eine zweite Person (R15, R31, R39, R40).
  Die veröffentlichte Anpassung wirkt im lokalen Claim; einschalten mit `EDUKSX_ACCESS_MAPPINGS=true`.
  Festlegungen F42–F44.
- **Rollenmodell, Etappe 2c, erster Teil (#157):** `Access\RoleMapping` – anpassbare Zuordnung Funktionsrolle →
  Modulrollen als reine Regeln: drei Zustände (Standard, Individuell, Keine Zuordnung), geltende Zuordnung,
  Rechte einer Rolle samt geerbten (R2), Wirkungsanalyse (R31) mit Kennzeichen für die zweite Person (R15) und
  Fingerabdruck für die Freigabe (R40). Noch ohne Wirkung auf die Prüfung; Speichern und Veröffentlichen folgen.
  Festlegungen F40 und F41.
- **Rollenmodell, Etappe 2b, achter Teil (#156):** Abschluss nach der Datenschutzprüfung. Ohne eingerichtetes
  Sicherheitsprotokoll ändert die lokale Rechteverwaltung nichts (E33). `eduksx:erster-admin` verlangt neu
  `--auftrag=<referenz>`. Rechte der Rechteverwaltung gelten nie aus einer Delegation; als letzter
  Organisations-Admin zählt nur eine Zuweisung für die ganze Organisation. Eine gesperrte Rolle nimmt keine neuen
  Zuweisungen an. `Assignments::prune()` löscht beendete Zuweisungen nach der Aufbewahrungsfrist
  (`eduksx.access_assignments.retention_years`, ab Werk 5 Jahre, E40), täglich mit `eduksx:zuweisungen-pruefen`.
  Etappe 2b steht im Regelnachweis als umgesetzt (R35). Festlegungen F34–F39.
- **Rollenmodell, Etappe 2b, siebter Teil (#156):** Lokale Herkunft: `Access\AccessOrigin` liefert im lokalen
  Betrieb die Herkunft einer Zuweisung aus dem eigenen Bestand (`LocalClaim::origin()`, Struktur wie bei Ident; E53,
  R27, R44). Festlegung F33.
- **Rollenmodell, Etappe 2b, sechster Teil (#156):** Sensible Zuweisungen erkennt der Core lokal aus dem Manifest
  (`AssignmentRules::sensitive()`, E43): `Assignments::request()` speichert sie von selbst als Vier-Augen-Antrag.
  Delegation durch die Inhaberin bzw. den Inhaber (`Assignments::delegate()`; E30, R7, R36): immer ein Antrag,
  wirksam nach Bestätigung durch eine zweite Person mit `access.delegations.manage` (E73, Konzept 1.18), nur
  delegierbare Rechte, endet mit der Quellzuweisung. Festlegungen F30–F32.
- **Rollenmodell, Etappe 2b, fünfter Teil (#156):** `Access\AccessLocks` sperrt im lokalen Betrieb Rollen und Konten
  sofort und entsperrt sie kontrolliert (R37); die Sperre einer Rolle gilt auch für die Rollen darunter, auch gegen
  einen schon ausgestellten Claim. Überprüfung zum Schuljahreswechsel (R9, E28, E48): `Assignments::review()`,
  `Access\AssignmentReview`, Fristen in `Access\ReviewCycle`, täglicher Lauf `eduksx:zuweisungen-pruefen` mit den
  Ereignissen `AssignmentReviewsDue` und `AssignmentReviewOverdue`. `eduksx:admin-entsperren` hebt auch die
  Kontosperre des letzten Organisations-Admins auf. Neue Spalte `access_assignments.review_reported_at` (die Tabelle
  ist noch in keiner Version erschienen). Festlegungen F25–F29 im Konzept.
- **Protokollpflicht, Auflagen der Abschlussprüfung 2a (#148; E33, E68):** Der Eintrag ans Protokoll nennt neu
  Referenz des Akteurs, Organisation und Konfigurationsversion (`AccessAudit::record()`); auch frühe Ablehnungen
  (Sperrstand aus, fremde Organisation, leere Abfrage, Gate ohne Claim) werden gekennzeichnet und vermerkt; der
  Eintrag einer Abfrage nennt die Zuweisungen (`AccessResolver::scopePaths()`).
- **Herkunft, Auflagen der Datenschutzprüfung (#148, #159; E53):** `AccessOrigin` hält nur noch die Geltungsbereiche
  vor (`scopes()`), nie die ganze Antwort; `of()` fragt immer bei Ident. Jeder Treffer wird erneut gegen den Claim
  geprüft; getrennt auch nach Modul und Konfigurationsversion; bei Gästen zählt die Gastsitzung; Gültigkeit der
  Zuweisung wird beachtet; bei veraltetem Sperrstand gibt es keine Herkunft (E66, Konzept 1.14). Neuer Schalter
  `EDUKSX_ACCESS_ORIGIN_STORE` (`eduksx.access_state.origin_store`) für einen eigenen Cache-Store.
- **Schemas `spec/v2` (#159):** Core liefert neu auch die Schemas der Version 2 aus (`oidc-claims`, `event` mit
  `ident.access.changed`, `access-state`, `access-assignment`; Entscheide E52, E53). Aufruf mit Version:
  `Schemas::errors('oidc-claims', $claims, 'v2')`; `Schemas::VERSIONS` nennt die Schemas je Version. `v1` bleibt
  unverändert der Standard.
- **Paket auf Packagist (#166):** `eduksx/core` ist unter <https://packagist.org/packages/eduksx/core> veröffentlicht
  und wird bei jedem Release von selbst aktualisiert. Module brauchen keinen Eintrag `repositories` mehr; die
  Kurzanleitung ist nachgeführt.
- **Plan zum OIDC-Client (#162):** [docs/PLAN-OIDC-CLIENT-2026-12.md](docs/PLAN-OIDC-CLIENT-2026-12.md) beschreibt den
  Baustein `Federation`, Sicherheitsregeln, Etappen und die Auflagen der Datenschutzsichtung. Entscheide A bis E sind gefallen (§5). Noch kein Code.
- **Öffentliche Schnittstelle gekennzeichnet und geprüft (#164):** Jede Klasse trägt eine Stufe: `@api` (stabil, 54
  Klassen), `@experimental` (37) oder `@internal` (15). `composer schnittstelle:check` läuft in `ci:check` und scheitert,
  wenn eine stabile Klasse gegenüber dem letzten Release bricht; Veraltetes bleibt ein Release lang mit `@deprecated`.
  Der Nachtlauf testet zusätzlich mit den niedrigsten erlaubten Abhängigkeiten. README «Öffentliche Schnittstelle».
  **Für Module:** Interne Klassen (Befehle, Mail-Transporte für Graph und Gmail, Hilfsklassen der Protokollierung)
  nicht direkt verwenden. `Access\*`, `Service\*`, `Archive\*` und `Platform\Metrics` gelten als experimentell.
- **Dienst-Tokens wechseln ohne Unterbruch (#163, Plattform S2):** `ServiceAccounts::rotateToken()` stellt ein
  Nachfolge-Token aus und lässt das alte nur noch für die Übergangszeit gelten (Vorgabe 24 Stunden, höchstens 7 Tage);
  `expiringTokens()` nennt Tokens, die bald ablaufen. Ablauf (höchstens 365 Tage), Widerruf, Präfix `<modul>_sa_` und
  «zuletzt verwendet» gab es bereits. JWT über JWKS folgt mit Ident.
- **`GET /metrics` für alle Module (#161, Plattform S5):** Mit `EDUKSX_METRICS_TOKEN` liefert Core Messwerte im
  Textformat von Prometheus, mit festen Namen (`eduksx_build_info`, `eduksx_http_requests_total`,
  `eduksx_http_request_duration_seconds`, `eduksx_logins_total`, `eduksx_queue_jobs`) und dem Modul im Label `module`.
  Ohne Token gibt es den Pfad nicht und es wird nichts gezählt. Eigene Bestandszahlen: `Metrics::gauge()`. Keine
  Personendaten in Namen, Labels oder Werten. **Übernahme:** Module mit eigener Route `/metrics` (Glossary) stellen auf
  Core um oder schalten `eduksx.routes.metrics` aus; README «/metrics (S5)». Module, die ihre Routen auf
  Vollständigkeit prüfen (Registry: `SitemapTest`), nehmen `/metrics` in die Ausnahmen auf; der Nachtlauf mit Core aus
  main meldet das bis dahin.

### Veraltet
- `Access\EmergencyAccess` (Notfallzugriff des Super-Admins im alten Modell) gilt nur noch bis zum Umstieg des Moduls
  auf das Rollenmodell; danach `Access\EmergencyGrants` (#316, Entscheid 18.12.2026).

### Geändert
- **Eingeschränkte Bearbeitung, Schulpräsidium (#330 a/b, F87):** `confirmLiftAsApprovingAuthority()` nimmt statt
  einer Unix-Zeit auch die Anfrage und liest den zweiten Faktor dann aus der Sitzung (`StepUp::isFresh()`); eine
  Unix-Zeit in der Zukunft gilt nicht mehr. Die Sperre von 30 Tagen greift auch, wenn das Recht über eine neue
  Zuordnung entzogen wurde (`RoleMappings::formerManifests()`: seither abgelöste Versionen, bei der ersten Version die
  Vorlage), solange jemand die betroffene Funktionsrolle hat oder in der Frist hatte.
- **Plattform-Schemas aus EduKSX-Architektur @ 12400cc:** S4 `event` v1/v2 mit optionalem `subject` in
  `ident.membership.*` und `ident.role.changed` (Plan S3 K5, EduKSX-Ident #87; braucht Core #184 zum Zuordnen des
  Entzugs). Mitgekommen: Beschreibung S7 `me-modules` (#232) und in `oidc-claims` v2 stehen `pupil` und `relation`
  nicht mehr im Token (E45, E53).
- **Anmelde-Drosselung mit HMAC (#305, Glossary #699):** `Auth\LoginThrottle` bildet die Schlüssel im Cache als
  HMAC-SHA-256 mit dem App-Schlüssel statt als einfachen SHA-256-Hash; Konten und Adressen lassen sich aus dem Cache
  nicht mehr durchprobieren (§ 7 IDG). Laufende Sperren (höchstens 60 Sekunden) beginnen beim Update neu; ohne
  `APP_KEY` bricht die Prüfung ab.
- **Drosselung von API und Ereignissen ohne IP im Klartext (#309):** Die Limiter `api` und `eduksx-events` bilden den
  Schlüssel aus der IP-Adresse mit dem neuen `Security\PseudonymousKey` (HMAC-SHA-256, Teilschlüssel je Zweck aus
  `APP_KEY`); bisher stand die Adresse im Klartext im Schlüssel, im Cache nur als einfacher MD5-Hash.
  `Auth\LoginThrottle` nutzt denselben Baustein, ebenso neu die Anmeldung über Ident (benannte Limiter
  `eduksx-federation`, `eduksx-federation-link` statt `throttle:N,1`), `/metrics` (`eduksx-metrics`), die Zähler der
  Kontoverknüpfung (Sitzung und Adresse, Anmeldekennung, Identität) und des Step-up (Auflagen privacy-reviewer).
  **Ohne `APP_KEY` antworten gedrosselte Routen (API, Ereignisse, Anmeldung) mit 500**; die Systemprüfung `app_key`
  meldet den fehlenden Schlüssel.
- **`SecurityLog::prune()` löscht nicht mehr ganze Einträge** (#188): Mit der Migration `2026_12_18_000800` bleibt
  von einem abgelaufenen Eintrag die leere Hülle, und `verify()` liefert zusätzlich `erased`. Ohne die Migration
  bleibt es beim bisherigen Löschen nach der Grundfrist. Die Kopie eines Eintrags im Anwendungsprotokoll enthält aus
  den Angaben nur noch Zählwerte.
- **Rollenkonzept 1.8 – Abgrenzung Ident und Core:** Neuer Abschnitt mit den Verträgen zwischen Ident und Core
  (E52–E55): Meldung über S4 und Abgleich des Sperrstands, Leseschnittstelle für Herkunft und Verweise, Verfahren für
  den ersten Organisations-Admin, Oberfläche als ein gemeinsamer Baustein. Nur Doku.
- **Rollenkonzept 1.7 (#191):** Das Glossary steht als Etappe 6b im Umsetzungsplan, unabhängig von der Registry
  (E51); Modus `hybrid`. Nur Doku.
- **Schnellere Doku-PRs (#178):** `tests.yml` fragt in jedem Job `ci_plan.py nur-doku`. Ändert ein Push oder Pull
  Request nur Dokumentation (`*.md`, `docs/**`, `site/**`), überspringen die Jobs Dienste, PHP und Tests und bleiben
  grün; die Prüfung von Version und CHANGELOG läuft weiter. Kein `paths-ignore`.
- **Kern und Zusatz (#165):** README nennt je Zusatzbereich Schalter, Migrationen und was dann lädt, und was Core immer
  lädt; ein Test hält fest, dass ohne Schalter keine Routen und keine Zeitplan-Einträge der Zusätze entstehen. Kein
  geändertes Verhalten.
- **Übernahme nötig – Absender von Plattform-Ereignissen ausdrücklich nennen (#158):** `EDUKSX_EVENTS_SOURCES` ist neu
  Pflicht. Ohne Eintrag weist `POST /api/v1/platform-events` jedes Ereignis mit 403 ab (bisher: leer = alle); `*` lässt
  ausdrücklich jeden Absender zu. Module setzen in `.env` den Absender von Ident und in Tests
  `config(['eduksx.events.sources' => [self::PLATFORM_EVENT_SOURCE]])` (neue Konstante im Trait
  `Testing\SendsPlatformEvents`). Die Signatur wird wie bisher immer geprüft.
- **Mindestlänge des Signaturschlüssels auch beim Prüfen (#158):** `Signer::verify()` weist mit `weak_key` ab, sobald ein
  Schlüssel unter `Signer::MIN_KEY_LENGTH` (32 Zeichen) konfiguriert ist; im Protokoll steht der Grund unter
  `eduksx.events.signature_rejected`.

### Behoben
- **Beispiel `mit-berechtigungsmanifest.json` (Steckbrief mit `access`, #344):** `function_roles` nannte die Wurzel `person`,
  die `AccessManifest::problems` abweist (S2); jetzt `pedagogy.teacher`, mit Test gegen den Baustein (gefunden in Ident #36).
- **Mail-Protokoll ohne Fehlertext (#214):** Gespeichert und angezeigt wird bei Fehlern nur noch ein fester
  Fehlerschlüssel (Kurzname der Ausnahme, sonst «Fehler»; neu `MailLog::errorKind()`), nie Freitext. Die Übersicht
  bereinigt auch den Altbestand beim Lesen: Fehlertexte werden zu Schlüsseln, unmaskierte Adressen werden maskiert.
  Ausnahmen ohne Meldung zeigen keinen Pfad mehr. Alte Einträge laufen mit der Frist von 90 Tagen aus.
- **Nachtlauf, Mutationstests Servicekonten (#146):** Der Bereich Service lag mit 66,0 % unter der Grenze von 68 %.
  Neue Tests für Anlegen, Ausstellen, Widerruf, Scopes, «zuletzt genutzt», alte Präfixe, Protokoll der Nutzung,
  Sichtbarkeit und Grenzen beim Wechsel.
- **Test ES256 (#250):** Die Testhilfe füllt die EC-Koordinaten auf 32 Bytes auf (RFC 7518 §6.2.1.2); bisher schlug
  `IdTokenVerifierTest` in etwa 2 von 256 Läufen fehl. Neuer Test mit führender Null.
- **PHPStan 2.4:** überflüssiges `array_values()` in `ArchiveOffers::files()` entfernt (Meldung `arrayValues.list`).

### Doku

- **Sicherheitsprotokoll der Plattform (#333):** Rollenkonzept Version 1.33 mit E95: drei feste Rechte
  `access.platform_audit.*`, Plattformrolle «Informationssicherheit der Plattform», nie zusammen mit der Betriebsrolle
  (Karenz 12 Monate), ohne dritte Person nur Auskunft zu zweit, Merkmal `organization_invalid`, Auskunft zu
  Plattformrollen über die Zuweisungen (EduKSX-Architektur RO16). Folgenabschätzung ergänzt (Risiken 35 bis 40, O23 bis
  O25). Umsetzung in #343 (F96, Version 1.34).
- **Eingeschränkte Bearbeitung, offene Punkte F87 (#330):** Rollenkonzept Version 1.32 mit E93: Reihenfolge der Prüfung
  (Mandant und Leserecht vor `processing_restricted`), gestufte Fristen des Protokolls (5 Jahre bzw. 12 Monate), Weg über
  das Schulpräsidium im Betrieb mit Ident (EduKSX-Architektur DB-E30 und RO15). F87 a und b nachgeführt (PR 342).
  Folgenabschätzung um die eingeschränkte Bearbeitung ergänzt (Risiken 29 bis 34, O20 bis O22). Umsetzung von E93 in
  #338 und #339.
- **Rollenkonzept Version 1.24 (#195, #293, #303):** Schlussprüfung des ganzen Konzepts durch den `privacy-reviewer`
  («unbedenklich mit Auflagen») eingearbeitet: Notfallzugriff auch für Felder mit erhöhtem Schutz (E79), Lernende
  vorerst ohne Zugang ohne Konto (E80), Zugriffe mit `sensitive` 5 Jahre im Protokoll (E81), eigenes Recht für die eingeschränkte Bearbeitung (E84, #303); ältere Abschnitte an
  E65 bis E77 angeglichen, Statusspalte für E42–E50. E77 um die Festlegungen aus #282 und die Verweise auf den
  DB-Standard B2b ergänzt. Noch kein Code.
- **Rollenkonzept Version 1.22 (#211):** Feldgruppe für Felder mit «erhöhtem Schutz» (`*_protected`, Entscheid zu
  EduKSX-Architektur #129): eigene Eigenschaft `elevated` im Berechtigungsmanifest, privilegiert und
  protokollpflichtig, nie vererbbar, Delegation ab Werk aus, Zuweisung ohne Vier-Augen-Antrag (E77). Noch kein Code;
  die Umsetzung folgt mit #282.
- **Rollenkonzept Version 1.6 (#172):** Auflagen aus der Datenschutzprüfung zu Version 1.4 eingearbeitet (E42–E50):
  Kontrolle des Notfallzugriffs mit Frist, Pflichtkombinationen für besonders schützenswerte Rechte, Regeln für den
  Zugang ohne Konto, Geltungsbereiche einzelner Personen nicht im Token, Einschalten der automatischen Freigabe,
  Servicekonten und feste Trennung von Kontrolle und Verwaltung, Frist beim letzten Admin, Pflichtfeld Grundlage in
  weiteren Bereichen. Noch kein Code.
- `CLAUDE.md` mit Abschnitt «Arbeitsweise»: Grundsätze (Konzepte, Datenschutz, Bedienbarkeit, Geschwindigkeit,
  Wartbarkeit), Tokenkosten, Fragen und Entscheide als Kachel mit Empfehlung und «Eigener Text»
  (my-github-blueprint #176).
- **Rollenkonzept Version 1.5 (#171):** Vorgaben ab Werk für Aufbewahrung und Löschung je Protokollkategorie (E40),
  Regeln für Plattformrollen (E41), Stand des IDG ohne Paragrafennummern; Datenschutzprüfung zu Version 1.4
  «unbedenklich mit Auflagen» (#172).
- **Rollenkonzept Version 1.4 (#147):** Entscheide E31–E39 aus der Zweitmeinung (Markus, 17.12.2026). Drei Schlüssel
  heissen neu `pedagogy.school_conference_member`, `pupil.class_council_member` und `pupil.school_parliament_member`
  (E31); Manifest mit Schemaversion und Übergangsfrist für das bisherige Modell (E32); fester Protokollumfang (E33);
  Wertelisten und Geltungsbereiche mit Schlüssel und «enthält» (E34); Quelle der Geltungsbereiche und Schuljahr (E35);
  keine Selbstzuweisung, Servicekonten mit Fachrechten nur mit Freigabe der ADV (E36); sensible Zuweisung, Sammelanträge
  und letzter Admin (E37); `delegated` im Claim und Gastzugang über Funktionsrolle (E38); Freigabe von Updates (E39).
  Neu die Tabelle «Offen je Etappe». Noch kein Code.
- **Rollen- und Berechtigungskonzept (#147):** `docs/KONZEPT-ROLLEN.md` Version 1.2 mit Funktionsrollen (15 Bereiche,
  84 zuweisbare Grundrollen, Schlüssel `bereich.rolle` nach S1–S10), kombinierten Geltungsbereichen, anpassbarer
  Zuordnung Funktionsrolle → Modulrollen, Berechtigungsmanifest, Lebenszyklus von Rollen und Modulen,
  Funktionstrennung, Regeln R1–R45 und dem Umsetzungsplan in zehn Etappen (#148, #149, #152–#154, #156, #157, Ident #36–#38,
  Registry #322). Noch kein Code.
  Version 1.2 präzisiert Claim und Entzug (Sperrstand lokal per Meldung von Ident, Abgleich jede Minute, bei veraltetem
  Stand nur sensible Rechte gesperrt), Vergabe vs. Delegation, Zielmandant, Plattformrollen, Rollen-Sperrung,
  versionsgebundene Freigaben, Abfrage-Autorisierung, Audit-Schutz und verbindliche Sicherheitstests.
  Version 1.3 ergänzt die Entscheide E21–E30 aus dem Review: Standardrollen `reader`/`editor`/`admin` keine Pflicht
  mehr, Token je Modul und Organisation, Ident als Register der Rechte, erster Organisations-Admin, genehmigende
  Stelle, Vorlage der `access.*`-Rechte, versäumte Überprüfung, Edulog-Vorschläge ohne Geltungsbereich, Stellvertretung.

## [0.8.0] – 2026-12-10

### Neu
- **AHV-Nummer prüfen (#119):** `EduKSX\Core\Data\SocialSecurityNumber` (`normalize()`, `format()`, `checkDigit()`,
  `problem()`, `isValid()`) und die Regel `SocialSecurityNumberRule` mit getrennten Meldungen für Format und Prüfziffer
  in `lang/*/validation.php` (de, en, fr, it); die Meldungen nennen den Wert nie. `checkDigit: false` prüft nur das
  Format, z. B. für Importe, die eine falsche Prüfziffer als Hinweis behandeln. Ersetzt in Registry
  `App\Support\SocialSecurityNumber`.
- **Übersicht der Core-Versionen in den Modulen (#140):** `.github/module.json` listet die Module, die Core einbinden
  (einmal eintragen = registrieren). Der Workflow `module-versionen` (montags, bei jedem Release und von Hand) liest mit
  `php bin/module-versionen.php` composer.json und composer.lock jedes Moduls und zeigt Versionsangabe, gesperrte
  Version und Rückstand zur neuesten Core-Version. `ModullisteTest` hält Liste, Nachtlauf und `site/module.html`
  gleich. Der Steckbrief nennt neu `standards.core` (installierte Version von `eduksx/core`, `Module::coreVersion()`).
- **Versionshinweise kompakt und Module mit Core (#133):** Seiten `site/versionen.html` (das Wichtigste je Version,
  Brüche hervorgehoben) und `site/module.html` (Module, die Core nutzen, mit Core-Version und Anpassungs-Issue), beide
  von der Hauptseite verlinkt. `VersionenSeiteTest` scheitert, wenn eine Version aus dem CHANGELOG auf der Seite fehlt –
  beim Release also die kompakte Fassung ergänzen.
- **Schichten der Bereiche (#127):** `schicht` je Bereich in `tests/bausteine.php` (basis → dienste → fach → einstieg).
  `php bin/bereiche.php check` (`composer bereiche:check`, Teil von `ci:check`, Test `SchichtenTest`) meldet jeden
  Verweis auf eine höhere Schicht und jeden Kreis. Das Schichtenbild der Kurzanleitung zeichnet `site/bereiche.js` im
  Browser aus `site/bereiche.json` (`composer bereiche`); die CI scheitert, wenn die Datei nicht zum Code passt. Das
  gezeichnete PNG entfällt.

### Geändert (Bruch)
- **E-Mail-Versand gehärtet (#117, aus der Einbindung in Registry):**
  - Endpunkte: `eduksx.mail.middleware` hat keine Voreinstellung mehr (vorher `['web', 'auth']` ohne Rechteprüfung);
    mit `routes` = true bricht der Start ohne sie ab. Neu `middleware_write` für Anlegen, Ändern, Löschen, Standard,
    aktiv und Testmail (ohne Angabe wie `middleware`).
  - Die Standard-Verbindung wird erst nach erfolgreicher Testmail `mail.default` (`default_requires_test`, Vorgabe
    true); bis dahin, nach einer Änderung und nach dem Löschen gilt wieder der Mailer der Umgebung (vorher blieb
    `mail.default` auf `eduksx-<gelöscht>`). Jeder Mailer `eduksx-<id>` hat seinen eigenen Absender.
  - SMTP nur zu öffentlichen Adressen und Ports 25, 465, 587, 2525 (`smtp_private_hosts`, `smtp_ports`); Anbieter
    `log` nur in `local` und `testing`. Interne Mailserver: `EDUKSX_MAIL_SMTP_PRIVATE_HOSTS=true`.
  - Testmail bei gesperrter Administration (`EDUKSX_MAIL_ENVIRONMENT=true`) 409. Änderungen und Testmails im
    Sicherheitsprotokoll (`mail.connection_*`, ohne Adressen und Zugangsdaten); Registry kann die eigene Middleware
    dafür entfernen. Server-Log der fehlgeschlagenen Testmail ohne Rohmeldung. OAuth-Token verschlüsselt und beim
    Ändern und Löschen verworfen.
- **Eigener Bereich `Problem` (#124):** `ProblemException` heisst neu `EduKSX\Core\Problem\ProblemException` (vorher
  `EduKSX\Core\Http\ProblemException`, ohne Alias). Module ändern ihre `use`-Zeile; Verhalten und Fehlerantworten
  bleiben gleich. Der Empfänger der Plattform-Ereignisse liegt neu in `Http\Controllers\ReceivePlatformEvent` (vorher
  `Events\ReceivePlatformEvent`). Damit verwenden `Mail` und `Events` nichts mehr aus `Http`.
- **Organisation der Anfrage und Protokollpaket (#125):** Neu `EduKSX\Core\OrganizationContext::set($id)` statt
  `Context::add('organization_id', $id)` (Schlüssel bleibt gleich); `OrganizationDebug::CONTEXT_KEY` entfällt.
  `LogPackage` heisst neu `EduKSX\Core\Platform\LogPackage` (vorher `Logging\LogPackage`), Befehl
  `eduksx:protokollpaket` unverändert. Damit ist der Kreis Platform → Access → Logging → Platform aufgelöst.
- **Maskierung als Grundbaustein (#126):** Neu `EduKSX\Core\Data\Masking` (`text()`, `array()`, `fromConfig()`,
  `MASK`). `Logging\MaskPersonalData` ist nur noch der Monolog-Prozessor (`new MaskPersonalData($masking)`); die
  statische `maskText()` und `maskArray()` entfallen. Damit verwendet `Security` nichts mehr aus `Logging`.
- **request_id als Grundbaustein (#123):** Neu `EduKSX\Core\RequestId` mit `forRequest($request)` (liest bzw. legt die
  ID an), `current()` (nur bei HTTP-Anfragen) und `fromContext()` (auch in Aufträgen) sowie `HEADER` und `CONTEXT_KEY`.
  **Entscheid:** `forRequest()` bleibt erhalten, wandert aber von `Http\Middleware\AssignRequestId` nach `RequestId`;
  `AssignRequestId::forRequest()`, `::HEADER` und `::ATTRIBUTE` entfallen ohne Alias. Module, die die ID lesen (z. B.
  Glossary in `DataChanges` und der Fehlerseite), nutzen `RequestId::current()` bzw. `RequestId::forRequest(request())`.
  Damit verwendet `Data` nichts mehr aus `Http`; es gibt keine Rückbezüge zwischen den Bereichen mehr.

### Neu
- **Kurzanleitung für Module (#120):** Seite `site/anleitung.html` auf GitHub Pages: Einbinden in 4 Schritten,
  Arten von Bausteinen, Bereiche unter `src/`, Bausteine nach Bereich, Migrationen, Befehle und Umgebungsvariablen.
  Dazu ein Schichtenbild der Abhängigkeiten zwischen den Bereichen (`site/core-bereiche-abhaengigkeiten.png`).
  README: Versionsangabe `composer require eduksx/core:^0.7` statt `^0.2`.

### Behoben
- **Composer: Laravel nicht mehr installierbar (#138):** Zwei Packagist-Warnungen (`PKSA-4hy6-m98j-dz9f`,
  `PKSA-8qx3-n5y5-vvnd`) haben eine fehlerhafte Versionsangabe und sperrten jede Version von `laravel/framework`.
  Beide sind in `config.policy.advisories.ignore-id` ausgenommen; dafür verlangt Core jetzt `laravel/framework`
  **^13.46** (tatsächlich betroffen sind nur ältere Versionen). Module brauchen in ihrer eigenen `composer.json` dieselbe
  Ausnahme, solange Packagist die Angaben nicht korrigiert hat.

## [0.7.0] – 2026-12-08

### Neu
- **Testhost für die Test-UI (#108, `docs/TESTEN.md`):** `tests/dienste/testplattform.sh ui` (bzw. `.ps1 ui`) startet
  zusätzlich den Dienst `testhost` (Profil `ui`, nur `127.0.0.1:8000`): Core über Orchestra Testbench mit Testwerten,
  Endpunkte des E-Mail-Versands ohne Anmeldung, SMTP über Mailpit, Graph und Gmail über WireMock, drei
  Beispiel-Verbindungen. Gegenstück: Testseite «Core › E-Mail-Versand» in EduKSX-UI (#129).
- **E-Mail-Versand als gemeinsamer Baustein (#85):** `Mail\MailConnections` mit Tabelle `mail_connections`
  (`--tag=eduksx-mail-connection-migrations`, A3a-konform): mehrere Verbindungen, genau eine Standard, weitere aktiv
  oder inaktiv, Zugangsdaten verschlüsselt (#88); SMTP mit Verschlüsselung keine/STARTTLS/SSL-TLS, Anbieter-Vorlagen
  und Testmail je Verbindung mit «geprüft am», aus dem Glossary herausgelöst (#89); Signatur als Text oder bereinigtes
  HTML und Antwortadresse je Verbindung (#90); Microsoft 365 über Microsoft Graph mit OAuth (#91) und Google Workspace
  über die Gmail-API mit Dienstkonto (#92), beide ohne SMTP. Endpunkte (JSON) über `eduksx.mail.routes`; Umgebung hat
  Vorrang (`EDUKSX_MAIL_ENVIRONMENT`).
  **Hinweis:** Microsoft 365 und Google Workspace sind in dieser Version nur gegen nachgebildete Schnittstellen
  (WireMock) und im Beta-Test geprüft; ein Versand über echte Testkonten im Nachtlauf steht noch aus (#112).
- **Testsuite für alle Bausteine (#99, `docs/TESTEN.md`):** Suiten `unit`, `feature`, `vertrag`, `integration` und
  `extern` mit Ordnern je Bereich; Bausteinmatrix `tests/bausteine.php` mit Pflicht-Suiten und Grenzen je Bereich, die
  CI scheitert bei einem Baustein ohne Tests. `eduksx-coverage --bereiche=… --testsuite=…` prüft die Abdeckung je
  Bereich, neues Skript `eduksx-msi` den Anteil erkannter Mutationen. Testumgebung `compose.test.yaml` (PostgreSQL,
  Mailpit mit STARTTLS und SSL/TLS, WireMock) mit `composer dienste:start` und `composer test:alles`.
  Mail-Integrationstests: SMTP mit allen Verschlüsselungen, Anmeldefehler, fremdes Zertifikat, stummer Server;
  Graph und Gmail über echtes HTTP mit Token-Erneuerung und Ablehnungen; XSS-Liste für die HTML-Signatur.
  Architekturregeln mit phpat. CI: PostgreSQL 17 zusätzlich, Mutationstests im PR; Nachtlauf `tests-nacht` mit echten
  Anbietern (Umgebung `test-extern`), Infection und den Modulen Glossary, Ident und Registry gegen Core aus main.
- **Mail (#99):** `eduksx.mail.smtp_ca_file` (`EDUKSX_MAIL_SMTP_CA_FILE`) für SMTP-Server mit eigener
  Zertifizierungsstelle; Adressen von Microsoft und Google in `eduksx.mail.endpoints` (nur für Tests ändern).

### Behoben
- **Testmail über eine inaktive Verbindung (#109):** ging mit «Mailer not defined» schief; jetzt wird der Mailer
  nur für die Testmail angelegt, die Verbindung bleibt inaktiv (Entscheid Markus 07.12.2026).
- **E-Mail-Versand mit PostgreSQL (#99):** Ohne Tabelle `mail_connections` brach die erste Mail die laufende
  Transaktion ab (PostgreSQL); `MailConnections::apply()` prüft die Tabelle jetzt vorher.

### Geändert
- **Tests nach Bereichen (#99):** `tests/<Suite>/<Bereich>/` statt `tests/Unit` und `tests/Feature` ohne Unterordner;
  `composer test` führt `unit`, `feature` und `vertrag` aus. Release wartet zusätzlich auf `tests-nacht`.
  Testplattform mit einem Befehl für Mac (`tests/dienste/testplattform.sh`) und Windows (`testplattform.ps1`): holen,
  bauen, starten, testen, beenden; Zertifikate entstehen im Container (kein OpenSSL auf dem PC nötig); das PHP-Image enthält Python für `composer ci:check`.
  MSI-Grenzen je Bereich nach dem ersten Nachtlauf auf die gemessenen Werte gesetzt (Ziele aus #99 als Kommentar).
- **Mail-Protokoll (#89):** Spalte «Versandweg» nennt bei Verbindungen deren Bezeichnung statt `eduksx-<id>`.
- **Modul-Grundgerüst nach Probe in EduKSX-Ident (#63):** `eduksx:module-init` setzt die Pfade für `test:coverage` nach
  den Ordnern des Moduls (`app/Services`, `app/Policies`, ohne beide ganz `app/`) – sonst fand `eduksx-coverage` keine
  Zeilen und die CI scheiterte. Meldet, wenn ein bestehendes `ci:check` `analyse` oder `test:coverage` nicht aufruft.
  Titel im OpenAPI-Gerüst mit Grossbuchstaben («Ident-API»).

## [0.6.0] – 2026-12-06

### Neu
- **Notfallzugriff (#66, Entscheid 06.12.2026):** `Access\EmergencyAccess` gibt dem Super-Admin besonders schützenswerte
  Rechte befristet frei: nur mit frischem Step-up und Grund, je Organisation, höchstens 60 Minuten, endet von selbst
  (Zeitplan jede Minute) oder vorzeitig (`end()`). Beginn, Ende, Ablauf und die erste Nutzung jedes Rechts im
  Sicherheitsprotokoll; Ereignis `EmergencyAccessChanged` für die Meldung an die Admins. `Abilities::registerGates()`
  berücksichtigt ihn, `Abilities::isSuperAdmin()` neu. Die Rollen-Rechte-Matrix erklärt den Weg – in den Modulen
  `php artisan eduksx:rollen-rechte` neu erzeugen.
- **Modul-Grundgerüst (#63):** Befehl `eduksx:module-init` nach Modulvorlage 4.2: legt `docs/NACHWEIS-ISMS.md`, die
  Datenschutz-Vorlagen (Verzeichnis, Folgenabschätzung; aus EduKSX-Architektur), `openapi/<modul>-v1.json`,
  Konformitätstest, `.spectral.yaml`, `phpstan.neon` (Stufe 8) und die Skripte `ci:check`, `lint`, `analyse`, `test` an;
  überschreibt nichts, meldet Abweichungen, `--dry-run`.
- **Codelisten (#62, DB-Standard E4/DB-E17):** `Codes\Languages` (ISO 639-1 mit deutschem Namen, Plattformsprachen
  de/fr/it/en), `Codes\SchoolLevel` und `Codes\SchoolCycle` (Werte wie Edulog), `Codes\Canton`; je Liste Werte,
  deutsche Labels, Validierungsregel und CHECK-Regel für `StrictSchema`; `CodeLists::parseMulti()` liest mehrwertige
  Angaben mit «##».
- **Pflichtspalten je Tabellenart (#62, DB-Standard A3a/DB-E14):** `Database\TableKind` und `Database\TableKinds`
  (Art je Tabelle: Hauptobjekt, Organisation, persönlich, Verknüpfung, Übersetzung, Protokoll, Hilfstabelle);
  Konformitätstest `assertRequiredColumnsConform()` prüft Pflichtspalten, UUID bzw. fortlaufende Zahl als `id`,
  NOT NULL für `organization_id`/`user_id`, UNIQUE bei Verknüpfung und Übersetzung, kein `updated_at` in Protokollen.
  Gilt erst, wenn das Modul DB-Standard ab 1.4 angibt (E5); Tabellen von Core sind vorerst ausgenommen.
- **Stufe Kanton Zürich (#62, DB-Standard B2/DB-E19):** `Data\ZhLevel` (öffentlich, intern, vertraulich),
  `DataClass::zhLevel()`, `DataClasses::highestLevel()`; Konformitätstest `assertClassificationConforms()` prüft,
  dass `classification` im Steckbrief mindestens die höchste Stufe der Felder ist.
- **Archivangebot «anbieten, dann löschen» (#62, DB-Standard B3/DB-E20):** `Archive\ArchiveOffers` mit Paket aus PDF/A
  und CSV (`Archive\ArchivePackage`, UTF-8, Semikolon, Formeln entschärft), Verzeichnis und SHA-256-Prüfsummen;
  gelöscht wird erst nach dem Entscheid «übernommen» bzw. «nicht archivwürdig» über die Löschung des Moduls
  (`deleteUsing()`), danach auch das Paket; ohne Antwort Erinnerung nach 90 Tagen (`eduksx:archivangebote`), nie
  stillschweigend gelöscht. Ereignis `ArchiveOfferChanged`, Sicherheitsprotokoll, Migration
  `eduksx-archive-migrations` (Tabelle nach A3a), Datenklassen.
- **Deutsche Beschreibungen (#62, DB-Standard A8/DB-E13):** `Data\Descriptions` (Tabelle: Kurzbeschreibung,
  Geltungsbereich, Herkunft/Verwendung; Spalte: Begriff, Herkunft/Verwendung; Label je Wert, auch aus Enums mit
  `label()`), feste Texte für Standardspalten und alle Tabellen von Core (`Data\CoreDescriptions`), Konformitätstest
  `assertDescriptionsComplete()`, `StrictSchema::comment()` schreibt sie unter PostgreSQL als COMMENT ON.

- **Abdeckung prüfen (#61):** `bin/eduksx-coverage` (auch für Module als `vendor/bin/eduksx-coverage`): führt PHPUnit mit
  Abdeckung aus und scheitert unter der Grenze (Vorgabe 80 %, Pfade wählbar, z. B. `app/Services`, `app/Policies`);
  ohne pcov bzw. Xdebug lokal nur ein Hinweis, in der CI ein Fehler.

### Geändert
- **ci:check nach KONZEPT-QUALITAET (#61, Entscheid 06.12.2026):** zusätzlich PHPStan **Stufe 8** mit Larastan
  (`composer analyse`, `phpstan.neon`) und Testabdeckung **80 %** in `src/` (`composer test:coverage`); die CI misst
  mit pcov. Neue Entwicklungs-Abhängigkeiten `phpstan/phpstan`, `larastan/larastan` (MIT). `eduksx:module-init`
  trägt `test:coverage` und Larastan in die Modulvorlage ein.
- **DB-Standard 1.5 (#62):** Core setzt DB-Standard 1.5 um (`extra.eduksx.standards.db`, `Module::STANDARDS`). Ein
  Modul arbeitet nach der Version, die es in `eduksx.manifest.standards` angibt; ohne Angabe gilt wie bisher DB 1.2.1
  (`Module::BASELINE`, auch im Steckbrief). Die neuen Prüfungen gelten erst nach der Übernahme (E5): Pflichtspalten ab
  1.4, deutsche Beschreibungen ab 1.3. `eduksx:module-init` trägt die neuen Prüfungen in den Konformitätstest ein.

### Behoben
- **Step-up (#61, gefunden mit PHPStan):** Ein angelegter, aber nicht bestätigter zweiter Faktor
  (`two_factor_confirmed_at` leer) wurde bei der Bestätigung akzeptiert; jetzt abgelehnt.

## [0.5.0] – 2026-12-06

### Neu
- **Erlaubte E-Mail-Domains (#55):** `Auth\AllowedDomains` mit Einstellung `accounts.allowed_domains` (leer = keine
  Einschränkung, Vorgabe; Umgebung `EDUKSX_ALLOWED_EMAIL_DOMAINS`), `allows()`, Validierungsregel `rule()` und Meldung
  de/en/fr/it für Administration und Befehl zum Anlegen; Vorbild Registry.
- **Mail-Protokoll ohne Inhalt (#53):** `Mail\MailLog` aus dem Glossary: Tabelle `mail_log` (Migration
  `eduksx-mail-migrations`, bestehende Tabelle bleibt), Art, maskierte Adresse, Ergebnis, Versandweg, Art des Fehlers;
  nie Inhalt, Betreff oder Fehlermeldung. Übersicht für die Systemseite, Frist 90 Tage (`eduksx:mailprotokoll`,
  täglich), Datenklassen.
- **Servicekonten (#51):** `Service\ServiceAccounts` aus dem Glossary (`ServiceAccountManager`): Token `<modul>_sa_`
  (SHA-256, höchstens 365 Tage, widerrufbar), Scopes nur innerhalb der eigenen Rechte, Verwaltung durch verantwortliche
  Person bzw. Admin, Protokoll `service_account_audit`, Ausschluss von Personen (`denyTokensUsing`, z. B. Testpersonen),
  alte Präfixe und Scope-Namen; Middleware `eduksx.service-token:<scope>` (401/403 als problem+json); Migration
  `eduksx-service-account-migrations`, Datenklassen.
- **Step-up mit TOTP (#50):** optionaler Baustein nach Registry: `Auth\StepUp` (frisch höchstens 10 Minuten,
  `confirmed()`, `verify()` mit `Auth\Totp` und Schutz vor Wiederverwendung, `verifyUsing()`), Middleware
  `eduksx.step-up` (Weiterleitung bzw. 423 als problem+json), Bestätigungsseite (`step_up.routes`, Ansicht
  veröffentlichbar), 5 Versuche in 5 Minuten, Einträge im Sicherheitsprotokoll; Texte de/en/fr/it.
- **Vier-Augen-Vergabe sensibler Rollen (#49):** optionaler Baustein nach Registry: `Access\RoleRequests` mit
  Antrag (Auftragsreferenz), Bestätigung durch zweite Person (nicht frisch ernannt, kein Strohmann), Ablehnen und
  Zurückziehen, erneute Prüfung in der Transaktion, Verfall und Löschfrist (`eduksx:rollenantraege`), Sicherheitsprotokoll,
  Ereignis `RoleRequestChanged`; Brücke `RoleRequestAccounts` zum Modul, Migration `eduksx-role-request-migrations`
  (höchstens ein offener Antrag je Person per Index).

### Geändert
- **Super-Admin ohne besonders schützenswerte Rechte (#52):** `Abilities::registerGates()` nimmt als drittes Argument
  den Super-Admin des Moduls (`Gate::before`); Rechte mit `sensitive` (RO3) braucht auch er über eine Rolle, ein
  Token-Scope begrenzt auch ihn. Matrix `ROLLEN-RECHTE.md` zeigt die Ausnahme («–»); `sensitive` zusammen mit `system`
  wird gemeldet. Module mit Matrix: `php artisan eduksx:rollen-rechte` neu erzeugen.
- CI: Action `setup-php` auf Commit-SHA gepinnt, Topics in `blueprint.toml` (#56)
- Blueprint-Konfiguration auf den aktuellen Stand der Vorlage gebracht: `[betrieb] umgebungen = []` (Bibliothek ohne
  eigenen Betrieb), `[konformitaet]`, `[einstellungen]`, `[datenschutz]`, Website `auto` (#56)

## [0.4.0] – 2026-11-26

### Neu

- **Einstellungen: Text mit Muster (#44):** `pattern` und `pattern_hint` für den Typ `text` (z. B. «Besitzer/Repository»,
  Glossary #523).
- **Anmeldung, Stufe 1 (#41):** nach KONZEPT-ANMELDUNG §3/AN5, Quelle Glossary: `Auth\Totp`, `Auth\RecoveryCodes`,
  `Auth\PasswordRules` (15/12 Zeichen, Liste bekannter Passwörter, externer Abgleich nur per Schalter),
  `Auth\LoginThrottle`, Middleware `SessionTimeout` (30 Min./8 Std./12 Std., Einstellungen `auth.*`),
  `LocalLogin::log()` ins Sicherheitsprotokoll; Texte de/en/fr/it.
- **Rechte und Rollen (#39):** `EduKSX\Core\Access\Abilities` nach KONZEPT-ROLLEN RO1/RO2: Rechte mit Scope-Aktion und
  Schutzklasse, Rollen mit Vererbung, Gates mit Begrenzung durch den Token-Scope (API C2), `roles` und `abilities` im
  Steckbrief, Befehl `eduksx:rollen-rechte` (Matrix `docs/ROLLEN-RECHTE.md`, `--check`), Konformitätstest
  `assertRolesConform()`.

## [0.3.0] – 2026-11-26

### Neu

- **Sicherheitsprotokoll (#36):** `EduKSX\Core\Security\SecurityLog` nach DB-Standard A7/DB-E7: Tabelle
  `security_events` (Migration `eduksx-security-migrations`), hash-verkettet mit eindeutigem `previous_hash`,
  maskierte Angaben, Kopie ins Protokoll, `verify()`, Prüfpunkt und Frist 1 Jahr (`eduksx:sicherheitsprotokoll`),
  Pseudonym `actor_ref` für Kontolöschungen; Datenklassen für `settings` und `security_events`.
- **Protokollierung Teil 2 (#35):** befristetes Debug je Organisation (`OrganizationDebug`, `eduksx:debug`, höchstens 60
  Minuten, Ablauf jede Minute, Ein/Aus/Ablauf im Sicherheitsprotokoll, Maskierung bleibt) und Protokollpaket für den
  Support (`LogPackage`, `eduksx:protokollpaket`: maskiert, mit Version, Steckbrief und /health, verschlüsselt mit
  libsodium, Löschung nach 30 Tagen).
- **Protokollierung (#33):** `UseEduksxFormat` (tap für Protokollkanäle: JSON mit Zeit in UTC, Modul, `request_id`,
  `trace_id`) und `MaskPersonalData` (Feldnamen und Muster: E-Mail, Telefon, AHV-Nummer, IBAN, Token); W3C `traceparent`
  übernehmen oder beginnen (`TraceContext`), `request_id` und `trace_id` im Laravel-Context (gehen in Aufträge mit),
  `TraceContext::headers()` für Dienst-zu-Dienst-Aufrufe, Trace aus S4-Ereignissen; Konformitätstest
  `assertLoggingMasksPersonalData()`. Schemas aus EduKSX-Architektur übernommen (S4 `traceparent`, Steckbrief `abilities`).
- **Einstellungen und Feature-Schalter (#31):** `EduKSX\Core\Settings\Settings` nach EduKSX-Architektur KONZEPT-STACK ST5,
  herausgelöst aus dem Glossary: Definitionen je Modul (Konfiguration oder `define()`), Vorrang Umgebung → Administration
  → Vorgabe mit Sperre und Herkunft (`source()`), nur Abweichungen in der Tabelle `settings` (Migration
  `eduksx-settings-migrations`), Geheimnisse verschlüsselt, jede Änderung in `data_changes`; `enabled()` für Schalter.

### Geändert

- **Stack (#29):** PHP 8.5, CI mit PostgreSQL 18 (EduKSX-Architektur KONZEPT-STACK ST2).
- **Projektstand (#27):** Verweis auf das umbenannte Repo EduKSX-Ident, Stand der neuen Bausteine.

## [0.2.1] – 2026-11-14

### Geändert

- **Lizenz der Schemas:** `resources/spec/` steht unter `GPL-3.0-or-later OR MIT` (EduKSX-Architektur `spec/LICENSE`, PR #56); damit sauber in Core (MIT) ausgeliefert.

### Behoben

- **Fehlertitel übersetzt (#24):** `title` in `problem+json` kommt in der Sprache der Anfrage (de, fr, it, en; Rückfall Englisch), `code` bleibt englisch (API A6). Module ergänzen eigene Codes unter `lang/vendor/eduksx/<sprache>/problems.php`.
- **Konformitätstest (#22):** Routen von Core selbst (`eduksx.*`, z. B. `POST /api/v1/platform-events`) zählen beim Abgleich mit der OpenAPI des Moduls nicht mit; sie beschreibt `spec/`.

## [0.2.0] – 2026-11-14

### Neu

- **Steckbrief und /health (#13):** `GET /.well-known/eduksx-module.json` aus `config/eduksx.php` (`manifest`, `version`) und `GET /health` mit den Prüfungen database, migrations, queue, storage; eigene Prüfungen über `Health::register()`; Antworten nach `spec/v1` (S5).
- **Empfang von S4-Ereignissen (#14):** `POST /api/v1/platform-events` mit Signaturprüfung `EduKSX-Signature` (300 s, konstante Zeit, Schlüsselwechsel), Prüfung gegen `event.schema.json`, Idempotenz über die Ereignis-ID (Tabelle `received_events`, tägliches Aufräumen) und Laravel-Events `eduksx:<art>`. `Signer` und `CloudEvent` auch für Absender (Ident); Test-Absender `SendsPlatformEvents`.
- **Historie data_changes (#15):** `RecordsDataChanges`, `DataChanges`, `DataClasses` und `DataClass` aus dem Glossary herausgelöst; handelnde Person und Quelle durch das Modul bestimmbar; Migration zum Veröffentlichen.
- **Plattform-Schemas (#16):** `spec/v1` aus EduKSX-Architektur v0.3.0 unverändert unter `resources/spec/` mit Herkunft und Prüfsummen; `Spec\Schemas` prüft dagegen (neue Abhängigkeit `opis/json-schema`, Apache-2.0); Werkzeug `bin/spec.php`.
- **Konformitätstest:** `assertPlatformEndpointsConform()` (Steckbrief und /health gegen die Schemas) und `assertDataClassesComplete()` (DB B2).

### Geändert

- **Modulschlüssel:** höchstens 16 Zeichen (vorher 20), damit jeder gültige Schlüssel auch dem Muster in `spec/v1` entspricht.
- **`ProblemException`** nimmt Feldfehler (`errors`) entgegen.

## [0.1.1] – 2026-11-13

### Behoben

- **OpenAPI mit servers-Präfix (#11):** Spectral-Regel und Konformitätstest werten Pfade relativ zur ersten `servers`-URL (z. B. `…/api` + `/v1/terms`).
- **Fremdschlüssel über eindeutigen Index (#11):** Der Konformitätstest erkennt Fremdschlüssel als indiziert, wenn ein eindeutiger Index (auch der Primärschlüssel) ihre ersten Spalten abdeckt.

## [0.1.0] – 2026-11-13

### Neu

- **Grundgerüst (#2):** Paket `eduksx/core` (MIT, PHP 8.4, Laravel 13), Service-Provider, Konfiguration `eduksx`, Modulschlüssel mit Prüfung, Tests mit SQLite und PostgreSQL.
- **HTTP-Basis (#3):** Fehler als `application/problem+json` mit `code`, `request_id` und Modulschlüssel im Typ; `X-Request-Id`; Sicherheitskopfzeilen; Abruflimit `api` je Token bzw. Adresse.
- **DB-Basis (#4):** `StrictSchema` (STRICT, CHECK, Fremdschlüssel) und optimistisches Sperren mit `lock_version`, aus dem Glossary übernommen.
- **Listen (#5):** Cursor-Pagination mit `limit`, `sort` und Filterprüfung im Cursor; Objekt-ETag mit `If-Match` (428/412) und Inhalts-ETag mit 304; CORS-Voreinstellung für öffentliches Lesen. Gemeinsame Fehlercodes über `ProblemException::common()`.
- **Prüfungen (#6):** Spectral-Regelsatz `eduksx` (OpenAPI 3.1, Modulschlüssel, Pfade, `operationId`, `security`, Beispiele, snake_case, Problem-Antworten; vorerst Warnungen), gemeinsame OpenAPI-Schemas und Konformitätstest `AssertsConformance` (Namen, STRICT, Index auf Fremdschlüsseln, Fehlerformat, Request-ID, Sicherheitskopfzeilen, Routen ↔ OpenAPI).
