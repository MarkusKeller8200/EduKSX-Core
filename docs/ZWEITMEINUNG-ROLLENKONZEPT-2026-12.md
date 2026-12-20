# Zweitmeinung Rollenkonzept 1.3 (Core #147)

Erstellt: 17.12.2026 · Stand der Status: 20.12.2026 · Verantwortlich: Markus Keller · Status: **PRÜFBERICHT** – keine Konzeptänderung; die Entscheide stehen in `docs/KONZEPT-ROLLEN.md` (EduKSX-Core).

> **Gekürzte Fassung.** Dieses Repository ist öffentlich. Einzelheiten aus den Datenschutzprüfungen stehen deshalb nicht hier, sondern im vollständigen Bericht bei Projektverantwortliche:r.

## Urteil

**Das Modell trägt und kann finalisiert werden, sobald neun Punkte entschieden und fünf Widersprüche zu anderen Dokumenten bereinigt sind.** Die Kette Zuweisung → Funktionsrolle → Modulrolle → Recht, die Trennung von Verwalten und Bearbeiten und die Regeln zum Entzug sind in sich schlüssig. Die Zahlen im Katalog stimmen (101 Einträge, 84 zuweisbar, 30 optional, jede Elternrolle existiert).

Die offenen Punkte sind keine Grundsatzfragen. Sie betreffen Stellen, an denen Etappe 2a (#148) ohne Entscheid raten müsste oder an denen zwei Aussagen des Konzepts sich widersprechen. Drei davon sind dringlich:

- **Schlüssel im Katalog:** Sie sind ab der ersten Auslieferung unveränderlich. Rund ein Dutzend verletzt die eigene Regel S7.
- **Umstellung der bestehenden Module:** E21 streicht die Standardrollen, ohne Übergangsfrist für Glossary und Registry. Registry muss im Januar 2027 live gehen.
- **Protokollierung:** Der Grundsatz «jede Entscheidung ist protokolliert» widerspricht dem Feld `audit` je Recht und der Datenminimierung.

Empfehlung: Version 1.4 mit den Entscheiden E31–E39 aus dem letzten Abschnitt, danach Status «final» und #147 schliessen.

*Diagram: Die neun Punkte liegen an allen fünf Gliedern der Kette (Kette der Rechtevergabe · neun Punkte an fünf Gliedern)*

Kein Glied der Kette ist grundsätzlich in Frage gestellt; die meisten Punkte liegen bei der Zuweisung.

## Stand der Punkte am 17.12.2026

**Alle 22 Punkte sind erledigt.** Die letzten sechs kamen am 17.12.2026 mit [Architektur PR 200](https://github.com/MarkusKeller8200/EduKSX-Architektur/pull/200) und [Core PR 174](https://github.com/MarkusKeller8200/EduKSX-Core/pull/174) auf main. Markus hat E31–E41 beschlossen; Version 1.4 steht auf `main` im Core ([PR 168](https://github.com/MarkusKeller8200/EduKSX-Core/pull/168)), die Angleichung im Architektur-Repo ebenfalls ([PR 196](https://github.com/MarkusKeller8200/EduKSX-Architektur/pull/196)). [Core #147](https://github.com/MarkusKeller8200/EduKSX-Core/issues/147) und [Architektur #195](https://github.com/MarkusKeller8200/EduKSX-Architektur/issues/195) sind geschlossen.

| Punkt | Stand | Nachweis und Rest |
| --- | --- | --- |
| E31 Schlüssel und S7 | Erledigt | Konzept 1.4: S7 lautet «Person oder Stelle», drei Gremien enden auf `_member` |
| E32 Übergang bestehender Module | Erledigt | Schemaversion `access.schema`; Registry geht mit dem heutigen Modell in Betrieb |
| E33 Protokollumfang | Erledigt | Abschnitt Sicherheitsprotokoll, Absatz «Protokollumfang» |
| E34 Werte des Manifests | Erledigt | Wertelisten; Tabelle der Geltungsbereiche mit «enthält»; `unit` neben `site` |
| E35 Quelle der Geltungsbereiche | Erledigt | Grundsatz und Schuljahr (31. Juli) im Konzept; der Vertrag selbst entsteht in Etappe 2a |
| E36 Selbstvergabe, Servicekonten | Erledigt | R6 und Abschnitt Zuweisung; Servicekonten bei `ict.system_admin` |
| E37 Vier-Augen, letzter Admin | Erledigt | Definition «sensibel», Sammelantrag, Schutz vor der Sperre nach E28 |
| E38 Delegation und Gast im Claim | Erledigt | `delegated` und `delegated_from`; Gast mit Funktionsrolle und Geltungsbereich |
| E39 Freigabe von Updates | Erledigt | Absatz «Freigabe von Updates», R29 |
| W1 Standardrollen (RO1) | Erledigt | Architektur-Konzept und API-Guideline: RO1 abgelöst. Die Beschreibung im Manifest-Schema ist in [Architektur PR 200](https://github.com/MarkusKeller8200/EduKSX-Architektur/pull/200) nachgeführt |
| W2 Claim-Schema | Erledigt | `spec/v2/oidc-claims.schema.json` mit drei gültigen und fünf ungültigen Beispielen in [Architektur PR 200](https://github.com/MarkusKeller8200/EduKSX-Architektur/pull/200) ([Issue 199](https://github.com/MarkusKeller8200/EduKSX-Architektur/issues/199)) |
| W3 `eduksx_orgs.role` | Erledigt | Plattform-Konzept und Schema `v2`: `role` ist reine Anzeige. Die Übernahme von `admin` als Zuweisung steht in [Ident #36](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/36) (Etappe 3) |
| W4 Tokenlaufzeit | Erledigt | Plattform-Konzept und API-Guideline: höchstens 5 Minuten |
| W5 Scope-Typen, Stellvertretung | Erledigt | Architektur RO3 und § 6 verweisen auf das Core-Konzept |
| Meldung an Instanzen, die nur ausgehend verbinden | Erledigt | Konzept 1.4, Abschnitt Entzug: dort gilt allein der Abgleich |
| E23 produktneutral | Erledigt | «Zitadel» kommt im Konzept nicht mehr vor |
| Datenschutz: Aufbewahrung | Erledigt | Vorgaben je Kategorie als E40 in [Core PR 174](https://github.com/MarkusKeller8200/EduKSX-Core/pull/174): 12 Monate bzw. 5 Jahre |
| Datenschutz: Kontrolle des Notfallzugriffs | Erledigt | Meldung an ISV und Datenschutzbeauftragte:n, Sichtung innert Frist der Organisation. Auflage zur Höchstfrist in [Core #172](https://github.com/MarkusKeller8200/EduKSX-Core/issues/172) |
| Datenschutz: «§ 20 IDG» | Erledigt | Paragraf gestrichen. Stand geprüft: Totalrevision am 23.03.2026 verabschiedet, Inkrafttreten offen; nachgeführt in [Core PR 174](https://github.com/MarkusKeller8200/EduKSX-Core/pull/174) |
| Kleinere Präzisierungen (8) | Erledigt | 7 in Version 1.4. Plattformrollen als E41 in [Core PR 174](https://github.com/MarkusKeller8200/EduKSX-Core/pull/174) |
| Urteil des `privacy-reviewer` zu 1.4 | Erledigt | «Unbedenklich mit Auflagen»; die elf Auflagen stehen im Abschnitt Datenschutz und als Stichworte in [Core #172](https://github.com/MarkusKeller8200/EduKSX-Core/issues/172) |
| Status «final», #147 schliessen | Erledigt | Konzept steht auf «BESCHLOSSEN»; #147 geschlossen |

«Erledigt» heisst: im Konzept oder in `spec/` festgelegt und auf `main`. Stand am Abend des 17.12.2026: Das Konzept steht bei Version 1.8. Version 1.6 arbeitet die Auflagen des `privacy-reviewer` ein (E42–E50), 1.7 nimmt das Glossary als Etappe 6b auf (E51), 1.8 legt die Schnittstellen zwischen Ident und Core fest (E52–E55). [Core #172](https://github.com/MarkusKeller8200/EduKSX-Core/issues/172) ist geschlossen, [Core #173](https://github.com/MarkusKeller8200/EduKSX-Core/issues/173) und [Core #191](https://github.com/MarkusKeller8200/EduKSX-Core/issues/191) sind umgesetzt und im Test. Etappe 2a ([Core #148](https://github.com/MarkusKeller8200/EduKSX-Core/issues/148)) ist in Arbeit: Katalog, Manifest-Schema 2, die Schemas `spec/v2` und der Claim `eduksx_roles` v2 sind mit [PR 192](https://github.com/MarkusKeller8200/EduKSX-Core/pull/192) und [PR 193](https://github.com/MarkusKeller8200/EduKSX-Core/pull/193) auf `main`. Die Etappen Core #156, #157, #149, Registry #322 und Ident #36 sind bereit, aber noch ohne Code. Offen bleibt die Datenschutz-Folgenabschätzung vor dem Produktivbetrieb.

## Grundlage der Prüfung

Geprüft ist `docs/KONZEPT-ROLLEN.md` Version 1.3 im Core, Stand `main` vom 17.12.2026 (Commit 89b23e3).

| Gelesen | Zweck |
| --- | --- |
| Core: Konzept 1.3 vollständig, `src/Access`, `config/eduksx.php`, Übergabe, Issues #147–#159 | innere Widersprüche, Umsetzbarkeit von Etappe 2 |
| Architektur: `KONZEPT-ROLLEN.md` (RO1–RO6), Plattform, API-Guideline, `spec/v1/oidc-claims.schema.json` | Widersprüche zwischen den Repos |
| Ident: `ClaimsBuilder`, Übergabe | heutiger Claim gegen den neuen |
| Registry: `docs/ROLLEN-RECHTE.md` (45 Rechte, 9 Modulrollen) | Probe am ersten Modul, das umstellt |

Nicht geprüft: der Text des ersten Reviews zu Version 1.2 (nur seine Ergebnisse E21–E30), die fachliche Vollständigkeit des Katalogs für Zürcher Schulen und die rechtliche Konformität im Einzelfall. Es lief kein Code; das Konzept hat noch keine Umsetzung.

## Was trägt

**Die Grundentscheide sind richtig und sollten nicht mehr angefasst werden.**

- **Funktionsrolle getrennt von Modulrolle.** Die Schule weist einmal zu, jedes Modul übersetzt selbst. Das hält bei neuen Modulen ohne Umbau.
- **Nur additive Vererbung, kein Deny.** Die Auswertung bleibt erklärbar (R2, R19). Deny-Regeln sind der häufigste Grund, warum Rechtemodelle undurchschaubar werden.
- **Geltungsbereich hängt an der Zuweisung.** «Kein Ausweiten» (R17) verhindert den klassischen Fehler, dass die weiteste Zuweisung alle Rechte öffnet.
- **Vergabe, Delegation und Genehmigung sind drei Vorgänge** (R36). Damit lässt sich ein nicht delegierbares Recht trotzdem ordentlich zuweisen.
- **Entzug mit lokalem Sperrstand** (R18, R38). Module bleiben nutzbar, wenn Ident kurz ausfällt, und heikle Rechte fallen trotzdem weg.
- **Ein Token je Modul und Organisation** (E22, E23). Das begrenzt, was ein gestohlenes Token verrät, und hält den Claim klein.
- **Derselbe Code lokal und in Ident** (R44). Registry kann ohne Ident umstellen.

## Neun Punkte vor der Finalisierung

**Jeder Punkt nennt die Stelle im Konzept, das Problem und eine Empfehlung.** Die Reihenfolge folgt der Dringlichkeit.

### 1. Schlüssel prüfen, bevor sie einfrieren

Stand: Erledigt als E31 in Version 1.4.

Der Schlüssel einer Grundrolle ändert sich nie (Abschnitt «Schlüssel»). Regel S7 verlangt Namen nach der Person. Diese Schlüssel benennen aber ein Gremium, eine Stelle oder eine Organisation:

| Art | Schlüssel | Vergleich im selben Katalog |
| --- | --- | --- |
| Gremium | `pedagogy.school_conference`, `pupil.class_council`, `pupil.school_parliament` | `board.member`, `parent.council_member` |
| Fachbereich | `administration.hr`, `.pupils`, `.special_needs`, `.finance`, `.facilities` | `administration.clerk` |
| Organisation | `partner.special_school`, `.hospital_school`, `.private_school`, `.public_school`, `.upper_secondary_school` | `partner.special_school_teacher` |
| Dienst | `pedagogy.civilian_service`, `ict.pedagogical_support`, `ict.technical_support` | `pedagogy.intern` |

Empfehlung: Die drei Gremien auf `…_member` umbenennen, weil der Katalog das bei Behörde und Elternrat schon so macht. S7 für die übrigen lockern auf «Person oder Stelle, nie Tätigkeit». Das kostet heute eine Zeile, nach der ersten Auslieferung eine Migration in jedem Modul.

### 2. Übergang für bestehende Module festlegen

Stand: Erledigt als E32 in Version 1.4.

E21 ersetzt `assertRolesConform()` durch die Manifest-Validierung, und `protection` ersetzt `class`. Das Konzept nennt keine Frist, in der das alte Format weiter gilt. Glossary und Registry brächen beim nächsten Core-Update.

Der Core hat dafür schon ein Muster: Ein Modul arbeitet nach der Standardversion, die es in `eduksx.manifest.standards` nennt, und ein Core-Update bricht kein Modul. Empfehlung: Das Manifest bekommt eine Schemaversion; ohne Angabe gilt das heutige Modell mit RO1 mindestens eine Minor-Version lang weiter.

Dazu gehört eine Terminfrage. Registry soll im Januar 2027 live gehen. Etappe 6 hängt an 2a, 2b, 2c und 5, und keine davon hat Code. Das Konzept sollte ausdrücklich sagen, dass Registry mit dem heutigen Rollenmodell live geht und später umstellt.

### 3. Festlegen, welche Entscheidungen protokolliert werden

Stand: Erledigt als E33 in Version 1.4.

Drei Stellen sagen Verschiedenes: Der Grundsatz lautet «jede Entscheidung ist nachvollziehbar und protokolliert». Das Manifest hat je Recht das Feld `audit`. Der Abschnitt Sicherheitsprotokoll verlangt Datenminimierung.

Wörtlich genommen entsteht bei jeder Liste ein Protokolleintrag je Person und Aufruf. Das ist ein Verhaltensprotokoll der Mitarbeitenden und kaum verhältnismässig. Empfehlung: Jede Entscheidung ist **erklärbar** (R19, Inspektor). **Protokolliert** werden Ablehnungen, privilegierte und besonders schützenswerte Zugriffe, Bekanntgaben, alle `access.*`-Vorgänge und Rechte mit `audit: true`.

### 4. Zulässige Werte des Manifests aufzählen

Stand: Erledigt als E34 in Version 1.4.

Das Schema soll unbekannte Angaben abweisen, das Konzept nennt die Werte aber nur in Beispielen.

| Feld | Im Konzept | Fehlt |
| --- | --- | --- |
| `category` | Beispiel `functional`; Text nennt technisch, fachlich, Governance | Liste der Werte; ein Wert für Rechteverwaltung, den die Prüfung aus E21 braucht |
| `actors` | Beispiel `person` | Werte für Gast und Servicekonto |
| `scope_types` | Tabelle mit 12 Geltungsbereichen, im Text vier Schlüssel (`site`, `class`, `group`, `level`) | Schlüssel für alle 12; ob Fachstelle und Gremium `site` oder `unit` sind |
| Hierarchie | «Organisation, Standort und Klasse bilden Hierarchien» | ob eine Zuweisung auf ein Schulhaus dessen Klassen einschliesst |

Empfehlung: Eine Tabelle «Schlüssel, Bedeutung, enthält» im Abschnitt Geltungsbereiche und je eine Werteliste beim Manifest.

### 5. Quelle der Geltungsbereiche ohne connect regeln

Stand: Erledigt als E35 in Version 1.4.

Standorte, Stufen und Klassen «kommen aus connect». connect gibt es noch nicht; nach dem Entscheid vom 17.12.2026 führt Registry seine Stammdaten selbst. Im lokalen Betrieb fehlt damit, wer eine Referenz prüft und wer sagt, welcher Datensatz zu welchem Geltungsbereich gehört.

Empfehlung: Ein Vertrag «Quelle der Geltungsbereiche» in Etappe 2a. Das Modul oder connect meldet je Typ an, wie eine ID im Mandanten geprüft wird, was sie enthält und über welche Spalte eine Ressource dazugehört. Daraus baut der Core die Abfrageeinschränkung.

Ungeklärt ist auch der Schuljahreswechsel: Aus der 3a wird die 4a. Empfehlung: Klassen, Gruppen und Kurse sind an ein Schuljahr gebunden, Zuweisungen darauf enden am 31. Juli von selbst. Das Wort «Nachfolger» steht im Konzept für abgeleitete Rollen und für untergeordnete Einheiten; beides sollte so heissen.

### 6. Selbstvergabe und Servicekonten schliessen

Stand: Erledigt als E36 in Version 1.4.

R6 sagt, der Organisations-Admin könne sich eine **sensible** Rolle nicht selbst geben. Der Abschnitt Rechteverwaltung sagt, **niemand** verschaffe sich allein zusätzliche Rechte. Nach R6 dürfte sich der Admin also eine normale Fachrolle selbst zuweisen und sähe dann Fachdaten.

Derselbe Weg steht über Servicekonten offen. Sie bekommen direkt Modulrollen, auch fachliche, und werden vom Organisations-Admin verwaltet (Tabelle Zuweisung) oder von der Systemadministration (Katalog). Wer ein Servicekonto anlegt und dessen Token hält, liest Fachdaten ohne eigene Fachrolle.

Empfehlung: Jede Zuweisung an die eigene Person braucht eine zweite Person. Ein Servicekonto mit Fachrechten braucht die Freigabe der ADV des Moduls. Zuständig ist eine Rolle, nicht zwei.

### 7. Vier-Augen alltagstauglich machen

Stand: Erledigt als E37 in Version 1.4.

Jede Rolle mit einem besonders schützenswerten Recht wird über einen Vier-Augen-Antrag zugewiesen (R5). In Registry enthalten heute 5 von 9 Modulrollen solche Rechte, darunter `secretariat` (AHV-Nummer) und `school_head`. Fast jede Zuweisung in Verwaltung und Schulleitung braucht also eine zweite Person. Fehlt sie, bleibt der Antrag offen (E26).

Vier Dinge sind nicht geregelt:

- Ab wann eine Funktionsrolle als sensibel gilt. Das hängt von der Zuordnung der Schule in jedem Modul ab.
- Was mit bestehenden Zuweisungen geschieht, wenn eine geänderte Zuordnung ein sensibles Recht dazugibt.
- Sammelanträge zum Schuljahreswechsel.
- Der letzte Admin. Die Regel aus dem Architektur-Konzept (§ 6) fehlt, und E28 kann nach 30 Tagen auch alle Organisations-Admins und Genehmigenden sperren. Dann kann niemand mehr reaktivieren.

Empfehlung: Sensibel ist eine Zuweisung, wenn ihre wirksame Zuordnung in irgendeinem Modul ein Recht mit `approval` enthält. Bei einer Änderung der Zuordnung genügt die Freigabe nach R15 für alle Betroffenen. Sammelanträge sind zulässig. Die letzte wirksame `org_admin`-Zuweisung und die letzte genehmigende Stelle werden nie automatisch gesperrt, sondern an das Schulpräsidium gemeldet.

### 8. Delegation und Gastzugang im Claim abbilden

Stand: Erledigt als E38 in Version 1.4.

Eine Delegation gibt nur die delegierbaren Rechte einer Rolle weiter. Der Claim kennt aber nur ganze Modulrollen. Ein Teil einer Modulrolle lässt sich so nicht ausdrücken.

Empfehlung: Der Eintrag bekommt `delegated: true` und die Quellzuweisung. Der Core filtert nicht delegierbare Rechte am einzelnen Recht, genau wie bei `inherited`.

Beim Zugang ohne Konto ist offen, ob er über eine Funktionsrolle läuft. Der Katalog führt `transition.teacher` mit «Zugang ohne Konto», die Tabelle der Zuweisungsarten sieht Funktionsrollen nur für Personen mit Konto vor. Empfehlung: Auch der Gast bekommt Funktionsrolle und Geltungsbereich. So bleiben Zuordnung, Inspektor und Prüfung dieselben.

### 9. Freigabe von Modul-Updates für viele Schulen klären

Stand: Erledigt als E39 in Version 1.4.

Neue Rechte aus einem Update wirken erst nach Freigabe je Organisation (R29, E24). Bei vielen Schulen heisst das: Eine neue Funktion bleibt unsichtbar, bis an jeder Schule jemand freigibt. Wer das ist, steht nirgends.

Empfehlung: Zuständig ist, wer `access.mappings.update` für das Modul hat. Als Einstellung je Organisation, ab Werk aus: Rechte mit `protection: normal`, die nicht besonders schützenswert sind, werden mit Meldung von selbst wirksam. Der Grundsatz «nie unbemerkt» bleibt gewahrt, weil die Meldung kommt.

## Fünf Widersprüche zu anderen Dokumenten

**Das Core-Konzept hat das Architektur-Konzept überholt, ohne dass dieses nachgeführt ist.** Beide Dateien heissen `docs/KONZEPT-ROLLEN.md` und stehen auf «BESCHLOSSEN». Abweichungen laufen nach dem Entscheid vom 17.12.2026 über das Architektur-Repo.

| Nr. | Core-Konzept 1.3 | Anderes Dokument | Vorschlag | Stand |
| --- | --- | --- | --- | --- |
| W1 | Standardrollen `reader`, `editor`, `admin` sind keine Pflicht (E21) | Architektur RO1 «BESCHLOSSEN»; API-Guideline nennt RO1; `Abilities::STANDARD_ROLES` und der Kommentar in `config/eduksx.php` | RO1 im Architektur-Konzept als abgelöst markieren, mit Verweis auf E21 | Erledigt |
| W2 | Claim `eduksx_roles` mit Objekten je Zuweisung, Organisation und Version | Plattform S1 und `spec/v1/oidc-claims.schema.json`: Liste von Rollennamen je Modul | neues Schema als `v2` in `spec/`; steht schon in Core #159 | Erledigt |
| W3 | `org_admin` ist eine Funktionsrolle; `eduksx_orgs` gewährt keine Rechte | Schema: `eduksx_orgs[].role` mit `admin` und `member`; Ident füllt es aus `org_role` | Feld `role` streichen oder als reine Anzeige kennzeichnen; Ident übernimmt `admin` als Zuweisung | Erledigt |
| W4 | Access-Token höchstens 5 Minuten | Plattform: 5–10 Minuten; API-Guideline: höchstens 10 Minuten | beide auf 5 Minuten setzen | Erledigt |
| W5 | Typen `site`, `class`, `level`; «Organisation» nie als stiller Standard; Stellvertretung nach E30 | Architektur RO3: `unit`, `group`, `self`, `organization` als Vorgabe; § 6: Stellvertretung gibt nie `admin` | RO3 und § 6 auf das Core-Konzept verweisen lassen | Erledigt |

Zu prüfen ist ausserdem die Meldung von Ident an die Module (R18, R38). Das Plattform-Konzept beschreibt selbst gehostete Instanzen als «nur ausgehend». Dort käme keine Meldung an, und es gälte nur der Abgleich jede Minute. Das Konzept sollte diesen Fall nennen.

Stand: Erledigt in Version 1.4, Abschnitt Entzug.

E23 verweist auf den «Organisations-Scope von Zitadel». Die Ident-Lösung wird nach dem Entscheid vom 17.12.2026 überprüft. Der Satz sollte produktneutral lauten.

Stand: Erledigt in Version 1.4.

## Datenschutz

**Aus Sicht des IDG des Kantons Zürich ist das Modell gut angelegt; drei Stellen brauchen eine Festlegung.** Minimalprinzip, Zweckbindung über die Kategorie der Rechte und die Trennung von Verwalten und Bearbeiten sind durchgängig.

- **Umfang des Protokolls.** Siehe Punkt 3. Ein Protokoll jeder erlaubten Entscheidung wäre selbst eine Bearbeitung von Personendaten der Mitarbeitenden ohne klaren Zweck. Stand: Erledigt als E33.
- **Aufbewahrung.** Die Fristen legt «die Organisation vor Produktivbetrieb» fest. Ohne Vorschlag des Core beginnt jede Schule bei null. Empfehlung: Der Core liefert je Kategorie eine Vorgabe, die Schule passt an. Stand: Erledigt als E40 in Core PR 174.
- **Kontrolle des Notfallzugriffs.** Er läuft ohne zweite Person, mit «nachträglicher Kontrolle». Wer kontrolliert, steht nicht da. Empfehlung: Meldung an ISV und Datenschutzbeauftragte:n, Sichtung innert einer festen Frist. Stand: Erledigt in Version 1.4; die Höchstfrist ist Auflage 1.

Der Katalog nennt bei `governance.subject_access` «§ 20 IDG». Das IDG wird totalrevidiert; der Kanton hat die Modernisierung im August 2023 angekündigt ([Medienmitteilung](https://www.zh.ch/de/news-uebersicht/medienmitteilungen/2023/08/kanton-zuerich-modernisiert-gesetz-ueber-information-und-datenschutz.html)). Ob und wann die neue Fassung gilt und welche Nummer das Auskunftsrecht dort trägt, konnte ich nicht bestätigen. Empfehlung: Im Konzept «Auskunft über eigene Personendaten (IDG)» schreiben, ohne Paragrafen.

Stand: Erledigt. Der Paragraf ist seit Version 1.4 gestrichen. Der Kantonsrat hat die Totalrevision am 23. März 2026 verabschiedet ([Datenschutzbeauftragte Kanton Zürich](https://www.datenschutz.ch/tb/2025/totalrevision-des-gesetzes-ueber-die-information-und-den-datenschutz), [datenrecht.ch](https://datenrecht.ch/en/kt-zh-totalrevision-des-idg-verabschiedet/)). Das Inkrafttreten ist noch nicht festgelegt, datenrecht.ch hält Mitte 2027 für wahrscheinlich; bis dahin gilt das bisherige IDG. Die Nummer des Auskunftsrechts im neuen Gesetz ist nicht bestätigt. Core PR 174 führt das nach.

### Urteil des privacy-reviewer zu Version 1.4

**Das Urteil lautet «unbedenklich mit Auflagen».** Stand: Erledigt. Geprüft ist das ganze Konzept 1.4 am 17.12.2026. Zwei Auflagen gelten vor dem Produktivbetrieb, sieben sollten im Konzept präzisiert werden, zwei sind Hinweise. Sie stehen als Stichworte in [Core #172](https://github.com/MarkusKeller8200/EduKSX-Core/issues/172).

Die elf Auflagen stehen als Stichworte in Core #172 und sind mit Version 1.6 als E42–E50 eingearbeitet (siehe unten); alle elf sind erledigt. Die Begründungen im Einzelnen stehen im vollständigen Bericht.

Auflage 2 und der Protokollzweck aus Auflage 11 sind in Core PR 174 schon aufgenommen. Nicht geprüft hat der privacy-reviewer das bestehende Notfallkonzept, das Architektur-Repo, Hosting und Verträge sowie die Rechtsgrundlagen der einzelnen Schulen. Das Urteil ist keine Rechtsauskunft.

## Kleinere Präzisierungen

**Diese Punkte brauchen keinen Entscheid, nur einen klareren Satz in Version 1.4.**

| Stelle | Heute | Vorschlag | Stand |
| --- | --- | --- | --- |
| Kurzfassung | «15 Bereiche mit 84 zuweisbaren Rollen» | 83 Rollen in 15 Bereichen und `org_admin` ausserhalb der Bereiche | Erledigt |
| Eigene Rollen | Tiefe «z. B. 3 eigene Ebenen» | feste Zahl nennen | Erledigt |
| Geltungsbereiche im Claim | Objekt mit einem Wert je Typ | ausdrücklich sagen: zwei Klassen sind zwei Zuweisungen | Erledigt |
| Plattformrollen | Prüfung geregelt (R45) | ergänzen, wer sie vergibt, genehmigt und überprüft | Erledigt |
| `ict.application_manager` | darf die Zuordnung ändern (`access.mappings.update`) | eine technische Rolle bestimmt so über Fachrechte; besser nur vorschlagen, ADV gibt frei | Erledigt |
| Step-up | «wo verlangt» | Alter des zweiten Faktors nennen; die API-Guideline sagt höchstens 15 Minuten | Erledigt |
| R35 | jede Regel hat automatisierte Tests | Tests tragen die Regelnummer, die CI prüft, dass jede Regel R1–R45 einen Test hat | Erledigt |
| Status | «BESCHLOSSEN», Details «in der Etappe» | eine Tabelle «Offen je Etappe»: PHP-Verträge (2a), Verfahren erster Admin (3), Aufbewahrungsfristen | Erledigt |

## Vorschlag für die Entscheide E31–E39

**Mit diesen neun Entscheiden und den bereinigten Widersprüchen W1–W5 ist das Konzept final.** Jede Zeile entspricht einem der neun Punkte.

| Nr. | Entscheid (Empfehlung) | Punkt | betrifft | Stand |
| --- | --- | --- | --- | --- |
| E31 | Drei Gremien-Schlüssel auf `…_member`; S7 lautet «Person oder Stelle, nie Tätigkeit» | 1 | Core #148 | Erledigt |
| E32 | Manifest mit Schemaversion; das heutige Modell gilt mindestens eine Minor-Version weiter; Registry geht mit dem heutigen Modell live | 2 | Core #148, Registry #322 | Erledigt |
| E33 | Erklärbar ist jede Entscheidung; protokolliert werden Ablehnungen, privilegierte und besonders schützenswerte Zugriffe, Bekanntgaben, `access.*` und Rechte mit `audit` | 3 | Core #157 | Erledigt |
| E34 | Wertelisten für `category`, `actors` und `scope_types`; Tabelle der Geltungsbereiche mit Schlüssel und «enthält» | 4 | Core #148 | Erledigt |
| E35 | Vertrag «Quelle der Geltungsbereiche»; Klassen, Gruppen und Kurse gelten je Schuljahr | 5 | Core #148, Registry #322 | Erledigt |
| E36 | Keine Zuweisung an die eigene Person ohne zweite Person; Servicekonto mit Fachrechten nur mit Freigabe der ADV | 6 | Core #156 | Erledigt |
| E37 | Definition «sensible Zuweisung», Sammelanträge, Schutz des letzten Admins und der letzten genehmigenden Stelle vor E28 | 7 | Core #156, Ident #36 | Erledigt |
| E38 | Claim-Eintrag mit `delegated`; Gastzugang läuft über Funktionsrolle und Geltungsbereich | 8 | Core #148, #149 | Erledigt |
| E39 | Freigabe von Updates durch `access.mappings.update`; normale Rechte auf Wunsch der Schule mit Meldung von selbst wirksam | 9 | Core #157, Ident #36 | Erledigt |

Die drei Schritte danach sind getan: Version 1.4 im Core, die Angleichung im Architektur-Repo für W1–W5 und das Urteil des `privacy-reviewer` zu Version 1.4. Den Stand je Punkt zeigt der Abschnitt «Stand der Punkte» oben.

## Version 1.6: Auflagen eingearbeitet

**Die zehn offenen Auflagen des `privacy-reviewer` sind als E42–E50 in [Core PR 175](https://github.com/MarkusKeller8200/EduKSX-Core/pull/175) eingearbeitet und seit 17.12.2026 auf main.** Markus hat das am 17.12.2026 beauftragt.

| Auflage | Entscheid | Festgelegt |
| --- | --- | --- |
| 1 Notfallzugriff | E42 | Meldung an Organisations-Admins, ISV und Datenschutzbeauftragte:n; Sichtung innert 5 Arbeitstagen, sonst Schulpräsidium |
| 3 Besonders schützenswerte Rechte | E43 | `sensitive` erzwingt `approval` und `audit`; Sammelanträge je Person ablehnbar |
| 4 Zugang ohne Konto | E44 | keine heiklen Rechte, getrennte Kanäle, höchstens 90 Tage, immer protokolliert |
| 5 Claim | E45 | `pupil` und `relation` nie im Token |
| 6 Freigabe von Updates | E46 | Automatik nur mit zweiter Person, nie für Gäste und Servicekonten |
| 7 Servicekonten | E47 | Geheimnis einmal angezeigt; Kontrolle und Vergabe nie bei derselben Person |
| 8 Letzter Admin | E48 | Ausnahme höchstens 30 weitere Tage |
| 9 Grundlage | E49 | Pflichtfeld auch bei `external`, `partner`, `transition` |
| 10, 11 Registry, Auskunft | E50 | Restrisiko dokumentieren; Auskunft weist Ergänzungen aus |

Der `privacy-reviewer` hat die erste Fassung von 1.6 geprüft: Urteil erneut «unbedenklich mit Auflagen», sieben Auflagen erfüllt, vier teilweise, dazu acht Folgewidersprüche. Diese zwölf Punkte sind im zweiten Commit eingearbeitet. Eine dritte Prüfung lief nicht. Offen bleibt die Folgenabschätzung vor dem Produktivbetrieb.

Die zwei offenen Rückmeldungen aus diesem Kapitel sind als Issues im Core geführt.

| Rückmeldung | Issue | Status |
| --- | --- | --- |
| Die zweite Fassung von 1.6 und die Versionen 1.7 und 1.8 sind nicht mehr vom `privacy-reviewer` geprüft | [Core #195](https://github.com/MarkusKeller8200/EduKSX-Core/issues/195) | Erledigt |
| Datenschutz-Folgenabschätzung und Vorabkontrolle vor dem Produktivbetrieb | [Core #176](https://github.com/MarkusKeller8200/EduKSX-Core/issues/176) | Erledigt |

## Schlussprüfung des ganzen Konzepts (Version 1.22 und 1.24)

Der `privacy-reviewer` hat das Rollenkonzept am 18.12.2026 im Stand 1.22 als Ganzes geprüft und die Version 1.24 danach nochmals. Urteil beide Male: «unbedenklich mit Auflagen» (keine Rechtsauskunft). Damit ist die Lücke aus dem Abschnitt «Version 1.6» geschlossen ([Core #195](https://github.com/MarkusKeller8200/EduKSX-Core/issues/195)). Version 1.24 ist mit [Core PR 306](https://github.com/MarkusKeller8200/EduKSX-Core/pull/306) auf `main`; jeder Punkt der Prüfung steht dort mit Status im Abschnitt «Entscheide 1.24».

| Punkt | Stand | Status |
| --- | --- | --- |
| Urteil zum ganzen Konzept (12 Auflagen, 11 Widersprüche zwischen älteren und neueren Abschnitten) | liegt vor, in Core #176 vermerkt | Erledigt |
| Notfallzugriff auch für Felder mit erhöhtem Schutz (E79), Lernende vorerst ohne Zugang ohne Konto (E80), Zugriffe mit `sensitive` 5 Jahre im Protokoll (E81) | entschieden am 18.12.2026, im Konzept | Erledigt |
| Ältere Abschnitte an E65 bis E77 angeglichen, Statusspalte für E42–E50 | im Konzept | Erledigt |
| Recht für die eingeschränkte Bearbeitung (E84, Core #303): Setzen sofort, Aufheben mit zweiter Person | im Konzept und im Core umgesetzt (Core #303 und #318 geschlossen); Reihenfolge der Prüfung und Fristen laufen in Core #338 | Erledigt |
| Umsetzung im Code: Core #314, #315, #316, #317, #318 | alle fünf Issues umgesetzt und geschlossen | Erledigt |
| Halt mit zweiter Person im Betrieb mit Ident (Ident #93) | entschieden, Ident #93 geschlossen; die Umsetzung im Core (#320) ist bereit, aber noch nicht gebaut | Offen |
| Vor dem Produktivbetrieb zu klären: Auskunft aus dem Protokoll für Betroffene ohne Konto, Umfang von Token und `eduksx_orgs`, Löschung der Kontoreferenzen in allen Tabellen der Rechteverwaltung, auffällige Zugriffe, Fristen der Kopien ausserhalb des Sicherheitsprotokolls | als «ZU PRÜFEN» im Konzept, Fragen an die Fachperson Datenschutz | Offen |
| Bestätigung von E73 (Delegation mit zweiter Person) und E74 (geerbte Rechte bei Updates) | steht aus | Offen |
