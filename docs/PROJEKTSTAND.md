# EduKSX-Core – Projektstand

> Stand 02.01.2027 (128): Version 0.22.0: Bausteine für Module, Administrationsseiten, Passwörter von Lernenden, Angaben aus Ident und Anmeldung mit Microsoft für den Mailversand, Rollenkonzept bis
> 1.80, Inhalt siehe (124) bis (127). **Bruch** für Module, die `Trash::restore()` oder `PersonalData::forAdministration()` nutzen. Durch automatische Tests belegt, nicht auf test und nicht mit
> einem echten Microsoft-Konto ausprobiert. #422 und #585 stehen im Meilenstein 0.23.0.
>
> Stand 02.01.2027 (127): Versandkonto mit «Mit Microsoft anmelden» verbinden (#695), Zustimmung eines Microsoft-Admins im selben Ablauf. Eine Migration. Kein Bruch. Durch automatische Tests belegt,
> nicht mit einem echten Mandanten ausprobiert.
>
> Stand 02.01.2027 (126): Rückseite ohne Konto innerhalb der Klasse lesen und drucken (#690), Kontoverwaltung unter PostgreSQL mit UUID (#696). Rollenkonzept 1.80 (E132, F151). Keine Migration, kein Bruch. Durch automatische Tests belegt,
> in keinem Modul ausprobiert; EduKSX-Registry #1044 wartet darauf. Mit echten Daten erst nach der Beurteilung der Fachperson (O55, O67).
>
> Stand 02.01.2027 (125): Folge-Issues aus EduKSX-Architektur 0.12.0 umgesetzt (Auftrag Markus): Referenzlisten (#676), vergessene Passwörter von Lernenden (#677),
> Administrationsseiten der Etappen 2 bis 4 (#679 bis #681), Namen und Adressen aus Ident (#686).
> Rollenkonzept 1.79 (E131, F150). Fünf Migrationen. **Bruch** für Module, die `Trash::restore()` oder `PersonalData::forAdministration()` nutzen. Durch automatische Tests belegt, nicht
> auf test und nicht in einem Modul ausprobiert. Offen: Beurteilung der Fachperson (O64 bis O66).
>
> Stand 02.01.2027 (124): Issues für 0.22.0 umgesetzt: wiederholte API-Anfragen (#655), Grundgerüst für MCP-Server (#651, neuer Bereich `Mcp`), PDF lesen (#650, neuer Bereich `Pdf`), Fristen der
> Rollenanträge (#678), Löschdatum beim Export des Plattformprotokolls (#683), Speichergrenze für Tests (#684); #682 war schon eingebaut. Planung erneuert bis 0.24.0. Rollenkonzept 1.78 (E130,
> F149). Eine Migration. Kein Bruch. Durch automatische Tests belegt, nicht auf test und nicht in einem Modul ausprobiert.
>
> Stand 01.01.2027 (123): Version 0.21.0: Datenschutz im Betrieb, Papierkorb, Auskunft und Inhaltsregeln, Rollenkonzept bis 1.77, Inhalt siehe (119) bis (122). Zwei Migrationen. **Bruch**
> für Module (#659), dazu ein Schritt beim Update mit bestehendem Löschregister (#653). Durch automatische Tests belegt, nicht auf test ausprobiert. #422 und #585 stehen
> im Meilenstein 0.22.0.
>
> Stand 01.01.2027 (122): Planung erneuert (Auftrag Markus): 0.22.0 ist in 0.21.0 aufgegangen, «Schnittstellen und Dokumente» rückt von 0.23.0 auf 0.22.0 auf. Dazu #672 in 0.21.0: Die
> Meldung zum Stichtag der Plattformrollen gilt ohne Mailversand nicht mehr als gesendet. Keine Migration.
>
> Stand 01.01.2027 (121): Drei kleine Issues kommen in 0.21.0 dazu (Kachel «#666, #667 und #669 in 0.21.0»): Tabelle auf SQLite nachträglich STRICT (#666, eine Migration), heikle Befehle
> ohne Mailversand (#667), Tage in Protokoll und Halt (#669). Rollenkonzept 1.77 (F148). Durch automatische Tests belegt, nicht auf test ausprobiert.
>
> Stand 01.01.2027 (120): Drei weitere Issues kommen in 0.21.0 dazu (Entscheid Markus, Kachel «Zusammenlegen als 0.21.0»): Papierkorb mit Frist (#657), Auskunft «alle Daten einer Person» (#658), Inhaltsregeln
> des Browsers aus dem Core (#659). Rollenkonzept 1.76 (E129, F147). Keine Migration. **Bruch** für Module (#659). Durch automatische Tests belegt, nicht auf test ausprobiert und
> nicht in einem Modul. Offen: O62, O63.
>
> Stand 01.01.2027 (119): Die sechs freigegebenen Issues für 0.21.0 umgesetzt: zurückgespielte Datenbank erkennen (#653), Mails auf dev und test umleiten (#648), Ausnahmen ohne Text
> im Protokoll (#649), Tage in Schweizer Zeit (#654), angemeldete Seiten nicht aufbewahren (#656), genauere Tests der Anmeldung (#662). Rollenkonzept 1.75 (E128, F146).
> Eine Migration. Kein Bruch, aber ein Schritt beim Update mit bestehendem Löschregister. Durch automatische Tests belegt, nicht auf test ausprobiert.
> Offen: O58 bis O61.
>
> Stand 01.01.2027 (118): Version 0.20.0: Zugang ohne Konto, Tabellen, KI-Aufrufe und sicherer Abruf, Rollenkonzept bis 1.74, Inhalt siehe (117); dazu die Modulliste mit
> allen 13 Modulen (#664). Eine Migration. **Bruch** für Module (#570, #652). Durch automatische Tests belegt, nicht auf test ausprobiert. #422 und #585 stehen neu im
> Meilenstein 0.21.0.
>
> Stand 01.01.2027 (117): Alle Issues für 0.20.0 umgesetzt: Zugang ohne Konto (#570) mit der Ausnahme für abgebende Lehrpersonen, Excel und CSV (#571, #572), KI-Aufrufe
> (#576, neuer Bereich `Ai`), sicherer Abruf fremder Adressen (#652, neuer Bereich `Fetch`). Rollenkonzept 1.74 (E127, F145). Eine Migration. **Bruch** für Module, die `GuestAccess` nutzen. Durch automatische Tests belegt, nicht auf test und
> nicht mit einem echten KI-Anbieter ausprobiert. Offen: Beurteilung der Fachperson (O55 bis O57).
>
> Stand 01.01.2027 (116): Version 0.19.0: gemeinsame Bausteine für Module, Notausgang nach AU4, Rollenkonzept bis 1.73, Inhalt siehe (115). Zwei Migrationen.
> **Bruch** für den Betrieb (#645). Durch automatische Tests belegt, nicht auf test ausprobiert. #422, #585 und #652 bis #654 stehen neu im Meilenstein 0.20.0.
>
> Stand 01.01.2027 (115): Alle freigegebenen Issues für 0.19.0 umgesetzt: Ereignisse senden (#591), Trennung der Organisationen im Modell (#592), Version anzeigen (#593),
> Löschlauf (#595), Umzug nach PostgreSQL und Beenden aller Sitzungen (#596), Erscheinungsbild (#597), Testmail und SMTP-Regel (#598, #609), Testhost (#644),
> Notausgang nach AU4 (#645). Rollenkonzept 1.73 (E126, F144). Zwei Migrationen. **Bruch** für den Betrieb (#645). Durch automatische Tests belegt, nicht auf
> test ausprobiert. Offen: #422 (Fachperson), #585 (Versuche auf test), #652 bis #654 (`triage`).
>
> Stand 01.01.2027 (114): Version 0.18.0: Passkey-Pflicht für Lernende, Protokoll gelöschter Schulen, Updates beim Selbst-Hosting, zweiter Faktor als Baustein,
> Rollenkonzept bis 1.72, Inhalt siehe (113). Drei Migrationen. Kein Bruch. Durch automatische Tests belegt, nicht auf test ausprobiert. #422 und #585 stehen
> neu im Meilenstein 0.19.0.
>
> Stand 01.01.2027 (113): Alle Issues für 0.18.0 umgesetzt, die sich bauen lassen: Passkey-Pflicht für Lernende und Verknüpfen mit Passkey (#424), Protokoll gelöschter
> Schulen (#437), Updates anstossen (#98), zweiter Faktor (#594), Einstiegsseiten (#573), dazu #638, #639, #640. Rollenkonzept 1.72 (E125, F143). Drei Migrationen.
> Durch automatische Tests belegt, nicht auf test und nicht mit echten Geräten ausprobiert. Offen: #422 (Fachperson), #585 (Versuche auf test).
>
> Stand 01.01.2027 (112): Version 0.17.0: Rückweg von EduKSX-Ident, Prüfweg bei geschützten Konten, weitere Befehle zu zweit, Rollenkonzept bis 1.71, Inhalt
> siehe (111). Zwei Migrationen. **Bruch** für Module mit der Kontoverwaltung des Core (#626) und für den Betrieb (#617). Durch automatische Tests belegt,
> nicht auf test ausprobiert. #422 und #585 stehen neu im Meilenstein 0.18.0.
>
> Stand 31.12.2026 (111): Alle Issues für 0.17.0 umgesetzt, die sich bauen lassen: Testmatrix (#631), Rückweg von Ident (#632), Prüfweg (#626), Befehle zu zweit
> (#617), Störungsmeldung (#627), PgBouncer in der CI und Lasttest (#619), dazu #618, #623, #625, #630, #633. Rollenkonzept 1.71 (F142). Zwei Migrationen
> (#623, #632). **Bruch** für Module mit der Kontoverwaltung des Core (#626). Der Lasttest fand einen Fehler im Sicherheitsprotokoll, er ist behoben. Offen:
> #422 (Fachperson), #585 (Versuche auf test).
>
> Stand 31.12.2026 (110): Version 0.16.0: Protokoll und Aufbewahrung, Administrationsseiten Etappe 1, Meldung auffälliger Zugriffe, Passkey-Pflicht für
> lokale Konten, Rollenkonzept bis 1.70, Inhalt siehe (107) bis (109). Vier Migrationen, je nach Modul. **Bruch** für Module mit Protokoll der Schule,
> Servicekonten oder eingeschränkter Bearbeitung. Nicht auf test und nicht mit echten Geräten ausprobiert: Belege in #585, Beurteilung zu #422 offen,
> beide im Meilenstein 0.17.0.
>
> Stand 31.12.2026 (109): Alle Issues für 0.16.0 umgesetzt, die sich bauen lassen: Administrationsseiten Etappe 1 (#600 bis #606), Protokoll der Schule und
> der Servicekonten, geschützte Werte, Löschung bei eingeschränkter Bearbeitung, Meldung auffälliger Zugriffe. Rollenkonzept 1.70 (F141). Drei Migrationen:
> Servicekonten (#301), eingeschränkte Bearbeitung (#523), bekannte Umgebungen (#385). Stand je Issue in [UEBERGABE.md](UEBERGABE.md). Offen sind Versuche
> auf test (#585) und die Beurteilung zu #422. Nicht veröffentlicht.
>
> Stand 31.12.2026 (108): Rollenkonzept 1.69 (E124, F140, #424 Teil 1): Passkey-Pflicht für lokale Konten mit Fristen, Einrichten, Wiederherstellen und
> befristeten Ausnahmen. Eine Migration, nur für Module mit dem Zusatz. Offen: Verknüpfen mit Passkey (PP8), Lernende.
>
> Stand 31.12.2026 (107): Seite «Was Core mitbringt» auf GitHub Pages (#613, PR #615): alle Bausteine mit Text und Pflicht-Angabe. Nur Seite,
> Testdaten und `bin/bereiche.php`, nichts unter `src/`. Keine Migration. Acht Karten führen zur bedienbaren Seite in der Test-UI.
>
> Stand 31.12.2026 (106): Version 0.15.0: Anbindung an Ident und Module, Rollenkonzept bis 1.68, Inhalt siehe (105). Vier Migrationen, je nach
> Modul. **Bruch** für Module mit der Kontoverwaltung des Core (#554). Nicht auf test ausprobiert: Die fehlenden Belege stehen in #585, die
> Beurteilung zu #422 fehlt; beide sind im Meilenstein 0.16.0.
>
> Stand 31.12.2026 (105): Alle Issues für 0.15.0 umgesetzt, die sich bauen lassen; Stand je Issue in [UEBERGABE.md](UEBERGABE.md) › «Freigabe für
> 0.15.0». Rollenkonzept bis 1.68. Vier Migrationen, je nach Modul: Servicekonten (#560), Bestandsabgleich (#484, #496), heikle Befehle (#555) und
> Wechsel zu Ident (#563). Offen sind Versuche auf test (#585, #422) und #86. Nicht veröffentlicht.
>
> Stand 30.12.2026 (104): Version 0.14.0: erhöhter Schutz und Rechteverwaltung, Rollenkonzept bis 1.67, Inhalt siehe (101) bis (103). Keine Migration.
> **Bruch** nur für Module mit einem Recht mit `elevated`, das weder Lesen noch Schreiben ist (#296). Nicht auf test ausprobiert: Die fehlenden
> Belege stehen in einem Sammel-Issue im Meilenstein 0.15.0, dazu #86, #422, #549, #554 und #555.
>
> Stand 28.12.2026 (103): Weitere Issues für 0.14.0: Passkey-Protokoll mit Organisation (#529), neue Anmeldung nach dem Ende einer Sitzung über
> Ident (#538, AM35, neues Cookie), Drosselung je Funktion (#525), Kontolöschung in den übrigen Tabellen (#398, Rollenkonzept 1.63, F127),
> Konformitätstest für das Berechtigungsmanifest (#389; Glossary und Registry ohne Abweichung),
> Kennzeichnung von Exportrechten im Manifest (#296, Rollenkonzept 1.64, F128),
> Auskunft mit Plattformrollen und Vorschlägen (#365, Rollenkonzept 1.65, F129),
> Seite «Schulpräsidium» (#422, Rollenkonzept 1.66, F130; Beurteilung der Fachperson offen),
> Meldung beim Wechsel der Einstufung (#297, Rollenkonzept 1.67, F131).
> Keine Migration.
>
> Stand 28.12.2026 (102): Rollenkonzept 1.62 (F126, #552, für 0.14.0): Eigene Rollen unter der Systemadministration erhalten das Recht der
> eingeschränkten Bearbeitung nie über die Zuordnung; Verstösse im Bestand meldet der tägliche Lauf. Keine Migration.
>
> Stand 28.12.2026 (101): Rollenkonzept 1.61 (F125, #429, für 0.14.0): Eigene Rollen folgen bei Enddatum und Funktionstrennung ihrer
> Elternkette, die jährliche Überprüfung zählt erst ab Beginn, Verstösse im Bestand meldet der tägliche Lauf. Keine Migration.
>
> Stand 28.12.2026 (100): 33 offene Issues sind auf die Versionen 0.14.0 bis 0.17.0 verteilt (Übersicht in `docs/UEBERGABE.md`).
> #465, #532 und #546 sind auf Entscheid ohne Beleg auf test geschlossen. Kein Code geändert.
>
> Stand 26.12.2026 (99): Version 0.13.0: Rechteübersicht der Person, Rollen im Modul vergeben, zwei Notfallkonten, Benutzerverwaltung,
> Rollenkonzept bis 1.60. Seit 0.13.0-beta.1 neu: Notfallkonten erhalten auch ohne Ident keine Zuweisung (#544), Module melden eigenen Zugang
> für verantwortliche Personen (#545). Eine Migration, nur für Module mit der Benutzerverwaltung. Fehlende Belege auf test stehen in #546,
> die übrigen Issues im Meilenstein 0.14.0.
>
> Stand 25.12.2026 (98): Vorabversion 0.13.0-beta.1 mit dem Vorbau aus (91) bis (96), zum Prüfen auf test. Eine Migration, nur für Module mit der
> Benutzerverwaltung (#95). Die Wahlen zu AM33, F122 b bis h und #519 sind bestätigt. Offen: Übernahme in den Modulen.
>
> Stand 25.12.2026 (97): Version 0.12.0 freigegeben: Rollen und Konten aus Ident samt Bestandsabgleich, lokale Zuweisungen neben Ident,
> Dienste mit Token von Ident, Rollenkonzept bis 1.54. Der Code ist derselbe wie in 0.12.0-beta.13. Belege auf test, die noch fehlen, stehen
> in #532; die Passkey-Pflicht (#396) wird mit 0.13.0 erprobt.
> Stand 24.12.2026 (96): Rollenkonzept 1.59 (E123, F123): Übertritt nach EduKSX-Architektur I19, Fall A mit Vorschlag und Bestätigung (#527).
> Neuer Geltungsbereich `transition_case`, Schemas auf dem Stand EduKSX-Architektur 3e0dea9. Keine Migration. #528 (Übergabe lokaler Rollen) folgt nach
> der fertigen Ident 0.4.0.
>
> Stand 23.12.2026 (95): Vorbau für 0.13.0: neue Anmeldung nach unvollständiger Abmeldung (#518, AM34), Protokoll zum Lösen bis zum Ende der
> Sperre (#519), Links aus `APP_URL` (#520), Suchmaschinen bei Störung gesperrt (#521). Keine Migration.
>
> Stand 23.12.2026 (94): Vorbau für 0.13.0: Benutzerverwaltung (#95; Rollenkonzept 1.58, E122): Konten ansehen, sperren, zweiten Faktor zurücksetzen.
> Eine Migration, nur für Module mit diesem Zusatz. Offen: Übernahme in den Modulen und Prüfung auf test.
>
> Stand 23.12.2026 (93): Vorbau für 0.13.0: zwei Notfallkonten mit Befehl, Meldung und Systemprüfung (#352, AM33). Umschalten auf `federated` oder
> `mixed` verlangt zwei bereite Konten. Keine Migration. Offen: Übernahme in den Modulen und Prüfung auf test.
>
> Stand 23.12.2026 (92): Vorbau für 0.13.0: Rollen im Modul vergeben, gespeichert in Ident (#509; Rollenkonzept 1.57, E121), Schlüssel
> `assignable_roles`. Schalter lesen `off` und `no` als aus (#512), Bestätigung von Schritt 2
> im Protokoll (#517, AM32). Schemas auf dem Stand EduKSX-Architektur 14dfdb9. Keine Migration. Mit Ident auf test zu erproben, sobald Ident #183 dort läuft.
>
> Stand 23.12.2026 (91): Vorbau für 0.13.0, nicht vor der fertigen 0.12.0 auf `main`: Rechteübersicht der Person (#506; Rollenkonzept 1.55,
> E119), Schlüssel `overview_roles`, Schemas auf dem Stand EduKSX-Architektur 3326a3f; Einstieg in die Rechteverwaltung und leichte Stufe in der
> Oberfläche (#507; 1.56, E120); Kontoauswahl nach einer Abweisung (#508, AM31). Keine Migration.
>
> Stand 24.12.2026 (90): Vorabversion 0.12.0-beta.13 mit #524 (Sitzungen enden beim Zurückspielen vor allen weiteren Schritten). Keine Migration.
> Offen für 0.12.0: #455 auf test, danach Freigabe der fertigen Version.
>
> Stand 23.12.2026 (89): Vorabversion 0.12.0-beta.12 mit den kleinen Punkten aus (88) und Diensten mit Token von Ident: zulässige Organisationen
> (#445), Zugriffe mit Fachrechten einzeln im Protokoll (#446), Form des Tokens (#449), Sperrstand (#454); Rollenkonzept 1.54, E118. Eine
> empfohlene Migration (Index). Offen für 0.12.0: Prüfung auf test.
>
> Stand 23.12.2026 (88): Kleine Punkte der 0.12.0: Bestätigung gilt nur für das eigene Konto (#435), Texte der Auskunft (#441), Sitzungen nach dem
> Zurückspielen (#460), Zeitzone der Fristen (#462), Betriebsumgebung (#463), Organisation der Sitzung (#464). Keine Migration. #484 nach 0.13.0.
>
> Stand 23.12.2026 (87): Vorabversion 0.12.0-beta.11 mit #502 (Bestandsabgleich weckt gesperrte Konten bei `active`, GR11) und #504 (klare
> Meldung, wenn Ident kein Token ausstellt). Keine Migration.
> Offen für 0.12.0: Prüfung auf test.
>
> Stand 23.12.2026 (86): Vorabversion 0.12.0-beta.10 mit #500 (Zugang nach dem Lösen über die Kontoverwaltung, falsch verknüpftes Konto;
> Rollenkonzept 1.53, E117) und E116 zu #497. Eine Migration ist Pflicht. Offen für 0.12.0: Prüfung auf test.
>
> Stand 23.12.2026 (85): Nach der Freigabe einer neuen Verknüpfung gilt nur das bisherige Konto (#497; Rollenkonzept 1.52, E116). Keine
> Migration. Der Weg über die Kontoverwaltung für Konten ohne Passwort ist #500, freigegeben für 0.12.0.
>
> Stand 23.12.2026 (84): Vorabversion 0.12.0-beta.9 mit #497 (kein neues Konto für eine gelöste Identität, weitere Anlässe nach VK14;
> Rollenkonzept 1.51, E115). Zwei Migrationen sind Pflicht. Offen für 0.12.0: Prüfung auf test.
>
> Stand 23.12.2026 (83): Vorabversion 0.12.0-beta.8 mit #493 (Zugangsrolle im Manifest gekennzeichnet; Rollenkonzept 1.50, E114) und #495
> (Bestandsabgleich weckt ruhende Konten). Keine Migration.
>
> Stand 23.12.2026 (82): Vorabversion 0.12.0-beta.7 mit #468 (Rechte aus Ident nur nach der Freigabe der Schule; Rollenkonzept 1.49, E113)
> und #488 (Bestandsabgleich je Konto ohne Organisation, BA17). Eine Migration. Offen für 0.12.0: Prüfung auf test.
>
> Stand 23.12.2026 (81): Vorabversion 0.12.0-beta.6 mit #489 (Konto erst nach einem Hinweis, Name und Adresse in einer zweiten Anfrage;
> Plan OIDC AM24) und #487 (Anmeldung nur mit einer Rolle oder als Installation «nur Anmeldung», Ende der Sitzung bei gewechselter
> Organisation; AM25). Keine Migration. Offen für 0.12.0: #488 und #468.
>
> Stand 23.12.2026 (80): Vorabversion 0.12.0-beta.5 mit den Nachträgen zu Ident (#472, #476, #477, #485; Rollenkonzept 1.48) und dem
> Abmelden ohne aufbewahrte Angaben zur Person (FA8), zum Prüfen auf test.
>
> Stand 23.12.2026 (79): Vorabversion 0.12.0-beta.4 mit der Zugangsrolle (#470) und der wirksamen festen Rolle der Notfallkonten (#481).
>
> Stand 23.12.2026 (78): Zugangsrolle ohne Rechte (#470, Rollenkonzept 1.47) im Test, für 0.12.0.
>
> Stand 23.12.2026 (77): Vorabversion 0.12.0-beta.3 mit #473, #474, #475, #478 und #479 (Befunde aus der Registry) und dem Eintrag
> einer Anmeldung ohne Passkey-Beleg ohne Organisation (#396), zum Prüfen auf test.
>
> Stand 23.12.2026 (76): Vorabversion 0.12.0-beta.2: Manifeststand nur für lokale Rechte (F108 t), Profilangaben für den eigenen Abschluss (#414).
>
> Stand 23.12.2026 (75): Vorabversion 0.12.0-beta.1 mit #396 (Teil Ident), #413, #442, #447 und #455, zum Prüfen auf test.
>
> Stand 23.12.2026 (74): Beim Verknüpfen zeigt die Seite das Konto bei Ident, ab Werk aus (#455, Plan OIDC AM18), im Test; für 0.12.0.
>
> Stand 23.12.2026 (73): Lokale Zuweisungen neben Ident (#442, Rollenkonzept 1.45 und 1.46, für 0.12.0) im Test, mit
> Ruheregister, fester Rolle der Notfallkonten und Prüfung der verantwortlichen Person von Servicekonten; ab Werk aus.
>
> Stand 23.12.2026 (72): Passkey-Pflicht für Konten aus Ident im Test, ab Werk aus (#396 Teil Ident), Stand im Steckbrief
> (#413); für 0.12.0. Offen: Erprobung mit dem Anmeldedienst, lokale Konten und Lernende (mit 0.13.0).
>
> Stand 23.12.2026 (71): Version 0.11.0 freigegeben: Anbindung der Module an Ident, höchstens eine Verknüpfung je Konto und
> Anbieter, Rollenkonzept bis 1.44. Auf test belegt sind #401, #402, #405, #415 und #456; die übrigen Prüfpunkte stehen in #465.
>
> Stand 23.12.2026 (70): Vorabversion 0.11.0-beta.5 mit #453 (höchstens eine Verknüpfung je Konto und Anbieter), #456 (Abmelden
> bei Ident ohne Rückfrage), #458 (Maskierung) und #459 (Protokoll der Bestätigung), zum Prüfen auf test.
>
> Stand 22.12.2026 (69): Vorabversion 0.11.0-beta.4 mit #439 (Organisation bei der Anmeldung über Ident), zum Prüfen auf test.
>
> Stand 22.12.2026 (68): Vorabversion 0.11.0-beta.3 mit #379, #427, #428, #431 und #434, zum Prüfen auf test.
>
> Stand 22.12.2026 (67): Prüfungen nur für die Anzeige stehen nicht mehr als Zugriff im Sicherheitsprotokoll
> (`AccessGates::shows()`, #431, Rollenkonzept 1.44); Rollenkonzept 1.43 zu #428. Im Test, nicht veröffentlicht.
>
> Stand 22.12.2026 (66): Gleiche erlaubte Zugriffe mit fachlichen Plattformrechten stehen je Stunde einmal im
> Sicherheitsprotokoll, mit Anzahl (#379, Rollenkonzept 1.42, E105); im Test, nicht veröffentlicht.
>
> Stand 22.12.2026 (65): Vorabversion 0.11.0-beta.2 mit der Ident-Anbindung der Module (PR 425), zum Prüfen auf test.
>
> Stand 22.12.2026 (64): Ident-Anbindung der Module: Verknüpfen aus «Mein Konto» (#419), Konto mit Profilangaben (#414),
> Abmeldung vom Anbieter (#415), Zugriffstoken für Dienste (#417); nicht veröffentlicht, Erprobung mit Zitadel offen.
>
> Stand 22.12.2026 (63): Vorabversion 0.11.0-beta.1 zum Prüfen von #401, #402 und #405 auf test. Die Änderungen stehen im
> CHANGELOG bis zur finalen Version unter «Unveröffentlicht».
>
> Stand 22.12.2026 (62): Abgekündigte Unix-Zeit beim zweiten Faktor entfernt (#418), erledigt. #409 und #410 sind erledigt.
> Notfallkonten und Benutzerverwaltung folgen mit 0.13.0; für die Prüfung auf test fehlt noch die Freigabe der Beta.
>
> Stand 22.12.2026 (61): Nicht verwendete Refresh-Tokens von Ident werden auch in Randfällen widerrufen (#409), und ein
> zweiter Halt behält die Vormerkung zum Leeren (#410), beides im Test.
>
> Stand 22.12.2026 (60): Lücken im Sicherheitsprotokoll bei anderer Reihenfolge der Migrationen geschlossen (#404), nicht
> verwendete Refresh-Tokens von Ident werden widerrufen (#405), beides im Test. Folgepunkte: #409, #410 (Stand 61).
>
> Stand 22.12.2026 (59): Zweiter Faktor von Ident über `amr` statt `acr` im Test (#402, KONZEPT-ANMELDUNG §4); Beleg für
> eine Anmeldung mit Passkey vorbereitet, die Pflicht folgt mit #396. Offen: Erprobung auf test.
>
> Stand 22.12.2026 (58): Geplante Befehle mit Schalter brechen nicht mehr ab, auch die Löschläufe (#401), im Test.
> #380, #393, #394 und #395 sind erledigt und geschlossen.
>
> Stand 22.12.2026 (57): `SpamGuard` nimmt das leere Honeypot-Feld auch als `null` an (#380), erledigt. Nachtlauf wieder
> grün (#395, #394; behoben mit PR #399), Konformität mit dem Blueprint ohne Abweichung (#393).
>
> Stand 21.12.2026 (56): Zugangscode aus dem Brief nur mit Einmalcode je Sitzung im Test (#391, Rollenkonzept 1.41,
> E103; Architektur RO21 b): `GuestAccess::verifyAccessCode()` und `redeem(..., $challenge)`, Sperre für beide Codes.
> Nicht rückführbare Referenz nach der Kontolöschung im Test (#397, E104, F104; F39, F57; Architektur RO22):
> `Access\AccountReferences`, Referenzen im Sicherheitsprotokoll mit Salz je Eintrag. Offen: Kanal, Kontaktdaten und
> Kanal E-Mail oder SMS, eine Adresse je Zugang im Modul, ohne beides Einmalcode der Verwaltung (E103 b, e, f). Offen: F104 c.
>
> Stand 19.12.2026 (55): Eingeschränkte Bearbeitung, Protokoll im Test (#373, #372, Rollenkonzept 1.40, F103;
> Architektur DB-E33, DB-E34, A7a Regel 10): abgewiesene Schreibversuche als `access.processing.write_refused`,
> Datensatz-Referenz als leerbare Angabe mit Verweis mit Salz, geleert beim Löschen des Datensatzes. Offen: F103 d.
>
> Stand 18.12.2026 (54): Eingeschränkte Bearbeitung, offene Punkte aus der Umsetzung entschieden (#346, Rollenkonzept
> 1.38, E101, F101; Architektur DB-E31 bis DB-E33): Konformitätstest mit Kopfzeilen, «nur Schreibrecht» und
> Sammelaufruf im Test; Leeren der Datensatz-Referenz (#372) und Protokoll des abgewiesenen Schreibversuchs (#373) offen.
>
> Stand 18.12.2026 (53): Halt und eingeschränkte Bearbeitung im Betrieb mit Ident im Test (#320, #339, Rollenkonzept
> 1.39, E102, F102): Claim der Anfrage, Kennung zeichengenau, Schulpräsidium beim Halt in beiden Betriebsarten,
> Besetzung als Stufe aus Ident (`access/staffing`). Offen: O29, O30; E102 h entschieden (über die Zuordnung, mit Warnung).
>
> Stand 18.12.2026 (52): Sperrfrist des Schulpräsidiums erkennt weitere Entzugswege im Test (#340, Rollenkonzept 1.37,
> F100): abgelöste Manifest-Freigaben, Wechsel des Schalters der Zuordnung, Änderung der Rechte im Manifest, Ablauf
> einer Zuweisung; `superseded_at`; Unix-Zeit für den zweiten Faktor abgekündigt (entfällt mit 0.11.0).
>
> Stand 18.12.2026 (51): Sicherheitsprotokoll der Plattform mit festen Rechten des Core im Test (#343, Architektur RO16):
> Rolle «Informationssicherheit der Plattform», Zweck und Geschäftsnummer, Funktionstrennung mit Karenz, Auskunft zu
> zweit; ab Werk aus bis zur Klärung (PP12).
>
> Stand 18.12.2026 (50): Rollenkonzept Version 1.33 (E95, #333): Plattformrecht für das Sicherheitsprotokoll ohne
> Organisation entschieden (feste Rechte, eigene Plattformrolle, Trennung vom Betrieb); Folgenabschätzung ergänzt
> (Risiken 35 bis 40). Umsetzung in #343 (F96, Version 1.34). Der Sammel-PR enthält auch die Versionen 1.34 bis
> 1.36 (F96, F98, E100/F99).
>
> Stand 18.12.2026 (49): Rollenkonzept Version 1.32 (E93, #330): offene Punkte der eingeschränkten Bearbeitung
> entschieden (Reihenfolge der Prüfung, gestufte Fristen, Schulpräsidium mit Ident); Folgenabschätzung ergänzt
> (Risiken 29 bis 34). Umsetzung offen in #338 und #339.
>
> Stand 18.12.2026 (48): Seite «Plattformbetrieb» ohne Organisation erreichbar, abgewiesene Aufrufe je Zeitfenster
> zusammengefasst (#334, Entscheide zu F86 b, d, e) im Test. Rollenkonzept Version 1.31 (E91, F91).
>
> Stand 18.12.2026 (47): Passkeys im Test (#351, KONZEPT-ANMELDUNG §3a, Plan Core 86 Paket B): `Auth\Passkeys` mit
> Tabelle `auth_passkeys`, Anmeldung ohne Passwort, zweiter Faktor, Step-up; Bibliothek `web-auth/webauthn-lib` optional.
>
> Stand 18.12.2026 (46): Berechtigungsmanifest nach Schema 2 im Steckbrief als `access` (#344, E24) für das Register
> der Rechte in Ident (#36). Schema-Kopie aus EduKSX-Architektur main (PR 268, e528d70).
>
> Stand 18.12.2026 (45): Bestandsabgleich mit Ident im Test (#310, KONZEPT-BESTANDSABGLEICH): `eduksx:bestandsabgleich`,
> zwei Schritte, Notbremse, Stand-Kennung, Pflichtlauf nach dem Zurückspielen; ab Werk aus, Löschung bei `unknown`
> zusätzlich ausgeschaltet bis zur Klärung der Subjekte.
>
> Stand 18.12.2026 (44): Helfer für `robots.txt`, `sitemap.xml` und `X-Robots-Tag` im Test (#209, Architektur #177
> S5/S6): `Http\SearchIndex`, ab Werk aus. Die Registry baut ihn noch selbst; Umstieg in EduKSX-Registry #394.
>
> Stand 18.12.2026 (43): Fachliche Plattformrollen in der leichten Stufe im Test (#326): Kennzeichnung im Manifest
> (`functional_platform_roles`), Vergabe ohne zweite Person (`PlatformAssignments::grant()`), Sichtung durch den
> Plattformbetrieb (`sight()`). Rollenkonzept Version 1.28 (E87–E89, F88).
>
> Stand 18.12.2026 (42): Seiten «Plattformbetrieb» und «Vorschläge» der gemeinsamen Rechteverwaltung im Test (#321):
> Der Core prüft den frischen zweiten Faktor für Plattformrollen selbst. Rollenkonzept Version 1.27 (F86).
>
> Stand 18.12.2026 (41): Eingeschränkte Bearbeitung (`Access\ProcessingRestrictions`, Recht `<ressource>.restrict_processing`)
> im Test (#318, E84, F87); Rollenkonzept Version 1.26 (E84 h, Verweise F83 a/c auf Ident #93). Weg über das Schulpräsidium
> mit Ident und Halt im Betrieb mit Ident (#320): offen.
>
> Stand 18.12.2026 (40): Lernende vorerst ohne Zugang ohne Konto (E80, #314); erlaubte Zugriffe mit `sensitive`-Rechten
> 5 Jahre im Sicherheitsprotokoll (`access.decision.sensitive`, E81, #315).
>
> Stand 18.12.2026 (39): Plattformrollen im lokalen Betrieb (`Access\PlatformAssignments`, `LocalClaim::forPlatform()`),
> Übernahme bestehender Rollen als Vorschlag (`Access\RoleProposals`) und Anleitung für Module im Test (#292,
> EduKSX-Architektur #254); Rollenkonzept Version 1.25 (E82, E83). Seite für den Plattformbetrieb und die Vorschläge: offen.
>
> Stand 18.12.2026 (38): Rollenkonzept Version 1.24 (E79–E81, E84; #195, #293, #303): Schlussprüfung des ganzen Konzepts
> eingearbeitet, E77 nachgeführt; offene Punkte daraus in «Entscheide 1.24».
>
> Stand 18.12.2026 (37): Eigenschaft `elevated` im Code (#282, E77): Manifest prüft die feste Kombination und das
> Grundrecht, Prüfung verlangt zweiten Faktor, Grundrecht und Referenzen der Datensätze; Protokoll, Matrix, Inspektor.
>
> Stand 18.12.2026 (36): Sicherheitsprotokoll: Frist ab dem Ende auch für Zuordnung, Stand des Manifests und eigene
> Rolle (#287); Einträge zu einem Halt bleiben bis zu dessen Ende und danach 12 Monate (EduKSX-Architektur #250).
>
> Stand 18.12.2026 (35): Rollenkonzept Version 1.22 (E77, #211): Feldgruppe «erhöhter Schutz» mit der Eigenschaft
> `elevated` im Berechtigungsmanifest; nur Konzept, Umsetzung im Code mit #282 (`triage`).
>
> Stand 18.12.2026 (34): Sicherheitsprotokoll, letzter Teil (#188): Halt mit eigenem Recht `access.audit.hold` und
> Bestätigung durch eine zweite Person, Seite «Halt» der Rechteverwaltung; Rollenkonzept Version 1.21 (E76, F83).
>
> Stand 18.12.2026 (30): Unterlagen für die Vorabkontrolle als Entwurf (#244, `docs/vorabkontrolle/`): Formular,
> ISDS-Konzept, Fragen an die Datenschutzbeauftragte; gemeinsam für Ident und Rollenmodell.
>
> Stand 18.12.2026 (3): Rollenkonzept Version 1.9 (E56–E58) nach der Datenschutzprüfung zu Claim, Sperrstand und
> Abruf; im Core umgesetzt (Gastsitzung, Konfigurationsversion, Bereinigung des Sperrstands).
>
> Stand 18.12.2026 (31): Sicherheitsprotokoll, dritter Teil (#188): Lesen, Auskunft, Export mit eigenem Recht,
> Zugriffsentscheide im Protokoll; Etappe 2c in `umgesetzt` (#157).
>
> Stand 18.12.2026 (30): Sicherheitsprotokoll, zweiter Teil (#188): Fristen je Kategorie, leere Hülle, Halt auf
> Auswahl, Löschnachweis (F76–F80).
>
> Stand 18.12.2026 (29): Gemeinsame Rechteverwaltung, fünfter Teil (#154): jährliche Überprüfung und Export der Matrix.
>
> Stand 18.12.2026 (28): Gemeinsame Rechteverwaltung, vierter Teil (#154): Seite «Rechte-Inspektor» und Kontosperre.
>
> Stand 18.12.2026 (27): Gemeinsame Rechteverwaltung, zweiter und dritter Teil (#154): Seiten für die eigenen Rollen
> der Schule und für Zuweisungen (Konto nachschlagen, erfassen, genehmigen, sperren, entziehen).
>
> Stand 18.12.2026 (26): Gemeinsame Rechteverwaltung, erster Teil (#154): Seiten für Matrix und Zuordnung aus dem
> Core (`Access\AccessAdmin`).
>
> Stand 18.12.2026 (25): Lebenszyklus eigener Rollen (#153): Entwurf, Ablösen, geführte Migration, Wirkung vor dem
> Aufheben einer Rollensperre, vorbereitete Kombinationsverbote (`Access\CustomRoles`, `Access\AccessLocks`).
>
> Stand 18.12.2026 (24): Rechte-Inspektor und Vorschau der betroffenen Konten im lokalen Betrieb (#152,
> `Access\AccessInspector`).
>
> Stand 18.12.2026 (23): Datenschutzprüfung der Etappe 2c: «unbedenklich mit Auflagen»; Auflagen im Code
> eingearbeitet (F55), fünf Punkte offen für den Entscheid (F56–F60).
>
> Stand 18.12.2026 (22): Etappe 2c, sechster Teil (#157): Vorlage der Zuordnung und Elternrollen des Katalogs
> gehören zum freigegebenen Stand; geerbte Rechte eines Updates warten auf die Freigabe (R11, E74).
>
> Stand 18.12.2026 (21): Etappe 2c, fünfter Teil (#157): Rollen-Rechte-Matrix je Organisation (`Access\MatrixExport`)
> und Deaktivierung des Moduls je Organisation (`AccessLocks::suspendModule()`).
>
> Stand 18.12.2026 (20): Etappe 2c, vierter Teil (#157): eigene Rollen der Schule (`Access\CustomRoles`),
> lokal anlegen, zuordnen, sperren, archivieren.
>
> Stand 18.12.2026 (19): Sicherheitsprotokoll, erster Teil (#188): Ziel und Ergebnis je Eintrag
> (`SecurityLog::step()`, Hash-Version 2), `Actor::console()`.
>
> Stand 18.12.2026 (18): Etappe 2c, dritter Teil (#157): freigegebener Stand des Manifests je Organisation
> (`Access\ManifestReleases`), neue Rechte eines Updates wirken erst nach Freigabe.
>
> Stand 18.12.2026 (17): Etappe 2c, zweiter Teil (#157): `Access\RoleMappings` (Versionen der Zuordnung je
> Organisation, Freigabe und Veröffentlichung, Tabelle `access_mappings`).
>
> Stand 18.12.2026 (16): Etappe 2c, erster Teil (#157): `Access\RoleMapping` (anpassbare Zuordnung als reine Regeln,
> Wirkungsanalyse).
>
> Stand 18.12.2026 (15): Etappe 2b, achter Teil (#156): Auflagen der Datenschutzprüfung zum Abschluss eingearbeitet
> (F34–F39), `Assignments::prune()` nach E40; Etappe 2b im Regelnachweis als umgesetzt.
>
> Stand 18.12.2026 (14): Etappe 2b, siebter Teil (#156): lokale Herkunft (`LocalClaim::origin()`); `AccessOrigin`
> arbeitet damit auch ohne Ident.
>
> Stand 18.12.2026 (13): Etappe 2b, sechster Teil (#156): sensible Zuweisungen aus dem Manifest (E43) und Delegation
> durch die Inhaberin bzw. den Inhaber (`Assignments::delegate()`, E73, am 18.12.2026 bestätigt).
>
> Stand 18.12.2026 (12): Etappe 2b, fünfter Teil (#156): Rollen und Konten lokal sperren (`Access\AccessLocks`) und
> Überprüfung zum Schuljahreswechsel (`Access\AssignmentReview`, täglicher Lauf `eduksx:zuweisungen-pruefen`).
>
> Stand 18.12.2026 (11): Etappe 2b, vierter Teil (#156): lokaler Claim aus Zuweisungen (`Access\LocalClaim`); Module
> ohne Ident prüfen damit Rechte über `AccessCheck` und die Gates.
>
> Stand 18.12.2026 (12): Etappe 5 im Test (#149): Zugang ohne Konto (`Access\GuestAccess`, `Access\GuestSession`),
> Konzept 1.17 (E70, E71). Folgenabschätzung zum Rollenmodell im Test (#176).
>
> Stand 18.12.2026 (10): Etappe 2b, dritter Teil (#156): Vergabebefugnis (`Access\GrantAuthority`,
> `Access\AccessAdministration`), Befehl `eduksx:erster-admin`.
>
> Stand 18.12.2026 (9): Etappe 2b, zweiter Teil (#156): lokale Zuweisungen gespeichert (`Access\Assignments`, Tabelle
> `access_assignments`) mit Antrag, Genehmigung, Sperre und Entzug.
>
> Stand 18.12.2026 (8): Etappe 2a im Test (#148, #159). Etappe 2b begonnen (#156): Regeln der lokalen Vergabe
> (`Access\Assignment`, `Access\AssignmentRules`).
>
> Stand 18.12.2026 (7): Protokollpflicht in der Zugriffsprüfung (`Access\AccessAudit`, E68); Freigabe nur bei der
> Zuweisung (E67); Konzept 1.15.
>
> Stand 18.12.2026 (6): Herkunft (`Access\AccessOrigin`) nach der Datenschutzprüfung geschärft: vorgehalten werden
> nur die Geltungsbereiche, jeder Treffer wird erneut geprüft, eigener Cache-Store wählbar.
>
> Stand 18.12.2026 (5): Etappe 2a (#148, #159): Herkunft einer Zuweisung mit kurzem Zwischenspeicher
> (`Access\AccessOrigin`, E53); Plattformkontext geschärft (E63–E65, Konzept 1.13).
>
> Stand 18.12.2026 (4): Etappe 2a, Plattformkontext (#148, #159): eigener Claim `eduksx_platform`
> (`Access\PlatformClaim`), Sperrstand der Plattform je Modul, Prüfung je Kontext (R45, E61, E62).
>
> Stand 18.12.2026 (3): Etappe 2a, fünfter Teil (#148): Gates von Laravel für Schema 2 (`Access\AccessGates`,
> `AccessScoped`); Akteur und Step-up aus dem Token, lokaler Betrieb in Produktion nur bestätigt (E59, E60).
>
> Stand 18.12.2026 (2): Etappe 2a (#159): Abruf bei Ident (`Access\IdentAccessClient`, Abgleich jede Minute,
> Herkunft einer Zuweisung). Die Gegenstelle in Ident gibt es noch nicht.
>
> Stand 18.12.2026 (2): Etappe 2a, vierter Teil (#148): einheitliche Zugriffsprüfung aus Claim, Sperrstand und
> Manifest (`Access\AccessCheck`, `AccessRequest`, `AccessDecision`, `AccessResolver`). Noch nicht an die Gates und
> die Anmeldung angeschlossen.
>
> Stand 18.12.2026 (1): Etappe 2a, dritter Teil (#148): lokaler Sperr- und Sicherheitsversionsstand
> (`Access\AccessState`, Tabellen `access_states`, `access_state_entries`), als Zusatzbereich aus. Abruf bei Ident
> und Anschluss an die Zugriffsprüfung folgen.
>
> Stand 17.12.2026 (7): Etappe 2a, zweiter Teil (#148, #159): Schemas `spec/v2` übernommen (`Schemas::VERSIONS`),
> Claim `eduksx_roles` v2 wird gelesen und geprüft (`Access\RoleClaim`). Noch nicht an die Zugriffsprüfung
> angeschlossen; Sperr- und Sicherheitsversionsstand folgt.
>
> Stand 17.12.2026 (6): Rollenkonzept Version 1.8: Abschnitt «Abgrenzung Ident und Core» mit E52–E55 (Meldung und
> Abgleich des Sperrstands, Herkunft und Verweise, erster Organisations-Admin, Oberfläche als ein Baustein) und Version
> 1.7 mit dem Glossary als Etappe 6b (E51). Nur Doku.
>
> Stand 17.12.2026 (5): Version 0.9.0 in Arbeit, alle offenen Issues im Meilenstein. Etappe 2a (#148), erster Teil:
> Katalog der Funktionsrollen, Typen der Geltungsbereiche und Prüfung des Manifests nach Schema 2; durchgesetzt wird
> Schema 2 noch nicht, das bisherige Modell gilt unverändert. `tests.yml` überspringt reine Doku-Änderungen (#178).
>
> Stand 17.12.2026 (4): Rollenkonzept Version 1.6 (#172): Auflagen aus der Datenschutzprüfung zu Version 1.4 als
> E42–E50 eingearbeitet. Erneute Prüfung durch den privacy-reviewer vor Etappe 2a. Nur Doku.
>
> Stand 17.12.2026 (3): Rollenkonzept Version 1.5 (#171): Aufbewahrung je Protokollkategorie (E40), Plattformrollen
> (E41), Stand IDG; Datenschutzprüfung zu 1.4 «unbedenklich mit Auflagen» (#172). Nur Doku.
>
> Stand 17.12.2026 (2): Rollenkonzept Version 1.4 (#147): Entscheide E31–E39 aus der Zweitmeinung (Gremien-Schlüssel
> auf `_member`, Schemaversion und Übergang für bestehende Module, Protokollumfang, Wertelisten und Geltungsbereiche
> mit Schlüssel, Quelle der Geltungsbereiche, keine Selbstzuweisung, letzter Admin, `delegated` im Claim, Freigabe von
> Updates). Offene Einzelheiten stehen in der Tabelle «Offen je Etappe». Nur Doku.
>
> Stand 17.12.2026: Rollenkonzept Version 1.3 (#147): Entscheide E21–E30 aus dem Review (RO1 entfällt, Token je Modul
> und Organisation, Ident als Register der Rechte im Plattformbetrieb, erster Organisations-Admin, genehmigende Stelle,
> Vorlage `access.*`, versäumte Überprüfung, Edulog ohne Geltungsbereich, Stellvertretung). Nur Doku.
>
> Stand 17.12.2026: Empfang von Plattform-Ereignissen verlangt genannte Absender (#158, im PR): ohne
> `EDUKSX_EVENTS_SOURCES` wird jedes Ereignis abgewiesen, `*` lässt ausdrücklich alle zu; die Mindestlänge des
> Schlüssels gilt auch beim Prüfen. **Übernahme nötig** in den Modulen beim nächsten Core-Update.
>
> Stand 16.12.2026: Rollen- und Berechtigungskonzept beschlossen und als `docs/KONZEPT-ROLLEN.md` festgeschrieben
> (#147, Etappe 1; Version 1.2 mit technischen Sicherheitspräzisierungen R1–R45; unveränderter Katalog).
> Vergabe/Delegation, Mandanten- und Plattformtrennung, Sperrung, Claim und Entzug, atomare Freigaben, Abfrage-
> und Audit-Sicherheit sowie Testfälle sind konkretisiert; Sicherheitsgrundlogik in Etappen 2/3. Nur Doku.
> Folge-Etappen freigegeben (`_1 bereit`):
> Core #148 (Katalog, Prüfung mit Geltungsbereich) und #149 (Zugang ohne Konto), Ident #36–#38, Registry #322;
> Core #152–#154 (Inspektor, Lebenszyklus, gemeinsame Rechteverwaltung).
>
> Stand 10.12.2026: Übersicht der Core-Versionen in den Modulen (#140): Liste `.github/module.json`, Workflow
> `module-versionen` (montags, bei Releases, von Hand), Steckbrief mit `standards.core`. Teil des Plans «Core-Updates per
> Renovate»: seit 22.12.2026 durch Dependabot ersetzt (Blueprint #223); Modulliste mit allen 13 Modulen seit #664.
>
> Stand 07.12.2026 (18:30): Testhost für die Test-UI (#108) im PR: `testplattform.sh ui` startet Core mit Testwerten auf
> 127.0.0.1:8000; die Test-UI liegt in EduKSX-UI (#129, Seite «Core › E-Mail-Versand»). Dabei gefunden: Testmail über
> eine inaktive Verbindung schlug fehl, behoben in #109 (Entscheid: Testmail auch für inaktive).
>
> Stand 07.12.2026: Meilenstein 0.7.0 «E-Mail-Versand» umgesetzt und gemergt (unveröffentlicht, Release nach Freigabe):
> Verbindungen mit Standard und aktiv/inaktiv (#88), SMTP und Testmail (#89), Signatur und Antwortadresse (#90),
> Microsoft 365 über Graph (#91), Google Workspace über die Gmail-API (#92); dazu der Fix aus PR 84 (#63) und die
> Testsuite für alle Bausteine (#99, `docs/TESTEN.md`): Suiten je Bereich, Bausteinmatrix, Testdienste in Docker,
> Nachtlauf mit echten Anbietern, Infection und den Modulen.
>
> Stand 06.12.2026 (2): Meilenstein 0.6.0 «Standards und Qualität» umgesetzt und gemergt (unveröffentlicht):
> `eduksx:module-init` (#63), DB-Standard 1.5 mit Codelisten, Pflichtspalten, Stufe Kanton ZH, Archivangebot und
> deutschen Beschreibungen (#62), ci:check mit PHPStan Stufe 8 und Abdeckung 80 % (#61, gemessen 91.8 %),
> Notfallzugriff (#66).
>
> Stand 06.12.2026: Release 0.5.0 «Konten und Zugang»: erlaubte E-Mail-Domains (#55), Mail-Protokoll (#53), Super-Admin
> ohne `*_sensitive` (#52), Servicekonten (#51), Step-up (#50), Vier-Augen-Vergabe (#49).
>
> Stand 26.11.2026: Release 0.3.0 – Stack PHP 8.5 (#29) und die Bausteine Einstellungen (#31), Protokollierung
> (#33, #35) und Sicherheitsprotokoll (#36). Release 0.4.0: Rechte und Rollen (#39), Anmeldung Stufe 1 (#41), Text mit
> Muster in den Einstellungen (#44). Als Nächstes aus #28: ci:check nach KONZEPT-QUALITAET, DB 1.4/1.5, eduksx:module-init;
> Core 0.3 (OIDC, Token-Prüfung, Standardtabellen) nach dem Zitadel-PoC (EduKSX-Architektur #36). Module:
> [EduKSX-Glossary](https://github.com/MarkusKeller8200/EduKSX-Glossary) und
> [EduKSX-Ident](https://github.com/MarkusKeller8200/EduKSX-Ident) (Ident #8–#13).

## Umgesetzt

| Bereich | Stand | Seit Version | Konzept |
|---|---|---|---|
| Grundgerüst Paket | im Beta-Test | 0.1.0 | EduKSX-Architektur `docs/KONZEPT-CORE.md` |
| Registrierung mit Einladung und Freigabe (`Accounts\AccountRequests`, `eduksx:kontoanfragen`, #354) | im Test | unveröffentlicht | EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3b |
| Bestandsabgleich mit Ident (`Events\IdentReconciliation`, `eduksx:bestandsabgleich`, #310) | im Test | unveröffentlicht | EduKSX-Architektur `docs/KONZEPT-BESTANDSABGLEICH.md` |
| HTTP-Basis (problem+json, Request-ID, Kopfzeilen, Abruflimit) | im Beta-Test | 0.1.0 | API-Standard A6, C5–C7 |
| DB-Basis (StrictSchema, lock_version) | im Beta-Test | 0.1.0 | DB-Standard A4, A6 |
| Listen (Cursor, ETag, CORS) | im Beta-Test | 0.1.0 | API-Standard A5, B2, B5, C6 |
| Prüfungen (Spectral-Regelsatz, Konformitätstest) | im Beta-Test | 0.1.0 | API-Standard D3, D8; DB E5 |
| Steckbrief und /health (#13) | veröffentlicht | 0.2.0 | Plattform S5 |
| /metrics im Textformat von Prometheus (#161) | umgesetzt, unveröffentlicht | – | Plattform S5, Qualität § 5 |
| Empfang S4-Ereignisse, Signer, CloudEvent (#14) | veröffentlicht | 0.2.0 | Plattform S4, SP6 |
| Historie data_changes mit Datenklassen (#15) | veröffentlicht | 0.2.0 | DB-Standard A7, B2 |
| Plattform-Schemas aus spec/ (#16) | veröffentlicht | 0.2.0 | Core C11 |
| Einstellungen und Feature-Schalter (#31) | im Beta-Test | 0.3.0 | KONZEPT-STACK ST5 |
| Protokollierung: JSON, Maskierung, traceparent (#33) | im Beta-Test | 0.3.0 | KONZEPT-PROTOKOLLIERUNG §6, §7 |
| Befristetes Debug je Organisation, Protokollpaket (#35) | im Beta-Test | 0.3.0 | KONZEPT-PROTOKOLLIERUNG §5, §9 |
| Sicherheitsprotokoll, hash-verkettet (#36) | im Beta-Test | 0.3.0 | DB-Standard A7, DB-E7 |
| Rechte und Rollen, Matrix eduksx:rollen-rechte (#39) | im Beta-Test | 0.4.0 | KONZEPT-ROLLEN RO1, RO2, §8 |
| Anmeldung Stufe 1: TOTP, Codes, Passwortregeln, Versuche, Sitzung (#41) | im Beta-Test | 0.4.0 | KONZEPT-ANMELDUNG §3, AN5 |
| Erlaubte E-Mail-Domains `accounts.allowed_domains` (#55) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN (Registry) |
| Mail-Protokoll ohne Inhalt (#53) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD11 |
| Super-Admin ohne `*_sensitive` (#52) | im Beta-Test | 0.5.0 | KONZEPT-ROLLEN RO3, ADMIN AD9 |
| Servicekonten (#51) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD16 |
| Step-up mit TOTP (#50, optional) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD8 |
| Vier-Augen-Vergabe sensibler Rollen (#49, optional) | im Beta-Test | 0.5.0 | KONZEPT-ADMIN AD6/AD7, U32 |
| Modul-Grundgerüst `eduksx:module-init` (#63) | gemergt, unveröffentlicht | – | KONZEPT-MODULVORLAGE 4.2 |
| Codelisten Sprachen, Schulstufen, Zyklen, Kantone (#62) | gemergt, unveröffentlicht | – | DB-Standard E4, DB-E17 |
| Pflichtspalten je Tabellenart im Konformitätstest (#62) | gemergt, unveröffentlicht | – | DB-Standard A3a, DB-E14 |
| Stufe Kanton ZH, `classification` im Steckbrief (#62) | gemergt, unveröffentlicht | – | DB-Standard B2, DB-E19 |
| Archivangebot «anbieten, dann löschen» (#62) | gemergt, unveröffentlicht | – | DB-Standard B3, DB-E20 |
| Deutsche Beschreibungen, DB-Standard 1.5 mit Versionsbindung (#62) | gemergt, unveröffentlicht | – | DB-Standard A8, E5 |
| ci:check: PHPStan Stufe 8, Abdeckung 80 % (#61) | gemergt, unveröffentlicht | – | KONZEPT-QUALITAET QZ3 |
| Notfallzugriff auf `*_sensitive` (#66) | veröffentlicht, veraltet ab Rollenmodell | 0.6.0 | KONZEPT-ROLLEN RO3 |
| Notfallzugriff im neuen Rollenmodell mit Meldung und Sichtung (`Access\EmergencyGrants`, #316) | in Arbeit | 0.9.0 | KONZEPT-ROLLEN R8, E42, E79, F90 |
| E-Mail-Versand: Verbindungen, Standard, aktiv/inaktiv, verschlüsselte Zugangsdaten (#88) | gemergt, unveröffentlicht | – | Issue #85 |
| E-Mail-Versand: SMTP, Vorlagen, Testmail je Verbindung (#89) | gemergt, unveröffentlicht | – | Issue #85, Glossary #219, #40 |
| E-Mail-Versand: Signatur (Text/HTML) und Antwortadresse (#90) | gemergt, unveröffentlicht | – | Issue #85 |
| E-Mail-Versand: Microsoft 365 über Graph mit OAuth (#91) | gemergt, unveröffentlicht | – | Issue #85 |
| E-Mail-Versand: Google Workspace über Gmail-API mit OAuth (#92) | gemergt, unveröffentlicht | – | Issue #85 |
| Testsuite: Suiten je Bereich, Bausteinmatrix, Abdeckung und MSI je Bereich, Testdienste, Nachtlauf (#99) | gemergt, unveröffentlicht | – | Issue #99, `docs/TESTEN.md` |
| Löschregister ausserhalb der DB, verschlüsselt und verkettet (#276) | gemergt, unveröffentlicht | – | DB-Standard B3, KONZEPT-DATENSICHERUNG SI15, SI16 |
| Sicherungen: Liste, Schalter, Systemprüfung (#277) | gemergt, unveröffentlicht | – | KONZEPT-DATENSICHERUNG SI1, SI9, SI14 |
| Sicherungen: verschlüsselter Dump mit öffentlichem Schlüssel (#278) | gemergt, unveröffentlicht | – | KONZEPT-DATENSICHERUNG SI3, SI6 |
| Sicherungen: Wiederherstellen per Befehl, Sperren und Löschregister bleiben wirksam (#281) | gemergt, unveröffentlicht | – | KONZEPT-DATENSICHERUNG SI15–SI18 |
| Sicherungen: Download nur für den Umzug, einmaliger Link (#280) | gemergt, unveröffentlicht | – | KONZEPT-DATENSICHERUNG SI10 |
| Nachtrag DSFA/ISDS und Regel für Kopien (#279) | gemergt, unveröffentlicht | – | KONZEPT-DATENSICHERUNG, Vorabkontrolle F4 |

## Offen bzw. geplant

- Release 0.7.0 nach Freigabe durch Markus (Entscheid 07.12.2026: erst auf Rückmeldung)
- Testsuite (#99): Testkonten für `extern` (Microsoft-365-Testmandant, Google-Workspace-Testdomain) in der Umgebung
  `test-extern` eintragen; MSI-Grenzen nach dem ersten Nachtlauf prüfen; Testumgebung für Module (module-init) offen
- E-Mail-Versand, Folge-Issues nach Freigabe: Formular in `@eduksx/ui`, Glossary und Registry (#107/#108) umstellen;
  Ideen aus #85 (Zweck je Verbindung, Failover, je Organisation, Ablauf des Client-Secrets, DNS-Prüfung SPF/DKIM/DMARC,
  `/health` «mail») sind noch nicht umgesetzt
- Glossary und Registry auf die Bausteine aus 0.5.0 und 0.6.0 umstellen (DB-Standard 1.5
  übernehmen: `eduksx.manifest.standards`, TableKinds, Descriptions, `classification`; Matrix neu erzeugen)
- Tabellen von Core nach A3a angleichen (heute in `TableKinds::CORE` ausgenommen), braucht Migrationen in den Modulen
- Archivangebot: Fristen und Zuständigkeit je Unterlagenart ZU PRÜFEN (#22, Architektur); eCH-0160 erst auf Verlangen
- 0.1.0, 0.1.1 und 0.2.0 veröffentlicht; Meilenstein 0.2.0 geschlossen
- Lizenz der Schemas geklärt: `spec/` steht zusätzlich unter MIT (Architektur PR #56)
- Core 0.3 (nach PoC #36): OIDC-Client und Abmelden, JWT-/Scope-Prüfung, Standardtabellen (C7); Ausnahmeregister im Konformitätstest
  (Nachtrag 17.12.2026: 0.3 erschien ohne OIDC-Client; der Plan dazu steht in
  [PLAN-OIDC-CLIENT-2026-12.md](PLAN-OIDC-CLIENT-2026-12.md), #162. Berichtigt 18.12.2026: Der OIDC-Client entsteht
  in 0.9.0 als Baustein `Federation`, Etappen #216 bis #220. Status: In Arbeit)

## Technik

- Namensraum `EduKSX\Core\`, Quellcode in `src/`, Konfiguration `config/eduksx.php`, Tests in `tests/` (Testbench).
- Prüfen: `composer ci:check` (Version, Schemas, Pint, PHPStan Stufe 8 mit Larastan, Tests mit Abdeckung ≥ 80 % über `bin/eduksx-coverage`; ohne pcov lokal ohne Abdeckung); PostgreSQL: `DB_CONNECTION=pgsql composer test`. Workflow `tests` (PHP 8.5 × SQLite/PostgreSQL 18).
- Öffentliche Schnittstelle (#164, gemergt, unveröffentlicht): Stufe je Klasse (`@api`, `@experimental`, `@internal`), `composer schnittstelle:check` vergleicht stabile Klassen mit dem letzten Release; Nachtlauf mit den niedrigsten erlaubten Abhängigkeiten.
