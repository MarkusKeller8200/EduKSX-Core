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
 * - angebot: Karte auf der Seite «Was Core mitbringt» (site/bausteine.html, #613). titel, gruppe (zugang, betrieb, nachweis,
 *   schnittstellen, hintergrund), pflicht (pflicht, bedingt mit «wenn», freiwillig, automatisch), text und grundlage
 *   (Fundstelle im Konzept). test_ui: Seite der Testseite von EduKSX-UI zum Bedienen (EduKSX-UI#484). teil_von: Bereich steht auf der Karte eines anderen. AngebotTest prüft die Angaben.
 *
 * Neuer Baustein: Ordner unter src/ anlegen, Zeile hier ergänzen, Tests in den Pflicht-Suiten schreiben, danach
 * `composer bereiche`.
 *
 * @return array<string, array{schicht: string|null, kurz?: string, suiten: list<string>, pfade?: list<string>, abdeckung: int|null, msi: int|null, angebot?: array<string, string>}>
 */
return [
    // Sicherheit, Zugang und Versand: höchste Grenzen
    'Access' => ['schicht' => 'fach', 'kurz' => 'Rechte, Rollen, Vier-Augen, Notfall', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 72, // Ziel 80 %
        'angebot' => ['titel' => 'Rechte und Rollen', 'gruppe' => 'zugang', 'pflicht' => 'pflicht', 'text' => 'Rollen bündeln Rechte, geprüft wird immer das Recht. Die Matrix zeigt, wer was darf.', 'grundlage' => 'Modulvorlage MV1', 'test_ui' => 'core-rechte']],
    'Accounts' => ['schicht' => 'fach', 'kurz' => 'Einladung, Registrierung, Freigabe', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #354
        'angebot' => ['titel' => 'Konten', 'gruppe' => 'zugang', 'pflicht' => 'freiwillig', 'text' => 'Personen einladen, Registrierungen annehmen und Konten freigeben. Wer die Selbstregistrierung öffnet, muss den Spam-Schutz einschalten.', 'grundlage' => 'Konzept Anmeldung §3b', 'test_ui' => 'core-konten']],
    'Auth' => ['schicht' => 'dienste', 'kurz' => 'Anmeldung, Step-up, Passkeys, Domains', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 75, // Ziel 80 %
        'angebot' => ['titel' => 'Anmeldung', 'gruppe' => 'zugang', 'pflicht' => 'bedingt', 'wenn' => 'sich Personen anmelden', 'text' => 'Anmelden mit Passwort und zweitem Faktor, mit Passkey oder über das Schulkonto. Heikle Aktionen verlangen eine frische Bestätigung. Passkey und Schulkonto sind im Aufbau.', 'grundlage' => 'Konzept Anmeldung', 'test_ui' => 'core-anmeldung']],
    'Federation' => ['schicht' => 'dienste', 'kurz' => 'Anmeldung über OIDC (im Aufbau)', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => null, // msi nach dem ersten Nachtlauf festlegen
        'angebot' => ['teil_von' => 'Auth']],
    'Events' => ['schicht' => 'fach', 'kurz' => 'Plattform-Ereignisse (S4)', 'suiten' => ['unit', 'feature'], 'abdeckung' => 90, 'msi' => 63, // Ziel 80 %
        'angebot' => ['titel' => 'Ereignisse', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es an Ident angeschlossen ist', 'text' => 'Erfährt, wenn ein Konto gesperrt oder gelöscht wird.', 'grundlage' => 'Plattform S4']],
    'Mail' => ['schicht' => 'fach', 'kurz' => 'E-Mail-Versand, Mail-Protokoll', 'suiten' => ['unit', 'feature', 'integration'], 'abdeckung' => 90, 'msi' => 66, // Ziel 80 %
        'angebot' => ['titel' => 'E-Mail-Versand', 'gruppe' => 'betrieb', 'pflicht' => 'freiwillig', 'text' => 'Versand über SMTP, Google Workspace oder Microsoft 365 einrichten und mit einer Testmail prüfen.', 'test_ui' => 'core-mail']],
    'Security' => ['schicht' => 'dienste', 'kurz' => 'Sicherheitsprotokoll', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 52, // Ziel 80 %
        'angebot' => ['titel' => 'Sicherheitsprotokoll', 'gruppe' => 'nachweis', 'pflicht' => 'pflicht', 'text' => 'Hält Anmeldungen, Änderungen an Rechten und heikle Aktionen fest. Nachträgliche Änderungen fallen auf.', 'grundlage' => 'Protokollierung PR3', 'test_ui' => 'core-protokoll']],
    'Spam' => ['schicht' => 'dienste', 'kurz' => 'Spam-Schutz für öffentliche Formulare', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #97
        'angebot' => ['teil_von' => 'Accounts']],
    'Erasure' => ['schicht' => 'dienste', 'kurz' => 'Register ausserhalb der Datenbank: Löschregister (B3), Bau des Ruheregisters', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #276
        'angebot' => ['titel' => 'Löschregister', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es Personendaten löscht', 'text' => 'Gelöschte Personen kommen mit einer Sicherung nicht zurück.', 'grundlage' => 'DB B3']],
    'Service' => ['schicht' => 'fach', 'kurz' => 'Servicekonten, Tokens', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => 68, // Ziel 80 %
        'angebot' => ['titel' => 'Servicekonten', 'gruppe' => 'zugang', 'pflicht' => 'bedingt', 'wenn' => 'andere Systeme zugreifen', 'text' => 'Technische Zugänge für andere Systeme, mit Ablaufdatum, Sperre und verantwortlicher Person.', 'grundlage' => 'Plattform S2']],

    // Daten und Betrieb
    'Backup' => ['schicht' => 'fach', 'kurz' => 'Datensicherung: Liste, Schalter, verschlüsselter Dump', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => null, // #277, #278
        'angebot' => ['titel' => 'Datensicherung', 'gruppe' => 'betrieb', 'pflicht' => 'freiwillig', 'text' => 'Einzelne verschlüsselte Sicherung, zum Beispiel vor einem Update. Die laufende Sicherung macht der Betrieb.', 'grundlage' => 'Konzept Datensicherung']],
    'Archive' => ['schicht' => 'fach', 'kurz' => 'Archivangebot', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 67, // Ziel 70 %
        'angebot' => ['titel' => 'Archivangebot', 'gruppe' => 'nachweis', 'pflicht' => 'bedingt', 'wenn' => 'es amtliche Unterlagen führt', 'text' => 'Bietet Unterlagen nach Ablauf der Frist zuerst dem Archiv an. Gelöscht wird erst nach einer Antwort.', 'grundlage' => 'DB B3']],
    'Retention' => ['schicht' => 'fach', 'kurz' => 'Löschlauf nach Fristen', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #595
        'angebot' => ['titel' => 'Löschlauf', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es Personendaten mit Frist führt', 'text' => 'Löscht nach Ablauf der Frist. Die Vorschau zeigt vorher die Anzahl, gesperrte Datensätze bleiben.', 'grundlage' => 'DB B3']],
    'Disclosure' => ['schicht' => 'fach', 'kurz' => 'Auskunft «alle Daten einer Person»', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #658
        'angebot' => ['titel' => 'Auskunft', 'gruppe' => 'nachweis', 'pflicht' => 'bedingt', 'wenn' => 'es Personendaten führt', 'text' => 'Stellt alle Daten zu einem Konto in einer Datei zusammen, für die Person selbst oder auf ein Gesuch. Geheimes fehlt, andere Personen sind ersetzt.', 'grundlage' => 'DB B8']],
    'Trash' => ['schicht' => 'fach', 'kurz' => 'Papierkorb mit Frist', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #657
        'angebot' => ['titel' => 'Papierkorb', 'gruppe' => 'betrieb', 'pflicht' => 'bedingt', 'wenn' => 'Personen Einträge löschen können', 'text' => 'Gelöschtes lässt sich 30 Tage lang wiederherstellen und verschwindet danach endgültig. Jede Person sieht nur, wofür sie das Recht hat.', 'grundlage' => 'DB B3']],
    'Data' => ['schicht' => 'basis', 'kurz' => 'Datenklassen, Historie, Maskierung, AHV-Nummer', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70,
        'angebot' => ['titel' => 'Historie', 'gruppe' => 'nachweis', 'pflicht' => 'pflicht', 'text' => 'Hält fest, wer wann welches Feld geändert hat. Bei Personendaten steht nur «geändert». Eine eigene Historie des Moduls genügt auch.', 'grundlage' => 'DB A7', 'test_ui' => 'core-protokoll']],
    'Database' => ['schicht' => 'basis', 'kurz' => 'StrictSchema, Tabellenarten, Trennung in PostgreSQL', 'suiten' => ['feature', 'integration'], 'abdeckung' => 85, 'msi' => 70,
        'angebot' => ['titel' => 'Strenge Tabellen', 'gruppe' => 'hintergrund', 'pflicht' => 'pflicht', 'text' => 'Die Datenbank weist falsche Werte ab.', 'grundlage' => 'DB A4']],
    'Reference' => ['schicht' => 'fach', 'kurz' => 'Referenzlisten: Länder, Kantone, Gemeinden, Ortschaften, Sprachen', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #676
        'angebot' => ['titel' => 'Referenzlisten', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es Länder, Gemeinden, Ortschaften oder Sprachen zur Auswahl stellt', 'text' => 'Hält amtliche Listen aus einem Datenpaket aktuell. Eigene Einträge der Schule bleiben unverändert.', 'grundlage' => 'DB E4a']],
    'Eloquent' => ['schicht' => 'basis', 'kurz' => 'Optimistisches Sperren, Trennung der Organisationen', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 70,
        'angebot' => ['titel' => 'Gleichzeitiges Bearbeiten', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'Daten änderbar sind', 'text' => 'Niemand überschreibt unbemerkt die Änderung einer anderen Person.', 'grundlage' => 'DB A6']],
    'Logging' => ['schicht' => 'dienste', 'kurz' => 'Protokollierung, Debug', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 59, // Ziel 70 %
        'angebot' => ['titel' => 'Protokollierung', 'gruppe' => 'hintergrund', 'pflicht' => 'pflicht', 'text' => 'Technische Protokolle in einem Format, Personendaten maskiert.', 'grundlage' => 'Protokollierung']],
    'Spreadsheet' => ['schicht' => 'basis', 'kurz' => 'Excel und CSV lesen und schreiben', 'suiten' => ['unit', 'feature'], 'abdeckung' => 85, 'msi' => null, // #96
        'angebot' => ['titel' => 'Excel und CSV', 'gruppe' => 'schnittstellen', 'pflicht' => 'freiwillig', 'text' => 'Tabellen einlesen, erzeugen und herunterladen. Schädliche Formeln werden entschärft.']],
    'Fetch' => ['schicht' => 'dienste', 'kurz' => 'Sicherer Abruf fremder Adressen (Schutz vor SSRF)', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #652
        'angebot' => ['titel' => 'Sicherer Abruf', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es Adressen aufruft, die jemand erfasst hat', 'text' => 'Ruft fremde Adressen ab, ohne dass ein Aufruf im internen Netz der Schule landet.', 'grundlage' => 'API G3']],
    'Ai' => ['schicht' => 'dienste', 'kurz' => 'KI-Aufrufe: Filter für Personenangaben, Modellaufruf', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #576
        'angebot' => ['titel' => 'KI-Aufrufe', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es KI-Modelle aufruft', 'text' => 'Ruft Sprachmodelle mit festem Antwortformat auf. Texte mit Anzeichen für Personendaten gehen nie hinaus.', 'grundlage' => 'KI-Werkzeuge KW11']],
    'Pdf' => ['schicht' => 'dienste', 'kurz' => 'PDF lesen: Text und Lage der Wörter, Scan erkennen', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #650
        'angebot' => ['titel' => 'PDF lesen', 'gruppe' => 'hintergrund', 'pflicht' => 'bedingt', 'wenn' => 'es Text aus PDF braucht', 'text' => 'Liest den Text eines PDF auf dem eigenen Server und erkennt eingescannte Seiten.', 'grundlage' => 'Core #650']],
    'Mcp' => ['schicht' => 'einstieg', 'kurz' => 'Grundgerüst für MCP-Server: Schalter, Begrenzung, lesende Werkzeuge', 'suiten' => ['feature'], 'abdeckung' => 90, 'msi' => null, // #651
        'angebot' => ['titel' => 'Zugriff für KI-Assistenten', 'gruppe' => 'schnittstellen', 'pflicht' => 'bedingt', 'wenn' => 'es KI-Assistenten lesen lässt', 'text' => 'KI-Assistenten können freigegebene Inhalte lesen. Der Zugriff ist ab Werk aus, begrenzt und gibt nie besonders schützenswerte Daten heraus.', 'grundlage' => 'API D5']],
    'System' => ['schicht' => 'fach', 'kurz' => 'Systemseite: Prüfungen, Umgebung, Versionen', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => null, // #93
        'angebot' => ['titel' => 'Systemseite', 'gruppe' => 'betrieb', 'pflicht' => 'freiwillig', 'text' => 'Zeigt der Administration, ob Datenbank, Speicher, Mail und Warteschlange laufen und welche Version installiert ist.', 'grundlage' => 'Adminseiten ADS2', 'test_ui' => 'core-system']],
    'Admin' => ['schicht' => 'fach', 'kurz' => 'Gemeinsame Administrationsseiten, Menüdaten, Sitemap', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => null, // #600
        'angebot' => ['titel' => 'Administrationsseiten', 'gruppe' => 'betrieb', 'pflicht' => 'freiwillig', 'text' => 'Bringt gemeinsame Seiten für Administration, System und Entwicklung mit: Recht, Daten und Menüeintrag kommen aus dem Core, das Aussehen vom Modul.', 'grundlage' => 'Adminseiten ADS1 bis ADS16']],
    'Settings' => ['schicht' => 'dienste', 'kurz' => 'Einstellungen, Schalter', 'suiten' => ['feature'], 'abdeckung' => 85, 'msi' => 66, // Ziel 70 %
        'angebot' => ['titel' => 'Einstellungen', 'gruppe' => 'betrieb', 'pflicht' => 'bedingt', 'wenn' => 'es Werte zum Einstellen gibt', 'text' => 'Schalter und Werte in der Administration ändern. Sichtbar ist, woher ein Wert kommt. Geheimnisse bleiben verborgen.', 'grundlage' => 'Stack ST5', 'test_ui' => 'core-einstellungen']],

    // Schnittstellen und Prüfungen
    'Http' => ['schicht' => 'einstieg', 'kurz' => 'Problem, Pagination, ETag, Middleware, Controller', 'suiten' => ['feature', 'vertrag'], 'abdeckung' => 80, 'msi' => 60,
        'angebot' => ['titel' => 'Fehlermeldungen', 'gruppe' => 'schnittstellen', 'pflicht' => 'pflicht', 'text' => 'Fehler sehen in jeder Schnittstelle gleich aus, mit einer Nummer zum Nachverfolgen.', 'grundlage' => 'API A6']],
    'Platform' => ['schicht' => 'fach', 'kurz' => 'Steckbrief, /health, /metrics, Protokollpaket', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 48, // Ziel 60 %
        'angebot' => ['titel' => 'Steckbrief und /health', 'gruppe' => 'schnittstellen', 'pflicht' => 'pflicht', 'text' => 'Jedes Modul meldet gleich, wie es heisst, welche Version läuft und ob alles in Ordnung ist.', 'grundlage' => 'Plattform S5']],
    'Spec' => ['schicht' => 'basis', 'kurz' => 'Plattform-Schemas', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 40, // Ziel 60 %
        'angebot' => ['titel' => 'Plattform-Schemas', 'gruppe' => 'hintergrund', 'pflicht' => 'automatisch', 'text' => 'Vorlagen, gegen die Schnittstellen geprüft werden.', 'grundlage' => 'Core C11']],
    'Testing' => ['schicht' => 'einstieg', 'kurz' => 'Konformitätstest, Test-Traits', 'suiten' => ['vertrag'], 'abdeckung' => 80, 'msi' => 53, // Ziel 60 %
        'angebot' => ['titel' => 'Konformitätstest', 'gruppe' => 'hintergrund', 'pflicht' => 'pflicht', 'text' => 'Prüft in jedem Modul, ob es die Regeln einhält.', 'grundlage' => 'API D8, DB E5']],

    // Übriges
    'Codes' => ['schicht' => 'basis', 'kurz' => 'Codelisten', 'suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null,
        'angebot' => ['titel' => 'Codelisten', 'gruppe' => 'schnittstellen', 'pflicht' => 'bedingt', 'wenn' => 'es diese Werte verwendet', 'text' => 'Feste Listen für Sprachen, Schulstufen, Zyklen und Kantone. So heisst dasselbe überall gleich.', 'grundlage' => 'DB E4']],
    'Problem' => ['schicht' => 'basis', 'kurz' => 'ProblemException (A6)', 'suiten' => ['unit'], 'abdeckung' => 90, 'msi' => null, // #124: Fehler nach API A6, ohne Abhängigkeiten
        'angebot' => ['teil_von' => 'Http']],
    'Console' => ['schicht' => 'einstieg', 'kurz' => 'Artisan-Befehle', 'suiten' => ['feature'], 'abdeckung' => 80, 'msi' => null,
        'angebot' => ['titel' => 'Befehle', 'gruppe' => 'hintergrund', 'pflicht' => 'automatisch', 'text' => 'Befehle für den Betrieb auf dem Server.']],
    'Kern' => ['schicht' => 'basis', 'kurz' => 'Module, OrganizationContext, RequestId', 'suiten' => ['unit'], 'pfade' => ['src/CoreServiceProvider.php', 'src/Module.php', 'src/OrganizationContext.php', 'src/RequestId.php'], 'abdeckung' => 80, 'msi' => null,
        'angebot' => ['titel' => 'Modulschlüssel', 'gruppe' => 'hintergrund', 'pflicht' => 'pflicht', 'text' => 'Name des Moduls, Organisation und Nummer jeder Anfrage.', 'grundlage' => 'API G2, C7']],
    'Werkzeuge' => ['schicht' => null, 'suiten' => ['unit'], 'pfade' => ['bin/'], 'abdeckung' => null, 'msi' => null],
];
