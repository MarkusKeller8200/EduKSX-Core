# Konzept: Rollen und Berechtigungen (#147)

Stand: 2027-01-02 (Version 1.81; 1.78 ist für Version 0.22.0 gebaut; Festlegungen der Etappen 2a bis 2c ergänzt) · Status: **BESCHLOSSEN** (Konzept), Umsetzung in Etappen

Verbindlichkeit nach `docs/KONZEPT-VORLAGE.md`: Das Grundkonzept ist **BESCHLOSSEN** (Markus, 16.12.2026).
Version 1.2 präzisiert die Sicherheits- und Implementierungsvorgaben im Auftrag von Markus vom 16.12.2026.
Version 1.3 ergänzt die Entscheide E21–E30 aus dem Review vom 17.12.2026 (Markus, alle wie empfohlen) und präzisiert
acht Stellen; siehe Abschnitt «Entscheide 1.3».
Version 1.4 ergänzt die Entscheide E31–E39 aus der Zweitmeinung vom 17.12.2026 (Markus, alle wie empfohlen); siehe
Abschnitt «Entscheide 1.4». Version 1.5 legt die Vorgaben für die Aufbewahrung (E40) und die Regeln für
Plattformrollen (E41) fest und führt den Stand des IDG nach; siehe Abschnitt «Entscheide 1.5». Version 1.6 arbeitet die Auflagen aus der Datenschutzprüfung zu Version 1.4 ein (E42–E50, #172); siehe Abschnitt «Entscheide 1.6». Version 1.7 nimmt das Glossary als Etappe 6b in den Umsetzungsplan auf (E51, #191). Version 1.8 legt die Schnittstellen zwischen Ident und Core fest (E52–E55); siehe Abschnitt «Abgrenzung Ident und Core». Version 1.9 arbeitet die Auflagen aus der Datenschutzprüfung zu Claim, Sperrstand und Abruf ein (E56–E58); siehe Abschnitt «Entscheide 1.9». Version 1.10 arbeitet die Auflagen aus der Datenschutzprüfung der Zugriffsprüfung ein (ab E59); siehe Abschnitt «Entscheide 1.10». Version 1.11 legt den Plattformkontext fest (E61, E62); siehe Abschnitt «Entscheide 1.11». Version 1.12 arbeitet die Datenschutzprüfung des Plattformkontexts ein (E63, F10); siehe Abschnitt «Entscheide 1.12». Version 1.13 schliesst zwei Punkte daraus (E64, E65); siehe Abschnitt «Entscheide 1.13». Version 1.14 legt nach der Datenschutzprüfung der Herkunft fest, was bei veraltetem Sperrstand gilt (E66); siehe Abschnitt «Entscheide 1.14». Version 1.15 legt fest, wo die Freigabe geprüft wird und was für protokollpflichtige Zugriffe ohne Protokoll gilt (E67, E68); siehe Abschnitt «Entscheide 1.15». Version 1.16 legt fest, dass sich auch der letzte Organisations-Admin sofort sperren lässt und wer danach entsperrt (E69, E72); siehe Abschnitt «Entscheide 1.16». Version 1.17 legt für den Zugang ohne Konto fest, wann Link und Code über denselben Kanal gehen dürfen und dass es neben dem Einmalcode einen Zugangscode gibt (E70, E71); siehe Abschnitt «Entscheide 1.17». Die Versionen 1.18 bis 1.25 stehen je in ihrem Abschnitt «Entscheide»: Delegation mit zweiter Person (E73), geerbte Rechte bei Updates (E74), Export des Sicherheitsprotokolls (E75), Halt (E76), Feldgruppe «erhöhter Schutz» (E77), Rechte der Datensicherung (E78) und die Schlussprüfung des ganzen Konzepts (E79–E81, #195) sowie das Recht für die eingeschränkte Bearbeitung (E84, #303), dazu Plattformrollen ohne Ident und die Übernahme bestehender Rollen (E82, E83, #292). Version 1.26 trägt den Entscheid zu E84 h (Schulpräsidium bei kleinen Schulen) und die Umsetzung von E84 (#318, F87) nach und verweist beim Halt im Betrieb mit Ident auf den Entscheid zu Ident #93 (F83 a, c); siehe Abschnitt «Entscheide 1.26». Version 1.27 legt die Seiten «Plattformbetrieb» und «Vorschläge» fest (#321, F86). Version 1.28 nimmt die Entscheide zu EduKSX-Architektur #262 auf: fachliche Plattformrolle mit leichter Stufe der Vergabe (E87, E88, #326, F88), Grundrechte des Kontos und selbst gegründete Organisation als geregelte Ausnahmen (E89); siehe Abschnitt «Entscheide 1.28». Version 1.29 legt die Pflichtangaben je Bekanntgabe an Stellen ohne Anmeldung fest (F89, Core #317); siehe Abschnitt «Entscheide 1.29». Version 1.30 setzt den Notfallzugriff im neuen Rollenmodell um (E90, F90, Core #316); siehe Abschnitt «Entscheide 1.30». Version 1.31 trägt die Entscheide zur Seite «Plattformbetrieb» nach (E91, F91, Core #334); siehe Abschnitt «Entscheide 1.31». Version 1.32 entscheidet die offenen Punkte der eingeschränkten Bearbeitung (E93, Core #330); siehe Abschnitt «Entscheide 1.32». Version 1.33 legt das Plattformrecht für das Sicherheitsprotokoll ohne Organisation fest (E95, Core #333); siehe Abschnitt «Entscheide 1.33». Version 1.34 trägt die Umsetzung der Rechte am Sicherheitsprotokoll der Plattform nach EduKSX-Architektur RO16 nach: feste Rechte `access.platform_audit.*`, Zweck und Geschäftsnummer, Funktionstrennung mit Karenz, Auskunft zu zweit, Merkmal `organization_invalid` und Auskunft zu Plattformrollen (F96, Core #343); siehe Abschnitt «Entscheide 1.34». Version 1.35 legt fest, wie der Core die Claims aus dem Token von Ident je Anfrage an die Zugriffsprüfung gibt, sie erneuert und den zweiten Faktor beim Anbieter bestätigen lässt (F98, Core #221); siehe Abschnitt «Entscheide 1.35». Version 1.36 legt die Rechte für Einladung und Freigabe bei der Registrierung fest (E100, F99, Core #354); siehe Abschnitt «Entscheide 1.36». Version 1.37 schliesst die Sperrfrist des Schulpräsidiums: weitere Wege des Entzugs, Zeitpunkt der Ablösung, Abkündigung der Unix-Zeit (F100, Core #340); siehe Abschnitt «Entscheide 1.37». Version 1.38 entscheidet die offenen Punkte aus der Umsetzung der eingeschränkten Bearbeitung: Antwort für Konten nur mit Schreibrecht, Datensatz-Referenz im Protokoll nach dem Löschen, Protokoll des abgewiesenen Schreibversuchs, geschärfter Konformitätstest (E101, F101, Core #346); siehe Abschnitt «Entscheide 1.38». Version 1.39 setzt den Halt mit zweiter Person und die Bestätigung durch das Schulpräsidium bei der eingeschränkten Bearbeitung im Betrieb mit Ident um (E102, F102, Core #320 und #339); siehe Abschnitt «Entscheide 1.39». Version 1.40 setzt das Protokoll des abgewiesenen Schreibversuchs und das Leeren der Datensatz-Referenz nach dem Löschen um (F103, Core #373 und #372; DB-Standard A7a Regel 10, DB-E34); siehe Abschnitt «Entscheide 1.40». Version 1.41 lässt den Zugangscode aus dem Brief nur zusammen mit einem Einmalcode je Sitzung gelten (E103, Core #391; EduKSX-Architektur RO21 b) und übernimmt die Entscheide aus der Folgenabschätzung mit der nicht rückführbaren Referenz nach einer Kontolöschung (E104, F104; F39, F57; Core #397; EduKSX-Architektur RO22); siehe Abschnitt «Entscheide 1.41». Version 1.42 fasst gleiche erlaubte Zugriffe mit fachlichen Plattformrechten je Zeitfenster zusammen (E105, F105, Core #379; ändert E33 und F81 d; EduKSX-Architektur RO23); siehe Abschnitt «Entscheide 1.42». Version 1.43 ordnet Anmeldungen über Ident mit bekannter Organisation dem Protokoll der Schule zu (E106, F106, Core #428; ändert E95 b; EduKSX-Architektur RO24); siehe Abschnitt «Entscheide 1.43». Version 1.44 trennt Prüfungen nur für die Anzeige vom Zugriff (E107, F107, Core #431; präzisiert E33); siehe Abschnitt «Entscheide 1.44». Version 1.45 regelt lokale Zuweisungen neben Ident (E108, F108, Core #442; ändert E59 und «Mit und ohne Ident»; EduKSX-Architektur RO25) und stellt klar, an welcher Funktionsrolle Daten von Lernenden hängen (E108 b, Core #447); siehe Abschnitt «Entscheide 1.45». Version 1.46 führt den zweiten Teil dazu aus: Ruheregister, feste Rolle der Notfallkonten, Rechteverwaltung über Ident und verantwortliche Person der Servicekonten (F108 j bis F108 s, Core #442); siehe Abschnitt «Entscheide 1.46». Version 1.54 führt Dienste mit Token von Ident nach (E118, F118, Core #445, #446, #449, #454; ändert E41, E47, E64 und E65 für Dienste; EduKSX-Architektur RO26); siehe Abschnitt «Entscheide 1.54». Version 1.55 führt die Rechteübersicht der Person ein (E119, F119, Core #506; EduKSX-Architektur RO29); siehe Abschnitt «Entscheide 1.55». Version 1.56 öffnet die Seite «Plattformbetrieb» für die leichte Stufe (E120, F120, Core #507; führt E88 in der Oberfläche aus); siehe Abschnitt «Entscheide 1.56». Version 1.57 regelt die Vergabe von Rollen im Modul (E121, F121, Core #509; EduKSX-Architektur §8m); siehe Abschnitt «Entscheide 1.57». Version 1.58 ergänzt die Rechte der Benutzerverwaltung (E122, F122, Core #95); siehe Abschnitt «Entscheide 1.58». Version 1.59 führt den Übertritt nach (E123, F123, Core #527; EduKSX-Architektur I19); siehe Abschnitt «Entscheide 1.59». Version 1.61 lässt eigene Rollen bei Enddatum und Funktionstrennung ihrer Elternkette folgen (F125, Core #429); siehe Abschnitt «Entscheide 1.61». Version 1.62 wendet dasselbe auf den Ausschluss vom Recht der eingeschränkten Bearbeitung an (F126, Core #552); siehe Abschnitt «Entscheide 1.62». Version 1.69 ergänzt das Recht für Ausnahmen von der Passkey-Pflicht (E124, F140, Core #424); siehe Abschnitt «Entscheide 1.69». Version 1.70 legt Protokoll und Aufbewahrung für 0.16.0 fest (F141); siehe Abschnitt «Entscheide 1.70». Was noch in einer Etappe festzulegen ist, steht in der Tabelle «Offen je Etappe».
Der Abschnitt «Ausblick» bleibt vorbereitet, aber nicht beschlossen. Ein Konzept ist keine Freigabe:
Jede Etappe wird erst umgesetzt, wenn ihr Issue auf `_1 bereit` steht. Technische Detailentscheide
und organisationsspezifische Aufbewahrungsfristen werden in der jeweiligen Etappe dokumentiert.

## Kurzfassung

**EduKSX vergibt Rechte über eine Kette: Zuweisung → Funktionsrolle → Modulrolle → Recht.** Eine Funktionsrolle beschreibt, was jemand an der Schule ist (z. B. Klassenlehrperson), und gilt in allen Modulen. Jedes Modul legt fest, welche seiner Modulrollen eine Funktionsrolle bekommt, und prüft im Code immer das einzelne Recht.

Der Core liefert einen festen Katalog mit 85 zuweisbaren Grundrollen: 84 in 15 Bereichen und den Organisations-Admin (`org_admin`) ausserhalb der Bereiche. Jede Rolle hat einen festen Schlüssel `bereich.rolle` und einen frei wählbaren Anzeigenamen. Eine Schule schaltet optionale Rollen ein, leitet eigene Rollen ab und passt an, welche Modulrollen eine Funktionsrolle bekommt, ohne dass Code geändert wird.

**Grundsätze**

- **Ident verwaltet, wer jemand ist. Das Modul legt fest, was die Person darf. Der Core setzt es durch.**
- Ohne zugewiesenes oder geerbtes Recht gibt es keinen Zugriff.
- Vererbung gibt nur Rechte dazu, nimmt nie welche weg.
- Besonders schützenswerte Rechte werden nie vererbt.
- Rechte auf Felder mit erhöhtem Schutz werden ebenfalls nie vererbt, aber ohne Vier-Augen-Antrag zugewiesen (E77).
- Sicherungen sieht, erstellt und lädt nur der Plattformbetrieb, nie der Organisations-Admin (E78). Der Download ist ab Werk aus, dient nur dem Umzug einer Instanz und bleibt in Registry aus (SI10).
- Wer Rollen verwaltet, sieht dadurch keine Fachdaten.
- Jedes Recht gilt nur im Geltungsbereich seiner Zuweisung.
- Jede Entscheidung über einen Zugriff ist erklärbar; protokolliert wird nach dem festgelegten Protokollumfang (E33).
- Module laufen auch ohne Ident mit demselben Rollenmodell.
- Jede Prüfung läuft auf dem Server und berücksichtigt den Mandanten; fehlen Angaben oder sind sie nicht auflösbar, wird der Zugriff verweigert.
- Ein Modul-Update vergibt nie unbemerkt neue Rechte.

## Modell

**Bei organisationsbezogenen Personenzuweisungen lautet die Kette Zuweisung → Funktionsrolle → Modulrolle → Recht. Geprüft wird immer das Recht, nie der Name einer Rolle.** Zugänge ohne Konto, Servicekonten und Plattformrollen haben eigene Zuweisungswege, nutzen aber dieselbe Prüfungslogik.

| Ebene | Inhalt | Wer legt fest | Wo | Beispiel |
| --- | --- | --- | --- | --- |
| Zuweisung | Person + Funktionsrolle + Zielorganisation + Geltungsbereiche + Zeitraum | autorisierte Vergabestelle der Schule | Ident, ohne Ident lokal im Modul | M. Muster ist Klassenlehrperson der 3a bis 31.07.2027 |
| Funktionsrolle | Was jemand an der Schule ist; gilt in allen Modulen | Core (Grundrollen), Schule (eigene Rollen) | Core-Katalog, Ident bzw. lokal | `pedagogy.class_teacher`, `org.pedagogy.cycle3_head` |
| Zuordnung | Welche Modulrollen eine Funktionsrolle bekommt | Modul (Vorlage), Schule (Anpassung) | Vorlage im Code des Moduls, Anpassung in Ident bzw. lokal | `pedagogy.teacher` → `registry: reader` |
| Modulrolle | Bündel von Rechten eines Moduls | Modul | Code des Moduls | `registry: secretariat` |
| Recht | Eine Aktion auf einer Ressource, mit Eigenschaften | Modul, beim Core angemeldet | Code des Moduls | `registry: transition_rounds.read` |

**Zuständigkeiten**

| Teil | Verantwortung |
| --- | --- |
| Ident | Identitäten, Mitgliedschaften, Zuweisungen, eigene Funktionsrollen und angepasste Zuordnungen je Organisation; löst die Kette auf und liefert je Modul die Modulrollen mit Geltungsbereich im Claim `eduksx_roles` |
| connect | Stammdaten: Standorte, Stufen, Fachstellen, Klassen und Gruppen, Beziehungen |
| Core (`src/Access`) | Rollenkatalog, Register der Rechte, Auflösung von Rechten und Geltungsbereichen, Vererbung je Recht, Bedingungen, Funktionstrennung, Rechte-Inspektor, Protokoll; gemeinsame Oberfläche für die Zuordnung; Zuweisungen und Auflösung für Module ohne Ident |
| Modul | Rechte mit Eigenschaften, Modulrollen, Vorlage der Zuordnung, fachliche Bedingungen (z. B. Prozessstatus) |

**Mit und ohne Ident:** Katalog, Zuweisungen und Auflösung sind ein Baustein im Core. Ein Modul mit lokaler Anmeldung (`eduksx.auth.local`) führt Zuweisungen und Zuordnungen selbst, mit denselben Regeln. Mit Ident kommen sie aus dem Claim, und Ident nutzt denselben Core-Code. Ein Wechsel von lokal zu Ident übernimmt die Zuweisungen, Zuordnungen, Freigaben und Geltungsbereiche nach Validierung der stabilen Identifikatoren und ihrer Mandantenzugehörigkeit. Die Migration darf keine zusätzlichen Rechte erzeugen. Ident und der lokale Baustein nutzen dieselben Verträge und müssen bei identischen Eingaben dieselbe Entscheidung liefern (R44). Ist ein Modul an Ident angeschlossen, können lokale Zuweisungen daneben bestehen: Es gilt je Sitzung genau eine Quelle, nie die Summe beider (E108).

### Plattform- und Organisationsmodule

| Modus | Berechtigungsmodell |
| --- | --- |
| `organization` | Organisationsbezogene Funktionsrollen und Zuweisungen mit Mandant und Geltungsbereich |
| `platform` | Globale Plattformrollen für Plattformfunktionen, beispielsweise die globale Redaktion in Glossary |
| `hybrid` | Beide Modelle, mit getrennten Namensräumen, Zuweisungen und Prüfungen je Aktion und Ressource |

Das Modul deklariert seinen Modus im Manifest (`access.mode`). Die Registrierung muss für jedes Recht den passenden Kontext eindeutig festlegen; in einem Hybridmodul dürfen Plattformrechte nicht als Ersatz für eine organisationsbezogene Zuweisung dienen. Auch globale Plattformrollen bestehen aus einzeln geprüften Rechten. Öffentliche, nicht authentifizierungspflichtige Funktionen werden vom Modul ausdrücklich als solche ausgewiesen; sie öffnen keinen Zugriff auf geschützte Daten. Der Notfallzugriff bleibt ein separater, befristeter und protokollierter Ausnahmeprozess (R8). Grundrechte des Kontos (Funktionen, die jedes aktive Personenkonto ohne Zuweisung hat, nur für eigene Daten und öffentliche Inhalte) sind eine abschliessend aufgezählte Ausnahme zu R14; sie stehen nicht im Manifest, wirken weder in einer Organisation noch im Plattformkontext und sind von den öffentlichen Funktionen getrennt (E89 a; Architektur RO12, GK1–GK10).

### Berechtigungsmanifest

**Jedes Modul beschreibt seine Rechte, Modulrollen und die Vorlage der Zuordnung in einem Manifest, das der Core auswertet.** Es steht in `config/eduksx.php` und im Steckbrief des Moduls; eine eigene Datei braucht es nicht. Jedes Recht trägt seine Eigenschaften (R16): vererbbar, delegierbar, Schutzklasse, besonders schützenswert, erhöhter Schutz (E77), Freigabe nötig, Step-up nötig, Befristung nötig, Protokoll nötig, zulässige Geltungsbereiche (`scope_types`), Zweckkategorie und zulässige Akteurstypen, dazu eine Bezeichnung (`label`) für Matrix und Oberfläche. Das Manifest hat ein versioniertes und validiertes Schema; Rechte und Modulrollen besitzen stabile, modulbezogene Schlüssel. Ein besonders schützenswertes Recht (`sensitive`) verlangt immer Freigabe (`approval`) und Protokoll (`audit`) und ist weder vererbbar noch delegierbar (E43). Ein privilegiertes oder besonders schützenswertes Recht darf den Akteurstyp `guest` nicht zulassen (E44). Unbekannte oder widersprüchliche Angaben (z. B. ein besonders schützenswertes, zugleich vererbbares Recht) werden abgewiesen. `delegable` bezeichnet die Weitergabe durch Inhaber:innen, nicht die autorisierte Vergabe (R36). Wurzel, Gruppe und Bereiche dürfen in `function_roles` nicht vorkommen; gemeinsame Basisrechte legt nur der Core fest.

**Erhöhter Schutz (E77):** Felder der Datenklasse «personenbezogen» mit dem Merkmal «erhöhter Schutz» (DB-Standard B2a) liest und ändert nur, wer das eigene Recht `<ressource>.read_protected` bzw. `<ressource>.write_protected` hat. Ein solches Recht trägt die Eigenschaft `elevated`. Sie verlangt immer die Schutzklasse `privileged` und Protokoll (`audit`), schliesst `sensitive` und Vererbung aus und löst keinen Vier-Augen-Antrag aus. Delegation ist ab Werk aus. Heisst das Recht anders als `read_protected` oder `write_protected`, sagt `export` (wahr/falsch), ob es Felder bekannt gibt (F128). Drei Begriffe sind auseinanderzuhalten: `protection` ist die Schutzklasse des Rechts, `sensitive` steht für Felder der Datenklasse «besonders schützenswert», `elevated` für Felder mit dem Merkmal «erhöhter Schutz». Einzelheiten im Abschnitt «Entscheide 1.22».

**Fachliche Plattformrolle (E87):** Eine Plattformrolle ohne unmittelbare Aussenwirkung (z. B. die Moderation im Glossary) kennzeichnet das Modul im Manifest mit `functional_platform_roles`. Das Schema weist die Kennzeichnung ab, wenn ein Recht der Rolle nicht im Kontext `platform` liegt, nicht fachlich ist (`category: functional`) oder `sensitive`, `elevated`, `approval` oder die Schutzklasse `system` trägt. Vergeben wird sie in der leichten Stufe (E88). Ohne Kennzeichnung gilt E41.

**Modulrollen ohne Standardnamen (E21):** Die bisherigen Standardrollen `reader`, `editor` und `admin` (RO1 im Architektur-Konzept, heute `Abilities::STANDARD_ROLES`) sind keine Pflicht mehr. Ein Modul benennt seine Modulrollen frei; an die Stelle von `assertRolesConform()` tritt die Validierung des Manifests. Sie weist zusätzlich jede Modulrolle ab, die technische oder Rechteverwaltungsrechte mit Fachrechten mischt.

**Felder im Übergang (Etappe 2a):** `protection` ersetzt das bisherige Feld `class`, `label` bleibt Pflicht. `scope_action` (OAuth-Scope `modul:ressource.aktion`) bleibt unverändert, bis über feinere API-Scopes entschieden ist (Ausblick). `scope_types` meint Geltungsbereiche, nicht OAuth-Scopes.

**Zulässige Werte (E34):** Das Schema weist jeden anderen Wert ab.

| Feld | Werte |
| --- | --- |
| `category` | `functional` (fachlich), `technical` (technisch), `access` (Rechteverwaltung), `governance` (Kontrolle) |
| `actors` | `person`, `guest` (Zugang ohne Konto), `service` (Servicekonto) |
| `protection` | `normal`, `privileged`, `system` |
| `scope_types` | Schlüssel aus der Tabelle im Abschnitt «Geltungsbereiche und Bedingungen» |

**Schemaversion und Übergang (E32):** Das Manifest nennt seine Schemaversion (`access.schema`); dieses Konzept beschreibt Version 2. Fehlt die Angabe, gilt das bisherige Modell (Standardrollen nach RO1, Feld `class`, `assertRolesConform()`) unverändert weiter, mindestens eine Minor-Version des Core nach Etappe 2a. Ein Core-Update bricht dadurch kein Modul; jedes Modul stellt mit einem eigenen Issue um.

```php
'access' => [
    'schema' => 2,
    'mode' => 'organization',
    'abilities' => [
        'pupils.read' => ['inheritable' => true, 'delegable' => true, 'protection' => 'normal',
                          'category' => 'functional', 'actors' => ['person'],
                          'sensitive' => false, 'approval' => false, 'step_up' => false,
                          'expiry_required' => false, 'audit' => true,
                          'scope_types' => ['organization', 'site', 'class'],
                          'label' => 'Lernende lesen'],
        'pupils.read_protected' => ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                          'category' => 'functional', 'actors' => ['person'],
                          'sensitive' => false, 'approval' => false, 'step_up' => false,
                          'expiry_required' => false, 'audit' => true, 'elevated' => true,
                          'scope_types' => ['organization', 'site', 'class'],
                          'label' => 'Lernende: Felder mit erhöhtem Schutz lesen'],
        'pupils.export_sensitive' => ['inheritable' => false, 'delegable' => false, 'protection' => 'privileged',
                          'category' => 'functional', 'actors' => ['person'],
                          'sensitive' => true, 'approval' => true, 'step_up' => true,
                          'expiry_required' => true, 'audit' => true,
                          'scope_types' => ['organization'],
                          'label' => 'Lernende mit besonders schützenswerten Daten exportieren'],
    ],
    'roles' => [
        'reader'             => ['pupils.read'],
        'sensitive_exporter' => ['pupils.export_sensitive'],
    ],
    'function_roles' => [
        'pedagogy.teacher' => ['reader'],
    ],
],
```

### Lebenszyklus eines Moduls

| Ereignis | Verhalten |
| --- | --- |
| Installation | Rechte, Modulrollen und Vorlage beim Core anmelden |
| Aktivierung | freigegebene Zuordnungen werden wirksam |
| Update mit neuen oder erweiterten Rechten | Vorschau, wer Rechte gewinnt; wirksam erst nach Freigabe |
| Update mit geänderten Rechten | bestehende Freigaben werden geprüft |
| Update mit entfernten Rechten | betroffene Zuordnungen werden sofort bereinigt, ohne auf eine Freigabe zu warten |
| Deaktivierung | alle Zugriffe auf das Modul gesperrt |
| Deinstallation | aktive Zuordnungen entfernt, Historie bleibt erhalten |

Der Core bewertet die freigegebene Version des Manifests und der Zuordnungen gemeinsam. Ein Update darf neue Rechte nicht allein dadurch wirksam machen, dass eine bereits zugewiesene Modulrolle im Code erweitert wurde. Bis zur Veröffentlichung gilt für unveränderte Rechte die freigegebene Konfiguration; entfernte oder sicherheitsbedingt gesperrte Rechte sind sofort unwirksam. Kann eine kompatible Prüfung nicht mehr gewährleistet werden, verweigert der Core die betroffenen Zugriffe. Das gilt auch bei gestaffelten Modul-Updates, Migrationen und Rollbacks.

**Register im Plattformbetrieb (E24):** Mit Ident ist Ident das Register der Rechte. Es liest das Manifest aus dem Steckbrief jedes Moduls, speichert es versioniert und lässt neue oder erweiterte Rechte erst nach Vorschau und Freigabe je Organisation wirken (R29). Das Modul nennt bei jeder Prüfung seine Manifestversion; weicht sie von der in Ident freigegebenen ab, gelten die Regeln dieses Abschnitts. Ohne Ident ist der lokale Baustein des Moduls das Register.

**Freigabe von Updates (E39):** Neue oder erweiterte Rechte eines Updates gibt frei, wer `access.mappings.update` für das Modul hat. Jede Organisation kann einstellen (ab Werk aus), dass Rechte der Schutzklasse `normal`, die weder `sensitive` noch `approval` verlangen, mit einer Meldung an diese Personen von selbst wirksam werden. Privilegierte und besonders schützenswerte Rechte brauchen immer die Freigabe. Die Einstellung schaltet nur ein, wer `access.mappings.update` hat, und nur mit der genehmigenden Stelle nach E26 als zweiter Person; sie gilt nie für Rechte, die Gäste oder Servicekonten zulassen (E46).

## Schlüssel

**Jede zuweisbare Rolle hat einen festen technischen Schlüssel `bereich.rolle`; der Name, den die Schule sieht, ist frei.** Am Schlüssel sieht man, wohin die Rolle gehört, und die Liste sortiert sich nach Bereichen.

| Nr. | Regel | Beispiel |
| --- | --- | --- |
| S1 | Zuweisbare Rolle = `bereich.rolle`; ohne Punkt nur Wurzel (`person`), Gruppe (`staff`), Bereiche und `org_admin`. | `board.member` |
| S2 | Bereiche und Gruppen sind nie zuweisbar. | `administration.clerk`, nicht `administration`; sieht die Rolle AHV-Nummer oder besondere Angaben von Lernenden: `administration.pupils` (E108 b) |
| S3 | Bereich in der Einzahl, Englisch, Kleinbuchstaben, Wörter mit `_`. | `parent`, `pupil`, `provider` |
| S4 | Kein Präfix, der den Bereich wiederholt. | `administration.hr` |
| S5 | Leitung eines Bereichs = `bereich.head`, Leitung einer Teilgruppe = `bereich.<gruppe>_head`. | `care.head`, `administration.pupils_head` |
| S6 | Schulleitung heisst überall `principal`. | `pedagogy.principal`, `transition.principal` |
| S7 | Rollen heissen nach der Person oder Stelle, nie nach der Tätigkeit; Mitglieder eines Gremiums enden auf `_member` (E31). | `counseling.speech_therapist`, `pupil.class_council_member` |
| S8 | Keine Abkürzungen ausser `ict`; die deutsche Bezeichnung trägt die gewohnten Kürzel (PICTS, DaZ, HSK). | `ict.pedagogical_support` |
| S9 | Die Elternrolle steht nicht im Schlüssel, sondern im Katalog. So bleibt der Schlüssel gleich, wenn sich der Baum ändert. | `pedagogy.class_teacher` erbt von `pedagogy.teacher` |
| S10 | Eigene Rollen der Schule: `org.<bereich>.<rolle>`, damit sie nie mit Grundrollen kollidieren. | `org.pedagogy.cycle3_head` |

**Anzeigenamen:** Der Schlüssel einer Grundrolle ändert sich nie. Jede Schule kann ihr einen eigenen Anzeigenamen geben, z. B. «Schulleitung Primar» für `pedagogy.principal`. Protokolle und Matrix zeigen beides.

**Edulog:** Die Rollen aus Edulog werden als Vorschlag übernommen: `teacher` → `pedagogy.teacher`, `principal` → `pedagogy.principal`, `administration` → `administration.clerk`, `technician` → `ict.technical_support`. Der Organisations-Admin bestätigt sie. Ein Vorschlag hat keinen Geltungsbereich: Der Organisations-Admin wählt ihn bei der Bestätigung (E29). Einen stillen Standard «Organisation» gibt es nicht.

## Rollenkatalog

**Der Core liefert 102 Einträge: die Wurzel, die Gruppe Mitarbeitende, 15 Bereiche und 85 zuweisbare Grundrollen, davon 31 optional.** Oben unter `person` stehen die Bereiche ohne Anstellung (Schulbehörde, Governance, Eltern, Dienstleister, Lernende, Externe, Partnerschulen, Übertritt), unten unter `staff` die Bereiche mit Anstellung (Gesamtleitung, Therapie und Beratung, Pädagogik, Schulverwaltung, ICT, Betrieb, Betreuung). Jede aktive Rolle erbt die vererbbaren Rechte entlang ihrer Elternkette, soweit Sicherheitsbedingungen dies erlauben. Wurzel, Standardbereiche und die Gruppe Mitarbeitende sind nicht zuweisbare Knoten des Vererbungsbaums. Sie dienen der Struktur; etwaige gemeinsame Basisrechte müssen ausdrücklich im Core festgelegt und freigegeben sein, nie über eine beliebige fachliche Zuordnung. Rein visuelle, individuell angelegte Gruppen sind keine Knoten dieses Baums.

| Bereich | Rolle | Schlüssel | erbt von | Hinweis |
| --- | --- | --- | --- | --- |
| – | Person mit Zugang | `person` | – | Wurzel, nicht zuweisbar; jede Person mit bestätigter Mitgliedschaft (die Mitgliedschaft ist keine Zuweisung) |
| – | Organisations-Admin | `org_admin` | `person` | verwaltet Personen und Rollen, ohne Fachrechte (R6) |
| – | Mitarbeitende | `staff` | `person` | Gruppe, nicht zuweisbar |
| Schulbehörde | Schulbehörde / Schulpflege | `board` | `person` | Bereich; das Gremium ist zugleich Geltungsbereich |
| Schulbehörde | Behördenmitglied | `board.member` | `board` |  |
| Schulbehörde | Schulpräsidium | `board.president` | `board.member` |  |
| Governance | Governance | `governance` | `person` | Bereich; intern oder extern; prüfen, nicht bearbeiten. Ausnahmen: Die ADV (`governance.data_owner`) pflegt die Zuordnung ihres Moduls und genehmigt Anträge (Abschnitt «Rechte der Rechteverwaltung»); `governance.subject_access` setzt die eingeschränkte Bearbeitung und hebt sie auf (E84) |
| Governance | Datenschutzbeauftragte:r | `governance.data_protection_officer` | `governance` | Protokolle, Rollen-Rechte-Matrix, Verzeichnis der Datenbestände; keine Fachdaten |
| Governance | Informationssicherheitsverantwortliche:r (ISV) | `governance.security_officer` | `governance` | Sicherheitsprotokoll, Vorfälle, Matrix; keine Fachdaten |
| Governance | Anwendungsdatenverantwortliche:r (ADV) | `governance.data_owner` | `governance` | fachlich verantwortlich für die Daten einer Anwendung; Geltungsbereich: Modul; gibt Rollen und Dienstleister-Zugänge frei |
| Governance | Externe Revision | `governance.auditor` | `governance` | optional; befristet, nur lesend |
| Governance | Auskunft über eigene Personendaten (IDG) | `governance.subject_access` | `governance` | nur zusätzlich zu einer Rolle der Verwaltung (Voraussetzung wird bei der Vergabe geprüft, Etappe 2b); in keiner Admin-Rolle; Vier-Augen; Inhalt nur nach den eigenen Leserechten; reichen sie nicht für eine vollständige Auskunft, ergänzt die ADV des betroffenen Moduls und die Auskunft weist die Ergänzung aus (E50) |
| Eltern | Eltern | `parent` | `person` | Bereich |
| Eltern | Erziehungsberechtigte | `parent.guardian` | `parent` | nur Daten der eigenen Kinder |
| Eltern | Elternrat-Mitglied | `parent.council_member` | `parent.guardian` | zusätzlich Daten des Gremiums, keine weiteren Daten von Lernenden |
| Eltern | Elternrat-Präsidium | `parent.council_president` | `parent.council_member` |  |
| Dienstleister | Dienstleister | `provider` | `person` | Bereich; nur mit Vertrag (Pflichtfeld Grundlage in der Zuweisung), befristet, Geltungsbereich: Modul; jede Nutzung protokolliert |
| Dienstleister | Externer IT-Dienstleister | `provider.it_support` | `provider` | optional; Support ohne Adminrechte, sieht Konfiguration und Fehlermeldungen, keine Fachdaten |
| Dienstleister | Externer IT-Dienstleister mit Adminrechten | `provider.it_admin` | `provider.it_support` | optional; Vier-Augen-Freigabe durch ADV, Step-up, höchstens bis Auftragsende |
| Dienstleister | Auftragsbearbeiter | `provider.processor` | `provider` | optional; Bearbeiten im Auftrag (IDG), Zugriff nur im vertraglichen Umfang |
| Dienstleister | Software-Hersteller (Support) | `provider.vendor_support` | `provider` | optional; Fehleranalyse auf Anfrage, keine Fachdaten |
| Lernende | Lernende | `pupil` | `person` | Bereich |
| Lernende | Schülerin, Schüler | `pupil.student` | `pupil` | nur eigene Daten (Geltungsbereich Selbst) |
| Lernende | Mitglied Klassenrat | `pupil.class_council_member` | `pupil.student` | Geltungsbereich: Klasse |
| Lernende | Mitglied Schulparlament | `pupil.school_parliament_member` | `pupil.student` | Geltungsbereich: Standort |
| Externe | Externe | `external` | `person` | Bereich; keine Daten von Lernenden ohne ausdrückliche Zuweisung; Pflichtfeld Grundlage in der Zuweisung (E49) |
| Externe | Schulärztin, Schularzt | `external.school_doctor` | `external` | optional; nur Klassenlisten und Termine, Befunde bleiben im kantonalen System eSUK |
| Externe | Schulzahnärztin, Schulzahnarzt | `external.school_dentist` | `external` | optional; wie Schularzt (Schulzahnpflege) |
| Externe | HSK-Lehrperson | `external.heritage_language_teacher` | `external` | optional; Heimatliche Sprache und Kultur |
| Externe | Externe Fachstelle | `external.specialist` | `external` | optional; z. B. Stopp Gewalt, Prävention |
| Externe | Externe Therapeutin, externer Therapeut | `external.therapist` | `external` | optional; im Auftrag der Schule, Geltungsbereich: einzelne Lernende |
| Externe | Berufsberatung (biz) | `external.career_counselor` | `external` | optional; kantonale Berufs-, Studien- und Laufbahnberatung |
| Partnerschulen | Partnerschulen | `partner` | `person` | Bereich; Zugriff nur auf einzelne betroffene Lernende; Pflichtfeld Grundlage in der Zuweisung (E49) |
| Partnerschulen | Sonderschule | `partner.special_school` | `partner` | optional; Tagessonderschule, HPS, Schulheim |
| Partnerschulen | Lehrperson Sonderschule (ISS) | `partner.special_school_teacher` | `partner.special_school` | optional; integrierte Sonderschulung in einer eigenen Klasse |
| Partnerschulen | Spitalschule | `partner.hospital_school` | `partner` | optional |
| Partnerschulen | Privatschule | `partner.private_school` | `partner` | optional |
| Partnerschulen | Andere Volksschule | `partner.public_school` | `partner` | optional; Schulwechsel eines Kindes (Fall C) |
| Partnerschulen | Weiterführende Schule | `partner.upper_secondary_school` | `partner` | optional; Mittel- und Berufsfachschule beim Übertritt |
| Übertritt | Übertritt | `transition` | `person` | Bereich; nur für Schulen mit Übertritt; alle Zuweisungen enden mit dem Abschluss; Pflichtfeld Grundlage in der Zuweisung (E49) |
| Übertritt | Abgebende Schulverwaltung | `transition.administration` | `transition` | optional; Geltungsbereich abgebende Schulgemeinde |
| Übertritt | Leitung abgebende Schulverwaltung | `transition.administration_head` | `transition.administration` | optional; erfasst Personen der eigenen Gemeinde (Fall B) |
| Übertritt | Prüfung der eigenen Lieferung | `transition.delivery_reviewer` | `transition` | optional; Zusatzrolle, gilt nur neben einer der beiden Rollen der abgebenden Schulverwaltung (E133) |
| Übertritt | Abgebende Schulleitung | `transition.principal` | `transition` | optional; meist ohne Modulrechte, z. B. nur Unterzeichnende |
| Übertritt | Abgebende Lehrperson | `transition.teacher` | `transition` | optional; meist Klassenlehrperson; Zugang ohne Konto; Geltungsbereich Klasse im Übertritt |
| Gesamtleitung | Gesamtleitung | `leadership` | `staff` | Bereich |
| Gesamtleitung | Geschäftsleitung | `leadership.executive_board` | `leadership` | optional |
| Gesamtleitung | Leitung Bildung | `leadership.education_head` | `leadership` | optional |
| Therapie und Beratung | Therapie und Beratung | `counseling` | `staff` | Bereich; alle Daten besonders schützenswert (R5) |
| Therapie und Beratung | Logopädie | `counseling.speech_therapist` | `counseling` |  |
| Therapie und Beratung | Psychomotorik | `counseling.psychomotor_therapist` | `counseling` |  |
| Therapie und Beratung | Psychotherapie | `counseling.psychotherapist` | `counseling` |  |
| Therapie und Beratung | Audiopädagogik | `counseling.audio_educator` | `counseling` |  |
| Therapie und Beratung | Schulsozialarbeit | `counseling.school_social_worker` | `counseling` |  |
| Therapie und Beratung | Schulpsychologischer Dienst | `counseling.school_psychologist` | `counseling` | optional, oft regional |
| Pädagogik | Pädagogik | `pedagogy` | `staff` | Bereich |
| Pädagogik | Schulleitung | `pedagogy.principal` | `pedagogy` | meist je Standort |
| Pädagogik | Schulleitungsassistenz | `pedagogy.principal_assistant` | `pedagogy` | optional; erbt nicht von der Schulleitung |
| Pädagogik | Lehrperson | `pedagogy.teacher` | `pedagogy` |  |
| Pädagogik | Klassenlehrperson | `pedagogy.class_teacher` | `pedagogy.teacher` | Geltungsbereich: Klasse |
| Pädagogik | Fachlehrperson | `pedagogy.subject_teacher` | `pedagogy.teacher` | Geltungsbereich: Kurs oder Fach |
| Pädagogik | Vikariat lang | `pedagogy.long_term_substitute` | `pedagogy.teacher` | befristet, wie Lehrperson; kantonal angestellt |
| Pädagogik | Schulische Heilpädagogik / Förderlehrperson | `pedagogy.special_needs_teacher` | `pedagogy.teacher` | Integrative Förderung, auch spezialisierte Förderlehrperson; besonders schützenswert (R5) |
| Pädagogik | DaZ-Lehrperson | `pedagogy.second_language_teacher` | `pedagogy.teacher` | Deutsch als Zweitsprache |
| Pädagogik | Kurslehrperson | `pedagogy.course_teacher` | `pedagogy.teacher` | optional; Kurse, Begabtenförderung |
| Pädagogik | Lehrperson Mittelschulvorbereitung | `pedagogy.exam_prep_teacher` | `pedagogy.teacher` | optional; Vorbereitungskurs für die Aufnahmeprüfung |
| Pädagogik | Berufswahl-Coach | `pedagogy.career_coach` | `pedagogy` | optional; schulinterne Begleitung der Berufswahl, auch ohne Lehrdiplom |
| Pädagogik | Kurzvikariat | `pedagogy.short_term_substitute` | `pedagogy` | höchstens 3 Tage, kommunal angestellt; weniger als Lehrperson |
| Pädagogik | Schulassistenz | `pedagogy.school_assistant` | `pedagogy` |  |
| Pädagogik | Klassenassistenz | `pedagogy.class_assistant` | `pedagogy` | Geltungsbereich: Klasse |
| Pädagogik | Zivildienstleistende | `pedagogy.civilian_service` | `pedagogy` | optional, befristet |
| Pädagogik | Praktikantinnen und Praktikanten | `pedagogy.intern` | `pedagogy` | optional, befristet |
| Pädagogik | Mitglied Schulkonferenz | `pedagogy.school_conference_member` | `pedagogy` | Gremium der Lehrpersonen eines Standorts |
| Schulverwaltung | Schulverwaltung | `administration` | `staff` | Bereich |
| Schulverwaltung | Schulverwaltung allgemein | `administration.clerk` | `administration` | allgemeine Aufgaben der Verwaltung; nie für AHV-Nummer oder besondere Angaben von Lernenden (E108 b, dafür `administration.pupils` oder enger) |
| Schulverwaltung | Schulverwaltungsleitung | `administration.head` | `administration` |  |
| Schulverwaltung | Fachbereich Mitarbeitende | `administration.hr` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Mitarbeitende | `administration.hr_head` | `administration.hr` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Lernende | `administration.pupils` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Lernende | `administration.pupils_head` | `administration.pupils` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Sonderpädagogik | `administration.special_needs` | `administration` | besonders schützenswert (R5) |
| Schulverwaltung | Leitung Fachbereich Sonderpädagogik | `administration.special_needs_head` | `administration.special_needs` | besonders schützenswerte Rechte stehen ausdrücklich in der Rolle (R5) |
| Schulverwaltung | Fachbereich Finanzen | `administration.finance` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Finanzen | `administration.finance_head` | `administration.finance` | Geltungsbereich = Fachstelle |
| Schulverwaltung | Fachbereich Infrastruktur / Liegenschaften | `administration.facilities` | `administration` |  |
| Schulverwaltung | Leitung Fachbereich Infrastruktur / Liegenschaften | `administration.facilities_head` | `administration.facilities` | Geltungsbereich = Fachstelle |
| ICT | ICT | `ict` | `staff` | Bereich |
| ICT | Leitung ICT | `ict.head` | `ict` | weitere ICT-Rollen nach Bedarf zusätzlich zuweisen |
| ICT | Pädagogischer ICT-Support (PICTS) | `ict.pedagogical_support` | `ict` | meist je Standort |
| ICT | Technischer ICT-Support (TICTS) | `ict.technical_support` | `ict` | meist je Standort |
| ICT | Systemadministration | `ict.system_admin` | `ict` | Einstellungen, Anbindungen und Servicekonten der Schule; keine Fachdaten |
| ICT | Applikationsverantwortliche:r | `ict.application_manager` | `ict` | technisch verantwortlich für ein Modul; Geltungsbereich: Modul |
| ICT | Lizenzverwaltung | `ict.license_manager` | `ict` | Lizenzen und Zuteilungen |
| Betrieb | Betrieb | `operations` | `staff` | Bereich |
| Betrieb | Hauswart / Hausdienst | `operations.caretaker` | `operations` | meist je Standort |
| Betrieb | Hauswartleitung | `operations.caretaker_head` | `operations.caretaker` |  |
| Betrieb | Hallenwart | `operations.hall_caretaker` | `operations` |  |
| Betrieb | Reinigung | `operations.cleaner` | `operations` |  |
| Betrieb | Schulbusfahrerin, Schulbusfahrer | `operations.bus_driver` | `operations` |  |
| Betreuung | Betreuung / Tagesstrukturen | `care` | `staff` | Bereich; Hort, Mittagstisch, Tagesschule |
| Betreuung | Betreuungsperson | `care.carer` | `care` |  |
| Betreuung | Leitung Betreuung | `care.head` | `care.carer` | erbt bewusst von der Betreuungsperson, weil die Leitung selbst betreut |

**Fachstellen:** Ist ein Fachbereich als Fachstelle organisiert, ist die Fachstelle eine Einheit (Geltungsbereich). Mitarbeitende erhalten die Rolle des Fachbereichs, die Leitung die Rolle `<fachbereich>_head`, die von ihr erbt.

**Stellen ohne Anmeldung:** Volksschulamt, kjz, KESB, Polizei und Gemeindeamt erhalten keine Rolle. Sie bekommen Daten über eine Schnittstelle oder einen Export; jede Bekanntgabe wird mit ihrer Grundlage und der Kategorie der empfangenden Stelle protokolliert (wie das Pflichtfeld Grundlage nach E49).

**Funktionen ohne Modulrechte:** Eine Funktionsrolle braucht nicht in jedem Modul Rechte. Sie kann in einem Modul nur als Adresse, Eingeladene oder Unterzeichnende vorkommen.

**Leitungen:** Der Rollenbaum ist kein Organigramm. Schulleitung, Gesamtleitung, Schulverwaltungsleitung und Leitung ICT erben vom jeweiligen Bereich, nicht automatisch die Rechte der Personen, die sie führen. Das Schulpräsidium (`board.president`) erbt als Behördenmitglied ausdrücklich von `board.member`. Leitungen einer Teilgruppe (Fachbereich, Hauswart, Betreuung) erben wie im Katalog festgelegt. Für weitere Aufgaben braucht es zusätzliche Zuweisungen.

## Geltungsbereiche und Bedingungen

**Jede organisationsbezogene Zuweisung nennt eine Zielorganisation und mindestens einen gültigen Geltungsbereich; sie gilt nur für die fachlich definierten Ressourcen darin und in den Einheiten, die der Geltungsbereich enthält.** Es braucht deshalb keine Rolle «Lehrperson Schulhaus Nord», sondern die Rolle Lehrperson mit dem Geltungsbereich Schulhaus Nord.

| Geltungsbereich | Schlüssel | Beispiel | enthält | Hinweis |
| --- | --- | --- | --- | --- |
| Organisation | `organization` | Sekundarschulgemeinde | alle Standorte, Einheiten, Klassen, Gruppen und Kurse der Organisation | grösster Bereich einer Schule |
| Standort | `site` | Schulhaus Nord | Klassen, Gruppen und Kurse des Standorts | jedes Schulhaus ist ein Standort |
| Einheit | `unit` | Fachstelle, Gremium | – | organisatorische Einheit ohne Klassen |
| Stufe | `level` | Kindergarten, Primarstufe, Sekundarstufe | – |  |
| Klasse | `class` | Klasse 3a | – | gilt je Schuljahr |
| Gruppe | `group` | Fördergruppe, Betreuungsgruppe | – | gilt je Schuljahr |
| Fach | `subject` | Mathematik | – |  |
| Kurs | `course` | Wahlfach Informatik | – | gilt je Schuljahr |
| Modul | `module` | Registry | – | z. B. für ADV, Applikationsverantwortliche, Dienstleister |
| Einzelne Lernende | `pupil` | ein Kind | – | Partnerschulen, externe Therapien, ISS |
| Beziehung | `relation` | eigene Kinder, zugeordnete Personen | – | Eltern |
| Selbst | `self` | eigene Daten | – | Lernende |
| Übertritt | `transition` | Übertritt 2027 | Klassen im Übertritt | endet mit dem Abschluss |
| Abgebende Schulgemeinde | `sending_organization` | Primarschule X | ihre Klassen im Übertritt | eine externe Gemeinde ist kein Standort der eigenen Schule |
| Klasse im Übertritt | `transition_class` | 6a der Primarschule X | – | auch mit Stellenteilung |
| Einzelner Schulwechsel | `transition_case` | zufällige Kennung | – | Pseudonym, Personendatum; nur in Tokens für die Registry der aufnehmenden Organisation (F123) |

Die Spalte «enthält» legt die Hierarchie fest (E34): Eine Zuweisung auf einen Standort gilt auch für dessen Klassen, Gruppen und Kurse. Stufe, Fach, Modul und Beziehungen sind zusätzliche oder unabhängige Dimensionen. «Selbst» und «Beziehung» werden anhand der Identität und aktuellen Zuordnung geprüft, nicht über die Hierarchie einer Klasse. Standorte, Einheiten, Stufen und Klassen kommen aus der angemeldeten Quelle der Geltungsbereiche: im Plattformbetrieb connect, im lokalen Betrieb das Modul selbst (E35). Jede Referenz nutzt einen stabilen, typisierten und im Zielmandanten validierten Schlüssel statt eines Anzeigenamens. Der Zielmandant wird separat gespeichert; ein organisationsweiter Geltungsbereich wird ausdrücklich als `organization` mit passender ID angegeben und niemals aus einer leeren Scope-Liste abgeleitet. Das Schema legt eindeutige Typen (z. B. `site`, `class`, `group`, `level`) fest. Unbekannte, widersprüchliche oder mandantenfremde Referenzen verweigern den Zugriff; der Core entfernt bei der Auflösung keine einschränkende Dimension. Die Plattform liegt ausserhalb jeder Organisation: Der Super-Admin hat keinen Geltungsbereich in einer Schule, nur den protokollierten Notfallzugriff.

**Quelle der Geltungsbereiche (E35):** Für jeden Typ, den ein Modul verwendet, ist eine Quelle angemeldet. Sie prüft, ob eine ID im Zielmandanten gültig ist, nennt, was die ID enthält, und sagt je Ressource, über welches Merkmal ein Datensatz zu einem Geltungsbereich gehört. Daraus baut der Core Einzelprüfung und Abfrageeinschränkung. Ohne angemeldete Quelle für einen Typ wird der Zugriff verweigert (R34). Den Vertrag legt Etappe 2a fest.

**Schuljahr (E35):** Klassen, Gruppen und Kurse gelten je Schuljahr; ihre ID wechselt mit dem Schuljahr. Zuweisungen mit einem solchen Geltungsbereich enden spätestens am 31. Juli und gehen nicht von selbst auf die Klasse des nächsten Schuljahrs über.

**Kein Ausweiten:** Jedes Recht behält den Geltungsbereich seiner Zuweisung. Wer als PICTS für das ganze Schulhaus und als Klassenlehrperson für die 3a zugewiesen ist, hat die Rechte der Klassenlehrperson trotzdem nur in der 3a. Rechte als Eltern hängen immer an der Beziehung zum eigenen Kind, auch im Elternrat.

**Kombinierte Geltungsbereiche:** Eine Zuweisung kann mehrere Geltungsbereiche haben; sie gelten alle zugleich (UND). Mehrere Zuweisungen sind getrennte Zugriffswege (ODER). Ein Geltungsbereich schränkt nur ein: Er erweitert nie, was ein Recht erlaubt, und ersetzt keine Beziehung oder Bedingung. Beim Klassenrat bleibt das Recht «eigene Daten» deshalb bei den eigenen Daten, auch mit dem Geltungsbereich Klasse.

| Funktion | Kombination |
| --- | --- |
| Stufenleitung | Standort + Stufe |
| Fachlehrperson | Standort + Klasse + Fach |
| Applikationsverantwortliche | Organisation + Modul |
| Externer Dienstleister | Organisation + Modul, mit Enddatum |
| Abgebende Lehrperson | Übertritt + abgebende Schulgemeinde + Klasse im Übertritt |
| Schulsozialarbeit | Standort + zugeordnete Lernende |
| Betreuungsperson | Standort + Betreuungsgruppe |

```json
{"role": "org.pedagogy.cycle3_head",
 "organization_id": "org-001",
 "scopes": {"site": "site-nord", "level": "cycle-3"}}
```

Je Typ steht in einer Zuweisung genau ein Wert. Zwei Klassen sind zwei Zuweisungen.

**Bedingungen:** Fall, Prozessstatus (z. B. Übertritt nur im Entwurf bearbeiten), einzelnes Objekt, Datenkategorie oder Feld sind keine Geltungsbereiche einer Zuweisung. Das Modul prüft sie über einen Haken im Core, nachdem Recht und Geltungsbereich erfüllt sind. Ein Zugriff ist nur erlaubt, wenn Recht, Geltungsbereich und alle Bedingungen über denselben Zuweisungsweg erfüllt sind. Nicht vererbbare Rechte, Befristung und Step-up werden pro Einzelrecht geprüft; die Pflichtfreigabe prüft die Vergabe, nicht der einzelne Zugriff (E67); eine Ablehnung eines Zugriffswegs darf nicht durch Vermischung mit einem anderen Zugriffsweg umgangen werden. Übergeordnete Sperren und Funktionstrennung gelten unabhängig von alternativen Zugriffswegen.

## Zuweisung und Zugang

**Rechte kommen auf drei Wegen zu einer Person oder einem System: über die Zuweisung einer Funktionsrolle, über einen befristeten Zugang ohne Konto oder als Servicekonto mit Modulrollen.**

| Art | Für wen | Inhalt | Ende |
| --- | --- | --- | --- |
| Zuweisung | Personen mit Konto | Funktionsrolle + Geltungsbereich + Beginn und Ende; im Bereich `provider` zusätzlich immer die Vertragsreferenz, in `external`, `partner` und `transition` die Grundlage (Vertrag, Auftrag oder Verfahren; E49) | Enddatum oder Überprüfung zum Schuljahreswechsel |
| Zugang ohne Konto | abgebende Lehrpersonen, Eltern; Lernende vorerst nicht (E80) | Funktionsrolle + Geltungsbereich wie bei einer Zuweisung (E38); Link und Einmalcode oder Zugangscode (E70, E71), gebunden an eine Klasse im Übertritt oder ein Kind; nur Hashes gespeichert, Sperre nach Fehlversuchen | Frist oder Abschluss, immer befristet |
| Servicekonto des Moduls | Schnittstellen ohne Ident | einzelne Scopes des Moduls, keine Funktionsrolle (lokale Zuweisung von Modulrollen: F14, F24); verwaltet von der Systemadministration (`ict.system_admin`); mit Fachrechten nur nach Freigabe der ADV des Moduls (E36) | Enddatum |
| Dienst mit Token von Ident | Schnittstellen mit Ident | einzelne Scopes, nie Modul- oder Plattformrollen (E118); eine Organisation oder die Plattform; mehr als technische Rechte nur nach Freigabe der ADV des Moduls (E36) | Enddatum: höchstens 12 Monate, mit privilegierten Rechten und im Plattformkontext 90 Tage |

- Eine Person kann mehrere Zuweisungen haben; die Rechte werden vereinigt, jedes im eigenen Geltungsbereich.
- **Stellvertretung** gibt es auf zwei Wegen (E30): durch die Vergabestelle als befristete Zuweisung nach den Regeln der Vergabe, oder durch die Inhaberin bzw. den Inhaber als Delegation (nur delegierbare, aktuell wirksame Rechte im eigenen Umfang; endet spätestens mit der Quellzuweisung). Jede Delegation bestätigt eine zweite Person (E73); die vertretene Person behält ihre Rolle.
- **Enddatum Pflicht** bei Vikariat, Praktikum, Zivildienst, Stellvertretung und Übertritt. Alle übrigen Zuweisungen werden zum Schuljahreswechsel überprüft.
- **Versäumte Überprüfung (E28):** Ab 1. Juni erinnert Ident bzw. der lokale Baustein an fällige Überprüfungen. Ist eine Zuweisung 30 Tage nach Schuljahresbeginn nicht bestätigt, wird sie gesperrt, nicht gelöscht; sie lässt sich kontrolliert reaktivieren.
- **Besonders schützenswerte Rollen** werden über einen Vier-Augen-Antrag zugewiesen. Sensibel ist eine Zuweisung, wenn die wirksame Zuordnung ihrer Funktionsrolle in irgendeinem Modul ein Recht mit `sensitive` oder `approval` enthält (E37, E43). Mehrere Zuweisungen lassen sich in einem Sammelantrag genehmigen, z. B. zum Schuljahreswechsel; der Antrag zeigt jede Person mit Rolle und Geltungsbereich einzeln, und jede Zeile lässt sich einzeln ablehnen. Gibt eine geänderte Zuordnung ein solches Recht dazu, gilt die Freigabe dieser Änderung (R15) für alle bestehenden Zuweisungen der Rolle; die Vorschau nennt die Betroffenen, und einzelne lassen sich ausnehmen.
- **Rechte auf Felder mit erhöhtem Schutz** (`elevated`, E77) machen eine Zuweisung nicht zum Vier-Augen-Antrag. Die Vergabe verlangt wie jede privilegierte Vergabe den zweiten Faktor der vergebenden Person (R7); die Zuweisung an die eigene Person bleibt ausgeschlossen (E36).
- **Keine Zuweisung an die eigene Person** ohne eine zweite Person, auch nicht bei normalen Rollen (E36).
- **Letzter Admin (E37):** Die letzte wirksame `org_admin`-Zuweisung einer Organisation lässt sich nicht entziehen. Sie und die letzte genehmigende Stelle (E26) werden bei versäumter Überprüfung nicht gesperrt, sondern dem Schulpräsidium, der ISV und der bzw. dem Datenschutzbeauftragten gemeldet. Die Ausnahme gilt höchstens 30 weitere Tage; ist die Zuweisung dann nicht bestätigt, meldet Ident den Fall dem Plattformbetrieb, der nur auf schriftlichen Auftrag der Schule nach dem Verfahren für den ersten Organisations-Admin (E25) handelt. Im lokalen Betrieb entscheidet das Schulpräsidium. Die Zuweisung bleibt bis zum Entscheid wirksam und gemeldet (E48).
- Ein **Konto in Ident** bekommen Eltern und Lernende erst, wenn ein Modul es wirklich braucht; bis dahin weist Ident Anmeldungen von Lernenden ab, und die Einführung bekommt ein eigenes Issue. Der Zugang ohne Konto ist ein Baustein im Core.
- Zugänge ohne Konto laufen über dieselbe Kette wie Zuweisungen: Der Gast erhält eine Funktionsrolle mit Geltungsbereich, das Modul lässt den Akteurstyp `guest` nur bei dafür vorgesehenen Rechten zu (E38), nie bei privilegierten oder besonders schützenswerten Rechten. Link und Code gehen über getrennte Kanäle; über denselben Kanal an dieselbe Adresse darf ein Einmalcode nur gehen, wenn er erst auf Anforderung in der laufenden Anmeldung erzeugt wird und höchstens 10 Minuten gilt (E70). Statt Einmalcodes kann ein Zugang einen Zugangscode tragen, der bis zur Frist mehrfach gilt und nur per Brief oder persönlich übergeben wird (E71). Ein Zugang gilt höchstens 90 Tage (die Organisation kann die Dauer verkürzen, nicht verlängern) und endet früher mit Frist oder Abschluss; er nennt wie jede Zuweisung seiner Bereiche die Grundlage (E49); jeder Zugriff eines Gastes wird protokolliert (E44). Sie sind an einen konkreten Zielmandanten, Zweck und Sitzung gebunden, nicht frei weitergebbar. Einmalcodes werden atomar verbraucht; Fehlversuche sperren den Zugang, auch beim Zugangscode; Sperren und Ablauf gelten auch für bereits gestartete Sitzungen. Verlangte Freigaben und Schutzbedingungen dürfen nicht über den kontolosen Weg umgangen werden.
- Servicekonten sind eigenständige technische Identitäten, keine Stellvertretung von Personen. Wer ein Servicekonto verwaltet, erhält dadurch keine Fachrechte; ein Servicekonto mit Fachrechten gibt die ADV des Moduls frei (E36). Das Geheimnis eines Servicekontos wird nur einmal angezeigt; Ausstellung, Wechsel und jeder Zugriff mit Fachrechten werden protokolliert (E47). Nur ausdrücklich für technische Identitäten zulässige Rechte dürfen zugewiesen werden; benötigte Freigaben sind einzuhalten. Rechte mit nicht erfüllbaren interaktiven Step-up- oder Funktionstrennungsbedingungen werden verweigert; einzige Ausnahme sind Rechte im Plattformkontext, dort sind Servicekonten vom Step-up ausgenommen (E65). Für Rechte mit erhöhtem Schutz ersetzen bei Servicekonten die Massnahmen nach E77 j den zweiten Faktor; solange Ident und die Module sie nicht durchsetzen, erhält kein Servicekonto ein solches Recht.

### Übertritt

**Beim Übertritt arbeiten Personen der abgebenden Schule befristet mit; ihre Rechte reichen nie über die eigene Gemeinde und den eigenen Übertritt hinaus.** Der Bereich Übertritt ist optional und hat vier Rollen: Abgebende Schulverwaltung, deren Leitung, Abgebende Schulleitung und Abgebende Lehrperson.

| Fall | Situation | Wie die Zuweisungen entstehen |
| --- | --- | --- |
| A | Eigene Schulgemeinde mit beiden Stufen | Vorschlag, die Schule bestätigt: Die Registry schlägt sie aus bestehenden Zuweisungen vor, z. B. Klassenlehrperson der 6. Klasse → Abgebende Lehrperson, mit dem Übertrittsverfahren als Grundlage. Die Rechteverwaltung bestätigt die Liste in einem Schritt und kann einzelne Einträge abwählen. Vorher gibt ein Vorschlag keine Rechte; nach 14 Tagen verfällt er und wird gelöscht (UT5) |
| B | Externe Schulgemeinde, z. B. Primarschule auf Gemeindegebiet und Sekundarschule als Kreisschulgemeinde | Die aufnehmende Schulverwaltung lädt die abgebende ein. Deren Leitung schlägt Personen der eigenen Gemeinde vor, die aufnehmende Schulverwaltung bestätigt je Person (UT6). |
| C | Schulwechsel eines einzelnen Kindes | Zuweisung nur für dieses Kind, mit einer zufälligen Kennung der Registry als Geltungsbereich, nie mit der Kennung des Kindes (UT7) |

Alle Zuweisungen im Übertritt enden spätestens mit seinem Abschluss und tragen ein Enddatum, spätestens den 31. Juli vor Beginn des Schuljahres der Aufnahme (UT8).

**Führung und Austausch (E123):** Die Registry der aufnehmenden Organisation führt den Übertritt, Ident führt nur die Zuweisungen (UT1). Die Registry meldet Eröffnen, Änderungen und Abschluss von Server zu Server (UT3). Nach dem Abschluss gibt es keinen Zugriff, auch wenn ein Token die Rolle noch trägt: Das prüft die Registry bei jedem Zugriff selbst (UT8). Massgebend ist EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3d (I19, UT1 bis UT13). Bis die Fachperson Datenschutz entschieden hat, wird nur mit erfundenen Daten erprobt (UT13).

**Externe Organisationen:** Herkunftsorganisation und Zielorganisation sind getrennte Angaben. Die aufnehmende Zielorganisation ist Eigentümerin der Zuweisung und bestätigt die betroffene externe Identität, die Rolle, den Übertritt, die abgebende Schulgemeinde und die Klasse bzw. das einzelne Kind. Die abgebende Organisation darf nur innerhalb des ausdrücklich delegierten Bereichs Vorschläge erfassen; daraus entstehen keine selbständigen Rechte im Zielmandanten. Jede Anfrage wird im Kontext genau einer Zielorganisation geprüft. Es gibt keinen direkten Zugriff auf Daten einer fremden Organisation aufgrund einer Rolle im Herkunftsmandanten (R22, R42).

## Anpassung durch die Schule

**Eine Schule passt das Modell an ihre Organisation an, ohne Code zu ändern; die Grundrollen und ihre Schlüssel bleiben unverändert.** Eine eigene Rolle hat genau eine Elternrolle und ist unmittelbar oder über weitere eigene Rollen von genau einer Grundrolle abgeleitet. Sie gibt nur Rechte dazu. Kennt ein Modul die eigene Rolle nicht, gelten ausschliesslich die vererbbaren Rechte aus den freigegebenen Zuordnungen ihrer Elternkette; dies ist keine direkte Zuordnung der Eltern-Modulrollen.

| Die Schule darf | Die Schule darf nicht |
| --- | --- |
| optionale Grundrollen ein- und ausschalten | Grundrollen ändern oder löschen |
| Grundrollen eigene Anzeigenamen geben | den Schlüssel einer Grundrolle ändern |
| eigene Funktionsrollen `org.<bereich>.<rolle>` anlegen, Anzeigenamen ändern, archivieren (höchstens 3 eigene Ebenen) | einer Rolle Rechte wegnehmen, die sie von der Elternrolle erbt |
| eigene visuelle Bereiche und Gruppen zum Ordnen anlegen (nicht zuweisbar) | eine Eltern-Kind-Beziehung im Vererbungsbaum ohne additive Vererbung anlegen |
| die Zuordnung Funktionsrolle → Modulrollen anpassen, ausgehend von der Vorlage des Moduls | Modulrollen aus einzelnen Rechten zusammenstellen |
| Rollen mit Geltungsbereich und Enddatum zuweisen | besonders schützenswerte Modulrollen ohne Vier-Augen-Antrag zuweisen |
| die Rollen-Rechte-Matrix der eigenen Organisation ansehen und exportieren | Rechte der Schutzklasse `system` vergeben; Rollen einer anderen Organisation sehen |

**Zuordnung anpassen:** Ohne Einstellung gilt die Vorlage des Moduls. Jede Anpassung ist versioniert und protokolliert; vor dem Speichern zeigt eine Vorschau, wer Rechte gewinnt oder verliert. Die Oberfläche dafür ist ein gemeinsamer Baustein aus dem Core (E55). Später kann ein Modul zusätzlich erlauben, eigene Modulrollen aus einzelnen Rechten zu bauen; deshalb melden die Module ihre Rechte schon jetzt mit allen Eigenschaften beim Core an.

### Zustände der Zuordnung

| Zustand | Verhalten |
| --- | --- |
| Standard | verwendet die aktuelle freigegebene Vorlage des Moduls |
| Individuell | verwendet die Zuordnung der Schule |
| Keine Zuordnung | die Rolle erhält ausdrücklich keine direkten Modulrollen; eine leere Zuordnung aktiviert die Vorlage nicht wieder |

Geerbte Rechte bleiben in allen drei Zuständen erhalten, soweit sie nach Sicherheitsregeln gültig sind. Jede individuelle Zuordnung lässt sich auf die Vorlage zurücksetzen; auch das Zurücksetzen durchläuft die Wirkungsanalyse und nötige Freigaben.

**Visuelle Gruppierung und Vererbung:** Der Katalog unterscheidet eine Elternreferenz für die Sicherheitsvererbung (`parent_role_id`) und eine separate Referenz für visuelle Gruppen (`category_id`). Die Umgruppierung ändert keine Rechte. Rollenbeziehungen bleiben mandantenbezogen, zyklenfrei und auf die festgelegte Tiefe begrenzt. Schlüssel sind dauerhaft stabil, auch für individuelle Rollen; gleichlautende individuelle Schlüssel sind nur innerhalb desselben Mandanten eindeutig.

### Lebenszyklus einer Rolle

| Zustand | Bedeutung |
| --- | --- |
| Entwurf | wird vorbereitet, nicht zuweisbar; Freigabe über den Vier-Augen-Antrag, wo nötig |
| Aktiv | zuweisbar und wirksam |
| Abgelöst | bestehende Zuweisungen wirken weiter, keine neuen Zuweisungen oder Ableitungen |
| Gesperrt | sofort unwirksam, keine neuen Zuweisungen oder Ableitungen; reversibel über kontrollierte Freigabe |
| Archiviert | nicht mehr wirksam, bleibt im Protokoll nachvollziehbar |

Vor dem Ablösen oder Archivieren zeigt der Core die Wirkung auf untergeordnete Rollen, Zuweisungen und Zuordnungen. Eine Rolle mit aktiven Abhängigkeiten wird nur mit einer geführten Migration archiviert. Eine sicherheitsbedingte Sperrung ist jederzeit ohne vorherige Migration möglich. Wird eine Elternrolle gesperrt, sind Zuweisungen an diese Rolle und die von ihr abgeleiteten Rollen bis zur kontrollierten Bereinigung unwirksam; unabhängige, weiterhin gültige Zuweisungen bleiben erhalten. Die Reaktivierung muss auch die Auswirkungen auf abgeleitete Rollen und zwischenzeitliche Änderungen prüfen. Das Deaktivieren einer optionalen Grundrolle folgt denselben Regeln und darf keine unbemerkte Rechteausweitung verursachen.

## Administration

**Verwalten und fachlich Bearbeiten sind getrennt: Keine Admin-Rolle sieht dadurch Fachdaten.** In kleinen Schulen kann dieselbe Person mehrere dieser Aufgaben haben, ausser Kontrolle und Verwaltung zugleich (E47); sie bleiben trotzdem getrennte Rollen.

| Rolle | Verantwortung | Fachdaten |
| --- | --- | --- |
| Super-Admin (Plattform) | Plattformbetrieb, Schutzklasse `system` | nein; besonders schützenswerte Daten und Felder mit erhöhtem Schutz nur über den Notfallzugriff (höchstens 60 Minuten, protokolliert; E79) |
| Organisations-Admin (`org_admin`) | Personen, Zuweisungen, eigene Rollen | nein |
| Systemadministration (`ict.system_admin`) | Einstellungen, Anbindungen, Servicekonten der Schule | nein |
| Applikationsverantwortliche (`ict.application_manager`) | Technik eines Moduls | nein |
| Zuordnung verwalten (eigenes Recht) | Zuordnung Funktionsrolle → Modulrollen eines Moduls | nein |
| Fachliche Modulrolle | fachliche Admin-Aufgaben, z. B. Export mit AHV-Nummer, Einschulung abschliessen | ja, im Geltungsbereich |
| ADV (`governance.data_owner`) | fachliche Verantwortung für die Daten eines Moduls, gibt Rollen und Dienstleister-Zugänge frei | nach eigenen Rechten |
| Datenschutz und ISV | Kontrolle: Protokolle, Matrix, Vorfälle | nein |

Ein Modul hat keine Admin-Rolle, die Technik und Fachliches mischt. Das Modul kennzeichnet technische, fachliche und Governance-Rechte eindeutig im Register; der Core validiert auch angepasste Zuordnungen und geerbte Rechte gegen die Zweckbindung der Funktionsrolle. Technische und reine Rechteverwaltungsrollen dürfen dadurch keine Fachrechte erhalten; eine Person mit zusätzlicher fachlicher Aufgabe erhält dafür eine separate fachliche Rolle. Der Notfallzugriff ist kein Umgehen dieser Trennung: Er benötigt einen dokumentierten Anlass, begrenzten Umfang, Step-up, maximal 60 Minuten Laufzeit, die Meldung an die Organisations-Admins, die ISV und die bzw. den Datenschutzbeauftragten und die nachträgliche Kontrolle (E42); eine vorgängige Zweitfreigabe ist gemäss bestehendem Notfallkonzept nicht erforderlich.

**Plattformrollen (E41):** Globale Plattformrollen (Modus `platform` und `hybrid`, z. B. die globale Redaktion in Glossary) vergibt der Plattformbetrieb. Jede Vergabe braucht eine zweite Person des Plattformbetriebs, nie die begünstigte; gibt es keine zweite Person, bleibt der Antrag offen. Die Vergabe verlangt Step-up, ist auf höchstens 12 Monate befristet und wird protokolliert. Der Plattformbetrieb überprüft alle Plattformrollen halbjährlich; eine nicht bestätigte Rolle wird nach 30 Tagen gesperrt. Die letzte wirksame Super-Admin-Zuweisung lässt sich nicht entziehen. Eine Plattformrolle gewährt keine Fachrechte eines Mandanten (R45). Ohne Ident führt der Core diese Rollen selbst nach denselben Regeln (E82). Ausnahme: Eine im Manifest gekennzeichnete fachliche Plattformrolle (E87) vergibt eine Person mit dem Plattformrecht der Rechteverwaltung ohne zweite Person, mit jährlicher Überprüfung und Meldung an den Plattformbetrieb (E88).

### Rechte der Rechteverwaltung

**Auch die Verwaltung von Rollen und Rechten läuft über einzelne Rechte des Core.** So kann z. B. eine Applikationsverantwortliche die Zuordnung ihres Moduls bearbeiten, ohne Rollen zuweisen zu dürfen. Die Berechtigung zur Verwaltung ersetzt keine fachliche Vergabebefugnis. Sie ist zusätzlich auf erlaubte Zielrollen, Rechte, Module, Mandanten, Geltungsbereiche und Zeiträume zu begrenzen. Der Core unterscheidet drei Vorgänge:

- **Vergabe (Assignment):** Eine ausdrücklich autorisierte Vergabestelle darf innerhalb ihrer Vergabebefugnis Rollen zuweisen, auch wenn ein darin enthaltenes Recht nicht delegierbar ist; in diesem Fall gelten weiterhin die Schutz-, Freigabe- und Befristungsregeln. Die Vergabestelle muss das fachliche Recht nicht selbst besitzen.
- **Delegation:** Inhaber:innen dürfen nur explizit delegierbare, aktuell wirksame Rechte innerhalb des eigenen Umfangs und der verbleibenden Laufzeit weitergeben. Eine Weiterdelegation setzt eine eigene ausdrückliche Befugnis voraus; der Entzug der Quellzuweisung beendet abhängige Delegationen.
- **Genehmigung:** Eine berechtigte, unabhängige zweite Person bestätigt eine konkrete Zuweisung oder Änderung. Sie erhält dadurch keine Fachrechte. Der Antrag allein gewährt keinen Zugriff.

Alle Wege (auch Rollenänderungen, Dienstkonten, Kopien, Stellvertretung, Einladungen und automatische Vergabe) prüfen die effektive Rechteausweitung samt geerbten Rechten. Niemand darf sich allein zusätzliche Rechte verschaffen, weder direkt noch über Gruppen, Zuordnungen oder eine andere Identität im eigenen Auftrag.

| Recht | Funktion |
| --- | --- |
| `access.roles.read` | Rollen ansehen |
| `access.roles.create` | eigene Rollen erstellen |
| `access.roles.update` | Rollen bearbeiten |
| `access.roles.archive` | Rollen ablösen und archivieren |
| `access.roles.suspend` | Rollen sofort sperren |
| `access.assignments.read` | Zuweisungen ansehen |
| `access.assignments.create` | Rollen zuweisen |
| `access.assignments.revoke` | Zuweisungen entziehen |
| `access.assignments.suspend` | Zuweisungen sofort sperren |
| `access.mappings.read` | Zuordnungen ansehen |
| `access.mappings.update` | Zuordnungen bearbeiten |
| `access.approvals.review` | Anträge prüfen |
| `access.approvals.approve` | Anträge genehmigen |
| `access.delegations.manage` | Stellvertretungen verwalten |
| `access.reviews.manage` | jährliche Überprüfung durchführen |
| `access.matrix.export` | Rollen-Rechte-Matrix exportieren |
| `access.inspector.use` | Rechte-Inspektor verwenden |
| `access.audit.read` | Sicherheitsprotokoll ansehen |
| `access.audit.export` | Sicherheitsprotokoll exportieren (E75) |
| `access.audit.hold` | Halt auf Einträgen des Sicherheitsprotokolls beantragen und bestätigen (E76) |

**Vorlage der Rechteverwaltung (E27):** Der Core liefert für die `access.*`-Rechte diese Vorlage; die Schule passt sie wie jede Zuordnung an. Geltungsbereich ist der der Zuweisung (ADV und Applikationsverantwortliche: ihr Modul). Selbstgenehmigung bleibt ausgeschlossen (R32). Ändert die Applikationsverantwortliche eine Zuordnung, gibt die ADV des Moduls die Änderung frei: Eine technische Rolle bestimmt nicht allein über Fachrechte.

| Funktionsrolle | `access.*`-Rechte |
| --- | --- |
| `org_admin` | `roles.*`, `assignments.*`, `mappings.read`, `approvals.review`, `approvals.approve`, `delegations.manage`, `reviews.manage`, `matrix.export`, `inspector.use` |
| `governance.data_owner` | `mappings.read`, `mappings.update`, `assignments.read`, `approvals.review`, `approvals.approve`, `matrix.export` |
| `ict.application_manager` | `mappings.read`, `mappings.update`, `matrix.export`, `inspector.use` |
| `governance.data_protection_officer` | `roles.read`, `assignments.read`, `mappings.read`, `matrix.export`, `inspector.use`, `audit.read`, `audit.export`, `audit.hold` |
| `governance.security_officer` | wie Datenschutz, dazu `roles.suspend` und `assignments.suspend` für Sicherheitsvorfälle |
| `governance.auditor` | `roles.read`, `assignments.read`, `mappings.read`, `matrix.export`, `audit.read` |
| `board.president` | `approvals.review`, `approvals.approve` (genehmigende Stelle nach E26) |

**Genehmigende Stelle (E26):** Für Vier-Augen-Anträge genehmigt in dieser Reihenfolge eine zweite Person mit `org_admin`, die ADV des betroffenen Moduls oder das Schulpräsidium; nie die antragstellende oder begünstigte Person. Fehlt eine solche Person, bleibt der Antrag offen; der Plattformbetrieb springt bei Anträgen nicht ein. Damit eine Organisation nicht blockiert, bleiben der letzte Organisations-Admin und die letzte genehmigende Stelle für höchstens 30 weitere Tage von der automatischen Sperre ausgenommen (E37, E48).

**Erster Organisations-Admin (E25):** Den ersten `org_admin` einer Organisation setzt der Plattformbetrieb auf schriftlichen Auftrag der Schule, protokolliert. Wirksam wird die Zuweisung erst nach Bestätigung durch eine von der Schule benannte Stelle (z. B. Schulpräsidium); das Verfahren steht im Abschnitt «Abgrenzung Ident und Core» (E54). Zulässig ist das, weil `org_admin` keine Fachrechte hat (R6); der Plattformbetrieb erhält dadurch keine Rechte in der Organisation. Weitere `org_admin` vergibt die Schule selbst.

### Veröffentlichung von Berechtigungskonfigurationen

Änderungen an Rollen, ihren Elternbeziehungen, Modulzuordnungen, Manifesten und Freigaben folgen einem einheitlichen Verfahren:

1. Entwurf auf Basis einer bestimmten aktiven Version erstellen.
2. Technisch validieren und effektive Rechte einschliesslich aller abgeleiteten Rollen, Zuweisungen und Delegationen vergleichen.
3. Die benötigten Freigaben einholen; eine Rechteausweitung mit privilegierten oder besonders schützenswerten Rechten sowie jede eigene Rechteausweitung erfordert eine unabhängige Genehmigung.
4. Genehmigungen an den unveränderbaren Inhalt, die Basisversion, betroffene Mandanten und den genehmigten Umfang binden. Bei einer materiellen Änderung oder abweichender Basisversion erneut validieren und, sofern nötig, genehmigen.
5. Die neue Version atomar veröffentlichen, betroffene Berechtigungs- und Sitzungscaches invalidieren und den Vorgang protokollieren.

Zustände: Entwurf, validiert, zur Freigabe, genehmigt, veröffentlicht, abgelehnt, abgelöst. Nur eine veröffentlichte Version darf Rechte gewähren; die Zustandswechsel sind berechtigt und protokolliert. Paralleländerungen dürfen keine Freigabe auf eine andere Version übertragen. Sicherheitsbedingte Entzüge und Sperren sind sofort wirksam und warten nicht auf eine Veröffentlichung oder Wirkungsanalyse. Sie werden unverzüglich protokolliert und dürfen durch Rollback oder Freigabe eines älteren Entwurfs nicht wieder aufgehoben werden.

### Funktionstrennung

**Eine Person darf mehrere Rollen haben, aber nie zwei Schritte desselben Vorgangs ausführen, die getrennt sein müssen.** Niemand genehmigt den eigenen Antrag, die eigene Rechteausweitung oder die eigene Rechnung, weder direkt noch über eine Stellvertretung. Diese dynamische Trennung gilt von Anfang an und passt auch für kleine Schulen. Eine Kombination ist ab Werk fest ausgeschlossen, damit Kontrolle und Verwaltung getrennt bleiben (E47): Wer eine Rolle im Bereich `governance` hat, erhält weder `org_admin` noch `ict.system_admin`. Geprüft wird am Recht: Kontrolle (`access.audit.read`) und Vergabe (`access.assignments.create`, `access.roles.create`, `access.roles.update`) liegen nie bei derselben Person; der Core weist Zuweisungen und Zuordnungen ab, die das ergeben. Weitere Verbote bestimmter Rollenkombinationen (statische Trennung, z. B. externe Revision und Sachbearbeitung) sind im Modell vorbereitet und kommen später als Einstellung je Schule.

## Durchsetzung und Auditierung

### Einheitliche serverseitige Prüfung

Jeder Zugriff wird über den gemeinsamen Access-Baustein geprüft. Der Core stellt Verträge für Einzelprüfung, verbindliche Autorisierung, Einschränkung von Abfragen und Erklärung einer Entscheidung bereit; die konkreten PHP-Schnittstellen werden in Etappe 2 festgelegt. Die Prüfung verifiziert den Akteur (Person, Gast oder Servicekonto), Sitzung, Zielmandant bzw. Plattformkontext und Modulstatus; anschliessend werden pro Zugriffsweg Zuweisung, Gültigkeit, Sperren, Manifest- und Konfigurationsversion, Einzelrecht, Vererbbarkeit, sämtliche Geltungsbereiche, Beziehungen, fachliche Bedingungen, Funktionstrennung und Step-up ausgewertet; die Freigabe ist mit der wirksamen Zuweisung schon geprüft (E67). Ist kein vollständiger Weg zulässig oder eine zwingende Prüfung nicht auflösbar, wird verweigert.

Die Module setzen die Prüfung an jeder geschützten Aktion durch, insbesondere:

| Zugriff | Durchsetzung |
| --- | --- |
| Listen, Suche, Dashboards, Statistiken | Datenbank- und Suchabfragen bereits auf erlaubte Datensätze/Felder einschränken, vor Pagination, Aggregation und Ausgabe |
| Detailansicht, Bearbeitung, API | jede Aktion und jedes konkrete Objekt prüfen; Änderungen an Zielobjekten und deren Beziehungen innerhalb des Schreibvorgangs absichern |
| Dokumente und Exporte | beim Erstellen, Abrufen und Bekanntgeben prüfen, einschliesslich direkter Downloads |
| Hintergrundprozesse, Benachrichtigungen und Schnittstellen | definierter Akteur und Mandant; Rechte zum Ausführungs- bzw. Auslieferungszeitpunkt erneut prüfen |
| Cache | nach Mandant, Akteur bzw. wirksamem Rechtekontext und Version trennen; keine Daten aus fremden oder veralteten Rechtekontexten ausliefern |

Die Abfrageeinschränkung muss zur Einzelprüfung konsistent sein, auch bei Beziehungen und mehreren Zuweisungen. Bedingungen, die nicht sicher in einer Abfrage abgebildet werden können, sind vor Ausgabe sicher auszuwerten oder die betroffene Abfrage ist zu verweigern. Die Oberfläche allein ist nie eine Sicherheitsgrenze.

### Sicherheitsprotokoll

Die Nachvollziehbarkeit jeder Zugriffentscheidung bleibt erhalten. Protokolle dürfen jedoch keine vollständigen Dateninhalte, Zugangscodes, Tokens, Geheimnisse oder unnötige Personendaten enthalten. Soweit nötig werden stabile Referenzen, Zeitpunkt, Akteur, Zielmandant, Modul, Recht, Ergebnis und Grund, Zuweisungs- und Konfigurationsreferenzen sowie eine Korrelations-ID erfasst.

| Kategorie | Erfasste Ereignisse |
| --- | --- |
| Zugriffsentscheidungen und Sicherheitsereignisse | verweigerte Entscheidungen, erlaubte Entscheidungen nach Protokollumfang (E33), Sperren, fehlgeschlagene Prüfungen, auffällige Zugriffe |
| Rollenverwaltung und Zuordnungen | Erstellung, Änderung, Vererbung, Versionierung, Zuweisung und Entzug |
| Freigaben und Delegation | Antrag, Genehmigung, Ablehnung, Stellvertretung, Vergabe und deren Herkunft |
| Besonders schützenswerte Daten und Bekanntgaben | Zugriffe mit besonders schützenswerten Rechten (`sensitive`), Exporte und Weitergaben (E81); Zugriffe mit erhöhtem Schutz (`elevated`) gehören zur ersten Kategorie (E77 l); Setzen, Aufheben und Einsicht bei eingeschränkter Bearbeitung (E84 g) |
| Notfallzugriff und technische Sicherheit | Beginn, Ende, Anlass, Umfang und Verwendung des Notfallzugriffs; sicherheitsrelevante Systemereignisse; Sichtung des Notfallzugriffs mit Ergebnis (E42); Ausstellung und Wechsel der Geheimnisse von Servicekonten (E47) |

**Protokollumfang (E33):** Jede Entscheidung ist erklärbar (R19, Rechte-Inspektor). Protokolliert werden Ablehnungen, Zugriffe mit privilegierten oder besonders schützenswerten Rechten, Bekanntgaben und Exporte, alle Vorgänge der Rechteverwaltung (`access.*`), der Notfallzugriff, alle Zugriffe von Gästen und von Servicekonten mit Fachrechten und Zugriffe mit Rechten, die im Manifest `audit` verlangen. Übrige erlaubte Zugriffe werden nicht einzeln protokolliert; ein lückenloses Verhaltensprotokoll der Mitarbeitenden wäre nicht verhältnismässig. Aus demselben Grund stehen gleiche erlaubte Zugriffe einer Person mit einem fachlichen Plattformrecht je Zeitfenster als ein Eintrag mit Anzahl im Protokoll (E105). Prüfungen nur für die Anzeige sind keine Zugriffe und stehen nie im Protokoll (E107).

**Aufbewahrung (E40):** Der Core liefert je Kategorie eine Vorgabe ab Werk; die Organisation passt sie vor dem Produktivbetrieb an ihre Vorschriften an und dokumentiert Abweichungen. Nach Ablauf der Frist löscht der Core die Einträge von selbst; die Löschung wird als Zählung ohne Personendaten vermerkt. Umsetzung im Sicherheitsprotokoll: F76 bis F79 (leere Hülle nach DB-Standard A7a, Frist ab dem Ende-Eintrag, Halt auf einer Auswahl).

| Kategorie | Vorgabe ab Werk | Frist läuft ab |
| --- | --- | --- |
| Zugriffsentscheidungen und Sicherheitsereignisse | 12 Monate | Ereignis |
| Rollenverwaltung und Zuordnungen | 5 Jahre | Ende der Zuweisung bzw. Ablösung der Version |
| Freigaben und Delegation | 5 Jahre | Ende der freigegebenen Zuweisung oder Delegation |
| Besonders schützenswerte Daten und Bekanntgaben | 5 Jahre | Ereignis |
| Notfallzugriff und technische Sicherheit | 5 Jahre (Notfallzugriff), 12 Monate (Systemereignisse) | Ereignis |

Die Werte sind eine Vorgabe des Core und keine Rechtsauskunft. Über die Frist hinaus bleiben Einträge nur erhalten, wenn für sie ein Halt gesetzt ist, etwa wegen eines Sicherheitsvorfalls, eines Auskunftsgesuchs oder eines Verfahrens: auf Antrag, mit zweiter Person und höchstens 5 Jahre je Halt (E76, F78, F83). Ohne Ende-Eintrag gilt die Obergrenze von 10 Jahren (F77 a). **OFFEN** (Betriebskonzept der Organisation): Der Eingang eines Auskunftsgesuchs oder eines Vorfalls muss einen Antrag auf einen Halt auslösen, damit betroffene Einträge nicht während des Verfahrens ablaufen. Protokolle dienen der Nachvollziehbarkeit und Sicherheit, nicht der Leistungs- oder Verhaltenskontrolle.

**Kontrolle (E42):** Jeder Notfallzugriff wird den Organisations-Admins, der ISV und der bzw. dem Datenschutzbeauftragten gemeldet. ISV oder Datenschutzbeauftragte:r sichten ihn innert höchstens 5 Arbeitstagen (Vorgabe ab Werk; die Organisation kann die Frist verkürzen, nicht verlängern) und halten das Ergebnis fest. Bleibt die Sichtung aus, geht die Meldung an das Schulpräsidium.

Auditdaten sind eigene geschützte Ressourcen mit Mandantentrennung, gesonderten Leserechten, überprüfbarem Integritätsschutz und restriktiver Löschung. Je Kategorie legt die Organisation dokumentiert Zweck, notwendige Details, Aufbewahrung, Zugriff und Löschung fest; die konkrete Konfiguration erfolgt vor Produktivbetrieb nach Datenschutz- und Sicherheitsprüfung. Ein Modul darf eine durch die Policy vorgeschriebene Protokollierung nicht abschalten. Kann ein kritischer Zugriff nicht zuverlässig und dauerhaft protokolliert werden, wird er verweigert.

## Regeln

**45 Regeln halten das Modell sicher und prüfbar.** Sie unterstützen die Umsetzung der Datenschutz- und Informationssicherheitsanforderungen: nur so viele Rechte wie für die Aufgabe nötig, Verwalten getrennt vom Bearbeiten, alles nachvollziehbar. Die rechtliche und organisatorische Konformität ist je Einsatz zu prüfen.

| Nr. | Regel |
| --- | --- |
| R1 | Geprüft wird immer das Recht, nie der Name einer Rolle. |
| R2 | Vererbung ist nur additiv: Eine aktive Rolle erhält die zulässigen vererbbaren Rechte ihrer Elternkette und kann weitere Rechte erhalten. Es gibt keine frei konfigurierbaren Deny-Rechte; zwingende Schutzregeln und Sperren bleiben wirksam. |
| R3 | Jede Rolle hat höchstens eine Elternrolle (Baum). Mehrere Aufgaben = mehrere Zuweisungen; die Rechte werden vereinigt. |
| R4 | Jede eigene Rolle stammt von genau einer Grundrolle ab und hat genau eine Elternrolle. Ohne eigene Modulzuordnung erhält sie nur zulässige geerbte Rechte aus ihrer Elternkette. |
| R5 | Besonders schützenswerte Rechte werden nie vererbt: Sie stehen in jeder Rolle ausdrücklich, auch beim Kombinieren und Kopieren, und ihre Zuweisung läuft über den Vier-Augen-Antrag. |
| R6 | Verwalten ist nicht Sehen: Der Organisations-Admin vergibt Rollen, bekommt dadurch aber keine Fachrechte. Niemand gibt sich selbst eine Rolle ohne eine zweite Person, auch nicht über ein Servicekonto (E36). Geregelte Ausnahme: die gründende Person einer leeren, selbst gegründeten Organisation (E89 b). Eine fachliche Plattformrolle vergibt nie die begünstigte Person (E88). |
| R7 | Keine Rechteausweitung: Delegation liegt vollständig innerhalb der eigenen gültigen delegierbaren Rechte, Geltungsbereiche und Laufzeit. Privilegierte Vergaben und wo verlangt die Nutzung erfordern Step-up (zweiter Faktor, höchstens 15 Minuten alt, nach API-Guideline); 15 Minuten sind die Obergrenze, eine Seite darf eine kürzere Frist verlangen (F82). Wer ein privilegiertes Recht nutzt, ist mit zweitem Faktor angemeldet (KONZEPT-ANMELDUNG §3 im Architektur-Repository, E77 d); Servicekonten haben keinen zweiten Faktor (E65, E77 j). |
| R8 | Rechte der Schutzklasse `system` hat nur der Plattformbetrieb; der Super-Admin bekommt besonders schützenswerte Rechte und Rechte mit erhöhtem Schutz (`elevated`) nur über den Notfallzugriff (E79). |
| R9 | Zuweisungen haben ein Enddatum oder werden zum Schuljahreswechsel überprüft; bei befristeten Einsätzen und im Übertritt ist das Enddatum Pflicht. Eine nicht überprüfte Zuweisung wird 30 Tage nach Schuljahresbeginn gesperrt (E28); ausgenommen sind für höchstens 30 weitere Tage der letzte Organisations-Admin und die letzte genehmigende Stelle (E37, E48). Zuweisungen auf Klassen, Gruppen und Kurse enden mit dem Schuljahr (E35). |
| R10 | Jede Änderung an Rollen, Zuordnungen und Zuweisungen steht im Sicherheitsprotokoll; die Matrix je Organisation lässt sich als ISMS-Nachweis erzeugen. |
| R11 | Grundrollen sind mit dem Core versioniert. Ändert ein Update geerbte Rechte, sieht der Organisations-Admin die Abweichung vor dem Wirksamwerden. |
| R12 | Stellvertretung ist eine befristete Zuweisung durch die Vergabestelle oder eine Delegation durch die Inhaberin bzw. den Inhaber (E30); jede Delegation bestätigt eine zweite Person (E73), und besonders schützenswerte Rechte sind nie delegierbar (E43). |
| R13 | Zugänge ohne Konto sind immer befristet und an eine Klasse im Übertritt oder ein Kind gebunden; sie laufen über Funktionsrolle und Geltungsbereich (E38), gelten höchstens 90 Tage, tragen nie privilegierte oder besonders schützenswerte Rechte und jeder Zugriff wird protokolliert (E44). Link und Code gehen über getrennte Kanäle, ausser der Einmalcode entsteht erst auf Anforderung in der laufenden Anmeldung (E70); ein mehrfach verwendbarer Zugangscode geht nur per Brief oder persönlich hinaus (E71). Lernende erhalten vorerst keinen Zugang ohne Konto (E80). Kein Zugang in diesem Sinn ist die einmalige Bestätigung des ersten Organisations-Admins per Link und Einmalcode (E54): Sie trägt keine Funktionsrolle und gewährt keine Rechte; die Regeln für die Kanäle (E70) gelten auch dort. **Nachtrag vom 31.12.2026 (F142):** Beschlossen ist eine einzige Ausnahme für abgebende Lehrpersonen (Architektur KONZEPT-IDENT UT9 a bis h) und für Eltern auf Wunsch der Zugang ohne Brief (KONZEPT-ROLLEN RO21 c). Umgesetzt mit F145 h (Core #570), ab Werk aus; für alle andern Gäste weist der Baustein solche Rechte weiter ab. |
| R14 | Ohne zugewiesenes oder gültig geerbtes Recht gibt es keinen Zugriff (Default Deny). Einzige Ausnahme sind die abschliessend aufgezählten Grundrechte des Kontos eines Moduls (E89 a); alles nicht Aufgezählte bleibt verweigert. |
| R15 | Die Zuordnung Funktionsrolle → Modulrollen ändert nur, wer das eigene Recht dafür hat. Betrifft sie privilegierte oder besonders schützenswerte Rechte, bestätigt eine zweite Person; niemand gibt einer eigenen Rolle allein neue Rechte. |
| R16 | Jedes Recht trägt Eigenschaften: vererbbar, delegierbar, Schutzklasse (`normal`, `privileged`, `system`), besonders schützenswert, erhöhter Schutz (`elevated`, E77), Vier-Augen nötig, Step-up nötig, Befristung nötig, Protokoll nötig, zulässige Geltungsbereiche, Zweckkategorie und zulässige Akteurstypen. |
| R17 | Jedes Recht behält den Geltungsbereich seiner Zuweisung; Zuweisungen weiten einander nicht aus. Rechte als Eltern hängen an der Beziehung zum Kind. |
| R18 | Reguläre Änderungen und Entzüge wirken spätestens nach 5 Minuten, auch bei gültigen Tokens. Sperren, sicherheitsbedingte Entzüge, Entzüge privilegierter und besonders schützenswerter Rechte sowie Moduldeaktivierungen wirken sofort ab Eingang der Meldung von Ident, spätestens nach dem nächsten Abgleich; ist Ident nicht erreichbar, wirken sie für normale Rechte spätestens mit dem Tokenablauf (5 Minuten); befristete Zuweisungen enden exakt zum Ablaufzeitpunkt (R38). |
| R19 | Jede Entscheidung über einen Zugriff lässt sich erklären: Recht, Modulrolle, Funktionsrolle, geerbt von, Geltungsbereich, Gültigkeit, Bedingungen. |
| R20 | Schlüssel folgen dem Schema S1–S10; eigene Rollen tragen das Präfix `org.`. |

**Betrieb, Lebenszyklus und Durchsetzung**

| Nr. | Regel |
| --- | --- |
| R21 | Eine Zuweisung kann mehrere Geltungsbereiche haben, die alle zugleich gelten. Ein Geltungsbereich schränkt nur ein und erweitert nie, was ein Recht erlaubt. |
| R22 | Jede organisationsbezogene Prüfung berücksichtigt zwingend genau einen Zielmandanten. Rollen und Daten ausserhalb dieses Mandanten sind nicht erreichbar; externe Personen benötigen eine explizite Zuweisung im Zielmandanten (R42). |
| R23 | Rollen haben einen Lebenszyklus: Entwurf, Aktiv, Abgelöst, Gesperrt, Archiviert. |
| R24 | Eine Rolle mit aktiven Abhängigkeiten wird nur mit Wirkungsanzeige und, wenn nötig, geführter Migration abgelöst oder archiviert; sofortige sicherheitsbedingte Sperren bleiben jederzeit möglich. |
| R25 | Niemand führt zwei Schritte desselben Vorgangs aus, die getrennt sein müssen. Ab Werk liegen Kontrolle und Vergabe nie bei derselben Person (E47); weitere Verbote von Rollenkombinationen sind vorbereitet. |
| R26 | Für jede Vergabe oder Delegation braucht es das passende `access.*`-Recht und eine ausdrückliche Befugnis für den Zielmandanten, die Rollen, Rechte, Geltungsbereiche und Laufzeit. Die Inhaberdelegation ist zusätzlich auf delegierbare Rechte beschränkt (R36). |
| R27 | Die Herkunft jedes wirksamen Rechts bleibt nachvollziehbar: Zuweisung, Funktionsrolle, Quellrolle, Modulrolle, direkt oder geerbt, Geltungsbereich, Gültigkeit, Version, Freigabe. Ob ein Recht vererbt wird, prüft der Core beim einzelnen Recht, nicht bei der Modulrolle. |
| R28 | Installation, Update, Deaktivierung und Deinstallation eines Moduls berücksichtigen seine Rechte und Zuordnungen. |
| R29 | Neue oder erweiterte Rechte aus einem Update werden erst nach Vorschau und Freigabe wirksam; entfernte Rechte werden ab der nächsten geschützten Prüfung sofort entzogen. Normale Rechte ohne `sensitive` und `approval` können auf Einstellung der Organisation mit Meldung von selbst wirksam werden, nie für Gäste und Servicekonten (E39, E46). |
| R30 | Jede veröffentlichte Berechtigungskonfiguration hat eine eindeutige Version. |
| R31 | Sicherheitsrelevante Änderungen werden vor der Freigabe simuliert (Vorschau, wer Rechte gewinnt oder verliert). |
| R32 | Eigene Rechteausweitungen werden weder direkt noch indirekt selbst genehmigt. |
| R33 | Rechte werden auf dem Server geprüft; die Oberfläche ist keine Sicherheitsgrenze. |
| R34 | Fehlen Berechtigungsangaben, sind sie ungültig oder nicht auflösbar, wird der Zugriff verweigert. |
| R35 | Jede Regel ist durch automatisierte Sicherheitstests zu prüfen; diese Tests sind Pflicht in jeder Etappe. Jeder Test nennt die Regel, die er prüft; die CI weist nach, dass jede Regel mindestens einen Test hat. |
| R36 | Autorisierte Vergabe, Inhaberdelegation und unabhängige Genehmigung sind getrennte Vorgänge. Nicht delegierbare Rechte sind nur über den autorisierten Vergabeweg und unter Einhaltung ihrer Schutzregeln zuweisbar. |
| R37 | Konten, Zuweisungen und Rollen können sofort und unabhängig von einer Migration gesperrt werden. Abhängige Zugriffswege werden unwirksam; Reaktivierung ist kontrolliert. |
| R38 | Die Fristen von R18 sind technisch durchzusetzen. Der Core hält den Sperr- und Sicherheitsversionsstand lokal, aktualisiert ihn über Meldungen von Ident und einen regelmässigen Abgleich und prüft jeden geschützten Zugriff gegen diesen lokalen Stand. Ist der Stand veraltet, werden privilegierte und besonders schützenswerte Rechte verweigert; übrige Rechte bleiben bis zum Ablauf des Tokens nutzbar. |
| R39 | Berechtigungskonfigurationen werden je betroffener Organisation vollständig und atomar veröffentlicht. Ein Rücksetzen darf keine zwischenzeitlichen Sperren oder Entzüge aufheben. |
| R40 | Genehmigungen sind an eine unveränderbare Version, Basisversion und den genehmigten Umfang gebunden; relevante Änderungen erfordern eine erneute Prüfung/Freigabe. |
| R41 | Autorisierung gilt auch für Datenabfragen, Suche, Berichte, statistische Auswertungen, Exporte, Dateien, Hintergrundprozesse und Schnittstellen. |
| R42 | Externe Personen erhalten explizite, befristete und von der Zielorganisation bestätigte Zuweisungen in dieser Organisation. Die Herkunftsorganisation allein begründet keinen Zugriff. |
| R43 | Auditdaten unterliegen eigenen Zugriffsrechten, Datenminimierung, Mandantentrennung, Integritätsschutz und dokumentierten Aufbewahrungs- und Löschregeln. |
| R44 | Betrieb mit Ident und lokaler Betrieb nutzen dieselbe Prüfungslogik und liefern bei identischen Eingaben dasselbe Ergebnis; Migrationen dürfen keine Rechte ausweiten. |
| R45 | Globale Plattformrechte und organisationsbezogene Rechte werden in getrennten Kontexten geprüft; eine Plattformrolle gewährt keine Fachrechte eines Mandanten. |

## Beispiel

**M. Muster hat zwei Zuweisungen und bekommt in Registry die Vereinigung beider Rollen, jeweils nur in ihrem Geltungsbereich.** Die Modulrollen sind erfunden, nicht die heutige Registry-Konfiguration.

| Zuweisung | Geltungsbereich | Kette der Funktionsrollen | Modulrollen in Registry |
| --- | --- | --- | --- |
| Klassenlehrperson bis 31.07.2027 | Klasse 3a | `pedagogy.class_teacher` ← `pedagogy.teacher` ← `pedagogy` ← `staff` ← `person` | `reader` (aus `pedagogy.teacher`) + `class_teacher` |
| Stufenleitung Zyklus 3 (eigene Rolle) | Schulhaus Nord + Zyklus 3 | `org.pedagogy.cycle3_head` ← `pedagogy.teacher` ← … | `reader` (aus `pedagogy.teacher`) + `editor` (von der Schule dazugegeben) |

Das Modul liefert die Vorlage im Code; die Schule kann sie anpassen. Ident löst die Kette mit der angepassten Zuordnung auf und liefert je Modul die Modulrollen mit Geltungsbereich.

```php
// config/eduksx.php eines Moduls: Vorlage, die Schule kann sie anpassen
'function_roles' => [
    'pedagogy.teacher'             => ['reader'],
    'pedagogy.class_teacher'       => ['class_teacher'],
    'administration.clerk'         => ['secretariat'],   // ohne AHV-Nummer und besondere Angaben von Lernenden (E108 b)
    'administration.pupils'        => ['pupil_office'],  // mit diesen Angaben (E108 b)
    'pedagogy.principal'           => ['school_head'],
    'administration.special_needs' => ['special_needs'], // besonders schützenswert: nicht vererbt (R5)
    'org_admin'                    => [],                // verwaltet nur (R6)
],
```

```json
{
  "eduksx_roles": {
    "organization_id": "org-001",
    "version": "org-001/42",
    "modules": {
      "registry": [
        {"role": "reader", "scopes": {"class": "class-3a"}, "inherited": true, "assignment": "a-17", "source_role": "pedagogy.teacher", "valid_until": "2027-07-31T22:00:00Z"},
        {"role": "class_teacher", "scopes": {"class": "class-3a"}, "inherited": false, "assignment": "a-17", "source_role": "pedagogy.class_teacher", "valid_until": "2027-07-31T22:00:00Z"},
        {"role": "reader", "scopes": {"site": "site-nord", "level": "cycle-3"}, "inherited": true, "assignment": "a-23", "source_role": "pedagogy.teacher"},
        {"role": "editor", "scopes": {"site": "site-nord", "level": "cycle-3"}, "inherited": false, "assignment": "a-23", "source_role": "org.pedagogy.cycle3_head"}
      ]
    }
  }
}
```

## Umsetzung

**Das Konzept wird in zehn Etappen umgesetzt (dazu 6b für das Glossary); jede ist für sich lauffähig, und Registry kann ohne Ident umstellen, sobald die Core-Etappen 2 und 5 fertig sind.** Datenschutzprüfung und automatisierte Sicherheitstests (R35) sind in jeder Etappe Pflicht. Kombinierte Geltungsbereiche, Herkunft je Recht, Delegationskontrolle, Mandantentrennung, Sperren, versionsgebundene Freigabe, minimale Wirkungsanalyse, Funktionstrennung und serverseitige Durchsetzung gehören bereits in die Etappen 2 und 3, einschliesslich des lokalen Betriebs in Etappe 2. Etappen 8 bis 10 ergänzen diese Grundlogik durch erweiterte Analysen, Verwaltung und Benutzeroberflächen; ein Modul darf nicht vor den für seine Rechte nötigen Sicherheitsprüfungen produktiv umgestellt werden.

**Bestehende Module (E32):** Glossary und Registry arbeiten bis zu ihrer Umstellung mit dem bisherigen Modell weiter. Registry geht mit dem heutigen Rollenmodell in Betrieb; Etappe 6 ist keine Voraussetzung für den Produktivstart. Registry hält vor dem Produktivstart in seiner Datenschutzdokumentation fest, welche Regeln dieses Konzepts bis zur Umstellung nicht gelten und welche Ersatzmassnahmen greifen (E50).

| Etappe | Repo | Inhalt | hängt ab von | Issue |
| --- | --- | --- | --- | --- |
| 1 Konzept | Core | `docs/KONZEPT-ROLLEN.md` | – | Core #147 |
| 2 Katalog und Prüfung | Core | Katalog mit Schlüsseln und Anzeigenamen; Rechte mit Eigenschaften; Vorlage und anpassbare Zuordnung; Vererbung, Mandanten, Geltungsbereiche und Bedingungen; lokale Vergabe, Sperren, Freigaben, Veröffentlichung, Wirkungsanalyse, Audit und Abfrageeinschränkung; gemeinsame Verträge für Ident | 1 | Core #148 (2a Katalog, Manifest, Prüfung), #156 (2b lokale Zuweisungen, Vergabe, Sperren), #157 (2c Zuordnung, Veröffentlichung, Audit) |
| 3 Zuweisungen in Ident | Ident | Zuweisungen, eigene Rollen, angepasste Zuordnungen je Organisation, Vier-Augen, versionsgebundene Freigaben und atomare Veröffentlichung, Claim, Sperr- und Versionsdienst, Entzug und Parität zum lokalen Betrieb | 2 | Ident #36 |
| 4 Externe Schulgemeinden | Ident | Übertritt Fälle A, B, C; Einladung, Herkunfts- und Zielorganisation, kontrollierte externe Vergabe | 3 | Ident #37 |
| 5 Zugang ohne Konto | Core | Link, Einmalcode oder Zugangscode (E70, E71), Sperre, Befristung; gebunden an Zielorganisation und Klasse oder Kind; Sitzungsentzug und Schutz vor Wiederverwendung | 2 | Core #149 |
| 6 Registry umstellen | Registry | Vorlage mit neuen Schlüsseln, admin aufteilen, mehrere Zuweisungen, Migration; Autorisierung von Listen, Detailzugriffen, Suche, Exporten, Dateien und Prozessen | 2, 5 (lokal); zusätzlich 3, 4 (mit Ident) | Registry #322 |
| 6b Glossary umstellen | Glossary | Manifest nach Schema 2 im Modus `hybrid` (globale Redaktion als Plattformrollen, Organisations-Admin in der Organisation); Gates auf die Rechte-Matrix umstellen, zuerst ohne Ident; unabhängig von Etappe 6, die Reihenfolge ergibt sich aus der Kapazität (E51) | 2 (lokal); zusätzlich 3 (mit Ident) | Glossary #682 |
| 7 Stammdaten und Einbindung | Ident, connect, UI | Stammdaten aus connect als Quelle der Geltungsbereiche; Ident bindet den gemeinsamen Baustein der Rechteverwaltung ein und ergänzt, was nur Ident hat (Plattformrollen, erster Organisations-Admin); keine eigenen Bildschirme für Zuweisung, Rollen und Zuordnung (E55) | 3, 10, connect | Ident #38 |
| 8 Rechte-Inspektor | Core, Ident | erklärt jede Entscheidung, erweiterte Wirkungsanalyse und Vorschau (Grundlogik bereits 2 und 3) | 2, 3 | Core #152 |
| 9 Lebenszyklus und Funktionstrennung | Core, Ident | erweiterte Bedienung des Rollenlebenszyklus, geführte Migration, Abhängigkeitsanalyse, vorbereitete Kombinationsverbote (Sperren und dynamische Funktionstrennung bereits 2 und 3) | 2, 3 | Core #153 |
| 10 Gemeinsame Rechteverwaltung | Core, UI | Standard-Oberfläche, einmal gebaut für alle Module und für Ident (E55): Zuweisungen, Rollen mit Vererbungsbaum, visueller Gruppierung und Anzeigenamen, Matrix, Zuordnung, Kataloge, Geltungsbereiche, Inspektor, Wirkungsanalyse, Rollenvergleich, Freigaben, Überprüfung, Protokoll, Export, Zurücksetzen | 2, 8, 9 | Core #154 |

### Abgrenzung Ident und Core

**Ident führt und liefert, der Core prüft und setzt durch; was beide brauchen, ist ein Vertrag im Architektur-Repo.** Die Tabelle «Zuständigkeiten» im Abschnitt «Modell» nennt die Aufgaben; hier stehen die Schnittstellen dazwischen (E52–E55, Markus, 17.12.2026). Die Schemas liegen in `spec/` im Repo EduKSX-Architektur; der Core übernimmt sie unverändert.

| Vertrag | Ident | Core | Schema | Etappe |
| --- | --- | --- | --- | --- |
| Claim `eduksx_roles` | stellt ihn aus (ein Modul, eine Organisation je Token) | liest und prüft ihn; liefert lokal dieselbe Struktur | `spec/v2/oidc-claims` (vorhanden) | 2a, 3 |
| Manifest der Rechte | liest es aus dem Steckbrief, führt das Register (E24) | prüft es (`AccessManifest`), nennt die Manifestversion | Steckbrief, Abschnitt `access` | 2a, 3 |
| Katalog der Funktionsrollen | verwendet ihn, führt eigene Rollen der Schule | liefert ihn (`RoleCatalog`, `function-roles.json`) | Core | 2a |
| Meldung über Sperren und Entzüge (E52) | sendet `ident.access.changed` über S4 | empfängt, führt den lokalen Stand nach | `spec/v2/event` (neu) | 2a, 3 |
| Abgleich des Sperr- und Sicherheitsversionsstands (E52) | bietet `GET /api/v1/access/state` an | ruft mindestens jede Minute ab, hält die lokale Kopie, prüft jeden Zugriff dagegen | `spec/v2/access-state` (neu) | 2a, 3 |
| Herkunft und Verweise (E53) | bietet `GET /api/v1/access/assignments/{id}` an | ruft ab für Erklärung (Inspektor) und für Geltungsbereiche, die nie im Token stehen | `spec/v2/access-assignment` (neu) | 2a (Vertrag), 3, 8 |
| Erster Organisations-Admin (E54) | führt das Verfahren | stellt den Baustein «Zugang ohne Konto» (Link und Code) und für den lokalen Betrieb den Installationsbefehl | – | 3, 5 |
| Oberfläche der Rechteverwaltung (E55) | bindet den gemeinsamen Baustein ein | liefert Logik und Schnittstellen; die Komponenten liegen im UI-Repo | – | 7, 10 |

**Meldung und Abgleich (E52):** Ident meldet jede kritische Änderung (Tabelle «Entzug», erste Zeile) über den bestehenden Ereigniskanal S4 mit der Art `ident.access.changed`. Das Ereignis nennt die Organisation, die fortlaufende Sicherheitsversion dieser Organisation, die Art der Änderung (Konto, Zuweisung, Rolle, Gastsitzung, Konfiguration, Modul) und die betroffenen technischen IDs. Es enthält keine Namen, keine Adressen und keine Fachdaten. Signatur, Wiederholung und die Ablehnung alter Ereignisse gelten wie für jedes S4-Ereignis. Der Abgleich läuft unabhängig davon: Der Core ruft mit seinem Dienst-Token (S2) `GET /api/v1/access/state` für eine Organisation ab und nennt die letzte bekannte Sicherheitsversion; Ident antwortet mit der aktuellen Version und allen Sperren und Entzügen seither oder, wenn die Folge nicht mehr lückenlos lieferbar ist, mit dem vollständigen Stand. Ein Modul sieht nur den Stand der Organisationen, für die es bei Ident eingetragen ist, und nur Einträge, die das Modul betreffen. Erkennt der Core eine Lücke in der Versionsfolge, holt er sofort ab. Die Fristen und das Verhalten bei veraltetem Stand stehen im Abschnitt «Claim und Entzug» und gelten unverändert. Im lokalen Betrieb gibt es weder Meldung noch Abgleich; der lokale Baustein schreibt denselben Stand unmittelbar.

**Herkunft und Verweise (E53):** Ident liefert je Zuweisungs-ID aus dem Claim die vollständige Herkunft (Funktionsrolle, Quellrolle, Modulrolle, direkt oder geerbt, Geltungsbereiche, Gültigkeit, Konfigurationsversion, Freigabe, bei einer Delegation die Quellzuweisung) über `GET /api/v1/access/assignments/{id}`. Dieselbe Schnittstelle löst den serverseitigen Verweis auf, wenn eine Zuweisung die Geltungsbereiche `pupil` oder `relation` trägt (E45) oder der Claim wegen der Menge nur Verweise enthält. Abrufen darf nur das Modul selbst mit seinem Dienst-Token, nur für Zuweisungen, die es in der angefragten Organisation betreffen; jeder Abruf wird in Ident protokolliert. Der Core darf die Antwort höchstens bis zum Ablauf des Tokens (5 Minuten) und nur getrennt nach Organisation und Akteur zwischenspeichern; eine Sperre aus dem Sperrstand geht immer vor. Ist Ident nicht erreichbar und der Verweis nicht aufgelöst, wird verweigert (R34). Im lokalen Betrieb liefert der lokale Baustein dieselben Angaben aus der eigenen Datenbank.

**Erster Organisations-Admin (E54):** Der Plattformbetrieb erfasst in Ident die Referenz des schriftlichen Auftrags der Schule, die vorgesehene Person und die von der Schule benannte bestätigende Stelle. Die bestätigende Stelle erhält Link und Einmalcode über getrennte Kanäle (Baustein «Zugang ohne Konto», Etappe 5), gültig 14 Tage, einmal verwendbar. Erst mit ihrer Bestätigung wird die Zuweisung wirksam; verfällt die Frist, verfällt der Antrag. Die bestätigende Stelle und die vorgesehene Person sind nie dieselbe Person. Erfassung, Versand, Bestätigung, Ablehnung und Verfall stehen im Sicherheitsprotokoll; Link und Code nur als Hash. Dasselbe Verfahren gilt, wenn nach E48 kein Organisations-Admin mehr wirksam ist. Im lokalen Betrieb ohne Ident setzt ein Installationsbefehl des Core den ersten `org_admin`; er läuft nur, solange die Organisation keinen wirksamen `org_admin` hat, und wird protokolliert.

**Oberfläche (E55):** Die Bildschirme der Rechteverwaltung entstehen genau einmal, als gemeinsamer Baustein: Logik, Schnittstellen und Regeln im Core, Komponenten im UI-Repo (Etappe 10). Ein Modul mit lokaler Anmeldung bindet ihn gegen den lokalen Baustein ein, Ident gegen die eigene Datenhaltung; Bedienung und Regeln sind überall gleich. Ident baut keine eigenen Bildschirme für Zuweisungen, Rollen und Zuordnung, sondern ergänzt nur, was es allein gibt: Plattformrollen (E41) und das Verfahren für den ersten Organisations-Admin (E54). Etappe 7 liefert die Stammdaten aus connect und diese Einbindung; sie hängt deshalb neu auch an Etappe 10. Bis Etappe 10 fertig ist, verwalten Ident und die Module über Befehle und Schnittstellen. Wie Ident den Baustein an die eigene Datenhaltung anschliesst, regelt seit 0.15.0 der Vertrag in F138.

### Claim und Entzug

**Der Claim `eduksx_roles` nennt je Modul die Modulrollen mit kurzer Herkunft und ausdrücklich die Zielorganisation sowie die freigegebene Konfigurationsversion.** Jeder Eintrag enthält Modulrolle, kombinierte Geltungsbereiche, geerbt ja/nein, Zuweisungs-ID, Quellrolle und, falls befristet, den exakten Ablaufzeitpunkt (UTC, exklusiv). Die vollständige, zur Version passende Herkunft und Freigabereferenz kann der Core anhand dieser Daten bei Ident abfragen. Die eigene Funktionsrolle und Quellrolle müssen eindeutig rekonstruierbar sein. Werden identische Modulrollen über mehrere Pfade gewährt, bleiben die Pfade getrennt; eine direkt zugewiesene Modulrolle darf die Vererbungskennzeichnung einer anderen Zuweisung nicht überschreiben. Bei einem Dienst (`actor` = `service`) ist `modules` leer; seine Rechte stehen im Claim `scope` (E118). Mit «geerbt» filtert der Core nicht vererbbare Rechte auf Einzelrechtsebene (R27). Ein Eintrag aus einer Delegation trägt `delegated: true` und die Quellzuweisung (`delegated_from`); der Core filtert dann ebenso die nicht delegierbaren Rechte am einzelnen Recht (E38). Ohne Ident liefert der lokale Baustein dieselbe Struktur.

**Ein Modul, eine Organisation je Token (E22, E23):** Ident gibt im Claim nur die Einträge des empfangenden Moduls aus; es erkennt das Modul an der Client-ID der Anfrage. Ein Token gilt für genau eine Organisation: Das Modul fordert sie beim Anmelden an (Organisations-Scope des Identitätsdienstes), ein Wechsel der Organisation holt ein neues Token. Der Claim `eduksx_orgs` bleibt als Auswahlliste der bestätigten Organisationen und gewährt keine Rechte.

**ZU PRÜFEN (Schlussprüfung #195, Status: Offen):** ob Zuweisungs-ID und Quellrolle je Eintrag im Token und die Liste aller Organisationen der Person in `eduksx_orgs` erforderlich sind. Begründung heute: Die Zuweisungs-ID braucht es für den Entzug über den Sperrstand und für die Abfrage der Herkunft (E53), die Quellrolle für die Prüfung der Vererbung je Recht (R27), die Liste für den Wechsel der Organisation ohne weitere Abfrage. Die Frage geht mit den Unterlagen der Vorabkontrolle an die Fachperson Datenschutz.

Die Claims werden nur aus vertrauenswürdigen, für das jeweilige Modul bzw. den Empfänger ausgestellten Tokens akzeptiert. Signatur, Aussteller, Empfänger, Identität, Zeitgrenzen, Mandant, Kontext und unterstützte Version werden serverseitig geprüft. Ein organisationsbezogener Claim wird nie mandantenübergreifend wiederverwendet. Der Claim ersetzt nicht die Prüfung des aktuellen Berechtigungs- und Sperrstatus und enthält keine vertraulichen Fachdaten. Einträge mit den Geltungsbereichen `pupil` und `relation` stehen nie im Token: Für sie ist der serverseitig auflösbare Verweis Pflicht, damit ein Token nicht erkennen lässt, welches Kind eine Person betreut (E45). Bei grossen Zuweisungsmengen darf ein kompakter serverseitig auflösbarer Verweis eingesetzt werden, sofern dieselben Prüfungen und Herkunftsinformationen gewährleistet sind.

**Entzug:** Access Tokens gelten höchstens 5 Minuten; eine Erneuerung muss den aktuellen Berechtigungsstand berücksichtigen. Die folgende Tabelle konkretisiert R18 und R29.

| Ereignis | Maximale Wirksamkeitsfrist |
| --- | --- |
| Konto-, Rollen-, Zuweisungs- oder Gastsitzungssperre, sicherheitsbedingter Entzug, Entzug privilegierter/besonders schützenswerter Rechte, entfernte Rechte eines Modulupdates, Moduldeaktivierung | sofort ab Eingang der Meldung, spätestens nach dem nächsten Abgleich (höchstens 1 Minute); ist Ident nicht erreichbar, für normale Rechte spätestens mit dem Tokenablauf (5 Minuten) |
| Ablauf von Zuweisung, Stellvertretung, Gastzugang oder Servicekonto | zum exakten Ablaufzeitpunkt, unabhängig vom Token |
| reguläre Berechtigungsänderung bzw. Entzug | spätestens nach 5 Minuten |

Ident führt den massgebenden Sperr- und Sicherheitsversionsstand und meldet jede kritische Änderung den betroffenen Modulen unverzüglich, mit fortlaufender Sicherheitsversion; betroffene Sitzungen, Tokens, Refresh-Vorgänge und Caches sind zu invalidieren. Der Core hält diesen Stand lokal und prüft jeden geschützten Zugriff dagegen, ohne Ident bei jeder Anfrage abzufragen. So bleiben Module nutzbar, wenn Ident kurz nicht erreichbar ist. Erreicht eine Meldung ein Modul nicht, etwa eine selbst gehostete Instanz, die nur ausgehend verbindet, gilt allein der Abgleich. Damit eine verlorene Meldung nicht unbemerkt bleibt, gleicht der Core den Stand mindestens jede Minute mit Ident ab und lädt ihn neu, sobald er eine Lücke in der Versionsfolge erkennt. Der lokale Stand gilt als veraltet, wenn der letzte erfolgreiche Abgleich mehr als 2 Minuten zurückliegt oder eine erkannte Lücke nicht geschlossen werden konnte. Bei veraltetem Stand verweigert der Core privilegierte und besonders schützenswerte Rechte sowie Notfallzugriff und Vergabe von Rechten; übrige Rechte bleiben bis zum Ablauf des Tokens (höchstens 5 Minuten) nutzbar, eine Erneuerung des Tokens setzt einen aktuellen Stand voraus. Für bekannte Sperren ist nie ein veralteter «erlaubt»-Cache zulässig. Im lokalen Betrieb gilt der lokale Zustand unmittelbar. Versions- und Zeitprüfungen werden auch bei länger laufenden Exporten, Streams und Aufträgen vor weiterer Freigabe/Ausgabe durchgeführt; bereits rechtmässig ausgegebene Daten können nicht rückwirkend entzogen werden.

**Gastsitzung und Konfigurationsversion (E56):** Der Core prüft die Sitzungs-ID des Tokens (`sid`) gegen den Sperrstand; eine gesperrte oder entzogene Gastsitzung gilt nie, auch nicht bis zum Ablauf des Tokens. Ident stellt für Gäste kein Token ohne `sid` aus. Der Core vergleicht ausserdem die Version im Claim (`eduksx_roles.version`) mit der Konfigurationsversion des lokalen Stands: Weicht sie ab, gilt das Token nicht mehr, und der Client holt ein neues. So wirken entfernte Rechte ab der nächsten geschützten Prüfung (R29), nicht erst mit dem Tokenablauf. Kennt der Core noch keine Konfigurationsversion, gilt der Stand als veraltet (R38).

**Bereinigung des lokalen Stands (E57):** Der lokale Sperrstand enthält nur, was für die Prüfung nötig ist. Eine aufgehobene Sperre und eine abgelöste Konfigurationsversion werden gelöscht, sobald die lückenlos bekannte Sicherheitsversion sie erreicht hat; ältere Meldungen dazu werden ohnehin verworfen. Meldet Ident ein Konto oder eine Organisation als gelöscht (`ident.user.deleted`, `ident.organization.deleted`), merkt der Core die zugehörigen Einträge bzw. den ganzen Stand der Organisation sofort zur Löschung vor und löscht sie, sobald kein vorher ausgestelltes Token mehr gelten kann (nach 6 Minuten); so fällt eine Sperre nie vor dem letzten gültigen Token weg. Einmal täglich holt der Core den vollständigen Stand, damit nichts liegen bleibt, was Ident nicht mehr führt. Im lokalen Betrieb gelten dieselben Regeln ohne Abgleich. Die Nachvollziehbarkeit von Sperren und Aufhebungen liegt bei Ident und im Sicherheitsprotokoll (E40), nicht im Sperrstand.

**Schreibweise der IDs (E58):** Technische IDs (Konto `sub`, Zuweisung, Rollenschlüssel, Sitzung, Konfigurationsversion, Modulschlüssel) werden zeichengenau verglichen. Ident schreibt dieselbe ID im Claim, in Meldungen, im Abgleich und in der Herkunftsabfrage gleich. Die Organisations-ID ist eine UUID und wird klein geführt und verglichen.

### Verbindliche Sicherheitstests

Vor Freigabe der jeweiligen Etappe sind insbesondere die folgenden negativen und positiven Fälle automatisiert nachzuweisen:

| Testfall | Erwartung |
| --- | --- |
| Elternrolle mit vererbbaren und nicht vererbbaren Einzelrechten | Kindrolle erbt nur zulässige Einzelrechte; direkte ausdrückliche Vergabe mit Freigabe bleibt möglich |
| Klassenlehrperson Klasse 3a und PICTS Standort Nord | keine Erweiterung der Klassenlehrpersonenrechte auf weitere Klassen; Kombination aus Standort und Stufe wirkt als UND |
| Lernender im Klassenrat bzw. Elternratsmitglied | eigene Daten bzw. eigene Kinder bleiben beziehungsgebunden |
| Mehrfachzuweisung, Scope- und Mandantenwechsel | jeder Zugriffsweg bleibt getrennt; fremde Zielmandanten und manipulierte Referenzen werden abgewiesen |
| Externe Lehrperson im Übertritt | Zugriff nur auf bestätigte Zielorganisation, Übertritt und Klasse/Kind; kein Zugriff nach Abschluss |
| Vergabe eines nicht delegierbaren sensiblen Rechts | nur autorisierte, genehmigte Vergabe zulässig; Inhaberdelegation und Selbstgenehmigung unzulässig |
| Neue Rechte durch Rollen-, Zuordnungs- oder Manifestupdate | ohne passende Freigabe unwirksam; konkurrierende Änderungen und geänderte Entwürfe machen betroffene Freigaben ungültig |
| Sperre oder Entzug, auch bei verlorener Benachrichtigung und altem Token | Sperre wirkt ab Eingang der Meldung; eine verlorene Meldung wird beim nächsten Abgleich erkannt; bei veraltetem Stand werden privilegierte und besonders schützenswerte Rechte verweigert; reguläre Änderung spätestens nach 5 Minuten |
| Gesperrte Elternrolle, unabhängige weitere Zuweisung | abhängige Wege gesperrt; unabhängige zulässige Zuweisung bleibt wirksam |
| Abfrage, Suche, Aggregation, Export, Download, Hintergrundjob | keine Offenlegung unberechtigter Objekte oder Felder, auch nicht über Cache oder direkte URL |
| Plattformrolle und Organisationsrolle im Hybridmodul | getrennte Kontexte; Plattformrolle allein gewährt keine Fachrechte |
| Betrieb lokal und mit Ident | identische Eingaben ergeben identische Entscheidungen inkl. Herkunft und Sperren |
| Recht mit erhöhtem Schutz (`elevated`, E77) im Manifest | widersprüchliche Angaben abgewiesen: ohne `privileged` oder `audit`, zugleich `sensitive` oder vererbbar, Schlüssel und Eigenschaft passen nicht zusammen, Geltungsbereiche weiter als beim Leserecht |
| Zuweisung und Zugriff mit einem Recht mit erhöhtem Schutz | Zuweisung ohne Vier-Augen-Antrag möglich; Kindrolle und kopierte Rolle erhalten das Recht nicht von selbst; Zugriff ohne zweiten Faktor, ohne Protokoll oder ohne wirksames Leserecht im selben Geltungsbereich verweigert; Feld in keiner Standardantwort, Liste oder Suche mit Teiltreffer |
| Audit-Protokoll | erforderliche Ereignisse nachvollziehbar, keine Geheimnisse; unberechtigtes Lesen oder Manipulieren wird verhindert |

Die Testfälle ergänzen R35 und ersetzen keine modulspezifischen Sicherheits- und Datenschutztests.

## Entscheide 1.3

**Markus hat am 17.12.2026 die zehn Entscheide aus dem Review von Version 1.2 wie empfohlen beschlossen.** Sie sind in die jeweiligen Abschnitte eingearbeitet; die Tabelle zeigt, wo.

| Nr. | Entscheid | Abschnitt | betrifft |
| --- | --- | --- | --- |
| E21 | Standardrollen `reader`/`editor`/`admin` (RO1) keine Pflicht mehr; Manifest-Validierung ersetzt `assertRolesConform()` | Berechtigungsmanifest | #148, Ident #29 |
| E22 | Token enthält nur die Einträge des empfangenden Moduls | Claim und Entzug | Ident #36 |
| E23 | Ein Token gilt für genau eine Organisation; Wechsel holt ein neues Token | Claim und Entzug | Ident #36, Module |
| E24 | Im Plattformbetrieb ist Ident das Register der Rechte (Manifest aus dem Steckbrief, versioniert) | Lebenszyklus eines Moduls | #148, Ident #36 |
| E25 | Erster `org_admin` durch den Plattformbetrieb, wirksam nach Bestätigung der Schule | Administration | Ident #36 |
| E26 | Genehmigende Stelle: zweiter `org_admin`, ADV, Schulpräsidium; sonst bleibt der Antrag offen | Administration | #156, Ident #36 |
| E27 | Vorlage der `access.*`-Rechte je Funktionsrolle | Administration | #148 |
| E28 | Nicht überprüfte Zuweisung 30 Tage nach Schuljahresbeginn gesperrt; Erinnerung ab 1. Juni | Zuweisung und Zugang, R9 | #156, Ident #36 |
| E29 | Edulog-Vorschläge ohne Geltungsbereich; der Organisations-Admin wählt ihn | Schlüssel | Ident #36 |
| E30 | Stellvertretung als Zuweisung durch die Vergabestelle oder als Delegation durch die Inhaberin | Zuweisung und Zugang, R12 | #156 |

Präzisiert ohne neuen Entscheid: Sperrfrist bei nicht erreichbarem Ident (R18), `care.head`, Mitgliedschaft und Wurzel `person`, keine Bereiche in `function_roles`, Voraussetzung bei `governance.subject_access`, Vertragsreferenz bei Dienstleistern, Manifest-Felder `scope_types` und `label`, Lernende in Ident.

## Entscheide 1.4

**Markus hat am 17.12.2026 die neun Entscheide aus der Zweitmeinung zu Version 1.3 wie empfohlen beschlossen.** Sie sind in die jeweiligen Abschnitte eingearbeitet.

| Nr. | Entscheid | Abschnitt | betrifft |
| --- | --- | --- | --- |
| E31 | Mitglieder von Gremien enden auf `_member` (`pedagogy.school_conference_member`, `pupil.class_council_member`, `pupil.school_parliament_member`); S7 lautet «Person oder Stelle, nie Tätigkeit» | Schlüssel, Rollenkatalog | #148 |
| E32 | Manifest mit Schemaversion; das bisherige Modell gilt mindestens eine Minor-Version weiter; Registry geht mit dem heutigen Modell in Betrieb | Berechtigungsmanifest, Umsetzung | #148, Registry #322 |
| E33 | Jede Entscheidung ist erklärbar; protokolliert wird nach festem Protokollumfang | Sicherheitsprotokoll | #157 |
| E34 | Wertelisten für `category`, `actors`, `protection`; Geltungsbereiche mit Schlüssel und «enthält»; Standort (`site`) und Einheit (`unit`) getrennt | Berechtigungsmanifest, Geltungsbereiche | #148 |
| E35 | Vertrag «Quelle der Geltungsbereiche»; Klassen, Gruppen und Kurse gelten je Schuljahr | Geltungsbereiche | #148, Registry #322 |
| E36 | Keine Zuweisung an die eigene Person ohne zweite Person; Servicekonten bei der Systemadministration, mit Fachrechten nur nach Freigabe der ADV. Ausnahme selbst gegründete Organisation: E89 b | Zuweisung und Zugang, Administration, R6 | #156 |
| E37 | Definition der sensiblen Zuweisung, Sammelanträge, Schutz des letzten Organisations-Admins und der letzten genehmigenden Stelle | Zuweisung und Zugang, R9 | #156, Ident #36 |
| E38 | Claim-Eintrag mit `delegated` und `delegated_from`; Zugang ohne Konto über Funktionsrolle und Geltungsbereich | Claim und Entzug, Zuweisung und Zugang, R13 | #148, #149 |
| E39 | Updates gibt frei, wer `access.mappings.update` hat; normale Rechte auf Einstellung der Organisation mit Meldung von selbst wirksam | Lebenszyklus eines Moduls, R29 | #157, Ident #36 |

Präzisiert ohne neuen Entscheid: Zählung in der Kurzfassung, höchstens 3 eigene Ebenen, ein Wert je Typ in einer Zuweisung, Freigabe der ADV bei Zuordnungen der Applikationsverantwortlichen, Alter des zweiten Faktors, Regelnummer in den Tests (R35), Auskunft ohne Paragrafennummer, «abgeleitete Rollen» statt «Nachfolger», Identitätsdienst produktneutral, Instanzen ohne eingehende Verbindung, Vorgabe für Aufbewahrung, Kontrolle des Notfallzugriffs.

## Entscheide 1.5

**Version 1.5 schliesst drei Punkte, die Version 1.4 offen liess.** Sie gilt mit dem Merge als von Markus beschlossen.

| Nr. | Entscheid | Abschnitt | betrifft |
| --- | --- | --- | --- |
| E40 | Vorgaben ab Werk für Aufbewahrung und Löschung je Protokollkategorie; die Organisation passt sie an | Sicherheitsprotokoll | #171, #157 |
| E41 | Plattformrollen: Vergabe durch den Plattformbetrieb mit zweiter Person, Step-up, höchstens 12 Monate, halbjährliche Überprüfung. Ausnahme fachliche Plattformrolle: E87, E88. Dienste mit Token von Ident erhalten Scopes statt einer Plattformrolle, befristet auf 90 Tage statt überprüft (E118) | Administration, R45 | Ident #36 |

**Stand des IDG:** Der Kantonsrat hat die Totalrevision des IDG am 23. März 2026 verabschiedet. Das Inkrafttreten ist noch nicht festgelegt; bis dahin gelten das bisherige IDG und die IDV. Das Konzept nennt deshalb keine Paragrafennummern. Mit dem Inkrafttreten werden Begriffe und Verweise geprüft (Zeile in «Offen je Etappe»).

**Datenschutzprüfung:** Das Urteil des `privacy-reviewer` zu Version 1.4 lautet «unbedenklich mit Auflagen». Die Auflagen werden in #172 geführt; Version 1.6 arbeitet sie ein.

## Entscheide 1.6

**Version 1.6 arbeitet die Auflagen aus der Datenschutzprüfung zu Version 1.4 ein (Auftrag Markus, 17.12.2026, #172).** Sie gilt mit dem Merge als von Markus beschlossen. Die Folgenabschätzung steht seit Version 1.5 in «Offen je Etappe».

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E42 | Notfallzugriff: Meldung an Organisations-Admins, ISV und Datenschutzbeauftragte:n; Sichtung innert höchstens 5 Arbeitstagen, sonst Meldung an das Schulpräsidium | Sicherheitsprotokoll, Administration | #157 | Offen (Notfallzugriff läuft; Sichtung und Frist noch nicht umgesetzt) |
| E43 | (Nachtrag F142: Das Einschalten nach UT9 g bestätigt eine zweite Person, gesammelt je Klasse, jede Lehrperson einzeln ablehnbar.) `sensitive` erzwingt `approval` und `audit` und schliesst Vererbung und Delegation aus; sensibel ist eine Zuweisung mit `sensitive` oder `approval`; Sammelanträge zeigen jede Person einzeln ablehnbar | Berechtigungsmanifest, Zuweisung und Zugang | #148, #156 | Im Test |
| E44 | Zugang ohne Konto: nie privilegierte oder besonders schützenswerte Rechte, Link und Code über getrennte Kanäle (präzisiert mit E70 und E71), höchstens 90 Tage, jeder Zugriff protokolliert; einzige beschlossene Ausnahme: abgebende Lehrpersonen nach UT9 (F145 h), ab Werk aus | Zuweisung und Zugang, Sicherheitsprotokoll | #149, #630 | Im Test (Core); Lernende ausgenommen mit E80 |
| E45 | Geltungsbereiche `pupil` und `relation` nie im Token, nur als serverseitiger Verweis | Claim und Entzug | #148, Ident #36 | Im Test (Core), Verweis im Token: F134 |
| E46 | Automatische Freigabe von Updates (E39) nur mit zweiter Person einschaltbar, nie für Rechte von Gästen und Servicekonten | Lebenszyklus eines Moduls | #157 | Im Test |
| E47 | Geheimnis eines Servicekontos nur einmal angezeigt, Wechsel und Zugriffe protokolliert; `governance.*` nie zusammen mit `org_admin` oder `ict.system_admin` | Zuweisung und Zugang, Funktionstrennung | #156 | In Arbeit (Funktionstrennung im Test; Geheimnis der Servicekonten offen) |
| E48 | Ausnahme für den letzten Admin höchstens 30 weitere Tage; Meldung auch an ISV und Datenschutzbeauftragte:n; danach Plattformbetrieb nach E25 | Zuweisung und Zugang | #156, Ident #36 | Im Test (Core); Plattformbetrieb und Ident offen |
| E49 | Pflichtfeld Grundlage auch in den Bereichen `external`, `partner` und `transition` | Rollenkatalog, Zuweisung und Zugang | #148, #156 | Im Test |
| E50 | Registry dokumentiert Restrisiko und Ersatzmassnahmen bis zur Umstellung; eine Auskunft weist Ergänzungen aus, wenn die eigenen Leserechte nicht reichen | Umsetzung, Rollenkatalog | Registry #322, #157 | Offen (Registry) |

## Entscheide 1.7

**Markus hat am 17.12.2026 per Kachel entschieden, wie das Glossary in den Umsetzungsplan kommt (#191).**

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E51 | Das Glossary stellt als eigene Etappe 6b um, unabhängig von der Registry (Etappe 6). Beide hängen nur an den Etappen 2a bis 2c; eine Reihenfolge legt das Konzept nicht fest. Modus des Glossary: `hybrid`. | Umsetzung | #191, Glossary #682, Registry #322 | Erledigt ✅ |

## Entscheide 1.8

**Markus hat am 17.12.2026 per Kachel die vier offenen Punkte der Abgrenzung zwischen Ident und Core entschieden, alle wie empfohlen.** Sie stehen im Abschnitt «Abgrenzung Ident und Core». Die Umsetzung von Etappe 2a ruhte, bis sie entschieden waren.

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E52 | Sperren und Entzüge: Meldung über S4 (`ident.access.changed`) und zusätzlich Abgleich, den der Core mindestens jede Minute bei Ident abholt | Abgrenzung Ident und Core, Claim und Entzug | #148, #159, Ident #36 | Erledigt ✅ |
| E53 | Vollständige Herkunft und Verweise (`pupil`, `relation`) über eine Leseschnittstelle bei Ident; Vertrag in Etappe 2a, Bau in den Etappen 3 und 8 | Abgrenzung Ident und Core | #148, #152, Ident #36 | Erledigt ✅ |
| E54 | Erster Organisations-Admin: Erfassung durch den Plattformbetrieb, Bestätigung der Schule per Link und Einmalcode (14 Tage); lokal ein Installationsbefehl. Ausnahme selbst gegründete Organisation: E89 b | Abgrenzung Ident und Core, Administration | #149, #156, Ident #36 | Erledigt ✅ |
| E55 | Oberfläche der Rechteverwaltung als ein gemeinsamer Baustein (Core und UI), den Module und Ident einbinden; Etappe 7 nur noch Stammdaten und Einbindung | Abgrenzung Ident und Core, Umsetzung | #154, Ident #38 | Erledigt ✅ |

Die Schemas `spec/v2/event` (Art `ident.access.changed`), `spec/v2/access-state` und `spec/v2/access-assignment` liegen im Repo EduKSX-Architektur (EduKSX-Architektur #213); der Core hat sie übernommen.

**Lokaler Betrieb (E59):** Ein Modul ohne Ident führt Sperren und Zuweisungen selbst; der lokale Stand gilt unmittelbar und veraltet nie. Damit eine vergessene Adresse von Ident diesen Schutz (R38) nicht still aufhebt, gilt der lokale Betrieb in Produktion nur, wenn er eigens bestätigt ist (zweite Einstellung neben dem Schalter). Fehlt die Bestätigung, verweigert die Zugriffsprüfung alles und meldet es im Zustandsbefehl. Ausserhalb der Produktion genügt der Schalter. Ist eine Adresse von Ident gesetzt, führt Ident den Stand; lokale Zuweisungen wirken daneben nur, wenn das eigens eingeschaltet ist, und nur in lokalen Sitzungen (E108). Ohne diesen Schalter bleibt der lokale Teil aus.

**Art des Akteurs (E60):** Ob eine Person, ein Gast oder ein Servicekonto zugreift, schreibt Ident in den Claim `eduksx_roles` (Feld `actor` mit `person`, `guest` oder `service`); der Core liest die Angabe aus dem geprüften Token und nie aus einer Angabe des Moduls. Fehlt das Feld oder ist der Wert unbekannt, wird der Claim abgewiesen. Im lokalen Betrieb setzt der Core die Art aus dem eigenen Konto. Das Schema `oidc-claims` Version 2 wird dafür im Architektur-Repository ergänzt; ein Gast ohne Sitzungs-ID (`sid`) wird abgewiesen, weil sich sein Zugang sonst nicht sperren liesse.

**Plattformrollen im Token (E61):** Plattformrollen stehen nie im Claim `eduksx_roles`, sondern in einem eigenen Claim `eduksx_platform`: Version der Berechtigungskonfiguration der Plattform, Art des Akteurs und je Modul die Einträge mit Modulrolle, Zuweisung und Ablauf (E41: höchstens 12 Monate). Der Claim nennt keine Organisation und keine Geltungsbereiche (F3). Der Core liest ihn getrennt und prüft Rechte mit Kontext `platform` nur gegen ihn, Rechte mit Kontext `organization` nur gegen `eduksx_roles`; ein Weg aus dem einen Kontext gilt nie im anderen (R45). Ein Token darf beide Claims tragen (Hybridmodul). Die übrigen Prüfungen gelten gleich: Schutzklasse, Akteur, Step-up, Befristung, Delegation, Sperrstand, im Zweifel verweigern. Im lokalen Betrieb liefert das Modul dieselbe Struktur.

**Sperrstand der Plattform (E62):** Die Plattform hat je Modul einen eigenen Sperr- und Sicherheitsversionsstand mit denselben Meldungen, demselben Abgleich und denselben Fristen wie eine Organisation (R18, R38, E52): Entzug und Sperre einer Plattformrolle wirken sofort, auch bei gültigem Token; ist der Stand veraltet, werden Plattformrechte verweigert, denn sie gelten alle als privilegiert. Eine Kontosperre in einer Organisation sperrt die Plattformrollen dieses Kontos nicht von selbst; Ident meldet die Sperre eines Kontos auch im Stand der Plattform, wenn das Konto Plattformrollen hat.

## Entscheide 1.9

**Markus hat am 18.12.2026 per Kachel drei Auflagen aus der Datenschutzprüfung zu Claim, Sperrstand und Abruf entschieden, alle wie empfohlen.** Sie stehen im Abschnitt «Claim und Entzug». Die übrigen Auflagen derselben Prüfung betrafen nur den Code und sind dort behoben.

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E56 | Gesperrte Gastsitzung gilt nie (`sid` gegen den Sperrstand); weicht die Version im Claim von der bekannten Konfigurationsversion ab, gilt das Token nicht und wird erneuert | Claim und Entzug | #148, Ident #36 | Im Test |
| E57 | Sperrstand bereinigen: Aufgehobenes und Abgelöstes fällt weg, sobald es nicht mehr gebraucht wird; bei gelöschtem Konto oder gelöschter Organisation sofort; täglich vollständiger Abgleich | Claim und Entzug | #148, #159 | Im Test |
| E58 | Technische IDs zeichengenau vergleichen; Ident schreibt dieselbe ID überall gleich; Organisations-ID klein | Claim und Entzug, Abgrenzung Ident und Core | #159, Ident #36 | Im Test |

## Entscheide 1.10

**Markus hat am 18.12.2026 per Kachel Auflagen aus der Datenschutzprüfung der Zugriffsprüfung entschieden.** Die übrigen Auflagen betrafen nur den Code und sind dort behoben (Step-up aus dem Token, Einschränkung von Abfragen nur mit den Typen des Moduls, Erklärung nie an den Aufrufer).

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E59 | Lokaler Betrieb ohne Ident gilt in Produktion nur mit eigener Bestätigung; sonst verweigert die Prüfung alles und meldet es | Claim und Entzug | #148 | Im Test |
| E60 | Art des Akteurs (Person, Gast, Servicekonto) steht im Claim von Ident; der Core liest sie aus dem Token, nie vom Modul | Claim und Entzug, Einheitliche serverseitige Prüfung | #148, Ident #36, Architektur #216 | Im Test |

## Entscheide 1.11

**Markus hat am 18.12.2026 per Kachel den Plattformkontext festgelegt, beide wie empfohlen.** Die Absätze stehen im Abschnitt «Claim und Entzug».

| Nr. | Entscheid | Abschnitt | betrifft | Status |
| --- | --- | --- | --- | --- |
| E61 | Plattformrollen in einem eigenen Claim `eduksx_platform` ohne Organisation und Geltungsbereiche; getrennte Prüfung je Kontext | Claim und Entzug, R45 | #148, Ident #36, Glossary #682, Architektur #218 | Im Test (Core: `Access\PlatformClaim`; Gegenstelle in Ident offen) |
| E62 | Eigener Sperrstand der Plattform je Modul; Entzug und Sperre einer Plattformrolle wirken sofort; veraltet = verweigert | Claim und Entzug, R18, R38 | #148, #159, Ident #36, Architektur #218 | Im Test (Core: `Access\AccessState::PLATFORM`; Gegenstelle in Ident offen) |

## Entscheide 1.12

**Datenschutzprüfung des Plattformkontexts vom 18.12.2026: «unbedenklich mit Auflagen».** Was im Code behebbar war, ist behoben (F9 geschärft, F10). Markus hat per Kachel entschieden: «Schema lockern».

| Nr. | Entscheid oder Punkt | betrifft | Status |
| --- | --- | --- | --- |
| E63 | Ein Token braucht `eduksx_roles` oder `eduksx_platform`, nicht beide. Ein Konto des Plattformbetriebs braucht keine Mitgliedschaft in einer Organisation; `eduksx_orgs` ist nur mit `eduksx_roles` Pflicht | #148, Ident #36, Architektur #225 | Im Test (Schema in `spec/v2`, im Core übernommen; Gegenstelle in Ident offen) |
| – | Gäste und Servicekonten im Plattformkontext: Sind sie zugelassen? Die Sperre einer Gastsitzung in einer Organisation erreicht den Stand der Plattform heute nicht | #148, Ident #36 | Im Test (entschieden als E64) |
| – | Schutz der Plattformrechte: E62 nennt sie alle privilegiert, das Manifest erzwingt weder die Schutzklasse noch Step-up | #148 | Im Test (entschieden als E65) |
| – | Protokoll der Zugriffe im Plattformkontext (Inhalt, Ort, Frist) | 2c (#157) | OFFEN (mit dem Zugriffsprotokoll der Etappe 2c) |
| – | Löschung von Einträgen gelöschter Konten nach einem vollständigen Abgleich hängt daran, dass Ident das Konto nicht mehr führt | Ident #36 | OFFEN (Gegenstelle in Ident) |

Rechte der Schutzklasse `system` bleiben auch im Plattformkontext über eine Zuweisung unerreichbar (R8).

## Entscheide 1.13

**Markus hat am 18.12.2026 per Kachel zwei Punkte aus der Datenschutzprüfung des Plattformkontexts entschieden, beide wie empfohlen.**

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E64 | Im Plattformkontext erhalten nur Personen und Servicekonten Rechte. Gäste sind ausgeschlossen: Der Claim `eduksx_platform` kennt die Art `guest` nicht, und kein Plattformrecht nennt sie als Akteur. Damit braucht der Stand der Plattform keine Gastsitzungen. Dienste mit Token von Ident tragen dort Scopes, keine Rollen (E118) | #148, Ident #36, Architektur #225 | Im Test |
| E65 | Jedes Recht der Plattform ist mindestens `privileged` und verlangt Step-up; das Manifest ist sonst ungültig. Personen bestätigen mit dem zweiten Faktor (höchstens 15 Minuten alt, R7); Servicekonten haben keinen zweiten Faktor und sind im Plattformkontext vom Step-up ausgenommen; dafür gilt die Vergabe an einen Dienst dort höchstens 90 Tage (E118) | #148, Glossary #682 | Im Test |

## Entscheide 1.14

**Markus hat am 18.12.2026 per Kachel einen Punkt aus der Datenschutzprüfung der Herkunft entschieden, wie empfohlen.**

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E66 | Ist der Sperrstand veraltet (R38), gibt es keine Herkunft: weder Geltungsbereiche über Verweise (`pupil`, `relation`, E45) noch die Erklärung im Inspektor, auch nichts Vorgehaltenes. Zugriffe über Verweise werden so lange verweigert; eine noch unbekannte Sperre wirkt dort nie nach | #148, #159, Ident #36 | Im Test |

## Entscheide 1.15

**Markus hat am 18.12.2026 per Kachel zwei Punkte zur Auswertung von `approval` und `audit` entschieden, beide wie empfohlen.**

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E67 | Die Freigabe (`approval`, Vier-Augen-Antrag nach E43) wird nur bei der Zuweisung geprüft: Ohne Freigabe wird eine Zuweisung nie aktiv und steht nie im Token. Die Zugriffsprüfung im Modul prüft die Freigabe nicht nochmals; das Token trägt dafür kein Merkmal. Die Tests dazu gehören zur Vergabe (Ident, lokal Etappe 2b) | #148, #156, Ident #36 | Offen (Umsetzung bei der Vergabe) |
| E68 | Die Zugriffsprüfung kennzeichnet jeden protokollpflichtigen Entscheid (E33) und gibt ihn an das angeschlossene Protokoll. Ist kein Protokoll angeschlossen oder kann es nicht schreiben, wird ein protokollpflichtiger Zugriff verweigert, auch in der Einschränkung von Abfragen; Ablehnungen bleiben Ablehnungen. Das Protokoll selbst (Inhalt, Aufbewahrung) bringt Etappe 2c | #148, #157 | Im Test |

## Entscheide 1.16

**Markus hat am 18.12.2026 per Kachel entschieden, wie R37 und E37 beim letzten Organisations-Admin zusammengehen und wer entsperrt, wenn alle gesperrt sind, beide wie empfohlen.**

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E69 | Auch die letzte wirksame `org_admin`-Zuweisung einer Organisation lässt sich sofort sperren (R37, z. B. bei Verdacht auf Missbrauch); entziehen lässt sie sich weiterhin nicht (E37). Die Sperre wird dem Schulpräsidium, der ISV und der bzw. dem Datenschutzbeauftragten gemeldet und steht eigens im Sicherheitsprotokoll. Entsperren darf nur eine zweite Person, nie die begünstigte. Im lokalen Betrieb löst der Core dafür das Ereignis `LastOrgAdminSuspended` aus; die Meldung verschickt das Modul | #156, Ident #36 | Im Test |
| E72 | Sind im lokalen Betrieb alle Organisations-Admins gesperrt, hebt das Schulpräsidium (`board.president`) die Sperre eines Organisations-Admins auf; sperren darf es damit nicht. Fehlt auch das Schulpräsidium, hebt der Betrieb die Sperre mit einem Konsolenbefehl auf, nur mit der Referenz des schriftlichen Auftrags der Schule, nur solange die Organisation keinen wirksamen Organisations-Admin hat, und protokolliert. E70 und E71 folgen mit Version 1.17 (Zugang ohne Konto, #149) | #156 | Im Test |

## Entscheide 1.17

**Markus hat am 18.12.2026 zwei Fragen zum Zugang ohne Konto entschieden (EduKSX-Architektur #233): Frage 2 per Kachel, Frage 1 im Issue.** Anlass waren die heutigen Abläufe in Registry (Code an dieselbe Adresse wie der Link; Code im Brief an die Eltern), die von E44 abwichen.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E70 | Link und Einmalcode dürfen über denselben Kanal an dieselbe Adresse gehen, wenn der Code erst auf Anforderung in der laufenden Anmeldung erzeugt wird (wer den Link vorweist, löst ihn aus) und höchstens 10 Minuten gilt. Das Modul legt je Zugang beim Ausstellen fest, ob das erlaubt ist. Stellt die Verwaltung den Code im Voraus aus, bleibt es bei zwei Kanälen (E44). Die Bestätigung ohne Funktionsrolle (erster Organisations-Admin, E54) braucht immer zwei Kanäle. Wer das Postfach hat, hat damit Link und Code: Das Restrisiko steht in der Folgenabschätzung (Risiko 6) | Zuweisung und Zugang, R13, E44, #149, Registry #322 | Im Test |
| E71 | Neben dem Einmalcode gibt es den Zugangscode, z. B. im Brief an die Eltern: länger als der Einmalcode (12 Zeichen, seit F145 f 13 mit Prüfzeichen), mehrfach verwendbar bis zur Frist des Zugangs, zugestellt nur per Brief oder persönlich und nie über den Kanal des Links, nur für Zugänge mit Funktionsrolle, gespeichert nur als Hash. Fehlversuche sperren den Zugang; nach dem Entsperren gilt der Zugangscode weiter. Ein neuer Zugangscode ersetzt den alten und beendet laufende Sitzungen; das geht auch bei gesperrtem Zugang, damit ein bekannt gewordener Code vor dem Entsperren ersetzt wird. Link und Zugangscode gehen nie in derselben Sendung hinaus. Solange ein Zugangscode gilt, gibt es für diesen Zugang keine Einmalcodes. **Geändert mit Version 1.41 (E103):** Der Zugangscode genügt nie allein; jede Sitzung braucht zusätzlich einen Einmalcode über einen zweiten Kanal, nie über den Brief. **Nachtrag vom 31.12.2026 (F142 c):** Eltern können auf Wunsch ohne Brief zugreifen, allein mit dem Einmalcode auf Anforderung (E70) an ihre bestätigte Adresse | Zuweisung und Zugang, R13, E44, E103, #149, Registry #322 | Im Test (geändert mit E103, Core #391) |

## Entscheide 1.18

**Offene Stelle zwischen R26 und E30: wann eine Delegation durch die Inhaberin bzw. den Inhaber wirksam wird.** Markus hat am 18.12.2026 den Auftrag gegeben, offene Fragen bis zu seinem Test nach Empfehlung zu beantworten; die Kachel dazu steht im Projekt-Thread. Der Entscheid ist so umgesetzt und wartet auf seine Bestätigung.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E73 | Jede Delegation durch die Inhaberin bzw. den Inhaber ist ein Antrag und wird erst wirksam, wenn eine unabhängige zweite Person mit `access.delegations.manage` und der Befugnis für den Geltungsbereich sie bestätigt (R26 wörtlich); nie die delegierende oder die begünstigte Person. Bei sensiblen Rollen braucht die bestätigende Person zusätzlich `access.approvals.approve` (E30, E43). Begründung: Die strengere Lesart lässt sich später lockern, eine bereits wirksame Delegation nicht zurücknehmen | Zuweisung und Zugang, R7, R26, R36; #156, Ident #36 | Erledigt 🟢 (von Markus am 18.12.2026 per Kachel bestätigt) |

## Entscheide 1.19

**Offene Stelle in R11: wie ein Update geerbte Rechte im lokalen Betrieb wirksam macht.** Die Kachel dazu steht im Projekt-Thread vom 18.12.2026; gewählt ist die Empfehlung gemäss Auftrag von Markus vom selben Tag.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E74 | Geerbte Rechte folgen derselben Regel wie neue Rechte eines Updates (R29): Gibt ein Update einer Funktionsrolle in der Vorlage eine weitere Modulrolle oder einer Grundrolle des Katalogs eine andere Elternrolle, sieht die Schule das als wartende Änderung und gibt es frei; bis dahin gilt die neue Modulrolle nicht, und über die Grundrolle hinaus wird nichts geerbt. Freigegeben wird immer durch eine zweite Person, nie von selbst. Entferntes ist sofort weg. Verworfen: nur anzeigen und sofort wirken lassen; R11 lokal offen lassen | Anpassung durch die Schule, Lebenszyklus eines Moduls, R11, R29; #157, Ident #36 | Erledigt 🟢 (von Markus am 18.12.2026 per Kachel bestätigt) |

## Entscheide 1.20

**Export des Sicherheitsprotokolls.** Kacheln im Projekt-Thread vom 18.12.2026 (Markus): «Eigenes Recht für den Export» und «Freigeben wie vorgeschlagen» zu EduKSX-Architektur #240 (dort RO7).

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E75 | Ansehen und Exportieren des Sicherheitsprotokolls sind getrennte Rechte. Der Export verlangt `access.audit.export`; das Recht ist privilegiert (zweiter Faktor), jeder Export braucht eine Begründung und steht im Sicherheitsprotokoll. Ab Werk haben es nur `governance.security_officer` und `governance.data_protection_officer`, nicht `org_admin` und nicht `governance.auditor` | Sicherheitsprotokoll, Vorlage E27 | Im Test |

## Entscheide 1.21

**Halt auf dem Sicherheitsprotokoll.** Kacheln im Projekt-Thread vom 18.12.2026 (Markus): «Eigenes Recht, zweite Person» und «Freigeben wie vorgeschlagen» zu EduKSX-Architektur #243 (dort RO8).

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E76 | Einen Halt setzt, verschiebt und hebt auf, wer das eigene Recht `access.audit.hold` für die ganze Organisation hat; das Recht ist privilegiert (zweiter Faktor). Jeder dieser Schritte ist zuerst ein Antrag und wirkt erst, wenn eine zweite Person mit demselben Recht ihn bestätigt; den eigenen Antrag bestätigt niemand. Ab Werk haben das Recht nur `governance.security_officer` und `governance.data_protection_officer`, nicht `org_admin` und nicht `governance.auditor`. Antrag, Bestätigung und Ablehnung stehen im Sicherheitsprotokoll, auch der abgewiesene Versuch | Sicherheitsprotokoll, Vorlage E27 | Im Test |

## Entscheide 1.22

**Feldgruppe «erhöhter Schutz» (#211).** Grundlage ist der Entscheid vom 18.12.2026 zu EduKSX-Architektur #129 (dort KONZEPT-ROLLEN §5, KONZEPT-ANMELDUNG §3, DB-Standard B2a und B11): eigenes Recht `*_protected`, Zuweisung ohne Vier-Augen-Antrag, jeder Lesezugriff protokolliert, zweiter Faktor Pflicht. Kacheln im Projekt-Thread vom 18.12.2026 (Markus): «Eigene Eigenschaft elevated» und «Nicht vererbbar, Delegation ab Werk aus». Die Datenschutzprüfung des Entwurfs («unbedenklich mit Auflagen») ist eingearbeitet; zwei Auflagen betreffen Vorgaben an die Module und laufen über EduKSX-Architektur #247.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E77 | Rechte auf Felder mit dem Merkmal «erhöhter Schutz» (DB-Standard B2a) tragen im Manifest die eigene Eigenschaft `elevated`. Sie sind privilegiert und protokollpflichtig, nie besonders schützenswert (`sensitive`), nie vererbbar und ab Werk nicht delegierbar; ihre Zuweisung ist kein Vier-Augen-Antrag. Einzelheiten in der Tabelle unten | Berechtigungsmanifest, Zuweisung und Zugang, R16, Sicherheitstests | Im Test (PR 295) |

| Punkt | Festlegung zu E77 | Status |
| --- | --- | --- |
| a Name | Die Eigenschaft heisst `elevated` (wahr/falsch), nicht `protected`, damit sie nicht mit `protection` verwechselt wird. Der Schlüssel des Rechts endet auf `_protected`; welche Felder das Merkmal tragen, steht nur im DB-Standard B2a und wird hier nicht aufgezählt | Im Test (PR 295) |
| b Schlüssel und Eigenschaft | Ein Recht, dessen Schlüssel auf `_protected` endet, muss `elevated` tragen und umgekehrt. Üblich sind `<ressource>.read_protected` und `<ressource>.write_protected`; das Schema weist alles andere ab | Im Test (PR 295) |
| c Feste Kombination | `elevated` verlangt `protection: privileged`, `audit: true`, `sensitive: false` und `inheritable: false`. `approval` ist ab Werk `false`; ein Modul darf strenger sein und es verlangen, dann gilt der Vier-Augen-Antrag nach E43. Gäste sind ausgeschlossen (E44) | Im Test (PR 295) |
| d Zweiter Faktor | Wer das Recht nutzt, ist mit zweitem Faktor angemeldet (privilegiert). `step_up` ist ab Werk `false`: Lesen verlangt keinen frischen Faktor. Ein Recht, das diese Felder exportiert, trägt ebenfalls `elevated` und verlangt immer `step_up` und Protokoll. Ob ein Recht Felder bekannt gibt, sagt die Eigenschaft `export`, nicht der Name (F128). Exportrechte sind gleich nach Zweck geschnitten wie die Leserechte (DB-Standard B2b, RS4). Servicekonten brauchen keinen zweiten Faktor (Punkt j) | Im Test (PR 295; Erkennung des Exports: Core #296) |
| e Vererbung | Nicht vererbbar: Das Recht steht in jeder Rolle ausdrücklich, auch in eigenen Rollen der Schule und beim Kombinieren und Kopieren von Rollen (wie R5). Niemand erhält es über die Elternkette | Im Test (PR 295) |
| f Delegation | Ab Werk aus (`delegable: false`). Ein Modul kann sie je Recht einschalten, etwa für die Stellvertretung einer Klassenlehrperson. Jede Delegation eines solchen Rechts ist befristet und wird erst wirksam, wenn eine zweite Person sie bestätigt; das gilt für diese Rechte fest, unabhängig von E73 (am 18.12.2026 bestätigt) | Im Test (PR 295) |
| g Zuweisung | Kein Vier-Augen-Antrag: «sensibel» bleibt, was `sensitive` oder `approval` trägt (E43, F30). Es gelten die Regeln für privilegierte Rechte: zweiter Faktor der vergebenden Person (R7), keine Zuweisung an die eigene Person (E36), Überprüfung zum Schuljahreswechsel | Im Test (PR 295) |
| h Geltungsbereiche | Nie weiter als das Leserecht der Ressource: Das Schema prüft, dass `scope_types` eine Teilmenge der Geltungsbereiche von `<ressource>.read` ist. Das Recht wirkt nur dort, wo im selben Geltungsbereich auch das Leserecht wirkt; `write_protected` wirkt nur zusammen mit `read_protected`. Das Grundrecht ist `<ressource>.read` für `read_protected`, sonst `<ressource>.read_protected`; ein Modul gibt ein abweichendes Grundrecht über `base_ability` an, nur innerhalb derselben Ressource und desselben Kontexts und ohne Kreis in der Kette | Im Test (PR 295) |
| i Zuordnung und Updates | Gewinnt eine Rolle das Recht durch eine geänderte Zuordnung, bestätigt eine zweite Person die Änderung (R15, F41). Ein Update gibt es nie von selbst frei (E39). Bei veraltetem Sperrstand wird der Zugriff verweigert (E66) | Erledigt 🟢 (folgt aus `privileged`) |
| j Servicekonten | Nur, wenn das Modul den Akteurstyp `service` für das Recht ausdrücklich zulässt. Dann gilt zusätzlich zu F12: Befristung Pflicht, der Auftrag nennt Felder und Zweck, Freigabe je Schnittstelle und Feld (DB-E22, ab Werk aus), nie Weitergabe über MCP an externe KI-Dienste (API-Standard C4). Der Core erzwingt davon nur die Befristung; Auftrag, Freigabe je Feld und das Verbot der Weitergabe setzen Ident und die Module durch | Im Test (Core: Befristung, PR 295); Ident und Module Offen |
| k Protokoll | Jeder erlaubte Lese- und Schreibzugriff und jede Ablehnung ist protokollpflichtig (E33, E68); ohne Protokoll wird verweigert. Der Eintrag nennt Konto, Zeitpunkt, Recht, Geltungsbereich, Zweck und je Anfrage die stabile Referenz der betroffenen Datensätze (DB-Standard B11), nie den Feldinhalt und nie den Suchwert. Erlaubte Zugriffe stehen einzeln, gleiche Ablehnungen nach F81 d zusammengefasst. Das Modul übergibt die Referenzen in `AccessRequest::$records` (Pflicht, nur UUID oder ULID, höchstens 100 je Prüfung, mehr in Teilen); fehlen sie, wird mit `records_missing` verweigert. Der Eintrag trägt `elevated`, `category` (Zweckkategorie des Rechts; sie genügt vorläufig, ein Zweck je Zugriff ist nicht nötig: Entscheid 31.12.2026, F141 a, #300) und `records`. `AccessCheck::scopes()` verweigert Rechte mit `elevated`: Das Modul grenzt die Abfrage mit dem Grundrecht ein und prüft je Datensatz mit `decide()`. Auskunft nach der Referenz eines Datensatzes: F141 d | Im Test (PR 295) |
| l Aufbewahrung | Zugriffe und Ablehnungen gehören zur Kategorie «Zugriffsentscheidungen und Sicherheitsereignisse» (ab Werk 12 Monate, E40), Exporte und Bekanntgaben zur Kategorie «Besonders schützenswerte Daten und Bekanntgaben» (ab Werk 5 Jahre); ein erlaubter Export steht als `access.decision.exported` | Im Test (PR 295) |
| m Abfragen | Felder mit dem Merkmal stehen in keiner Standardantwort und in keiner Liste; Suche nur mit genauem Treffer, nie mit Teiltreffern (API-Standard C4, DB-E22). Das Modul setzt es durch, der Core prüft das Recht. Ausnahme: Die Tatsache, dass für eine Person eine Sperre besteht (nicht zu verwechseln mit der eingeschränkten Bearbeitung nach E84), ist für alle erkennbar, die ein Recht auf die Person haben; die Einzelheiten nicht (DB-Standard B2b, SV4; Entscheid 18.12.2026) | Offen (Umsetzung im Modul) |
| n Matrix und Inspektor | Rollen-Rechte-Matrix, ihr Export und der Rechte-Inspektor zeigen «erhöhter Schutz» als eigenes Merkmal, getrennt von «besonders schützenswert» | Im Test (PR 295) |
| o Schemaversion | Bleibt 2. `elevated` ist freiwillig und gilt ohne Angabe als `false`; bestehende Manifeste bleiben gültig | Im Test (PR 295) |
| p Wechsel der Einstufung | Stuft die Fachperson Datenschutz ein Feld als besondere Personendaten ein (EduKSX-Architektur #22), wechselt es zur Gruppe `*_sensitive`. Zuweisungen werden nie von selbst umgewandelt: Das Recht `*_protected` gibt auf dieses Feld keinen Zugriff mehr, Delegationen dafür enden, und die Organisation erhält vor dem Wirksamwerden eine Meldung mit den betroffenen Rollen. Eine Lockerung der Einstufung gibt es nur per Entscheid über EduKSX-Architektur. Lokal umgesetzt, siehe F131 | Im Test (Core #297) |
| q Sperrvermerke | Entschieden über EduKSX-Architektur #247 (18.12.2026): Eine Sperre wirkt auch ohne das Recht; die Tatsache der Einschränkung ist erkennbar, die Einzelheiten brauchen das Recht (DB-Standard B2b Ziffer 1, DB-E26). Für die Auskunft an Betroffene gilt B2b Ziffer 3 (DB-E28; die Fachperson Datenschutz prüft). Gedeckte Angaben sieht ohne Recht niemand ausser über den Notfallzugriff (B2b SV12, E79) | Im Test (Architektur #247) |
| r Ressourcenschnitt | Entschieden über EduKSX-Architektur #247 (18.12.2026): Module schneiden die Rechte `*_protected` verbindlich nach Zweck, allein über die Wahl der Ressourcen im Manifest (DB-Standard B2b Ziffer 2, DB-E27). Schlüsselform und `elevated` bleiben unverändert | Im Test (Architektur #247) |
| s Auffällige Zugriffe | **ZU PRÜFEN** mit der Umsetzung: was für diese Feldgruppe als auffälliger Zugriff gilt (z. B. ungewöhnlich viele Datensätze in kurzer Zeit), weil das Lesen keinen frischen Faktor verlangt. Umgesetzt mit F141 g; Schwellen vorläufig | Im Test (Core #298) |

## Entscheide 1.23

**Rechte der Datensicherung (#277, #278, #280).** Grundlage ist der Entscheid SI11 in EduKSX-Architektur `docs/KONZEPT-DATENSICHERUNG.md` (BESCHLOSSEN 18.12.2026): Erstellen und Herunterladen nur im Plattformkontext, mindestens `privileged`, zweiter Faktor, Protokoll; nie Organisations-Admin, keine Gäste. Ein Dump enthält die Daten aller Organisationen eines Moduls; deshalb gehört keines der drei Rechte in eine Organisation. Dieser Abschnitt ordnet die Rechte ins Rollenmodell ein und legt nichts fest, was SI1–SI21 widerspricht.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E78 | Die Datensicherung kennt drei Rechte im Plattformkontext: `backups.read` (Liste der Sicherungen ansehen), `backups.create` (Sicherung über die Oberfläche auslösen) und `backups.download` (Sicherung herunterladen). Alle drei sind `privileged`, verlangen Step-up und Protokoll (E65), sind nie vererbbar und nie delegierbar und nennen als Akteur nur `person`. Organisations-Admin, Grundrollen und Gäste erhalten sie nie (E64, F6). Einzelheiten in der Tabelle unten | Berechtigungsmanifest, Administration (Plattformrollen), R45 | Offen (Umsetzung #277, #278, #280) |

| Punkt | Festlegung zu E78 | Status |
| --- | --- | --- |
| a Kontext | Die drei Rechte sind Plattformrechte (`context: platform`, `scope_types` leer, F2, F3). Ein Modul im Modus `organization` nimmt sie nur auf, wenn es auf `hybrid` umstellt; sonst bleibt die Seite «Sicherungen» aus. Eine Modulrolle mischt sie nicht mit Organisationsrechten (F4) | Offen (Umsetzung #277) |
| b Schalter vor Recht | Die Rechte wirken nur, wenn der Schalter des Moduls an ist (SI9: `list`, `create`, `download`). Ist er aus, antwortet der Core mit 404, auch mit Recht. Umgekehrt öffnet ein eingeschalteter Schalter nichts ohne Recht: Die Seite verlangt eine Middleware mit Anmeldung und Rechteprüfung, sonst startet der Core nicht. Den Schalter `download` setzt nur der Betrieb in der Konfiguration, nie die Oberfläche; in Modulen mit besonders schützenswerten Personendaten braucht er zusätzlich einen zweiten, bewusst gesetzten Schalter (SI9) | Im Test (#277) |
| c Lesen | `backups.read` zeigt nur Kennung, Zeitpunkt, Grösse, Herkunft, Zustand, Auslöser (nur die Art: von Hand, Zeitplan, vor Update; nie eine Person) und Ablauf, nie Pfade, Akteure oder Gründe (KONZEPT-DATENSICHERUNG §4.2). Step-up nach E65 (zweiter Faktor höchstens 15 Minuten alt, R7) | Im Test (#277) |
| d Erstellen | `backups.create` gilt nur für das Auslösen über die Oberfläche. Der Befehl `eduksx:sicherung` und der Zeitplan laufen auf dem Server ohne Recht; wer Serverzugang hat, ist schon Betrieb. Jede Sicherung, auch die abgelehnte, steht im Sicherheitsprotokoll (`backup.created` mit dem Ergebnis `ok`, `denied` oder `failed`). **ZU PRÜFEN** mit KONZEPT-PROTOKOLLIERUNG: ob abgelehnte Versuche einen eigenen Ereignisnamen brauchen | Offen (Oberfläche später) |
| e Herunterladen | `backups.download` verlangt zusätzlich zu E65 einen zweiten Faktor, der höchstens 10 Minuten alt ist, und einen Pflichtgrund aus einer Auswahl mit Geschäftsnummer, ohne Personendaten. Dazu kommen ein einmaliger, kurzlebiger Link, eine Obergrenze je Zeitraum, Protokoll auch bei Abbruch und ein Alarm bei jedem Download und jedem abgelehnten Versuch (SI12). Die Zuweisung ist ein Vier-Augen-Antrag (`approval: true`, wie E41 für jede Plattformrolle). Ab Werk ist der Download aus und dient nur dem Umzug einer Instanz (SI10); in Registry bleibt er aus | Im Test (#280: `BackupDownload`, Middleware mit `eduksx.step-up`; Rechte im Manifest je Modul offen) |
| f Funktionstrennung | Wer `backups.download` hat, verwahrt nicht den privaten Schlüssel des Betriebs (SI4: «Betrieb, getrennte Person»). Solange der Betrieb aus einer Person besteht, bleibt der Download aus. Im Selbst-Hosting hält die Schule den Schlüssel; dort fehlt die Trennung, und `download` bleibt aus (SI4). Das ist eine organisatorische Regel; der Core kann sie nicht prüfen | Offen (Betrieb, MarKusSX-Operation `docs/DATENSICHERUNG-CORE.md`) |
| g Servicekonten | Keines der drei Rechte lässt `service` zu. Automatische Sicherungen laufen über den Zeitplan auf dem Server, nicht über eine Schnittstelle | Offen (Umsetzung #277) |
| h Wiederherstellen | Kein Recht in der Oberfläche: Wiederherstellen gibt es nur als Befehl auf dem Server (SI1, `restore_command`, #281: `eduksx:wiederherstellen`) | Erledigt 🟢 (Festlegung) |

## Entscheide 1.24

**Schlussprüfung des ganzen Konzepts (#195).** Der `privacy-reviewer` hat das Konzept im Stand 1.22 als Ganzes geprüft: «unbedenklich mit Auflagen» (zwölf Auflagen, elf Widersprüche zwischen älteren und neueren Abschnitten; keine Rechtsauskunft). Kacheln im Projekt-Thread vom 18.12.2026 (Markus): «Wie besonders schützenswert», «Vorerst ausnehmen» und «Sensitive 5 Jahre, erhöht 12 Monate». Zugleich nachgeführt: Festlegungen aus der Umsetzung von E77 (#282), die Verweise auf den DB-Standard B2b (#293) und das Recht für die eingeschränkte Bearbeitung (E84, #303).

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E79 | Der Notfallzugriff behandelt Felder mit erhöhtem Schutz wie besonders schützenswerte Daten: Der Plattformbetrieb sieht sie nur über den Notfallzugriff (höchstens 60 Minuten, protokolliert, gemeldet und gesichtet nach E42) | Administration, R8, E77 | Offen (Umsetzung mit «Notfallzugriff im neuen Modell») |
| E80 | Lernende erhalten vorerst keinen Zugang ohne Konto. Er bleibt abgebenden Lehrpersonen und Eltern vorbehalten, bis Zustellkanal, Information der Eltern und Umfang für Minderjährige festgelegt sind | Zuweisung und Zugang, R13 | Im Test (Core #314/#315, PR 322) |
| E81 | Zugriffe mit besonders schützenswerten Rechten (`sensitive`) bleiben ab Werk 5 Jahre im Protokoll (Kategorie «Besonders schützenswerte Daten und Bekanntgaben»), Zugriffe mit erhöhtem Schutz (`elevated`) 12 Monate (E77 l) | Sicherheitsprotokoll, E40, F76 | Im Test (Core #314/#315, PR 322) |
| E84 | Die Einschränkung der Bearbeitung (DB-Standard B13, EB1–EB8) setzt und hebt auf, wer das eigene Recht `<ressource>.restrict_processing` des Moduls hat. Einzelheiten in der Tabelle «Festlegung zu E84» | Berechtigungsmanifest, Zuweisung und Zugang, Sicherheitsprotokoll | Im Test (Core #318, PR 325; F87) |

**Eingeschränkte Bearbeitung (#303).** Grundlage ist der DB-Standard B13 mit dem Entscheid DB-E29 (EduKSX-Architektur #253): Regel EB5 überlässt dem Rollenkonzept, welches Recht das Setzen und Aufheben erlaubt. Kachel im Projekt-Thread vom 18.12.2026 (Markus): «Nur beim Aufheben» (zweite Person). Die übrigen Punkte sind der dazu vorgelegte Vorschlag; sie gelten mit dem Merge dieser Version. Die Nummern E82 und E83 gehören zu Version 1.25.

| Punkt | Festlegung zu E84 | Status |
| --- | --- | --- |
| a Recht | Je Ressource mit Personenbezug ein eigenes Recht `<ressource>.restrict_processing` im Manifest des Moduls. Es erlaubt Setzen und Aufheben der Einschränkung; ein anderes Recht (auch Schreibrechte oder `org_admin`) genügt nie | Im Test (Core #318) |
| b Eigenschaften | `protection: privileged`, `step_up: true` (frischer zweiter Faktor je Vorgang), `audit: true`, `sensitive: false`, nicht vererbbar, nicht delegierbar; Akteur nur `person`, nie Gast oder Servicekonto. Geltungsbereich nie weiter als das Leserecht der Ressource | Im Test (Core #318) |
| c Setzen | Wirkt sofort, damit die Person ohne Verzug geschützt ist. Pflicht sind Geschäftsnummer und Datum der Überprüfung (B13 EB6, EB8). Am Datum der Überprüfung erhalten die Personen mit dem Recht eine Meldung; die Einschränkung endet nie von selbst | Im Test (Core #318) |
| d Aufheben | Ist ein Antrag und wirkt erst, wenn eine zweite Person mit demselben Recht ihn bestätigt; den eigenen Antrag bestätigt niemand. Ein Antrag, den innert 30 Tagen niemand bestätigt, verfällt (wie beim Halt, F83). Die Aufhebung legt von Sperren gedeckte Angaben nicht frei (B13 EB7) | Im Test (Core #318) |
| e Einsicht | Wer das Recht hat, sieht die ausgeblendeten Angaben nur für diesen Zweck und nur auf ausdrückliche Anfrage; jede Einsicht steht im Protokoll (B13 EB5, DB-Standard B11). Die Einsicht geht nie weiter als die eigenen Leserechte: Felder der Klasse «besonders schützenswert» nur mit dem jeweiligen Recht `*_sensitive` (E43), von Sperren gedeckte Angaben und Felder mit erhöhtem Schutz nur mit dem Recht `*_protected` (E77, DB-Standard B2b). Für den Plattformbetrieb gilt der Notfallzugriff (E79) | Im Test (Core #318) |
| f Ab Werk | Nur die Grundrolle `governance.subject_access` (Auskunft über eigene Personendaten). Die Schule kann das Recht über die anpassbare Zuordnung weiteren Rollen geben, nie `org_admin` und `ict.system_admin` (wie E47); die Änderung bestätigt eine zweite Person (R15, F41) | Im Test (Core #318) |
| g Protokoll | Setzen, Antrag und Bestätigung der Aufhebung und jede Einsicht stehen im Sicherheitsprotokoll, ebenso jede Ablehnung: wer, wann, Geschäftsnummer, stabile Referenz des Datensatzes (DB-Standard B11) und bei der Einsicht eine feste Zweckkategorie; nie Freitext und nie der Grund im Klartext (B13 EB8). Kategorie «Besonders schützenswerte Daten und Bekanntgaben» (ab Werk 5 Jahre). Seit Version 1.32 gestuft (E93 b): abgewiesene Versuche, Erinnerungen und die Einsicht des Schulpräsidiums in offene Anträge 12 Monate; die Fristen sind **ZU PRÜFEN** durch die Fachperson Datenschutz | Im Test (Core #318); Staffelung Offen (Core #338) |
| h Kleine Schulen | Entschieden am 18.12.2026 (Markus, Kommentar in Core #318): Gibt es an der Schule ausser der antragstellenden keine Person mit dem Recht, bestätigt die genehmigende Stelle nach E26 (Schulpräsidium) die Aufhebung. Es sieht dafür nur den Antrag mit Geschäftsnummer und Datum, nie Ressource, Datensatz oder Inhalt, und bestätigt mit frischem zweitem Faktor; den eigenen Antrag bestätigt es nie. Hatte in den letzten 30 Tagen eine weitere Person das Recht (Entzug oder Sperre), ist dieser Weg gesperrt. Im lokalen Betrieb setzt der Core das durch (F87). Im Betrieb mit Ident entschieden am 18.12.2026 (E93 c; EduKSX-Architektur KONZEPT-ROLLEN §8c, RO15): Schulpräsidium aus dem Token, Besetzung als Stufe aus Ident; umgesetzt mit E102 e (Core #339) | Im Test (lokal, Core #318; mit Ident Core #339) |

**Auflagen und Widersprüche aus der Schlussprüfung.** Einzelheiten stehen bewusst nicht in diesem öffentlichen Repository.

| Punkt | Umgang | Status |
| --- | --- | --- |
| Servicekonten und zweiter Faktor | Absatz zu Servicekonten nennt die Ausnahme im Plattformkontext (E65) und den Ersatz bei erhöhtem Schutz (E77 j) | Erledigt 🟢 |
| Notfallzugriff für Felder mit erhöhtem Schutz | E79 | Erledigt 🟢 (Konzept) |
| Auskunft aus dem Protokoll für Betroffene ohne Konto | Technisch möglich mit F141 d (#299); Umfang **ZU PRÜFEN** mit F81 c; Frage an die Fachperson Datenschutz | Offen |
| Löschung und Anonymisierung der Kontoreferenzen in allen Tabellen der Rechteverwaltung (F39, F57) | Voraussetzung für den Produktivbetrieb; entschieden mit EduKSX-Architektur #235 (RO22 a), umgesetzt mit E104 und F104 (Core #397) | Im Test (Core #397) |
| Kopie im Anwendungsprotokoll, Zähler im Zwischenspeicher, Pseudonyme | bleibt bei den offenen Punkten F80 a–c und F81 d | Offen |
| Zweite Person beim Halt im Betrieb mit Ident | Entschieden mit Ident #93 (EduKSX-Architektur PR 261, §8a RO11, HI1–HI12): Ablauf bleibt im Core, Recht und Person kommen aus Ident; Einzelheiten bei F83 a und c. Umgesetzt mit E102, F102 (Core #320) | Im Test (Core #320) |
| Auffällige Zugriffe: Kriterien, Zweck, Empfängerkreis | E77 s, F141 g (#298); Beurteilung der Schwellen durch die Fachperson offen | Im Test |
| Bekanntgaben an Stellen ohne Anmeldung | Grundlage und Kategorie der empfangenden Stelle sind Pflicht (Abschnitt «Geltungsbereiche und Bedingungen»); Baustein `Security\Disclosures` (F89, Core #317) | Im Test (Baustein); Durchsetzung über Manifest `audit` offen (Etappe 2c) |
| Lernende als Gäste | E80 | Erledigt 🟢 (Konzept) |
| Umfang von Token und `eduksx_orgs` | **ZU PRÜFEN** im Abschnitt «Claim und Entzug» | Offen |
| Einsicht in Konto-Kennungen in Inspektor, Anträgen und Überprüfung | bleibt bei den offenen Punkten F62, F69 und F73 | Offen |
| Statusspalte E42–E50, Kopf bis 1.24 | nachgetragen | Erledigt 🟢 |
| Datenschutzprüfung der Version 1.24 selbst («unbedenklich mit Auflagen», sechs Auflagen zu E84, E77 und zum Halt) | eingearbeitet; offen bleiben E84 h und der Auslöser für den Halt bei Gesuchen | Erledigt 🟢 |
| Bestätigung von E73 und E74 | von Markus am 18.12.2026 per Kachel bestätigt («Beide bestätigen»); R12 und «Zuweisung und Zugang» folgen E73 | Erledigt 🟢 |
| Aufbewahrung der Zugriffe mit `sensitive` | E81; Text zum Halt und Obergrenze 10 Jahre im Abschnitt «Sicherheitsprotokoll» nachgeführt | Erledigt 🟢 (Konzept) |
| Freigabe je Zugriff oder bei der Zuweisung | ältere Stellen folgen E67 | Erledigt 🟢 |
| Zugang ohne Konto: Ausnahme E54, Kanäle nach E70 und E71 | R13 und drei weitere Stellen nachgeführt | Erledigt 🟢 |
| Frist des zweiten Faktors (15 bzw. 10 Minuten), zweiter Faktor bei privilegierten Rechten | R7 nachgeführt | Erledigt 🟢 |
| Geltungsbereiche `pupil` und `relation` lokal (F24 gegen F33) | Stand zu klären mit der Umsetzung der Etappe 2b | Offen |
| Statusangaben R13 und F77–F83 (offene Unterpunkte als eigene Zeilen) | folgt mit der nächsten Nachführung der Festlegungen | Offen |
| Hinweis «prüfen, nicht bearbeiten» im Bereich Governance | Ausnahme für die ADV ergänzt | Erledigt 🟢 |

## Entscheide 1.25

Plattformrollen ohne Ident und Übernahme bestehender Rollen (#292). Etappe 6b verlangt Plattformrollen «zuerst ohne Ident», E41 und E55 kannten sie nur aus Ident. Markus hat am 18.12.2026 per Kachel entschieden: «Lokal im Core, Regeln wie E41», «Als Vorschlag zur Bestätigung» und zur Betriebsrolle «Befehl, solange weniger als zwei». Die Regeln stehen im Rollenkonzept der Architektur (KONZEPT-ROLLEN §8, RO9 mit P1–P6, RO10 mit U1–U4; EduKSX-Architektur #254). Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen»; was im Code behebbar war, ist behoben, der Rest steht in F84 und F85.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E82 | Im lokalen Betrieb führt der Core die Plattformrollen selbst, getrennt von den Zuweisungen der Organisationen (R45). Es gelten die Regeln von E41 unverändert: Antrag, Bestätigung durch eine zweite Person des Plattformbetriebs (nie die antragstellende, nie die begünstigte), frischer zweiter Faktor, höchstens 12 Monate, halbjährliche Überprüfung, Sperre 30 Tage nach versäumter Überprüfung; die letzte wirksame Betriebsrolle wird nicht gesperrt, sondern gemeldet, und lässt sich nicht entziehen. «Plattformbetrieb» ist, wer die Betriebsrolle wirksam hat; sie setzt ein Installationsbefehl mit der Referenz des schriftlichen Auftrags, solange weniger als zwei bestehen. Nur Personen und Servicekonten (E64). Mit dem Anschluss an Ident endet der lokale Bestand; Ident ist dann das Register. Für fachliche Plattformrollen gilt die leichte Stufe (E88) | Administration, Plattformkontext, E41, E54, E61, E62, Etappe 6b | Im Test (#292); Übernahme des Bestands nach Ident offen (F33) |
| E83 | Bestehende Rollen eines Moduls werden beim Umstellen nie still übernommen. Das Modul nennt die Zuordnung «bisherige Rolle → Funktionsrolle» bzw. «→ Plattformrolle»; ein Befehl legt daraus je Konto einen Vorschlag an. Ein Vorschlag hat keinen Geltungsbereich: Der Organisations-Admin bestätigt ihn und wählt den Geltungsbereich (wie bei Edulog, E29), daraus entsteht eine gewöhnliche Zuweisung mit allen Regeln. Ein Vorschlag für eine Plattformrolle wird zum Antrag nach E82. Niemand bestätigt für sich selbst. Offene Vorschläge verfallen nach 30 Tagen; bis zur Umstellung gilt das bisherige Modell (E32). Bei der Übergabe lokaler Zuweisungen an Ident trägt der Vorschlag dagegen den bisherigen Geltungsbereich als Obergrenze (Architektur §8n UE4, F135) | Umsetzung, Zuweisung und Zugang, E29, E32 | Im Test (#292) |

## Entscheide 1.26

Eingeschränkte Bearbeitung umgesetzt (Core #318) und Halt im Betrieb mit Ident entschieden (Ident #93). Ohne neue Entscheidnummer: E84 h ist im Kommentar zu Core #318 vom 18.12.2026 entschieden (Markus: das Schulpräsidium bestätigt die Aufhebung und sieht nur den Antrag mit Geschäftsnummer); der Halt im Betrieb mit Ident ist mit EduKSX-Architektur PR 261 (§8a RO11, HI1–HI12) entschieden. Festlegungen der Umsetzung stehen in F87.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E84 h | Festlegung h nachgeführt: Schulpräsidium bestätigt, wenn es keine zweite Person mit dem Recht gibt; mit Ident offen | Im Test (lokal, Core #318) |
| E84 a–g | Umsetzung im Core (F87) | Im Test (Core #318) |
| F83 a, c | Verweis auf den Entscheid zu Ident #93: Ablauf im Core, Recht und Person aus Ident, nur eine Person mit dem Recht → Schulpräsidium, Halt auf dem Protokoll von Ident per Betriebsbefehl mit zweiter Person des Betriebs | Offen (Umsetzung Core #320) |
| E80, E81 | Stand der Umsetzung nachgeführt | Im Test (Core #314/#315, PR 322) |

## Entscheide 1.28

Grundrechte des Kontos, selbst gegründete Organisation und fachliche Plattformrollen (#326). Anlass ist die Umstellung des Glossary (EduKSX-Glossary #682). Markus hat am 18.12.2026 per Kachel entschieden: «Recht des Moduls mit Leitplanken», «Geregelte Ausnahme» und «Leichte Stufe nur Moderation». Die Regeln stehen im Rollenkonzept der Architektur (KONZEPT-ROLLEN §8b: RO12 mit GK1–GK10, RO13 mit FP1–FP10, RO14 mit SG1–SG8; EduKSX-Architektur #262, PR 264). Die Datenschutzprüfung zu #262 lautet «unbedenklich mit Auflagen» (A1–A16); A11 verlangt, dass E41 und E82 ausdrücklich angepasst werden, was hiermit geschieht. Die Datenschutzprüfung der Umsetzung (#326) vom 18.12.2026 lautet ebenfalls «unbedenklich mit Auflagen»; die Auflagen im Code sind behoben, der Rest steht in F88.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E87 | Fachliche Plattformrolle: Ein Modul kann eine Plattformrolle im Manifest kennzeichnen (`functional_platform_roles`). Zulässig nur, wenn alle Rechte im Kontext `platform` liegen, fachlich sind und keines `sensitive`, `elevated`, mit Freigabe oder `system` ist; das prüft das Schema. Keines öffnet Personendaten Dritter über den Anzeigenamen von Beitragenden hinaus, erlaubt Suche, Liste oder Export über Beitragende, löscht endgültig oder wirkt unmittelbar nach aussen; das hält die Datenschutzprüfung des Moduls je Rolle fest (FP1, FP2). Rechteverwaltung, Technik und Betriebsrolle der Plattform sind nie fachliche Plattformrollen. E64 und E65 bleiben unverändert | Berechtigungsmanifest, E41, E82, RO13 | Im Test (#326) |
| E88 | Leichte Stufe der Vergabe: Eine fachliche Plattformrolle vergibt eine Person mit dem Plattformrecht der Rechteverwaltung des Moduls (selbst nach E41 vergeben), mit frischem zweitem Faktor, ohne zweite Person; nie an sich selbst, nur an Personen (Servicekonten immer nach E41), und nicht, wer ein Kontrollrecht hat (darunter das Leserecht auf das Sicherheitsprotokoll). Höchstens 12 Monate, jährliche Überprüfung durch die Rechteverwaltung der Plattform (nie durch die Person, die vergeben hat), ohne Bestätigung Sperre nach 30 Tagen. Jede Vergabe wird dem Plattformbetrieb gemeldet, der sie nachträglich sichtet. Vergabe, Überprüfung, Sichtung, Sperre und Entzug stehen im Sicherheitsprotokoll. Wer vergibt, erhält dadurch keine Fachrechte (R6). Bestehende Rollen nur als Vorschlag (E83). Ändert E41 und E82 für gekennzeichnete Rollen; die Redaktion bleibt bei E41 | Administration, E41, E82, R6, RO13 (FP3–FP10) | Im Test (#326, F88) |
| E89 | Geregelte Ausnahmen: (a) Grundrechte des Kontos: Funktionen, die jedes aktive Personenkonto eines Moduls ohne Zuweisung hat, nur für eigene Daten und öffentliche Inhalte, Schutzklasse `normal`, nie für Gäste oder Servicekonten, ausserhalb des Manifests, abschliessend im Steckbrief und in `docs/ROLLEN-RECHTE.md` des Moduls aufgezählt, instanzweit abschaltbar; Ausnahme zu R14 (RO12, GK1–GK10). (b) Selbst gegründete Organisation: Die gründende Person wird erste Organisations-Admin der leeren Organisation; nie eine Kontrollrolle, keine Fachrechte, höchstens eine Organisation je Konto, keine Aufnahme fremder Konten ohne deren Zutun, Kennzeichnung «nicht verifiziert»; Ausnahme zu R6, E36 und E54 (RO14, SG1–SG8; SG8 mit Ident ZU PRÜFEN) | Plattform- und Organisationsmodule, R6, R14, E36, E54 | Offen (Umsetzung im Modul; der Core baut dafür nichts) |

## Entscheide 1.29

Pflichtangaben je Bekanntgabe an Stellen ohne Anmeldung umgesetzt (Core #317). Ohne neue Entscheidnummer: Die Regel steht schon im Abschnitt «Geltungsbereiche und Bedingungen» (Stellen ohne Anmeldung) und in E81; Plan und Code hat der `privacy-reviewer` am 18.12.2026 geprüft («unbedenklich mit Auflagen», P1–P8). Festlegung: F89.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F89 | Baustein `Security\Disclosures` mit Pflichtangaben, Katalog der Empfängerkategorien und Frist 5 Jahre | Im Test (Core #317) |
| F89 a–d | Auskunft nach Referenz, Vergessen eines Kontos, Mindestanzahl der Zusammenfassung, Durchsetzung über Manifest `audit` | Offen |

## Entscheide 1.30

Notfallzugriff im neuen Rollenmodell mit Meldung und Sichtung (Core #316). Markus hat am 18.12.2026 per Kachel entschieden: «Alle drei wie empfohlen». Plan und Code hat der `privacy-reviewer` geprüft («unbedenklich mit Auflagen», Plan Q1–Q14, Code A1–A8). Festlegung: F90.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E90 | Notfallzugriff im neuen Rollenmodell: (a) Der Umfang nennt je Start einzelne Rechte des Moduls mit `sensitive` oder `elevated`, nie alle und nie einen Export; eine Ausweitung ist ein neuer Start. (b) Die Frist der Sichtung zählt 5 Arbeitstage Montag bis Freitag ohne Feiertage, Zeitzone Europe/Zurich; die Organisation kann sie nur verkürzen. (c) Der Notfallzugriff des Super-Admins im alten Modell (RO3, #66) bleibt befristet für Module im alten Modell, ist als veraltet markiert und entfällt mit dem Umstieg des letzten Moduls; Sichtung gibt es nur im neuen Modell | Administration, Sicherheitsprotokoll (E42, E79, R8) | Im Test (Core #316) |

## Entscheide 1.31

Seiten «Plattformbetrieb» und «Vorschläge»: offene Punkte F86 b, d und e (Core #334, Folge von #321). Markus hat am 18.12.2026 per Kachel entschieden: «Ohne Organisation zulassen», «Nein, wie bei Zuweisungen» und «Je Stunde zusammenfassen». Den Code hat der `privacy-reviewer` geprüft («unbedenklich mit Auflagen»; was im Code behebbar war, ist behoben). Festlegung: F91.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E91 | Seite «Plattformbetrieb»: (a) Sie verlangt das angemeldete Konto, keine Organisation; Plattformrollen gelten für keine Organisation (R45). Betriebsrolle und frischer zweiter Faktor bleiben für jeden Schritt Pflicht; alle anderen Seiten der Rechteverwaltung bleiben an die Organisation gebunden. (b) Die Seite «Vorschläge» verlangt keinen frischen zweiten Faktor: Aus der Bestätigung entsteht eine gewöhnliche Zuweisung nach allen Regeln der Zuweisungen. (c) Gleiche abgewiesene Aufrufe desselben Kontos stehen je Zeitfenster von 60 Minuten einmal im Sicherheitsprotokoll, die Wiederholungen danach als ein Eintrag mit Anzahl, wie bei den Zugriffsentscheiden (F81 d) | Plattformrollen (E41, E82), Übernahme (E83), Sicherheitsprotokoll, F86 b, d, e | Im Test (#334) |

## Entscheide 1.32

Eingeschränkte Bearbeitung: offene Punkte F87 a bis f (Core #330, Folge von #318). Markus hat am 18.12.2026 per Kachel entschieden: «Mandant und Leserecht zuerst», «Gestuft: 5 Jahre und 12 Monate» und «Ident meldet nur eine Stufe». Die Punkte c und e stehen im Architektur-Repository (DB-Standard B13 EB7 mit DB-E30; KONZEPT-ROLLEN §8c mit RO15, EA1–EA10; EduKSX-Architektur PR 266). Der `privacy-reviewer` hat den Entwurf geprüft («unbedenklich mit Auflagen», eingearbeitet). Alle drei Entscheide sind **ZU PRÜFEN** durch die Fachperson Datenschutz (Prüfauftrag, Fragen 18 bis 20).

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E93 | Eingeschränkte Bearbeitung, Nachtrag zu E84: (a) **Reihenfolge der Prüfung.** Zuerst Anmeldung, Mandant und das Leserecht auf den Eintrag; wer den Eintrag weder sehen noch schreiben darf, erhält die Antwort wie ohne Einschränkung, nie `processing_restricted` (seit Version 1.38 genauer gefasst, E101 a). Danach die Einschränkung, vor Sperre, Schreibrecht, Validierung, `If-Match` und Eindeutigkeit. Ein Schreibzugriff auf einen eingeschränkten Eintrag wird nie ausgeführt, auch nicht mit Schreibrecht ohne Leserecht (Import, Servicekonto); ein solches Konto erhält `processing_restricted` (E101 a). Bei abhängigen Einträgen und Sammelaufrufen zählt das Recht auf den eingeschränkten Eintrag, je Element. (b) **Fristen des Protokolls, gestuft.** 5 Jahre für Setzen, Überprüfen, Antrag, Bestätigung, Ablehnung des Antrags, Verfall und Einsicht; 12 Monate für abgewiesene Versuche, Erinnerungen und die Einsicht des Schulpräsidiums in offene Anträge. Der Eintrag zum Entfernen beim Löschen des Datensatzes nennt nur die Einschränkung und die Ressource, nicht den Datensatz. (c) **Betrieb mit Ident.** Ein Ablauf für beide Betriebsarten im Baustein; als Schulpräsidium gilt das Konto mit der Quellrolle `board.president` für die ganze Organisation (nicht geerbt, nicht delegiert, mit `approvals.approve`); Ident meldet dem Modul die Besetzung nur als Stufe (keine, eine, mehrere) und ob in den letzten 30 Tagen ein Konto die Rolle verloren hat, ohne Kennungen. Ohne Antwort von Ident bleibt die Einschränkung bestehen | E84 d, g, h; F87; DB-Standard B13 | (a), (b) Im Test (Core #338, PR 360; Konformitätstest Core #346); (c) Im Test (Core #339, E102 e) |

Stand der Punkte aus F87:

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F87 a | Zweiter Faktor für das Schulpräsidium: Mit einer Anfrage liest der Core ihn aus der Sitzung; die Sitzung muss der bestätigenden Person gehören. Die Unix-Zeit als zweiter Weg ist mit 0.11.0 entfallen (F100 e) | Im Test (#330, PR 342) |
| F87 b | Die Sperre von 30 Tagen zählt auch einen Entzug über eine neue Zuordnung (abgelöste Versionen und die Vorlage vor der ersten Version). Manifest-Freigabe, eigene Rollen, Schalter und Ablauf siehe F100 | Im Test (#330, PR 342; #340) |
| F87 c | Reihenfolge der Prüfung: E93 a, E101 a | Im Test (Core #338, PR 360; #346) |
| F87 d | Fristen des Protokolls: E93 b; Referenz nach dem Löschen und abgewiesene Schreibversuche: E101 b, c | Im Test (Core #338, PR 360); E101 b, c Offen (Core #372, #373); Fristen **ZU PRÜFEN** (Frage 19) |
| F87 e | Betrieb mit Ident: E93 c, umgesetzt mit E102 e | Im Test (Core #339) |
| F87 f | Folgenabschätzung um die eingeschränkte Bearbeitung ergänzt: Datenbestand, Risiken 29 bis 34, offene Punkte O20 bis O22 | Im Test (#330) |

## Entscheide 1.33

Sicherheitsprotokoll der Plattform: Lesen der Einträge ohne Organisation (Core #333, Folge von #329). Markus hat am 18.12.2026 per Kachel entschieden: «Eine Rolle, drei feste Rechte», «Nur Auskunft zu zweit», «Behalten und kennzeichnen» und «Abgleich über die Tabelle». Die Regeln stehen im Architektur-Repository (KONZEPT-ROLLEN §8d mit RO16, PP1–PP12; EduKSX-Architektur PR 269). Der `privacy-reviewer` hat den Entwurf geprüft («unbedenklich mit Auflagen», eingearbeitet). **ZU PRÜFEN** durch die Fachperson Datenschutz (Prüfauftrag, Frage 21): Aufgabe und Grundlage des Lesens durch den Betreiber, Karenz, Information der Schulen; vorher wird nicht produktiv gelesen (PP12).

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E95 | Sicherheitsprotokoll der Plattform. Einzelheiten in der Tabelle «Festlegung zu E95» | Sicherheitsprotokoll, Administration (E41, E47, E75, E82), R25, R45 | Im Test (Core #343, F96; Lesen ohne Organisation Core #329); Klärung vor dem Einschalten Offen |

| Punkt | Festlegung zu E95 | Status |
| --- | --- | --- |
| a Rechte | Drei feste Rechte in der Vorlage der `access.*`-Rechte, Kontext Plattform: `access.platform_audit.read` (Liste), `access.platform_audit.disclose` (Auskunft zu einem Konto), `access.platform_audit.export`. Alle privilegiert mit frischem zweitem Faktor, mit Protokoll, nicht vererbbar, nicht delegierbar, nur Personen. Der Export verlangt eine Begründung (wie E75). Ein Modul übergibt kein eigenes Recht mehr | Im Test (Core #343, F96) |
| b Zweck und Umfang | Zulässig: Vorfälle und Missbrauch erkennen und aufklären, Auskunft an betroffene Personen, Nachweis gegenüber der Aufsicht. Nicht zulässig: Leistungs- und Verhaltenskontrolle, Auswertungen über Schulen hinweg, Suche nach Personen ohne Anlass. Jede Abfrage trägt eine feste Zweckkategorie und eine Geschäftsnummer ohne Namen. Das Recht zeigt nur Einträge ohne Organisation, nie Einträge einer Schule (auch keine Anmeldungen über Ident mit bekannter Organisation, E106); die Liste bietet keine Suche nach Personen, und Kennungen ohne technische ID erscheinen nur als Art der handelnden Stelle | Im Test (Core #343, F96) |
| c Rolle ab Werk | Die Plattformrolle «Informationssicherheit der Plattform» trägt die drei Rechte und sonst keines. Vergabe nach E41 und E82: Antrag, zweite Person des Plattformbetriebs, höchstens 12 Monate, halbjährliche Überprüfung; die Überprüfung sichtet auch die Zugriffe dieser Rolle | Im Test (Core #343, F96) |
| d Funktionstrennung | E47 gilt auch auf Ebene Plattform und je Person: Wer die Betriebsrolle wirksam hat oder in den letzten 12 Monaten hatte, liest und exportiert nie, und umgekehrt. Geprüft bei der Vergabe und bei jedem Zugriff. Die Dauer der Karenz ist **ZU PRÜFEN** | Im Test (Core #343, F96); Dauer der Karenz **ZU PRÜFEN** |
| e Kleine Betreiber | Die Trennung verlangt eine dritte Person. Fehlt sie, ist nur die Auskunft an eine betroffene Person möglich: Eine Person des Betriebs stellt sie zusammen, die zweite bestätigt jeden Vorgang. Liste und Export bleiben gesperrt; für einen Vorfall vergibt der Betrieb die Rolle befristet an eine dritte, auch externe Person | Im Test (Core #343, F96) |
| f Kontrolle der lesenden Person | Jeder Export und jede Auskunft wird dem Plattformbetrieb und der auftraggebenden Stelle gemeldet, nur mit Anzahl und Zweckkategorie | Im Test (Core #343, F96) |
| g Abgelehnte Entscheide ohne gültige Organisation | Sie bleiben im Protokoll der Plattform und tragen das Merkmal `organization_invalid`; der ungültige Wert wird nie gespeichert. Wiederholungen werden wie bisher zusammengefasst (F81 d) | Im Test (Core #343, F96) |
| h Auskunft zu Plattformrollen | Die Auskunft nimmt die Einträge `access.platform.*` über die Zuweisungen des Kontos dazu; das Protokoll erhält kein neues Feld. Die Zeile der Zuweisung bleibt mindestens so lange wie die Einträge, die Auskunft sagt, ob sie vollständig ist, und nennt nie die Kennung der beantragenden oder bestätigenden Person. Löst F84 b für das Protokoll | Im Test (Core #343, F96) |
| i Mit Ident | Vergibt Ident Plattformrollen, setzt es d bei der Vergabe durch; der Core prüft beim Zugriff aus dem Token. Bis dahin weist der Befehl des Betriebs die verbotene Kombination selbst ab | Offen (mit den Plattformrollen in Ident) |
| k Aufbewahrung | Einträge ohne Organisation folgen den Fristen ihrer Kategorie (E40); Lesen, Auskunft und Export der Plattform stehen selbst im Protokoll. Frist und Löschung der Exportdatei wie beim Export einer Schule (F81 e). Die Exportdatei gilt 7 Tage (F149 b, ändert F96 d). Bestätigung der Fristen **ZU PRÜFEN** | Im Test (Core #683); Bestätigung Offen |
| l Folgenabschätzung | Um das Protokoll der Plattform und die Tabelle der Plattformrollen ergänzt (Risiken 35 bis 40, O23 bis O25); löst F84 c. Hülle und Halt (F80 d) bleiben offen | Im Test (#333); F80 d Offen |

## Entscheide 1.34

Sicherheitsprotokoll der Plattform (Core #343; EduKSX-Architektur RO16, PP1–PP12, beschlossen 18.12.2026 mit PR 269).
Plan und Code hat der `privacy-reviewer` geprüft («unbedenklich mit Auflagen», Plan G1–G9, Code H1–H3; alle umgesetzt).
Kein neuer Entscheid; Festlegung: F96. Umsetzungsstand der Punkte aus RO16:

| Punkt RO16 | Umsetzung im Core | Status |
| --- | --- | --- |
| PP1 feste Rechte | `access.platform_audit.read`, `.disclose`, `.export` prüft der Core selbst (`AccessCheck::decidePlatformAudit()`); die Namen sind für Module gesperrt | Im Test (Core #343) |
| PP2 Zweck und Geschäftsnummer | Pflicht bei jeder Abfrage; Zwecke `incident`, `subject_access`, `supervision` | Im Test (Core #343) |
| PP3 Umfang | Liste und Export nur ohne Organisation, Filter nur Aktion, Ergebnis, Zeitraum; Angaben nur aus fester Liste | Im Test (Core #343) |
| PP4 eigene Rolle | `platform_information_security` («Informationssicherheit der Plattform»), Standardstufe mit Antrag und zweiter Person | Im Test (Core #343) |
| PP5 Funktionstrennung mit Karenz | Betriebsrolle und Rolle PP4 schliessen sich mit 12 Monaten Karenz aus, bei Vergabe und Zugriff | Im Test (Core #343) |
| PP6 Auskunft zu zweit | nur wenn niemand die Rolle PP4 hat; zwei Personen des Betriebs, Vorgang höchstens 24 Stunden | Im Test (Core #343) |
| PP7 Meldung | Ereignis `PlatformAuditReported` nach jedem Export und jeder Auskunft; Zählung für die Überprüfung | Im Test (Core #343) |
| PP8 `organization_invalid` | Merkmal bei abgelehntem Entscheid mit ungültiger Organisation, der Wert nie | Im Test (Core #343) |
| PP9 Auskunft zu Plattformrollen | Auskunft enthält die Einträge zu den Plattformrollen des Kontos | Im Test (Core #343) |
| PP10 Karenz mit Ident | setzt Ident bei der Vergabe durch | Offen (Ident) |
| PP11 Frist der Exportdatei | 7 Tage, der Export nennt das Datum; löschen muss das Modul bzw. die Person (F149 b) | Im Test (Core #683) |
| PP12 Klärung vor Betrieb | Schalter `EDUKSX_PLATFORM_AUDIT_ENABLED`, ab Werk aus | Offen (Klärung) |

## Entscheide 1.35

Claims aus dem Token von Ident in der Zugriffsprüfung (Core #221; R7, R18, R38, E52–E56). Markus hat am 18.12.2026
per Kachel entschieden, dass der Core gegen `spec/v2/oidc-claims` und einen Test-Anbieter baut, ohne auf Ident #36
zu warten, und dass der Core das Refresh-Token von Ident verschlüsselt halten darf («Ja, mit Auflagen P221»; Ausnahme
P3a in `docs/PLAN-OIDC-CLIENT-2026-12.md` §10). Plan und Code hat der `privacy-reviewer` geprüft («unbedenklich mit
Auflagen», P221-1–P221-14). Kein neuer Entscheid; Festlegung: F98.

## Entscheide 1.36

Registrierung mit Einladung und Freigabe (Core #354, EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3b und §5, AN9). Markus hat die Pakete der Anmeldung Stufe 2 am 18.12.2026 per Kachel freigegeben (Q3, Q4–Q8 wie vorgeschlagen). Plan und Code hat der `privacy-reviewer` geprüft («unbedenklich mit Auflagen», Plan R7–R10, R12; Code P1–P6). Festlegung: F99.

| Nr. | Entscheid | betrifft | Status |
| --- | --- | --- | --- |
| E100 | Rechte der Kontoverwaltung, Teil Registrierung: `accounts.invite` (per Mail einladen, Rolle aus der Liste des Moduls; eigene offene Einladungen widerrufen) und `accounts.approve` (Selbstregistrierungen freigeben oder ablehnen und dabei die Rolle festlegen; Einladungen mit einer Rolle mit Vier-Augen-Pflicht als zweite Person bestätigen). Beide sind `privileged`, gelten nur in der eigenen Organisation (ohne Organisation nur für Plattformrollen, R10 des Plans), sind nicht vererbbar und nicht delegierbar und nennen als Akteur nur `person`. Freigeben ist eine heikle Aktion (frischer zweiter Faktor, E65). Gäste und Servicekonten erhalten sie nie. Das Modul nennt sie in seinem Manifest; die Vorlage je Funktionsrolle legt es selbst fest (Empfehlung: Organisations-Admin beide) | Berechtigungsmanifest, Administration | Im Test (Core #354) |

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F99 | Baustein `Accounts\AccountRequests` mit Tabelle `account_requests`, Schnittstelle `AccountProvisioning`, Konstanten `Accounts\AccountRights`; Protokoll `accounts.request_approved` und `accounts.request_rejected` in der Kategorie `roles` (5 Jahre, RG10), übrige `accounts.*` 1 Jahr | Im Test (Core #354) |
| F99 a | Wer nur `accounts.invite` hat, sieht nur die eigenen Einladungen, nie Selbstregistrierungen | Im Test |
| F99 b | Rolle mit Vier-Augen-Pflicht bei der Freigabe einer Registrierung gesperrt; sie folgt nach der Aktivierung über einen Rollenantrag | Im Test |
| F99 c | `accounts.view`, `accounts.lock`, `accounts.reset_factor` folgen mit der Benutzerverwaltung (Core #95): siehe E122 | Im Test (Core #95) |

## Entscheide 1.37

Sperrfrist des Schulpräsidiums: weitere Wege des Entzugs (Core #340, Folge aus #330 b; E84 h, F87 b). Markus hat
#340 am 18.12.2026 freigegeben. Plan geprüft vom `privacy-reviewer` («unbedenklich mit Auflagen», A1–A6, eingearbeitet).
Kein neuer Entscheid: Die Punkte a–e des Issues sind Festlegungen der Umsetzung von E84 h. Festlegung: F100.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F100 | `Access\RestrictionWithdrawals` (intern) entscheidet, ob der Weg über das Schulpräsidium in den letzten 30 Tagen gesperrt ist; im Zweifel gesperrt. Ablehnung mit neutraler Meldung ohne Datum und Weg, mit Ausweg (zweite Person mit dem Recht, später erneut versuchen); der technische Sperrgrund steht nur im Protokoll als Merkmal `block` aus der festen Liste `withdrawn`, `configuration_changed`, `unobserved`, nie mit Konten oder Rollen; er ist kein Grund der Einschränkung im Sinn von E84 g. Fehlt die Beobachtung, sagt die Meldung, dass der Betrieb benachrichtigt werden soll, und der tägliche Lauf meldet die fehlende Tabelle im Log | Im Test (Core #340) |
| F100 a | Manifest-Freigabe: Jeder seit Beginn der Frist abgelöste Stand zählt, gleich warum er abgelöst wurde, auch die Bestätigung eines veralteten Antrags. Gerechnet mit den Modulrollen und der Vorlage des Stands und jeder Zuordnung, die in der Frist galt (Obermenge). Ein Update des Moduls, das die Rechte `<ressource>.restrict_processing` ändert (Modulrollen, Eigenschaften oder Vorlage, R29), zählt ab der ersten Beobachtung als Änderung | Im Test (Core #340) |
| F100 b | Eigene Rollen: kein eigener Weg nötig. Das Recht ist nie vererbbar (E84 b); Elternrolle und zurückgehaltene Elternrollen ändern es nicht. Archivieren verlangt eine Zuordnung ohne die Rolle und keine offene Zuweisung (R24), die Migration beendet die alte Zuweisung; beides erkennt die Frist schon. Neu zählt auch eine Zuweisung, die in der Frist über `valid_until` abgelaufen ist | Im Test (Core #340) |
| F100 c | Schalter `eduksx.access_mappings.enabled`: Wechsel in beide Richtungen zählen. Schalter und Manifest sind Konfiguration ohne Zeitstempel; der tägliche Lauf (03:55) und jede Bestätigung durch das Schulpräsidium beobachten den Stand in der Hilfstabelle `processing_restriction_watch`, als Zeitpunkt gilt die erste Beobachtung nach dem Wechsel. Die erste Beobachtung überhaupt zählt als Wechsel, wenn Hinweise bestehen: ausgeschaltet, aber Zuordnung oder Freigabe vorhanden; eingeschaltet und ein aktiver Stand seit weniger als 30 Tagen wirksam (Bestätigung bzw. Anlegen) oder abweichend vom Manifest. Fehlt die Tabelle oder lässt sich die Beobachtung nicht schreiben, ist der Weg gesperrt. Restrisiko: Ein Hin- und Zurückschalten zwischen zwei Beobachtungen bleibt unerkannt | Im Test (Core #340) |
| F100 d | Zeitpunkt der Ablösung als eigenes Feld `superseded_at` in `access_mappings` und `access_manifest_releases`; bestehende abgelöste Zeilen übernehmen `updated_at` (nie früher, also strenger). Fehlt die Migration oder der Wert, gilt `updated_at` | Im Test (Core #340) |
| F100 e | Unix-Zeit als Weg für den zweiten Faktor war mit 0.10.0 abgekündigt und ist mit 0.11.0 entfallen (#418); nur noch die Anfrage mit Sitzung der bestätigenden Person. Kein Modul nutzt den Weg (Registry, Glossary, Connectors, Ident geprüft) | Im Test (Core #340, #418) |

## Entscheide 1.38

Eingeschränkte Bearbeitung: offene Punkte aus der Umsetzung von E93 (Core #346, Folge aus #338; Auflagen 3 bis 6 der
Datenschutzprüfung zu #338). Markus hat die Punkte b bis d am 18.12.2026 per Entscheidkarte entschieden; im
Architektur-Repository stehen sie als DB-E31 bis DB-E33 (DB-Standard B13 EB7 und EB8, EduKSX-Architektur PR 274). Varianten
geprüft vom `privacy-reviewer` («unbedenklich mit Auflagen», 1 bis 18; zu a empfahl die Prüfung ein eigenes Recht je
Integration, entschieden wurde anders). Entscheid: E101. Festlegung: F101.

| Nr. | Entscheid | Ändert | Status |
| --- | --- | --- | --- |
| E101 | Eingeschränkte Bearbeitung, Nachtrag zu E93: (a) **Konto nur mit Schreibrecht.** `processing_restricted` erhält, wer den Eintrag sehen oder schreiben darf, also auch ein Konto mit Schreibrecht ohne Leserecht (Import, Servicekonto); nur wer weder noch darf, erhält die Antwort wie ohne Einschränkung. Die Abweisung nennt nur den Code und die gesendete ID, weder Geschäftsnummer noch Grund. Restrisiko: Ein solches Konto kann an gesendeten IDs ablesen, welche Einträge eingeschränkt sind; dagegen wirken das Protokoll nach (c) und die Abruflimits. Verworfen: eigenes Recht je Integration; immer neutrales `403`. (b) **Datensatz-Referenz nach dem Löschen.** Wird der Datensatz gelöscht, wird seine Referenz in allen Einträgen `access.processing.*` geleert, auch in jenen früher aufgehobener Einschränkungen und abgewiesener Versuche; Geschäftsnummer, wer und wann bleiben bis zum Fristende. Ein Halt geht vor; die Prüfbarkeit der Kette bleibt gewahrt. Wie eine einzelne Angabe in einem verketteten Eintrag geleert wird, ist **OFFEN** (Nachtrag zu DB-Standard A7a, mit Core #372). Verworfen: belassen; auch die Geschäftsnummer leeren. (c) **Abgewiesener Schreibversuch.** Der Baustein protokolliert jeden mit `processing_restricted` abgewiesenen Schreibversuch einheitlich als `access.processing.write_refused` (12 Monate nach E93 b): Konto, Ressource, Datensatz-Referenz, ID der Einschränkung, Name des Rechts; keine Nutzdaten, kein Freitext. Nur wenn tatsächlich abgewiesen wird, nie für Konten ohne Lese- und Schreibrecht; je Sammelaufruf ein Eintrag mit der Anzahl, gleiche Versuche zusammengefasst. Module protokollieren den Versuch nicht zusätzlich. Die Einträge belegen, dass die Einschränkung gewirkt hat; sie dienen nicht der Auswertung von Verhalten oder Leistung. Verworfen: nicht protokollieren; Sache des Moduls | E84 g, E93 a und b; F87 c, d; DB-Standard B13 (DB-E31 bis DB-E33) | (a) Im Test (Core #338, #346); (b) Offen (Core #372); (c) Offen (Core #373); alle **ZU PRÜFEN** (Fragen 18 und 19) |

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F101 | Konformitätstest `assertProcessingRestrictionOrderConforms()`: ohne Lese- und Schreibrecht sind Status, Inhalt und alle Kopfzeilen (ausser `Date`, `X-Request-Id`, Cookies und Zählern der Ratenbegrenzung; Liste überschreibbar) mit und ohne Einschränkung gleich; eine Abweisung trägt weder `ETag` noch `Location` und nur die Felder des Fehlerformats | Im Test (Core #346, PR 371) |
| F101 a | Freiwillige Angabe `$writeOnly`: Schreibzugriff nur mit Schreibrecht antwortet eingeschränkt mit `403 processing_restricted` (E101 a) | Im Test (Core #346, PR 371) |
| F101 b | Freiwillige Angabe `$bulk`: Sammelaufruf mit einem verborgenen und einem sichtbaren Element; das verborgene verändert die Antwort nie, das sichtbare meldet `processing_restricted`. Module, deren Sammelaufruf schon am verborgenen Element scheitert (alles oder nichts), lassen die Angabe weg | Im Test (Core #346, PR 371) |
| F101 c | Nicht prüfbar im Konformitätstest: Zeitverhalten und dass wirklich nichts geschrieben wurde; das belegt das Modul. Lesezugriffe ohne Leserecht deckt der Test der Anzeige ab (B13 EB8) | Offen |

## Entscheide 1.39

Halt und eingeschränkte Bearbeitung im Betrieb mit Ident (Core #320, #339; EduKSX-Architektur KONZEPT-ROLLEN §8a RO11,
HI1–HI12 und §8c RO15, EA1–EA10; Vertrag der Besetzung KONZEPT-IDENT IA8, EduKSX-Architektur PR 276). Markus hat
#320 und #339 am 18.12.2026 freigegeben. Plan geprüft vom `privacy-reviewer` («unbedenklich mit Auflagen», P1–P11,
eingearbeitet bis auf die vermerkten Punkte). Entscheid: E102. Festlegung: F102.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E102 a | Recht und Person kommen mit Ident nur aus dem geprüften Claim der Anfrage (`RoleClaim`, nie aus einer übergebenen Konto-ID): Art `person`, Organisation des Claims, Sperrstand aktuell, Version passt. `access.audit.hold` gilt nur aus einem Eintrag, dessen Quellrolle es nach der festen Vorlage E27 hat, für die ganze Organisation, nicht geerbt, nicht delegiert. Das Schulpräsidium ebenso mit Quellrolle `board.president` und `access.approvals.approve` (E26) | Im Test (Core #320) |
| E102 b | Kennung mit Ident ist `sub` des Tokens, zeichengenau (HI3, EA3): im Antrag, im Entscheid, im Protokoll, in der Auswahl eines Halts (auch Einträge, die nur `by` nennen) und beim Vergessen (Anträge, Einschränkungen und Sicherheitsprotokoll, ohne die Schritte für lokale Konten). Eine Kennung in Form einer UUID gilt nur in Kleinschrift, sonst wird die Auswahl abgewiesen. Lokal bleibt der Vergleich ohne Unterschied der Schreibweise | Im Test (Core #320, #339) |
| E102 c | Ein Antrag merkt sich, solange er offen ist, Zuweisung, Quellrolle, Version des Sperrstands und Ende der Gültigkeit der antragstellenden Person (nie angezeigt). Hat sie das Recht beim Bestätigen nicht mehr (Sperrstand, Ablauf, Wechsel der Betriebsart), lässt sich der Antrag nur noch ablehnen (HI8) | Im Test (Core #320) |
| E102 d | Hat ausser der antragstellenden Person niemand `access.audit.hold`, bestätigt das Schulpräsidium den Halt (HI6, wie E84 h), in beiden Betriebsarten, mit frischem zweitem Faktor, nie den eigenen Antrag; hat das Schulpräsidium das Recht selbst, bestätigt es als zweite Person. Gesperrt bei einem Entzug in den letzten 30 Tagen. Lokal zählt der Core die Zuweisungen (`Assignments::holders`, `RestrictionWithdrawals`); mit Ident fragt er die Besetzung als Stufe ab (IA8, `rights: ["access.audit.hold"]`), offen nur bei Stufe «eine» ohne Entzug. Die Abfrage mit `rights` weicht von §8a ab (Ident erfährt den Zeitpunkt eines Antrags); beschlossen mit KONZEPT-IDENT IA8 (EduKSX-Architektur PR 276, 18.12.2026) | Im Test (Core #320); Beurteilung der Abweichung durch die Fachperson Offen (O29) |
| E102 e | Eingeschränkte Bearbeitung mit Ident (E84 h, E93 c): Schulpräsidium aus dem Claim, Besetzung der Modulrollen mit `*.restrict_processing` als Stufe aus Ident; jede andere Antwort, ein Fehler oder keine Antwort in 5 Sekunden → verweigert, die Einschränkung bleibt (fail-closed) | Im Test (Core #339) |
| E102 f | Wer im Halt ausgewählt ist, entscheidet nicht über den Antrag (P10): weder bestätigen noch ablehnen, beim Setzen (handelnde Person oder Ziel) wie beim Verschieben und Aufheben (Einträge unter dem Halt, die sie ausgelöst hat, als Ziel oder mit `by` nennen); zurückziehen darf die antragstellende Person immer. Die Übersicht für das Schulpräsidium zeigt nur Schritt, Anlass, Art der Auswahl, Datum der Überprüfung und Datum des Antrags, verlangt mit Ident eine Anmeldung mit zweitem Faktor und steht im Protokoll (`access.audit.holds_authority_viewed`) | Im Test (Core #320) |
| E102 g | Die Zuweisung einer Rolle, die nach der Vorlage `access.audit.hold` oder ein Recht `*.restrict_processing` gibt, braucht lokal die Freigabe durch eine zweite Person (HI4, EA1; R44 wie `special()` in Ident) | Im Test (Core #320) |
| E102 h | Mit Ident sieht der Core `access.audit.hold` nur, wenn die Zuordnung des Moduls den Funktionsrollen der Vorlage eine Modulrolle gibt (Befund B1). Entschieden am 18.12.2026 (Markus, «Über die Zuordnung, mit Warnung»): Das Recht kommt über die Zuordnung, das Recht selbst aus der Quellrolle nach der Vorlage E27. `eduksx:anmeldung-pruefen` warnt, wenn die Vorlage des Manifests einer Funktionsrolle mit dem Recht keine Modulrolle gibt (`ClaimAuthority::holdMappingWarning()`), und nennt den Scope `ident:access.staffing` | Im Test (Core #320) |
| E102 i | Die Fristen der Grundlage und der Betrieb mit zwei Konten derselben Person bleiben **ZU PRÜFEN** mit der Fachperson (EduKSX-Architektur #22) | Offen |
| F102 | Umsetzung: `Access\AuditHolds` und `Access\ProcessingRestrictions` nehmen `string\|RoleClaim`; intern `Access\ClaimAuthority` (Claim prüfen, Eintrag nach Vorlage, Schulpräsidium, Besetzung); `Access\IdentAccessClient::staffing()` (`POST access/staffing`, Schema geprüft, Organisation, Modul, Einmalwert, `generated_at` höchstens 60 Sekunden alt). `AuditHolds::confirmAsApprovingAuthority()` und `openForAuthority()` neu. `Events\IdentAccountEvents` vergisst die Kennung aus Ident in Anträgen, Einschränkungen und Sicherheitsprotokoll vor der Verknüpfung (auch beim Bestandsabgleich). `AssignmentRules::sensitive()` erweitert. Seite «Halt» im Betrieb mit Ident mit dem Claim der Anfrage; ohne frischen zweiten Faktor Weg zur Bestätigung beim Anbieter. Im Protokoll `authority: true` und `staffing` (`one`, `none`, `many`, `withdrawn`, `unavailable`). Ident braucht den Scope `ident:access.staffing` für das Modul. Die Seite «Halt» braucht im Betrieb mit Ident `ResolveIdentClaims` in `eduksx.access_admin.middleware`. Lokal hängt die Sperrfrist des Schulpräsidiums beim Halt an `RestrictionWithdrawals` und damit an der Migration `processing-restrictions`; fehlt sie, bleibt der Weg gesperrt (fail-closed) | Im Test (Core #320, #339) |

## Entscheide 1.40

Eingeschränkte Bearbeitung, Protokoll (Core #373 und #372; EduKSX-Architektur DB-Standard B13 EB8, DB-E32, DB-E33 und
A7a Regel 10, DB-E34, PR 277). Markus hat beide am 19.12.2026 freigegeben und den Mechanismus «Verweis mit Salz» per
Kachel gewählt. Plan geprüft vom `privacy-reviewer` («unbedenklich mit Auflagen», Q1–Q15). Festlegung: F103.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F103 a | Abgewiesener Schreibversuch (DB-E33): `assertWritable()`, `assertWritableFor()` und `refusedForWrite()` schreiben `access.processing.write_refused` (`denied`, Kategorie `security`, 12 Monate) nur im Zweig, der mit `processing_restricted` abweist, nie ohne Lese- und Schreibrecht. Inhalt: Akteur (Konto bzw. Servicekonto, mit Ident `by`), Einschränkung als Ziel, `resource`, `restriction`, `ability`, die Datensatz-Referenz als leerbare Angabe; Sammelaufruf ein Eintrag mit `count`, ohne Datensatz-IDs. Gleiche Versuche (Organisation, Akteur, Recht, Ressource, Einschränkung) stehen je Zeitfenster einmal im Protokoll, Wiederholungen als Anzahl; der Zähler kennt den Datensatz nicht. `assertWritableFor()` und `refusedForWrite()` nehmen `?Actor` und `?string $ability`; fehlt der Akteur, gilt der angemeldete Akteur der Anfrage und das Log warnt einmal. Module protokollieren den Versuch nicht zusätzlich. Zweck: Nachweis der Wirkung, keine Auswertung von Verhalten oder Leistung | Im Test (Core #373) |
| F103 b | Leerbare Angabe (A7a Regel 10): `SecurityLog::step()` nimmt `$erasable`; im Hash nur `HMAC-SHA256(Salz, Name \| Wert)` unter `details.erasable`, Wert und Salz (`random_bytes`, 128 Bit) in `erasable_value` und `erasable_salt`. `clearErasable()` leert beide; unter einem Halt vorgemerkt (`security_hold_entries.clear_erasable`; fehlt die Spalte, wird der Eintrag beim Aufheben zur Hülle, #404) und beim Aufheben nachgeholt; Nachweis `security_log.erasable_cleared` nur mit Anzahlen. `verify()` rechnet den Verweis nach, meldet Wert ohne Salz, Salz ohne Wert und falschen Verweis als Bruch und nennt `cleared`. Die Hülle leert beide Spalten mit. `ErasureRegister::apply()` holt das Leeren nach einer Wiederherstellung für alle registrierten IDs nach | Im Test (Core #372) |
| F103 c | `ProcessingRestrictions::forgetRecord()` leert die Referenz «<ressource>/<id>» in allen `access.processing.*`-Einträgen der Organisation, auch ohne aktive Einschränkung (früher aufgehobene, abgewiesene Versuche). Geschäftsnummer, wer und wann bleiben. Ältere Einträge mit `record_id` im verketteten Inhalt werden zur Hülle (Regel 10 h), unter einem Halt vorgemerkt | Im Test (Core #372) |
| F103 d | Leser und Export des Sicherheitsprotokolls geben `erasable_value` nicht aus, nur den Verweis (sparsam; für eine Auskunft fragt das Modul die Einschränkung selbst ab). Die Nachweise `security_log.erasable_cleared` (auch beim Aufheben eines Halts und für ältere Einträge, die zur Hülle werden) nennen nur Anzahlen; `verify()` und `checkpoint()` melden `cleared`, der Abgleich mit der Summe der Nachweise geschieht wie bei den Hüllen ausserhalb. Die Einschränkung als Ziel (`target_id`, `details.restriction`) bleibt stehen: Im Core verweist nach dem Löschen nichts mehr von ihr auf den Datensatz; Module, die die Ereignisse `ProcessingRestricted`/`Lifted` speichern, löschen deren `record_id` selbst mit dem Datensatz. `assertWritable()` vor einer eigenen Transaktion des Moduls aufrufen, sonst nimmt ein Rollback den ersten Eintrag eines Zeitfensters mit. Bei wiederholten Sammelaufrufen nennt die Zusammenfassung nur die Zahl der Aufrufe (`repeated`) | Im Test (Core #372, #373) |
| F103 e | **Offen:** Wiederherstellung ohne Eintrag im Löschregister (A7a Regel 10 f: Protokoll bleibt ungelesen, bis der Fall geklärt ist) ist nicht durchgesetzt; das Nachholen setzt voraus, dass das Modul die Löschung im Register einträgt. Physische Löschung in alten Zeilenversionen, Write-Ahead-Log, Replikaten, Sicherungen und erstellten Exporten nach deren Fristen (C2). Ob die betroffene Person erfährt, wer den Schreibversuch unternommen hat (Auflage 18), und die Fristen bleiben **ZU PRÜFEN** mit der Fachperson (EduKSX-Architektur #22, Frage 19) | Offen |

## Entscheide 1.41

Zugang ohne Konto und Kontolöschung (Core #391 und #397; EduKSX-Architektur §8e RO21 b und RO22, #233 und #235).
Markus hat beide Issues am 21.12.2026 freigegeben; die Entscheide RO21 b (20.12.2026) und RO22 (18.12.2026) sind im
Architektur-Konzept beschlossen. Die Nummern E103, E104 und F104 sind über den Koordinator vergeben.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E103 a | **Zugangscode nie allein** (ändert E71; RO21 b). Solange für einen Zugang ein Zugangscode gilt, löst `GuestAccess::redeem()` keinen Zugangscode ein; wer ihn dort eingibt, erhält keine Sitzung, und der Versuch zählt als Fehlversuch. Die Anmeldung hat zwei Schritte: `verifyAccessCode($token, $zugangscode, $kanal)` prüft Link und Zugangscode und stellt erst dann einen Einmalcode für den zweiten Kanal aus, zusammen mit einer Bestätigung (`challenge`, 256 Bit Zufall, gespeichert nur als SHA-256 in `guest_access_codes.challenge_hash`). `redeem($token, $einmalcode, $challenge)` beginnt die Sitzung nur mit beiden; die Bestätigung hält das Modul nur in seiner Serversitzung. Damit genügt weder der Brief allein noch das Postfach allein, auch nicht, wenn jemand den Einmalcode aus dem Postfach liest, während die Eltern angemeldet werden | Im Test (Core #391) |
| E103 b | **Zweiter Kanal.** Entschieden am 21.12.2026 (Markus, Kachel zu Core #391 Punkt 1): E-Mail oder SMS, je nachdem, was die Schule von den Eltern hat (`SECOND_FACTOR_CHANNELS`); nie Brief, Telefon oder persönlich und nie der Kanal des Zugangscodes. Der Einmalcode gilt höchstens 10 Minuten (wie E70) und einmal. Die Verwaltung (`code()`) und der Link allein (`requestCode()`) erzeugen für einen Zugang mit Zugangscode keine Einmalcodes. Für Eltern ohne E-Mail und SMS gilt E103 f; der Core kennt keine Adresse | Im Test (Core #391) |
| E103 e | **Kontaktdaten der Eltern** (entschieden am 21.12.2026, Markus, Kachel zu Core #391 Punkt 2). Das Modul hält je Zugang genau eine Adresse für den Einmalcode, eine E-Mail-Adresse oder eine Mobilnummer, nur im Modul und nie im Core. Zweck: allein die Zustellung des Einmalcodes zu diesem Zugang. Frist (DB-Standard B9): gelöscht mit Ablauf oder Widerruf des Zugangs, spätestens nach 90 Tagen, und mit `forget()`. Kein Zugriff anderer Teile des Moduls darauf, keine Weitergabe, nicht im Protokoll | Pflicht des Moduls; Umsetzung Registry #322 |
| E103 f | **Eltern ohne E-Mail und SMS** (entschieden am 21.12.2026, Markus, Kachel zu Core #391 Punkt 3: «Einmalcode persönlich je Besuch»). Die Verwaltung erzeugt bei Bedarf einen Einmalcode (`handoverCode()`, Kanal persönlich oder Telefon, `HANDOVER_CHANNELS`, nie der Kanal des Zugangscodes) und übergibt ihn persönlich oder am Telefon. Er gilt höchstens `code_ttl` (ab Werk 10, höchstens 15 Minuten) und einmal und nur zusammen mit dem Zugangscode (`redeemHandover($token, $zugangscode, $einmalcode)`); über `redeem()` lässt er sich nie einlösen. Fehlversuche zählen wie in E103 c; im Protokoll steht `handover` | Im Test (Core #391) |
| E103 c | **Sperre für beide Codes** (geändert mit F145 d, Entscheid Markus 01.01.2027). Ein falscher Zugangscode im ersten Schritt und ein falscher Einmalcode mit passender Bestätigung im zweiten zählen auf dieselben Fehlversuche des Zugangs; ein Versuch ohne passende Bestätigung scheitert immer und zählt nicht; nach `lock_after` ist er gesperrt (R13). Je Einmalcode gelten weiter `code_attempts`, `code_interval` und `codes_per_day`. Ein neuer Zugangscode macht einen begonnenen ersten Schritt ungültig | Im Test (Core #391) |
| E103 d | **Ohne die Spalte kein Zugangscode.** Fehlt die Migration `2026_12_21_000100`, stellt `accessCode()` keinen Zugangscode aus, `verifyAccessCode()` liefert nichts und `redeem()` öffnet für einen Zugang mit Zugangscode keine Sitzung; ein Rückfall auf den Zugangscode allein ist ausgeschlossen (RO21, Übergang). Die Migration beendet laufende Sitzungen von Zugängen mit Zugangscode. Der Kanal wird vor dem Zugangscode geprüft, damit die Antwort nie verrät, ob er stimmt. Im Protokoll stehen `guest_access.code_issued` und `guest_access.redeemed` mit `second_factor`, nie Code, Bestätigung oder Adresse | Im Test (Core #391) |
| E103 g | **Eltern ohne Brief (RO21 c, 31.12.2026):** E103 a gilt nur, solange für den Zugang ein Zugangscode besteht. Auf Wunsch stellt die Schule einzeln um: Der Zugangscode verfällt, und es gilt der Weg nach E70. Näheres in F142 c; im Core `GuestAccess::endAccessCode()` | Baustein: Im Test (Core #570); Umsetzung im Modul (Registry): Offen |
| E104 a | **Kontolöschung** (RO22 a, O4). Die Fristen nach E40 bleiben nach einer Kontolöschung bestehen. In der Rechteverwaltung und im Sicherheitsprotokoll bleibt nur eine nicht rückführbare Referenz auf das gelöschte Konto: zufällig oder mit einem Salz gebildet, das mit dem Konto gelöscht wird (DB-Standard A7a Regeln 2 und 10). Sie lässt sich aus Kennung, E-Mail-Adresse oder `subject` nicht nachrechnen. Das Verfahren legt F104 fest | Im Test (Core #397) |
| E104 b | **Einstufung** (RO22 b, O11). Zuweisungen mit `pupil` oder `relation`, ihre Protokolleinträge und das Feld «Grundlage» gelten dauerhaft als besonders schützenswert, mit Leseprotokoll nach DB-Standard B11. Im Code schon so eingestuft (`DataClass::Sensitive`, E81: 5 Jahre im Sicherheitsprotokoll); die Bestätigung durch die Fachperson bleibt bei EduKSX-Architektur #22 | Erledigt 🟢 (Haltung); Fachperson Offen (#22) |
| E104 c | **Lernende** (RO22 c). Lernende erhalten vorerst keinen Zugang ohne Konto (E80, unverändert). Die Rechte urteilsfähiger und volljähriger Lernender bleiben **ZU PRÜFEN** (EduKSX-Architektur #22) | Im Test (E80, Core #314); ZU PRÜFEN (#22) |
| F104 a | **Rechteverwaltung.** `Access\AccountReferences::forget()` ersetzt die Kennung in allen Tabellen der Rechteverwaltung (`AccountReferences::COLUMNS`: Zuweisungen, Zuordnungen, freigegebene Stände des Manifests, eigene Rollen, Plattformrollen, Vorschläge, Notfallzugriffe, Anfragen zur Einsicht ins Plattformprotokoll, Anträge auf Rollenwechsel) durch die Ersatzreferenz `forgotten:<32 Hex>`. Sie ist zufällig, je Lauf neu und nirgends gespeichert. Innerhalb eines Laufs gilt sie für alle Spalten; so bleiben die Prüfregeln «zweite Person ist eine andere» gültig (F57), verschiedene Personen bleiben verschieden. Jede Schreibweise der Kennung erhält ihre eigene Ersatzreferenz, damit zeichengenaue Prüfregeln erfüllt bleiben. Spalten mit Fremdschlüssel oder vom Typ UUID (z. B. `role_requests` der Registry) bleiben dem Modul, das den Datensatz löscht. Vorher endet, was noch läuft: offene Anträge gelten als abgelehnt bzw. verfallen, aktive und ruhende Zuweisungen als entzogen (mit Sperrstand und abhängigen Delegationen wie `Assignments::revoke()`), laufende Notfallzugriffe als widerrufen (die Sichtung bleibt fällig), offene Anfragen zur Einsicht ins Plattformprotokoll, die das Konto betreffen oder gestellt hat, fallen weg; handelnd steht `system`. Innerhalb der Rechteverwaltung bleiben die Einträge der gelöschten Person untereinander verknüpfbar (für die Prüfregeln nötig), aber nicht mehr der Person zuzuordnen. Lokal läuft der Schritt mit `SecurityLog::forget()`, mit Ident mit `IdentAccountEvents::forgetSubject()` und der Kennung zeichengenau (E102 b). Im Protokoll: `access.references_forgotten` nur mit Anzahlen | Im Test (Core #397) |
| F104 b | **Sicherheitsprotokoll.** `actor_ref` und `target_ref` sind ab der Migration `2026_12_21_000200` `HMAC-SHA256(Salz, event_id \| Kennung)` mit einem zufälligen Salz je Eintrag und Rolle (`actor_salt`, `target_salt`, ausserhalb der Kette). Beim Vergessen wird das Salz mit der Kennung geleert, unter einem Halt mit dessen Ende. `verify()` rechnet die Referenz nach, solange die Kennung da ist; ein Salz ohne Kennung oder eine Kennung, deren Salz entfernt wurde, ist ein Bruch. Einträge aus der Zeit vor der Migration tragen die frühere, nachrechenbare Referenz; nennen sie das vergessene Konto, als handelnde Person oder als Ziel, werden sie beim Vergessen zur leeren Hülle (A7a), auch wenn ihre Frist noch läuft. Das betrifft nur Einträge vor dem Produktivbetrieb und geht bewusst zulasten des Nachweises über Handlungen Dritter. Fehlen die Migrationen bis `2026_12_21_000200` oder die Löschmarke, bricht `SecurityLog::forget()` mit einem Fehler ab, statt still nachrechenbare Referenzen stehen zu lassen | Im Test (Core #397) |
| F104 c | **Grenzen.** Physische Löschung in alten Zeilenversionen, Write-Ahead-Log, Replikaten, Sicherungen und Exporten nach deren Fristen wie bei F103 e (C2). Module, die Kontokennungen in eigenen Tabellen führen, ersetzen sie selbst. Weitere Core-Tabellen ausserhalb der Rechteverwaltung mit Kontokennung: umgesetzt mit F127 (Core #398) | Im Test (Core #398) |

## Entscheide 1.42

Menge des Sicherheitsprotokolls bei fachlichen Plattformrechten (Core #379; EduKSX-Architektur #321, RO23). Jedes
Plattformrecht ist mindestens `privileged` (E65) und damit protokollpflichtig (E33). Führt ein Modul seine Fachrechte
als Plattformrechte (Redaktion im Glossary), entstünde aus normaler Arbeit ein Verhaltensprotokoll, das E33 ausschliesst.
Markus hat am 22.12.2026 per Kachel entschieden: «Alle fachlichen Plattformrechte». Plan geprüft vom `privacy-reviewer`
(vertretbar, mit Auflagen; Umgang in `docs/plan/PLAN-379-protokollmenge-2026-12.md`).

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E105 | Gleiche erlaubte Zugriffe einer Person mit einem fachlichen Plattformrecht stehen je Zeitfenster von 60 Minuten einmal im Sicherheitsprotokoll; die Wiederholungen folgen als ein Eintrag mit Anzahl, Beginn und letztem Zeitpunkt. Zweck ist Sicherheit und Nachvollziehbarkeit, keine Leistungs- oder Verhaltenskontrolle. Einzeln bleiben: Ablehnungen nach F81 d, Rechteverwaltung (`access`), Technik, Kontrolle, Datensicherung, Notfallzugriff, Exporte, Rechte mit `sensitive`, `elevated` oder Freigabe, alle Zugriffe von Servicekonten und alle Rechte einer Organisation. Frist 12 Monate (E40). Ändert E33 und F81 d | Im Test (Core #379) |
| F105 a | `Access\AllowedRepeats` (intern). Gleich heisst: Konto, Recht, Grund, Zuweisungen, Konfigurationsversion und Kontext; eine neue Zuweisung ergibt einen neuen Eintrag. Einstellung `eduksx.security_log.allowed_window_minutes` (ab Werk 60, 0 = einzeln, höchstens 1440). Den Abschluss schreibt der nächste gleiche Zugriff nach Ablauf oder der tägliche Befehl, als `access.decision.allowed` mit `repeated`, `window_from` und `last_at` | Im Test (Core #379) |
| F105 b | E68 bleibt: Das Fenster öffnet erst, wenn der erste Eintrag gesichert ist, und nie in einer offenen Transaktion. Lässt sich eine Wiederholung nicht zählen, wird sie einzeln geschrieben; ohne eingerichtetes Protokoll wird auch im Fenster verweigert. Eigene Zähler im Cache (höchstens 5000), getrennt von den Ablehnungen. Geht der Cache verloren, fehlt die Anzahl, nie der erste Zugriff | Im Test (Core #379) |
| F105 c | Kontolöschung: Offene Zähler verfallen ohne Eintrag, neu auch bei Kennungen aus Ident und für Ablehnungen; eine Löschmarke (Hash, 10 Minuten) hält gleichzeitige Anfragen davon ab, die Kennung zurückzuschreiben. Die Auskunft und das Protokoll der Plattform nennen Anzahl und Zeitraum | Im Test (Core #379) |
| F105 d | Prüfungen nur für die Anzeige (Knöpfe) sind seit E107 getrennt (Core #431). **Offen:** Der Cache braucht denselben Schutz wie das Protokoll (F81 d). Ein Halt mit Zeitraum (F78) wählt eine Zusammenfassung nach ihrem Abschluss aus, nicht nach dem Zeitraum der Wiederholungen; das Ende des Zeitraums ist darum um das Fenster und einen Tag weiter zu wählen | Offen |

## Entscheide 1.43

Anmeldungen über Ident im Protokoll der Schule (Core #428; EduKSX-Architektur #322, RO24, KONZEPT-ROLLEN §8g). Markus hat am
22.12.2026 per Kachel entschieden: «Schule eintragen, Rest ohne Halt».

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E106 | Anmelden, Abmelden, Verknüpfen und Bestätigen über Ident tragen die Organisation aus dem geprüften Token, wo sie bekannt ist. Die Einträge gehören zum Protokoll der Schule und fallen unter ihren Halt (E76); die Plattform sieht sie nicht mehr. Ändert E95 b: Einträge ohne Organisation sind bei Anmeldungen über die Föderation nur noch jene ohne bekannte Organisation. Lesen durch die Schule dient nie der Leistungs- oder Verhaltenskontrolle, namentlich nicht der Auswertung von Arbeitszeiten | Im Test (Core #428) |
| F106 a | Ohne Organisation bleiben gescheiterte und abgewiesene Anmeldungen, abgelehnte Verknüpfungen und verworfene Claims (auch wenn das Token eine Organisation nennt), die Abmeldung durch den Anbieter, gelöste Verknüpfungen sowie Sperre und Löschung des ganzen Kontos. Sie laufen nach ihrer Frist ab (E40) und fallen unter keinen Halt einer Schule | Im Test (Core #428) |
| F106 b | Der Halt findet die Einträge einer Person über ihre Kennung aus Ident und über ihr Konto im Modul; wer so ausgewählt ist, entscheidet nicht mit (F83). Die Organisation steht nie in der Sitzung, bis zur Bestätigung einer Verknüpfung verschlüsselt im Cache. Ältere Einträge ändern sich nicht (verkettetes Protokoll) | Im Test (Core #428) |
| F106 c | Auskunft aus zwei Protokollen: umgesetzt, im Test (Core #434). Zweck und Geschäftsnummer beim Lesen durch die Schule: F141 b (Core #436). **Offen:** Protokoll einer gelöschten Organisation (Core #437), Missbrauch über Schulen hinweg (EduKSX-Ident #141) | Offen |

## Entscheide 1.44

Prüfungen nur für die Anzeige (Core #431, aus der Datenschutzprüfung zu #379; löst den ersten Punkt von F105 d). Zeigte
eine Seite einen Knopf nur bei vorhandenem Recht, zählte schon diese Frage im Protokoll als Zugriff. Es hielt damit
Zugriffe fest, die nie stattfanden. Freigabe des Issues durch Markus per Kachel am 22.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E107 | Eine Prüfung nur für die Anzeige (Knopf, Menüpunkt) ist kein Zugriff und steht nicht im Sicherheitsprotokoll, weder bei Ja noch bei Nein. Sie gibt nie etwas frei: Vor jeder Aktion und vor jedem Laden oder Ausgeben von Daten entscheidet weiter das Gate mit Protokoll (R33, E33, E68). Präzisiert E33 | Im Test (Core #431) |
| F107 a | `AccessGates::shows($recht, $objekt)` rechnet mit denselben Quellen, Geltungsbereichen und Sperren wie das Gate, für die angemeldete Person, und gibt nur Ja oder Nein zurück, nie Gründe oder Zuweisungen. Ohne Person, ohne registrierte Gates, bei unbekanntem Recht oder unverständlichem Objekt: Nein (R34) | Im Test (Core #431) |
| F107 b | Der zweite Faktor gilt für die Anzeige als bestätigt: Der Knopf bleibt sichtbar, die Aktion verlangt die Bestätigung (R7). Ein fehlendes Protokoll verhindert erst die Aktion (E68). Bei erhöhtem Schutz nennt das Objekt auch für die Anzeige seine Referenz (E77 k). Der Knopf hängt nur am Recht, nie daran, ob geschützte Angaben vorhanden sind; sonst verriete er sie ohne zweiten Faktor und ohne Protokoll | Im Test (Core #431) |
| F107 c | **Grenze:** Ob ein Modul `shows()` nur für die Anzeige verwendet, kann der Core nicht erzwingen. Module prüfen es im Review; zu jeder Aktion gehört ein Test, der sie ohne Recht verweigert. Die Umstellung bestehender Knöpfe ist Sache der Module | Offen (Module) |

## Entscheide 1.45

Lokale Zuweisungen und Zuweisungen aus Ident nebeneinander (Core #442). Grundlage ist EduKSX-Architektur
`docs/KONZEPT-ROLLEN.md` §8h (RO25, MX1–MX20) und `docs/KONZEPT-ANMELDUNG.md` AN15, entschieden am 22.12.2026. Bisher
schaltete eine Adresse von Ident den lokalen Teil ganz ab: Notfallkonten und Externe hatten dann keine Rolle mehr.
Freigabe der Umsetzung durch Markus per Kachel am 22.12.2026. Plan:
[PLAN-442](plan/PLAN-442-LOKAL-NEBEN-IDENT-2026-12.md).

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E108 | Neben Ident gelten in jeder Sitzung nur die Zuweisungen einer Quelle: in einer Sitzung über Ident nur jene aus dem Token, in einer lokalen Sitzung nur die lokalen. Sie werden nie vereinigt, und keine springt für die andere ein. Ab Werk aus (`eduksx.access_state.local_with_ident`); ein Update schaltet nichts ein. Ändert E59 (MX1–MX4) | Im Test (Core #442) |
| E108 b | **Rollen mit Daten von Lernenden (#447, Architektur MX20):** Sieht die Schulverwaltung in einem Modul die AHV-Nummer oder besondere Angaben von Lernenden, hängt die Modulrolle an `administration.pupils` oder einer enger zuständigen Funktionsrolle, nie an `administration.clerk`. Andere Funktionsrollen bleiben unberührt; Rechte auf geschützte Feldgruppen werden weiter ausdrücklich vergeben | Im Test (Core #447) |
| F108 a | **Quelle:** Der Core bestimmt sie allein aus der Anmeldung auf dem Server (`Access\AccessSession`), nie aus einer Angabe des Moduls. Ein Claim aus der anderen Quelle wird mit `source_mismatch` abgewiesen, und auch die Rechteverwaltung nutzt lokale Rollen nur in einer lokalen Sitzung. Ist der Anbieter unklar, gibt es keine lokalen Rollen (R34) | Im Test (Core #442) |
| F108 b | **Stand je Quelle:** Version, Entzug von Rollen und Zuweisungen gelten je Quelle. Sperren von Konto und Modul gelten aus beiden, auch über die Verknüpfung, nach ihrem Lösen und nach dem Ausschalten von Ident. Hebt Ident eine Sperre auf, fällt auch die beim Lösen behaltene Kopie weg; vorher hebt das Modul sie nicht auf. Verschwindet sie bei Ident ohne Aufhebung, etwa weil Ident das Konto löscht, bleibt das Konto gesperrt, und das Modul hebt sie nach seinen Regeln auf. Als letzter Weg hebt `eduksx:sperre-aufheben` eine im Modul gespeicherte Sperre auf Auftrag auf. Ein veralteter Stand von Ident sperrt nur Rechte aus Ident (MX13); Ausnahme ist der Übergang in F108 e | Im Test (Core #442) |
| F108 c | **Verknüpfte Konten:** In einer lokalen Sitzung haben sie nur die Grundrechte. Alle lokalen Zuweisungen ruhen ab dem Verknüpfen, in derselben Transaktion; die Seite zum Verknüpfen sagt das vorher (MX5, MX6) | Im Test (Core #442) |
| F108 d | **Ruhen:** Eine ruhende Zuweisung wirkt nirgends und zählt nirgends mit, auch bei ausgeschaltetem Schalter. Nichts weckt sie von selbst, auch nicht das Lösen der Verknüpfung. Zurück kommt sie nur als neue Vergabe durch eine andere Person nach den geltenden Regeln, die dabei Grund und Datum sieht, und nie, solange das Konto verknüpft ist oder Ident die Organisation führt. Sie endet mit ihrem Ablauf, mit dem Austritt, spätestens nach 12 Monaten (Frist ZU PRÜFEN, #22). Die Auskunft liest sie mit `DormantAssignments::of()` (MX6) | Im Test (Core #442) |
| F108 e | **Von Ident geführte Organisation:** keine neuen lokalen Zuweisungen. Privilegierte und besonders geschützte ruhen sofort, die übrigen nach 30 Tagen und wirken bis dahin nur bei aktuellem Stand von Ident. Die Frist startet nie neu; ohne bekannten Beginn wirken sie nicht, bis der Abgleich mit Ident ihn klärt (MX9) | Im Test (Core #442) |
| F108 t | **Freigegebener Stand des Manifests (F45):** gehört zur lokalen Quelle und gilt nur für lokale Claims. Rechte aus Ident prüft der Core gegen das Manifest des Moduls, wie ohne den Schalter; ihre Zuordnung gibt Ident frei (R29). Der Abgleich der Manifestversion mit Ident (E24) ist mit E113 geregelt (#468) | ABGELÖST für Rechte aus Ident durch E113 |
| F108 u | **Halt und Einschränkung neben Ident (#478, MX2 bis MX4):** Die Seite «Halt» nimmt in einer lokalen Sitzung die lokalen Rechte, in einer Sitzung über Ident nur das Token. Antrag und Bestätigung eines Halts stammen aus derselben Quelle. Bei der Aufhebung einer Einschränkung gilt eine Person auch über ihre Verknüpfung als dieselbe; einen lokal gestellten Antrag bestätigt über Ident niemand, er wird abgelehnt und neu gestellt. Ein lokal gesetzter Halt erfasst bei verknüpften Personen Konto und Kennung. Restrisiko: zwei nicht verknüpfte Konten derselben Person erkennt der Core nicht | Im Test (Core #478) |
| F108 f | **Selbst gegründete Organisation:** bleibt lokal, bis das Modul sie von Hand zuordnet (`IdentTransitions::lead()`), nie über den Namen; der Core meldet Ident nichts (Architektur SG8) | Im Test (Core #442) |
| F108 l | **Vor der Zuordnung (MX19):** `IdentTransitions::withoutIdent()` nennt die Konten mit Rolle, die nicht mit Ident verknüpft sind. `lead()` verlangt ihre Anzahl als Bestätigung und protokolliert nur die Anzahl. Anzeige mit Namen, Berechtigung und zweiter Faktor sind Sache des Moduls | Im Test (Core #442) |
| F108 g | **Plattformrollen:** In `mixed` bestehen lokal nur die gekennzeichneten fachlichen (FP1, FP2). Vergeben lassen sie sich nur aus einer Sitzung über Ident, deren Token das Recht dazu gibt. Die übrigen kommen aus Ident; im Modus `local` ruhen sie 30 Tage nach dem Anschluss (MX7, MX8, MX11) | Im Test (Core #442) |
| F108 h | **Lokale Anmeldung Externer mit solchen Rollen:** zweiter Faktor bei jeder Anmeldung, höchstens 30 Minuten ohne Aktivität. Der Core sagt, wann beides gilt, auch wenn das Modul das Konto nicht als privilegiert meldet; den Faktor verlangt das Modul bei seiner Anmeldung (`AuthMode::requiresSecondFactor()`), die Leerlaufzeit setzt `SessionTimeout` durch. Der Core lässt sie nur zu, wenn das Modul mit `ExternalPrivileges` bestätigt, dass das Konto sonst keine Verwaltungsrechte hat (MX8) | Im Test (Core #442) |
| F108 i | **Protokoll:** Zugriffe und Rechteverwaltung nennen die Quelle (`source`), sobald Ident angeschlossen ist; Ruhen, Rückweg und Ablauf stehen als eigene Einträge, ohne Kennung aus Ident (MX16) | Im Test (Core #442) |
| F108 j | **Grenze:** Ausserhalb von Entwicklungs- und Testumgebungen (`APP_ENV`) bleibt der lokale Teil neben Ident aus, auch wenn der Schalter gesetzt ist, bis alle Bedingungen aus F108 q erfüllt sind; jede unbekannte Umgebung zählt als Produktion; der Zustandsbefehl nennt, was fehlt | Im Test (Core #442) |
| F108 k | Zweiter Teil, ausgeführt in Version 1.46 (F108 m bis F108 s) | Im Test (Core #442) |

## Entscheide 1.46

Zweiter Teil von Core #442, in der Freigabe vom 22.12.2026 enthalten. Grundlage: EduKSX-Architektur §8h MX6, MX10 bis MX12
und MX15. Keine neuen Entscheide, nur Festlegungen der Umsetzung. Über die Architektur hinaus gehen die Freigabe zum neuen
Verknüpfen nach dem Zurückspielen (F108 n) und der Wechsel in zwei Schritten (F108 s); sie sind dort zum Nachtragen gemeldet.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F108 m | **Ruheregister (MX6):** Ausserhalb der Datenbank, verschlüsselt mit eigenem Schlüssel, nur anhängend (ausser beim Kürzen, F133), in eigener Ablage. Es hält fest, welche Zuweisung ruht, welche feste Rolle entzogen ist, welches Konto verknüpft oder gelöst ist und welche Organisation Ident führt; nur IDs und Zeitpunkte. Was schützt, steht darin, bevor der Schritt gilt; was lockert, erst danach. Bricht ein Schritt ab, wird seine Zeile für ungültig erklärt. Es beginnt nur mit `eduksx:ruheregister --einrichten`, nie von selbst | Im Test (Core #442) |
| F108 n | **Nach dem Zurückspielen (MX6):** Reihenfolge Löschregister, Ruheregister, Pflichtlauf des Bestandsabgleichs. Bis der Pflichtlauf gelungen ist, wirken lokale Zuweisungen von Personen nur für Notfallkonten; Servicekonten arbeiten weiter. Der Core erkennt den Rückstand auch ohne den eigenen Befehl, weil die Datenbank die letzte bekannte Zeile kennt. Das gilt auch, wenn Ident inzwischen ausgeschaltet ist oder der Schlüssel fehlt; ohne Ident gibt eine Person mit Auftrag frei. Eine seither gelöste Verknüpfung fällt wieder weg; wer sie gelöst hat, ist nicht bekannt, darum verknüpft die Person erst nach der Freigabe durch die Kontoverwaltung neu (KONZEPT-ANMELDUNG VK4), sofern das Modul diese Freigabe anbietet | Im Test (Core #442) |
| F108 o | **Wenn das Register nicht passt:** Fehlt es, ist es beschädigt oder kennt es den Stand der Datenbank nicht, hilft nur `--alles-ruhen` mit Auftrag. Alle lokalen Zuweisungen von Personen ruhen dann, und das Register beginnt neu. Weil Entzüge fehlen können, enden auch die festen Rollen der Notfallkonten; Verknüpfungen sind von Hand zu prüfen | Im Test (Core #442) |
| F108 p | **Notfallkonten (MX10):** Neben Ident wirkt für sie nur eine feste Rolle mit technischen Rechten (`eduksx.access_platform.emergency_role`), gesetzt und entfernt nur mit `eduksx:notfallkonto-rolle` und Auftrag. Fachdaten, Vergabe, Kontrolle, Halt, Notfallzugriff und Datensicherung sind im Core ausgeschlossen. Die Seite zeigt die Rolle ohne Knöpfe. Die Rolle läuft nicht ab; im lokalen Claim gilt sie so lange wie dieser, höchstens fünf Minuten (#481), die Grenze von 12 Monaten (E41) bleibt für alle anderen. Notfallkonten lassen sich nicht verknüpfen | Im Test (Core #442) |
| F108 q | **Bedingungen für die Produktion:** begonnenes Ruheregister mit eigenem Schlüssel und eigener Ablage ausserhalb der Anwendung, eingetragene Aufbewahrung der Sicherungen (F133 a), eingeschalteter Bestandsabgleich, Prüfung der verantwortlichen Personen und die Bestätigung `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION`. Ein späterer Ausfall der Ablage sperrt, schaltet aber nicht um | Im Test (Core #442) |
| F108 r | **Rechteverwaltung über Ident (MX11, MX12):** In einer Sitzung über Ident zählen für Schritte an Zuweisungen nur die Rechte aus dem geprüften Token dieser Anfrage: gleiche Organisation und Person, weder geerbt noch delegiert, mit zweitem Faktor. Alle Regeln der Vergabe bleiben. In einer von Ident geführten Organisation entsteht nichts Neues; möglich sind Überprüfen, Sperren und Entziehen. Eigene Rollen, Zuordnung und Kontosperren behalten ihre bisherigen Regeln | Im Test (Core #442) |
| F108 s | **Verantwortliche Person eines Servicekontos (MX15):** Verliert sie den Zugang, beginnt eine Frist von 30 Tagen, mit privilegierten Scopes von 7 Tagen; danach ist das Servicekonto gesperrt. Ist die Person gesperrt, gilt das sofort. Die Verantwortung wechselt in zwei Schritten: Eine berechtigte Person schlägt vor, die neue nimmt innert 14 Tagen in ihrer eigenen Sitzung an, weil der Core nur dort ihre Rechte für die Scopes prüfen kann; alte Tokens werden dabei widerrufen. Nach dem Zurückspielen sperrt der Lauf ohne Frist, wenn deren Beginn nicht bekannt ist | Im Test (Core #442) |
| F109 | Kürzen und Aufbewahrung des Ruheregisters samt abgelöster Register (`alt-…`), auch für gelöschte Konten (DSFA O35): umgesetzt mit F133, Frist ZU PRÜFEN | Im Test (Core #559) |
| F110 | Unterscheidung zwischen verfügter und automatischer Sperre in F108 s (EduKSX-Architektur #337): umgesetzt mit F132. Eine blosse Drosselung nach Fehlversuchen meldet ein Modul mit `isLocked()` weiterhin nie | Im Test (Core #560) |

## Entscheide 1.47

Zugangsrolle eines Moduls (Core #470). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8j (RO27, GR1–GR10),
entschieden am 23.12.2026; Freigabe der Umsetzung durch Markus per Kachel am 23.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E109 | Ein Modul darf höchstens eine **Zugangsrolle** führen: eine Modulrolle ohne ein einziges Recht. Hat die Schule eine Funktionsrolle in Ident dafür freigegeben (GR3), erhalten ihre Mitarbeitenden damit bei der ersten Anmeldung ein Konto mit den Grundrechten, sonst nichts. Nicht zu verwechseln mit den Grundrollen des Katalogs, von denen eigene Rollen abstammen (R4) | Im Test (Core #470) |
| F111 a | **Erkennung:** am Manifest, weil die Rolle kein Recht hat (`Access\AccessRole::name()`), ohne neue Angabe. Eine Rolle ohne Rechte allein für Funktionen der Governance zählt nicht dazu; sie bringt die Funktion ins Token, etwa für den Halt. Das Schulpräsidium (HI6) gehört nicht dazu, weil GR2 Behörden ausschliesst; es braucht vorerst eine Modulrolle mit einem Recht. Ident prüft gleich. Seit 1.50 zählt nur die Kennzeichnung im Manifest (E114) | Im Test (Core #470) |
| F111 b | **Prüfung:** Das Manifest ist ungültig bei mehreren Zugangsrollen (GR1; seit 1.50 F114 a) oder wenn eine an einer Funktionsrolle ausserhalb der Gruppe `staff` hängt (GR2). Dieselbe Regel gilt für die Zuordnung, die eine Schule anpasst, auch mit eigenen Rollen; eine bereits veröffentlichte Zuordnung bleibt bis zur nächsten Änderung bestehen. Geprüft wird das volle Manifest, nie der freigegebene Stand: Dort ist eine Rolle auch leer, solange ihre Rechte auf die Freigabe warten | Im Test (Core #470) |
| F111 c | **Freigabe (GR3) und Ausschluss (GR7):** führt Ident; ein Konto entsteht nur aus dem geprüften Token. Ident vererbt die Zugangsrolle nie. Lokal vererbt der Core sie wie jede Modulrolle, ohne Folge, weil sie kein Recht hat; ein lokaler Eintrag ist nie Grund für ein neues Konto | Im Test (Ident #161) |
| F111 d | **Ruhen und Löschen (GR8):** führt das Modul, wie GR8 es vorsieht; ob später der Core, klärt die Architektur. Der Core meldet Sperre, Austritt und Löschung (`AccountLifecycle`). Den blossen Entzug der Funktionsrolle meldet er nicht: Das Modul merkt ihn daran, dass kein Eintrag mehr kommt, spätestens nach der Frist ohne Anmeldung. Fristen bleiben ZU PRÜFEN (DSFA O36) | Im Test (Core #470) |

## Entscheide 1.48

Nachträge zur Anbindung an Ident (Core #472, #476, #477, #485). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` AI10,
MX21, MX22 und `docs/KONZEPT-ANMELDUNG.md` VK14, FA8; Freigabe der Umsetzung durch Markus per Kachel am 23.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E110 | **Ohne Adresse von Ident gilt nichts aus Ident (MX21):** Ist der Sperrstand eingeschaltet, aber keine Adresse eingetragen, übernimmt das Modul keine Meldungen und wendet keine Rollen aus Token von Ident an. Bestehende Sperren gelten weiter. Eine nicht übernommene Meldung steht ohne Angaben zum Konto im Betriebsprotokoll | Im Test (Core #476) |
| F112 a | **Unterbruch und Wiedereintragen:** Der Lauf jede Minute und jede nicht übernommene Meldung vermerken den Stand aus Ident einmal als unterbrochen (`access.ident.disconnected`). Danach gelten Rollen aus Ident erst nach einem vollständigen Abgleich (`access.ident.resumed`), und verknüpfte Konten melden sich bis dahin auch lokal nicht an; Notfallkonten ausgenommen. Das gilt für die ganze Installation, auch für eine Organisation, deren erster Abgleich nach einer Lücke noch fehlt. Eine Organisation, die Ident nicht mehr kennt, stellt das Modul mit `IdentTransitions::release()` klar oder löscht sie; bis dahin wartet die lokale Anmeldung verknüpfter Konten | Im Test (Core #476) |
| F112 b | **Stehen gebliebene Sperren aus Ident:** Ohne Adresse hebt sie `eduksx:sperre-aufheben` auf, mit Geschäftsnummer und zwei Personen mit eigenem Konto im Modul. Keine davon ist die gesperrte Person, auch nicht unter ihrer Kennung aus Ident. Beide stehen je in einem Eintrag des Sicherheitsprotokolls; der Betrieb belegt sie im schriftlichen Auftrag. Mit Adresse hebt nur Ident auf | Im Test (Core #476) |
| F112 c | **Adresse austragen oder ändern** ist Sache des Betriebs, mit zweiter Person und schriftlichem Auftrag. Ablauf: austragen, den Lauf abwarten, neu eintragen. Eine leere Angabe gilt als nicht eingetragen | Im Test (Core #476) |
| E111 | **Wartefrist ab `valid_from` (MX22):** Das Token nennt je Eintrag den Tag, seit dem die Zuweisung ununterbrochen gilt, höchstens 30 Tage zurück. Gezählt werden volle Tage nach diesem Tag. Reichen mehrere Zuweisungen, genügt eine, die die Frist erfüllt. Ohne Tag oder mit einem künftigen gilt die Frist als nicht erfüllt. Der Tag dient nur dieser Prüfung. Er steht in keiner Tabelle und in keinem Protokoll, nur mit den übrigen Rollen des Tokens im verschlüsselten Zustand der laufenden Sitzung, höchstens 12 Stunden | Im Test (Core #485) |
| F112 d | **Lokal** zählt der späteste Zeitpunkt aus Beginn, Bestätigung und letztem Entsperren der Zuweisung (`resumed_at`). Ein rückdatierter Beginn verkürzt die Frist nicht; eine Sperre des Kontos allein setzt sie nicht neu | Im Test (Core #485) |
| E112 | **Lösen nach einer Änderung am Konto (VK14):** Ändert eine andere Person die E-Mail-Adresse oder setzt sie den zweiten Faktor zurück, löst der Core alle Verknüpfungen des Kontos ohne Anfrage und sperrt das neue Verknüpfen bis zur Freigabe. Wer das Konto geändert hat, gibt nicht frei; das gilt auch, wenn die Verknüpfung schon vorher gelöst war, und für alle Personen, die es seither geändert haben. Der Core merkt sich dazu ihre Konto-IDs, bis neu verknüpft ist oder eines der Konten gelöscht wird | Im Test (Core #477) |
| F112 e | **Organisation im Protokoll (AI10):** Einträge zu Verknüpfungen nennen eine Organisation nur bei einer Installation mit fester Organisation. Sonst wird keine vermutet und keine nachgetragen | Im Test (Core #472) |

## Entscheide 1.49

Freigegebener Stand der Rechte bei Rollen aus Ident (Core #468). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8k (RO28,
FS1 bis FS11); Freigabe der Umsetzung durch Markus per Kachel am 23.12.2026. Damit gilt R29 auch für Rollen aus Ident (E24).

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E113 | **Ein Recht aus einer Rolle von Ident gilt nur, wenn die Schule es freigegeben hat (FS4, FS5):** Es steht im freigegebenen Stand unter dieser Modulrolle, und seine Eigenschaften sind seither gleich. Ohne bekannten Stand zur Version des jüngsten Abgleichs gibt keine Modulrolle aus Ident ein Recht. Ein leerer Stand ist gültig. Bei Plattformrollen zählt die vom Plattformbetrieb genehmigte Fassung (FS9) | Im Test (Core #468) |
| F113 a | **Abruf (FS2, FS3):** Der Abgleich verlangt den Stand nur, wenn er zur gemeldeten Version keinen kennt, und nach der Meldung einer neuen Freigabe sofort. Sperren gelten auch dann, wenn nur der Stand fehlt; der Lauf gilt als misslungen und fragt erneut | Im Test (Core #468) |
| F113 b | **Aufbewahrung und Nachweis (FS10):** Der Core hält je Organisation nur den Stand zur geltenden Version (`access_states.released`) und löscht den früheren mit der neuen Version. Das Sicherheitsprotokoll nennt je übernommenem Stand Version, Fingerabdruck und Zeitpunkt (`access.released_rights.applied`), nie eine Person. Lässt sich das nicht schreiben, gilt der Stand nicht. Ohne eingerichtetes Sicherheitsprotokoll entfällt der Nachweis; im Betrieb ist es Pflicht | Im Test (Core #468) |
| F113 c | **Lokale Zuweisungen (FS7):** Es gilt der lokale Stand (F45). Wo Ident die Organisation führt oder der Core es noch nicht weiss, muss das Recht in beiden Ständen freigegeben sein; das gilt auch für Zugänge ohne Konto und die Anzeige im Inspektor | Im Test (Core #468) |
| F113 d | **Notfallzugriff (FS8):** Der Umfang nennt nur Rechte, die in mindestens einer Modulrolle freigegeben sind: mit einer Plattformrolle aus Ident nach dem Stand von Ident, sofern Ident die Organisation führt, sonst nach dem lokalen. Notfallkonten folgen dem lokalen Stand | Im Test (Core #468) |
| F113 e | **Eigener Grund (FS10):** Scheitert der Zugriff nur an der Freigabe, nennt der Entscheid `not_released`. Es entsteht kein zusätzlicher Eintrag im Protokoll | Im Test (Core #468) |

### Nachweis je Regel (R35)

`tests/regeln-rollen.php` ordnet jede Regel R1–R45 der Etappe zu, in der der Core sie durchsetzt; eine Regel, die mehrere Etappen betrifft, steht bei der ersten. Der Test `RegelnachweisTest` läuft in der CI und schlägt fehl, wenn eine Regel des Konzepts keine Etappe hat oder eine Regel einer umgesetzten Etappe keinen Test, der sie im Kommentar nennt.

| Etappe | Regeln | Status |
| --- | --- | --- |
| 2a (#148, #159) | R1, R5, R8, R14, R16–R22, R27, R30, R33–R35, R38, R44, R45 | Im Test |
| 2b (#156) | R3, R6, R7, R9, R12, R25, R26, R32, R36, R37 | Im Test |
| 2c (#157) | R2, R4, R10, R11, R15, R28, R29, R31, R39, R40, R43 | Im Test |
| 4 (Ident #37) | R42 | Offen |
| 5 (#149) | R13 | Offen |
| 6 (Registry #322) | R41 | Offen |
| 9 (#153) | R23, R24 | Im Test |

### Offen je Etappe

Das Konzept ist beschlossen; diese Einzelheiten legt die genannte Etappe fest und dokumentiert sie dort.

| Punkt | Etappe | Status |
| --- | --- | --- |
| Löschung und Anonymisierung der Kontoreferenzen in allen Tabellen der Rechteverwaltung (F39, F57; EduKSX-Architektur #235) | E104, F104 (Core #397) | Im Test (Core #397) |
| Zugangscode aus dem Brief nur mit Einmalcode je Sitzung (E103; EduKSX-Architektur RO21 b) | Core #391 | Im Test; Kontaktdaten Pflicht des Moduls (E103 e, Registry #322) |
| Lernende ohne Zugang ohne Konto (E80), Frist für Zugriffe mit `sensitive` (E81) | Core #314, #315 (PR 322) | Im Test (Core #314/#315, PR 322) |
| Notfallzugriff im neuen Rollenmodell für besonders schützenswerte Rechte und Felder mit erhöhtem Schutz (E42, E79, E90, F90) | Core #316 | Im Test; F90 a–h Offen |
| Pflichtangaben je Bekanntgabe (F89) | Core #317 (PR 328) | Im Test |
| Eingeschränkte Bearbeitung (E84 a–h, F87) | Core #318 (PR 325) | Im Test |
| Schulpräsidium bei der eingeschränkten Bearbeitung im Betrieb mit Ident (E84 h, E93 c, E102 e) | Core #339, EduKSX-Ident #102 | Im Test |
| Eingeschränkte Bearbeitung: Reihenfolge der Prüfung und gestufte Fristen (E93 a, b) | Core #338 (PR 360) | Im Test |
| Eingeschränkte Bearbeitung: Konto nur mit Schreibrecht, geschärfter Konformitätstest (E101 a, F101) | Core #346 (PR 371) | Im Test |
| Eingeschränkte Bearbeitung: Datensatz-Referenz im Protokoll beim Löschen leeren (E101 b) | Core #372 | Offen |
| Eingeschränkte Bearbeitung: abgewiesenen Schreibversuch protokollieren (E101 c) | Core #373 | Offen |
| Rechte am Sicherheitsprotokoll der Plattform: Klärung vor dem Einschalten (PP12), Karenz mit Ident (PP10), Frist der Exportdatei (PP11), Empfänger der Meldung (F96) | Core #343 (PR 350) | Im Test; F96 a–f Offen |
| Claims aus dem Token von Ident je Anfrage, Erneuerung und Step-up beim Anbieter (R7, R18, R38, E56, F98) | Core #221 (PR 356) | Im Test; F98 a–d Offen |
| Eigenschaft `elevated` für Rechte mit erhöhtem Schutz (E77): Schema, Zugriffsprüfung, Matrix, Inspektor, Sicherheitstests | eigenes Issue #282 (`triage`) | Offen |
| PHP-Schnittstellen für Einzelprüfung, Abfrageeinschränkung und Erklärung: `Access\AccessCheck`, `AccessRequest`, `AccessDecision` | 2a (#148) | Im Test |
| Autorisierung über die Gates von Laravel: `Access\AccessGates`, Objekte nennen ihre Geltungsbereiche über `Access\AccessScoped` (F8) | 2a (#148) | Im Test |
| Claim aus dem geprüften Token der Anmeldung an die Gates übergeben (#162) | 2a (#148) | OFFEN |
| Rechte im Plattformkontext (E61, E62): Schemas in `spec/v2` (Architektur #218), Claim `eduksx_platform` (`Access\PlatformClaim`), Sperrstand der Plattform und Prüfung je Kontext im Core (F9) | 2a (#148, #159) | Im Test |
| Token nur mit Plattformrollen (E63): `spec/v2/oidc-claims` verlangt heute immer auch `eduksx_orgs` und `eduksx_roles`; Schema über Architektur #225 gelockert und im Core übernommen | 2a (#148, Architektur #225) | Im Test |
| Schema des Manifests (Version 2): siehe «Festlegungen der Etappe 2a» | 2a (#148) | Im Test |
| Vertrag «Quelle der Geltungsbereiche»: Das Modul nennt in `Access\AccessRequest` alle Geltungsbereiche des Objekts; fehlt einer, wird verweigert | 2a (#148) | Im Test |
| Schema des Claims `eduksx_roles` in `spec/v2` (Architektur): in den Core übernommen, `Access\RoleClaim` | 2a (#148, #159) | Im Test |
| Schemas für `ident.access.changed`, `access-state` und `access-assignment` in `spec/v2` (Architektur, E52, E53): übernommen; `Access\AccessState`, `Access\IdentAccessClient` | 2a (#159) | Im Test |
| Anschluss von Claim und Sperrstand an die Zugriffsprüfung (`Access\AccessCheck`) | 2a (#148) | Im Test |
| Zwischenspeicher der Herkunft (E53): `Access\AccessOrigin` hält nur die Geltungsbereiche vor, höchstens bis zum Ablauf des Tokens und der Zuweisung, getrennt nach Modul, Organisation, Akteur, Zuweisung und Konfigurationsversion; jeder Treffer wird erneut gegen den Claim geprüft, bei Gästen gegen die Gastsitzung; eine Sperre geht vor. Die ganze Herkunft (Inspektor) wird nie vorgehalten. Im lokalen Betrieb kommt sie aus den lokalen Zuweisungen (F33) | 2a (#148, #159) | Im Test |
| Zuweisung, die im Claim nur als Verweis steht; vorgehaltene Geltungsbereiche erscheinen nicht im Abrufprotokoll von Ident | 2a (#148, #159) | OFFEN |
| Art des Akteurs aus dem Token (E60): Feld `actor` im Schema `oidc-claims` Version 2 (Architektur #216) übernommen, `Access\RoleClaim` liest es, `AccessRequest` ohne Angabe des Moduls; ein Gast ohne `sid` wird abgewiesen | 2a (#148) | Im Test |
| Ident setzt `actor` im Claim (E60); Art des Akteurs im lokalen Betrieb aus dem eigenen Konto | 3 (Ident #36), 2b (#156) | OFFEN |
| Auswertung von `approval` und `audit` bei der Prüfung: festgelegt mit E67 und E68; `Access\AccessAudit` kennzeichnet und verweigert ohne Protokoll | 2a (#148) | Im Test |
| Inhalt und Aufbewahrung des Zugriffsprotokolls; Protokoll an `AccessAudit::using()` anschliessen; Umgang mit Sichtbarkeitsprüfungen der Oberfläche: erledigt mit E107 (Core #431, im Test) | 2c (#157) | OFFEN |
| Vertrag des Protokollschreibers: nur durch den Core gesetzt und von Modulen nicht ersetzbar, schreibt synchron und dauerhaft; Exporte und Bekanntgaben verlangen im Manifest immer `audit`; Notfallzugriff im neuen Modell | 2c (#157) | OFFEN |
| Gegenstelle in Ident für Abgleich und Herkunft; `sid` der Gastsitzung im Token (E56); gleiche Schreibweise der IDs (E58) | 3 (Ident #36) | OFFEN |
| Schema `oidc-claims` Version 2 nennt `pupil` und `relation` nur als Verweis (E45): `scopes_by_reference`, übernommen mit F134 | Architektur #215, #318 | Im Test (Core #561) |
| Zugang ohne Konto: `Access\GuestAccess` und `Access\GuestSession` (Link und Einmalcode nur als Hash und über verschiedene Kanäle, Ausnahmen nach E70 und E71, Code einmal verwendbar, Sperre nach Fehlversuchen, höchstens 90 Tage, Sitzung geprüft bei jeder Anfrage) | 5 (#149) | Im Test |
| Claim eines Gastes im lokalen Betrieb aus der Gastsitzung (gemeinsame Stelle der Etappe 2b; `GuestAccess::session()` ist lokal massgebend) | 2b (#156), 5 (#149) | OFFEN |
| Anpassung der Aufbewahrungsvorgaben (E40) durch die Organisation | vor Produktivbetrieb | OFFEN |
| Verfahren für den ersten Organisations-Admin (E25): festgelegt mit E54; lokal Befehl `eduksx:erster-admin` (F22, im Test); Umsetzung in Ident | 3 (Ident #36), lokal 2b (#156) | OFFEN |
| Begriffe und Verweise nach Inkrafttreten des totalrevidierten IDG prüfen | bei Inkrafttreten | OFFEN |
| Datenschutz-Folgenabschätzung und Vorabkontrolle: Entwurf in [DATENSCHUTZ-FOLGENABSCHAETZUNG.md](DATENSCHUTZ-FOLGENABSCHAETZUNG.md) (#176); Prüfung durch Fachperson, Entscheid über die Vorabkontrolle und Einreichung durch das öffentliche Organ stehen aus | vor Produktivbetrieb | Im Test |
| Restrisiko und Ersatzmassnahmen von Registry bis zur Umstellung (E50) | vor Produktivstart Registry | OFFEN |

### Festlegungen der Etappe 2a

Einzelheiten zum Manifest nach Schema 2, die das Konzept der Etappe überlässt (#148). Sie gelten mit dem Merge des
jeweiligen Pull Requests als von Markus bestätigt; geprüft werden sie in `Access\AccessManifest`.

| Nr. | Festlegung | Grund | Status |
| --- | --- | --- | --- |
| F1 | `scope_action` ist im Schema 2 freiwillig. Ohne Angabe ist das Recht über ein Token mit Scopes nicht erreichbar. | Das Beispiel im Konzept nennt es nicht; Default Deny (R34) | Im Test |
| F2 | Im Modus `hybrid` nennt jedes Recht `context` (`organization` oder `platform`); sonst folgt der Kontext dem Modus. | «Die Registrierung muss für jedes Recht den passenden Kontext eindeutig festlegen» (R45) | Im Test |
| F3 | Plattformrechte haben keine Geltungsbereiche (`scope_types` leer); alle übrigen Rechte nennen mindestens einen. | Die Plattform liegt ausserhalb jeder Organisation; `organization` wird nie aus einer leeren Liste abgeleitet | Im Test |
| F4 | Eine Modulrolle nennt nur Rechte, keine anderen Modulrollen. Eine Modulrolle mischt Plattform- und Organisationsrechte nicht. | Herkunft je Einzelrecht bleibt eindeutig (R27, R45) | Im Test |
| F5 | Rechte der Schutzklasse `system` stehen in keiner Modulrolle; ein besonders schützenswertes Recht ist nie `system`. | R8 | Im Test |
| F6 | Die Vorlage `function_roles` nennt nur Grundrollen des Katalogs, keine eigenen Rollen der Schule und keine Plattformrollen. | Eigene Rollen kennt nur die Schule (S10); R45 | Im Test |
| F7 | Die Manifestversion (E24) ist ein Fingerabdruck über den Inhalt, unabhängig von der Reihenfolge. | Eindeutig ohne Pflege von Hand (R30) | Im Test |
| F8 | Mit gesetztem `access.schema` registriert das bisherige Modell keine Gates und verweigert. Gates nach Schema 2 entstehen nur über `Access\AccessGates` aus einem gültigen Manifest; sie entscheiden je Aufruf über Claim, Geltungsbereich und Sperrstand, ohne Super-Admin daran vorbei. | R34; kein Modul läuft unbemerkt mit halbem Modell | Im Test |
| F9 | Der Sperrstand der Plattform liegt im Core in denselben Tabellen wie der einer Organisation, unter der Null-UUID an der Stelle der Organisation (`AccessState::PLATFORM`); als Organisation wird sie nie angenommen, weder in Meldung und Abgleich noch in einem Claim oder beim Aufnehmen in den Abgleich. Ein Modul ohne Rechte der Plattform führt diesen Stand nicht und löscht einen alten. Im Stand der Plattform meint die Art `role` die Modulrolle des Eintrags (es gibt keine Quellrolle). Gates für Rechte der Plattform fragen nur den Claim der Plattform und nehmen kein Objekt mit Geltungsbereichen an. | E61, E62, R45; keine zweite Tabellenfamilie, kein Weg von einem Kontext in den anderen | Im Test |
| F10 | Trägt ein Token beide Claims (`eduksx_roles`, `eduksx_platform`), nennen beide dieselbe Art des Akteurs; sonst gilt keiner der beiden. Eine Plattformrolle im Claim gilt höchstens 12 Monate ab jetzt (E41). | E60, E41; ein Token steht für genau einen Akteur | Im Test |

### Festlegungen der Etappe 2b

Einzelheiten, die das Konzept der Etappe überlässt (#156). Sie ändern keinen Entscheid.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| F11 | Enddatum Pflicht (R9) gilt für die Grundrollen `pedagogy.long_term_substitute`, `pedagogy.short_term_substitute`, `pedagogy.intern` und `pedagogy.civilian_service`, für jede Rolle im Bereich `transition` (auch eigene), für jede Stellvertretung und Delegation, für Servicekonten und für Zuweisungen mit Geltungsbereich Klasse, Gruppe oder Kurs (E35) | Im Test |
| F12 | Eine lokale Zuweisung nennt das Konto nur über eine stabile Referenz, nie über eine Adresse. Servicekonten brauchen immer eine Grundlage (Auftrag) und erhalten weder Stellvertretung noch Delegation | Im Test |
| F13 | Bei der Trennung von Kontrolle und Verwaltung (E47) zählt `governance.subject_access` nicht als Kontrollrolle: Sie gibt nur Auskunft über eigene Daten und setzt eine Rolle der Schulverwaltung (Bereich `administration`) voraus | Im Test |
| F14 | Im lokalen Betrieb braucht jede Zuweisung an ein Servicekonto die Genehmigung einer zweiten Person, bis sich aus dem Manifest ableiten lässt, ob seine Modulrollen Fachrechte enthalten (E36); strenger als der Entscheid, nie lockerer | Im Test |
| F15 | Bei der Funktionstrennung (E47) zählen auch gesperrte Zuweisungen des Kontos, weil sie sich entsperren lassen; offene Anträge zählen erst bei der Genehmigung. Die letzte Rolle der Schulverwaltung lässt sich nicht entziehen, solange das Konto `governance.subject_access` hat oder beantragt hat (F13) | Im Test |
| F16 | Die Datenbank hält die Kernregeln der Vergabe selbst: keine Genehmigung durch die antragstellende oder begünstigte Person, keine wirksame eigene oder sensible Zuweisung ohne zweite Person (R32, E36, E43) | Im Test |
| F17 | Sperre des letzten Organisations-Admins: entschieden mit E69 (sperrbar mit Meldung, nicht entziehbar) | Im Test |
| F18 | Bis Zuordnungen anpassbar sind (Etappe 2c), gilt die Vorlage der Rechteverwaltung (E27) im lokalen Betrieb fest und nur für den genauen Rollenschlüssel; eigene Rollen und Unterrollen erben sie nicht | Im Test |
| F19 | Befugnis (R26): Die Vergabestelle handelt nur in ihrer Organisation und nur an Zuweisungen, die jeden Geltungsbereich ihrer eigenen Zuweisung selbst nennen. Organisationsweit deckt alles ab, ein Modulbereich nur das eigene Modul. Ob eine Klasse in einem Standort liegt, prüft der Core ohne Stammdaten nicht | Im Test |
| F20 | Schritte und Rechte im lokalen Betrieb: erfassen `access.assignments.create`, genehmigen und fremde Anträge ablehnen `access.approvals.approve`, sperren und entsperren `access.assignments.suspend`, entziehen `access.assignments.revoke`. Den eigenen Antrag zieht die antragstellende Person zurück, und die begünstigte lehnt ihn ab, ohne eigenes Recht. Servicekonten erfasst nur `ict.system_admin` und gibt nur `governance.data_owner` frei (E36) | Im Test |
| F21 | Genehmigende Stelle (E26): Jede der drei Stellen darf genehmigen; die Reihenfolge im Konzept ist die Reihenfolge der Anfrage, keine Sperre für die späteren Stellen | Im Test |
| F22 | Erster Organisations-Admin im lokalen Betrieb (E25, E54): Befehl `eduksx:erster-admin`, nur solange die Organisation keine beantragte, wirksame oder gesperrte `org_admin`-Zuweisung hat. Sind alle Organisations-Admins gesperrt: entschieden mit E72 (Schulpräsidium, sonst Befehl `eduksx:admin-entsperren` mit Auftragsreferenz) | Im Test |
| F23 | Lokaler Claim: Der Core stellt ihn bei jeder Anfrage aus den wirksamen Zuweisungen neu aus (höchstens 5 Minuten, nie gespeichert) und liest ihn mit demselben Code wie den Claim von Ident. Modulrollen kommen aus der Zuordnung des Manifests: die der zugewiesenen Rolle direkt, die der Elternrollen als geerbt; steht dieselbe Modulrolle direkt und geerbt, zählt der direkte Weg. Als Version gilt `local`, bis lokal eine Konfiguration veröffentlicht wird (2c) | Im Test |
| F24 | Lokal noch nicht ausgestellt und damit ohne Wirkung: Zuweisungen mit `pupil` oder `relation` (E45; brauchen die lokale Herkunft) und Servicekonten (der Claim verlangt eine Quellrolle, die ein Servicekonto nicht hat; Klärung über das Schema in EduKSX-Architektur). Eigene Rollen der Schule stellt der Core seit Etappe 2c aus (F48), sofern die anpassbare Zuordnung eingeschaltet ist | OFFEN |
| F25 | Fristen der Überprüfung (R9, E28, E48): Das Schuljahr beginnt am 1. August (aus E35). Erinnert wird ab 1. Juni, gesperrt ab 31. August (30 Tage nach Schuljahresbeginn), die Ausnahme endet am 30. September; Tagesgrenzen in der Zeitzone der Anwendung. Überprüft werden wirksame Zuweisungen ohne Enddatum. Bestätigt ist, was seit dem 1. Juni bestätigt, genehmigt oder erfasst wurde; vor dem 1. Juni gilt noch der Durchgang des Vorjahrs | Im Test |
| F26 | `org_admin` und die Einträge darüber lassen sich lokal nicht als Rolle sperren, weil sich die Organisation sonst aussperrt; einzelne Zuweisungen und Konten von Organisations-Admins lassen sich sperren (E69). Die Sperre einer Rolle gilt lokal auch für alle Rollen darunter, in der Prüfung und gegen einen schon ausgestellten Claim. Mit Ident sperrt der Core wie bisher genau die Rollen, die Ident im Sperrstand nennt; ob Ident die Rollen darunter selbst nennt, klärt Ident #36 | Im Test |
| F27 | Rolle sperren und entsperren verlangt `access.roles.suspend`, Konto sperren und entsperren `access.assignments.suspend`, je für die ganze Organisation. Entsperren darf nie, wer selbst profitiert: beim Konto die Person selbst, bei der Rolle wer eine Zuweisung an diese Rolle oder eine Rolle darunter hat. Hat die Organisation keinen anderen wirksamen Organisations-Admin, entsperrt das Schulpräsidium das Konto eines Organisations-Admins (E72); der Befehl nach E72 hebt auch die Kontosperre auf. Trifft eine Kontosperre den letzten wirksamen Organisations-Admin, wird sie wie in E69 gemeldet | Im Test |
| F28 | Bestätigen verlangt `access.reviews.manage` und die Befugnis für die Zuweisung; nie bestätigt die begünstigte Person. Hat die Organisation keinen anderen wirksamen Organisations-Admin, bestätigt das Schulpräsidium die Zuweisung eines Organisations-Admins oder einer genehmigenden Stelle (E48: lokal entscheidet das Schulpräsidium). Eine kontrolliert entsperrte Zuweisung gilt als überprüft | Im Test |
| F29 | Letzte genehmigende Stelle (E26) ist die letzte wirksame Zuweisung an `org_admin`, `governance.data_owner` oder `board.president`. Sie und der letzte Organisations-Admin werden bei versäumter Überprüfung gemeldet statt gesperrt: je Stufe einmal (nach der Frist, nach den 30 weiteren Tagen), als Ereignis für das Modul und im Sicherheitsprotokoll. Danach bleibt die Zuweisung wirksam, bis das Schulpräsidium sie bestätigt oder jemand sie sperrt; fehlt ein Schulpräsidium, bleibt sie gemeldet | Im Test |
| F30 | Sensibel (E43) leitet der Core lokal aus dem Manifest des eigenen Moduls ab: Gibt die Funktionsrolle über ihre Modulrollen ein Recht mit `sensitive` oder `approval`, ist die Zuweisung ein Vier-Augen-Antrag; über Elternrollen zählen nur vererbbare Rechte (R27). Was andere Module zuordnen, kennt der lokale Baustein nicht; das Modul kann die Zuweisung zusätzlich als sensibel kennzeichnen | Im Test |
| F31 | Lokale Delegation (E30, R7, R36): dieselbe Funktionsrolle und dieselben Geltungsbereiche wie die Quellzuweisung, innerhalb ihrer Laufzeit und immer mit Enddatum; nur aus einer eigenen, jetzt wirksamen Zuweisung und nur, wenn die Rolle im Modul mindestens ein delegierbares Recht gibt. Engere Geltungsbereiche und Weiterdelegation gibt es lokal nicht. Der Claim kennzeichnet die Einträge als delegiert, sodass nur delegierbare Rechte gelten | Im Test |
| F32 | Eine Delegation gilt nur, solange die Quellzuweisung wirksam und das Konto der Inhaberin bzw. des Inhabers nicht gesperrt ist; mit dem Entzug der Quelle wird sie entzogen, ein offener Antrag abgelehnt. Die eigene Delegation beendet die Inhaberin bzw. der Inhaber selbst; die begünstigte Person kann den Antrag ablehnen | Im Test |
| F33 | Lokale Herkunft (E53, R27, R44): Im lokalen Betrieb liefert der Core die Herkunft einer Zuweisung in derselben Struktur wie Ident (`spec/v2/access-assignment`) aus dem eigenen Bestand, nur für Zuweisungen des vorgelegten Claims, nie für gesperrte, und ohne Zwischenspeicher. Als Freigabereferenz gilt die ID der Zuweisung. Die Übernahme der lokalen Zuweisungen nach Ident läuft als Übergabe von Vorschlägen mit dem Austauschformat `spec/v2/access-proposals` (EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8n, F135) | Im Test |
| F34 | Ohne eingerichtetes Sicherheitsprotokoll ändert die lokale Rechteverwaltung nichts (E33): Zuweisungen, Sperren, Überprüfung und die Befehle verweigern dann jeden ändernden Schritt. Der Befehl `eduksx:erster-admin` verlangt wie `eduksx:admin-entsperren` die Geschäfts- oder Beschlussnummer des schriftlichen Auftrags der Schule; sie steht im Protokoll und enthält keine Namen | Im Test |
| F35 | Rechte der Rechteverwaltung (`access.*`) und die Stellung als Schulpräsidium gelten nie aus einer Delegation (R36). Als «anderer wirksamer Organisations-Admin» und als genehmigende Stelle (E37, E26, E72) zählt nur eine Zuweisung für die ganze Organisation, die keine Delegation ist | Im Test |
| F36 | Eine gesperrte Rolle nimmt keine neuen Zuweisungen an (R37): Erfassen, Genehmigen und Delegieren werden abgelehnt, auch für Rollen darunter. Schritte, die den Bestand der Organisation prüfen (letzter Organisations-Admin, Funktionstrennung E47, erster Organisations-Admin), laufen je Organisation nacheinander | Im Test |
| F37 | Wer mit einer Zuweisung nichts zu tun hat (weder begünstigt noch antragstellend noch mit einem Recht der Rechteverwaltung in der Organisation), erhält bei jedem Schritt dieselbe Ablehnung, ob es die Zuweisung gibt oder nicht. Beim Entsperren wird zuerst das Recht geprüft, dann der Zustand. Ein Konto hat eine Schreibweise: Eine UUID steht klein geschrieben; auch die vertretene Person ist eine stabile Referenz. Die Grundlage ist ein Verweis ohne Namen und ohne Gründe | Im Test |
| F38 | Aufbewahrung der lokalen Zuweisungen nach E40 («Rollenverwaltung und Zuordnungen»): Beendete Zuweisungen (entzogen, abgelehnt, abgelaufen) löscht der Core 5 Jahre nach dem Ende, täglich mit `eduksx:zuweisungen-pruefen`; vermerkt wird nur die Anzahl. Die Frist ist eine Vorgabe ab Werk (`eduksx.access_assignments.retention_years`), keine Rechtsauskunft | Im Test |
| F39 | Löschung eines Kontos im lokalen Betrieb: Was mit den Zuweisungen und mit den Kontoreferenzen in den Protokolleinträgen geschieht (Anonymisierung nach dem Entscheid zu O4), legt das Konzept in EduKSX-Architektur fest (Architektur #235); das Protokoll selbst folgt mit Etappe 2c (#157, #188). Bis dahin gilt für Zuweisungen nur die Frist nach F38. Entschieden mit RO22 a (E104) und umgesetzt mit F104 (Core #397): nicht rückführbare Ersatzreferenz in den Tabellen der Rechteverwaltung, Referenz mit Salz im Sicherheitsprotokoll; die Fristen nach F38 und E40 laufen weiter | Im Test (Core #397) |

### Festlegungen der Etappe 2c

| Nr. | Festlegung | Status |
| --- | --- | --- |
| F40 | Die Anpassung einer Organisation nennt nur, was von der Vorlage abweicht: je Funktionsrolle die Liste ihrer Modulrollen (Individuell) oder eine leere Liste (Keine Zuordnung); ohne Eintrag gilt die Vorlage (Standard). Zurücksetzen entfernt den Eintrag. Angepasst werden nur zuweisbare Rollen des Katalogs mit Modulrollen des Manifests; eine Modulrolle mit einem Recht der Schutzklasse `system` vergibt die Schule nie neu | Im Test |
| F41 | Wirkungsanalyse (R31): Der Core vergleicht je zuweisbarer Rolle die Rechte vor und nach der Änderung, einschliesslich der vererbbaren Rechte aus der Elternkette. Eine zweite Person bestätigt (R15), sobald eine Rolle ein Recht gewinnt, das nicht `normal` ist oder `sensitive` oder `approval` verlangt; das gilt auch beim Zurücksetzen auf die Vorlage. Eine Freigabe ist an den Fingerabdruck der Anpassung gebunden (R40) | Im Test |
| F42 | Veröffentlichung lokal (R39, R40): Je Organisation gibt es Versionen der Anpassung mit den Zuständen Entwurf, validiert, zur Freigabe, genehmigt, veröffentlicht, abgelehnt, abgelöst; höchstens eine ist veröffentlicht, die Vorlage ist Version 0. Entwerfen, validieren, einreichen und veröffentlichen verlangt `access.mappings.update`, genehmigen und ablehnen `access.approvals.approve`, je für die ganze Organisation. Einen Entwurf ändert nur, wer ihn angelegt hat | Im Test |
| F43 | Eine zweite Person bestätigt auch dann, wenn die entwerfende Person selbst eine Rolle hat, die Rechte gewinnt (R15); wer selbst eine solche Rolle hat, genehmigt nicht. Die Freigabe gilt für Inhalt, Basisversion und Manifest: Eine Änderung am Entwurf setzt ihn zurück, eine andere veröffentlichte Version verlangt einen neuen Entwurf, ein anderes Manifest eine neue Validierung | Im Test |
| F44 | Die veröffentlichte Anpassung wirkt lokal über den Claim (`LocalClaim`) und über die Ableitung von «sensibel» und «delegierbar» bei der Vergabe; einschalten mit `eduksx.access_mappings.enabled`. Sperren und Entzüge stehen im Sperrstand und bleiben von jeder Veröffentlichung unberührt (R39). Mit Ident führt Ident die Zuordnungen (E24) | Im Test |
| F45 | Lebenszyklus des Moduls lokal (R28, R29): Je Organisation hält der Core den freigegebenen Stand des Manifests fest (Modulrolle → Rechte mit Fingerabdruck der Eigenschaften). Die Zugriffsprüfung gibt nur, was darin steht und seither unverändert ist; ein Recht mit geänderten Eigenschaften wartet wie ein neues (die Bezeichnung zählt nicht), entfernte Rechte sind sofort weg. Ohne freigegebenen Stand gibt keine Modulrolle ein Recht | Im Test |
| F46 | Den ersten Stand hält die Installation fest: mit dem ersten Organisations-Admin oder, wenn die Freigabe nachträglich eingeschaltet wird, mit `eduksx:manifest-freigeben` und Auftragsreferenz. Danach gibt frei, wer `access.mappings.update` für die ganze Organisation hat (E39); wartet ein Recht, das nicht von selbst wirksam werden darf, bestätigt eine zweite Person mit `access.approvals.approve` genau den beantragten Stand (R15, R40) | Im Test |
| F47 | «Von selbst freigeben» (E39, E46) ist eine Einstellung am freigegebenen Stand, ab Werk aus; einschalten braucht die zweite Person. Dann macht der Core bei der täglichen Prüfung (oder nach einem Update über `ManifestReleases::sync()`) Rechte der Schutzklasse `normal` ohne `sensitive` und `approval` wirksam, die nur Personen zulassen, und löst dafür eine Meldung aus; alle anderen warten weiter | Im Test |
| F48 | Eigene Rollen führt der Core lokal in `access_custom_roles`, mit demselben Schalter wie die anpassbare Zuordnung. Anlegen verlangt `access.roles.create`, umbenennen `access.roles.update`, archivieren `access.roles.archive`, je für die ganze Organisation. Eine eigene Rolle gilt sofort, gibt für sich aber keine Rechte: Sie erbt die vererbbaren Rechte ihrer Elternkette (R4), eigene Modulrollen erhält sie nur über eine veröffentlichte Zuordnung mit deren Freigaben (R15) | Im Test |
| F49 | Eine eigene Rolle liegt im Bereich ihrer Grundrolle (`org.<bereich>.<rolle>`, S10): So gelten Vergabebefugnis, Funktionstrennung und «Grundlage Pflicht» des Bereichs auch für sie. Von `org_admin` lässt sich nichts ableiten; Rechte der Rechteverwaltung erbt eine eigene Rolle nie (F18). Die Elternrolle ändert sich nach dem Anlegen nicht mehr | Im Test |
| F50 | Archiviert wird eine eigene Rolle nur, wenn nichts mehr an ihr hängt: keine offene Zuweisung, keine abgeleitete Rolle, kein Eintrag in der veröffentlichten Zuordnung (R24); `CustomRoles::impact()` zeigt die Wirkung vorher. Eine geführte Migration gibt es noch nicht. Der Schlüssel einer archivierten Rolle wird nie neu vergeben, damit ältere Zuweisungen und Protokolleinträge eindeutig bleiben | Im Test |
| F51 | Eigene Rollen lassen sich lokal wie Grundrollen sperren; die Sperre einer Rolle der Elternkette gilt auch für sie (R37, F26). Zugewiesen wird nur eine Rolle, die die Organisation führt und die nicht archiviert ist. Eine Zuordnung, die eine nicht geführte Rolle nennt, wird weder angenommen noch veröffentlicht | Im Test |
| F52 | Deaktivierung lokal (R28): `AccessLocks::suspendModule()` sperrt das Modul für die Organisation im Sperrstand, sofort und auch gegen einen schon ausgestellten Claim (R18); verlangt `access.roles.suspend` für die ganze Organisation. Zuweisungen, Zuordnung und eigene Rollen bleiben; die Rechteverwaltung bleibt erreichbar, damit sich die Sperre aufheben lässt. Eine Deinstallation gibt es lokal nicht als eigenen Schritt: Die Daten der Rechteverwaltung liegen im Modul und folgen dessen Löschkonzept; «Zuordnungen entfernt, Historie bleibt» setzt Ident um | Im Test |
| F53 | Die Rollen-Rechte-Matrix (R10) erzeugt lokal `MatrixExport::create()` aus dem, was jetzt gilt: freigegebener Stand des Manifests, veröffentlichte Zuordnung, eigene Rollen. Sie nennt je Funktionsrolle die Rechte, direkt oder geerbt, mit ihren Eigenschaften, und keine Personen. Verlangt `access.matrix.export` für die ganze Organisation; jeder Export steht im Sicherheitsprotokoll mit der Version der Zuordnung und dem Fingerabdruck des Manifests | Im Test |
| F54 | E74 lokal: Der freigegebene Stand je Organisation (F45) hält zusätzlich die Vorlage der Zuordnung und die Elternrolle jeder Grundrolle fest. `ManifestReleases::pending()` zeigt Abweichungen unter `@template` (`<funktionsrolle>/<modulrolle>`) und `@parents` (Grundrolle); `release()` verlangt dafür immer die zweite Person. Eine Anpassung der Schule (F42) geht der Vorlage wie bisher vor. Eine Freigabe der Zuordnung (R40) ist an das Manifest und an den freigegebenen Stand gebunden. Ein Stand aus der Zeit vor dieser Festlegung hält nichts zurück; `release()` zieht ihn nach, immer mit zweiter Person | Im Test |
| F55 | Auflagen aus der Datenschutzprüfung der Etappe 2c, umgesetzt: Jeder Schritt prüft zuerst das Recht und erst dann, ob es eine Rolle oder Version gibt. `state()` fragt nur in der eigenen Organisation. `ManifestReleases::impact()` zeigt vor der Freigabe, welche Funktionsrollen Rechte gewinnen oder verlieren (R31). Ist eine zugewiesene Rolle lokal gesperrt, fallen in einem schon ausgestellten Claim auch ihre geerbten Einträge weg (R18, R37) | Im Test |
| F56 | Aufbewahrung von `access_mappings`, `access_manifest_releases` und `access_custom_roles`: E40 nennt 5 Jahre ab Ablösung; offen ist die Frist für abgelehnte Anträge und liegengebliebene Entwürfe, der Umgang mit archivierten eigenen Rollen (F50: der Schlüssel bleibt) und der Löschlauf. Bis zum Entscheid bleibt die Historie stehen | OFFEN |
| F57 | Kontolöschung: Was mit den Kontoreferenzen (`*_by_id`) der drei Tabellen geschieht, folgt F39 (Architektur #235); die Prüfregeln «zweite Person ist eine andere» müssen eine Anonymisierung zulassen. Umgesetzt mit F104 (Core #397): je Konto und Lauf eine Ersatzreferenz für alle Spalten, damit bleiben die Prüfregeln gültig | Im Test (Core #397) |
| F58 | Freigabe des Manifests: Ob wie bei der Zuordnung (F43) nicht allein freigibt und nicht bestätigt, wer selbst eine Rolle hat, die dadurch Rechte gewinnt (R15, R32). Heute gilt nur: nie die antragstellende Person | OFFEN |
| F59 | Ob die Schule eine Modulrolle mit einem Recht der Schutzklasse `system` schon zuordnen darf, solange die Vorlage sie der Rolle erst wartend gibt (`@template`). Heute ja, mit zweiter Person (F40, F42) | OFFEN |
| F60 | Schlüssel und Anzeigename einer eigenen Rolle bezeichnen eine Funktion, nie eine Person; der Schlüssel bleibt dauerhaft in Protokoll, Zuordnung und Matrix. Der Core prüft nur Form und Länge; die Oberfläche des Moduls weist darauf hin. Offen ist, ob das genügt | OFFEN |
| F61 | Rechte-Inspektor lokal (Etappe 8, #152): `AccessInspector::explain()` rechnet mit dem, was jetzt gilt, und nennt Entscheid, Grund, zulässige und verworfene Wege, Bedingungen des Rechts (zweiter Faktor, Protokollpflicht) und den Stand jeder Zuweisung des Kontos (wirksam, beantragt, abgelaufen, gesperrt, entzogen). `AccessInspector::affected()` nennt zu einer Wirkungsanalyse die Konten mit wirksamer Zuweisung. Beides verlangt `access.inspector.use` für die ganze Organisation und steht im Sicherheitsprotokoll (bei der Erklärung mit dem geprüften Konto als Ziel, bei der Vorschau nur mit Anzahlen). Der Inspektor löst keinen Zugriff aus und zeigt keine Fachdaten. Den zweiten Faktor des geprüften Kontos kennt er nicht und rechnet, als wäre er bestätigt. Nach der Datenschutzprüfung: Auch der abgewiesene Versuch steht im Protokoll (E33); die Vorschau protokolliert die abgefragten Funktionsrollen und nennt nur Konten zu Rollen mit tatsächlicher Wirkung; entzogene und abgelaufene Zuweisungen erscheinen 90 Tage lang und ohne die Werte ihrer Geltungsbereiche; Verweise auf einzelne Lernende oder Beziehungen (`pupil`, `relation`) zeigt der Inspektor nie | Im Test |
| F62 | **OFFEN** (Datenschutzprüfung #152, Entscheid Projektverantwortung): (a) Vorschau an eine konkrete Änderung binden (Entwurfs- oder Freigabe-ID statt Rollenliste); (b) ob `ict.application_manager` ohne `access.assignments.read` Zuweisungen und Kontolisten sehen darf; (c) Begründung je Abfrage, Kennzeichnung von Abfragen zu Konten der Rechteverwaltung, Information der Mitarbeitenden über Einsicht und Protokollierung (ZU PRÜFEN durch die Schule); (d) frischer zweiter Faktor der abfragenden Person als Pflicht des Bausteins statt des Moduls | Offen |
| F63 | Lebenszyklus eigener Rollen lokal (Etappe 9, #153): `CustomRoles::draft()` legt einen Entwurf an (nicht zuweisbar, nicht zuordenbar, ohne Wirkung); `activate()` gibt ihn frei, nie durch das Konto, das ihn angelegt hat (R25). `retire()` löst eine Rolle ab und nennt wahlweise die Nachfolgerolle: Bestehende Zuweisungen wirken weiter, neue Zuweisungen und Ableitungen sind abgewiesen; `reinstate()` nimmt die Ablösung zurück, nicht durch ein Konto mit eigener Zuweisung an die Rolle (R32). Geführte Migration (R24): `CustomRoles::migrate()` verlangt eine abgelöste Rolle mit Nachfolgerolle und beantragt jede wirksame Zuweisung an der Nachfolgerolle neu, nach allen Regeln einer Vergabe (Befugnis, Funktionstrennung, Vier-Augen); was als sensibel erfasst war, bleibt es, und das Datum der jährlichen Bestätigung geht mit. Die alte endet erst, wenn die neue wirkt. Ein Entwurf zählt als Abhängigkeit seiner Elternrolle; von einer abgelösten Rolle schon abgeleitete Rollen bleiben zuweisbar. Der Schritt ist wiederholbar; gesperrte und beantragte Zuweisungen bleiben und werden von Hand geklärt. Vor dem Aufheben einer Rollensperre nennt `AccessLocks::resumeImpact()` die Rollen darunter, die wieder gelten, die eigens gesperrten und die Anzahl betroffener Zuweisungen. Vorbereitete Kombinationsverbote: Paare von Funktionsrollen in `eduksx.access_combinations` (ab Werk leer), eigene Rollen zählen mit ihrer Elternkette; ein ungültiger Eintrag weist jede Vergabe ab | Im Test |
| F64 | **OFFEN** (Entscheid Projektverantwortung, #153): (a) ob das Aufheben einer Rollensperre zusätzlich eine zweite Person verlangt (heute: eigenes Recht `access.roles.suspend`, nicht selbst betroffen, Wirkungsanzeige); (b) Kombinationsverbote als Einstellung je Schule mit eigenem Recht und Vier-Augen statt als Konfiguration des Betriebs; (c) Lebenszyklus der Grundrollen des Katalogs (Ablösen einer Katalogrolle über ein Katalog-Update); (d) ob eine geführte Migration auf eine Nachfolgerolle mit mehr Rechten immer eine zweite Person verlangt oder die Nachfolgerolle auf denselben Bereich beschränkt wird (R24, R31, R32); (e) ob neue eigene Rollen immer über Entwurf und Freigabe durch eine zweite Person entstehen oder `create()` daneben bleibt | Offen |
| F65 | Gemeinsame Rechteverwaltung, erster Teil (Etappe 10, #154, E55): Der Core bringt die Seiten selbst mit (serverseitig gerenderte Ansichten unter `eduksx::access.*`, überschreibbar; schlichtes, zugängliches HTML ohne eigenes Skript), eingeschaltet mit `eduksx.access_admin.enabled`. Das Modul legt die Middleware fest (Anmeldung, zweiter Faktor) und nennt mit `AccessAdmin::using()` Organisation und handelndes Konto. Erster Umfang: Matrix (Funktionsrolle, Stand, Modulrollen, Rechte) und Zuordnung mit Vorschau der Wirkung, Einreichen, Freigeben oder Ablehnen, Veröffentlichen und Zurücksetzen auf die Vorlage. Jede Seite verlangt das passende `access.*`-Recht für die ganze Organisation (sonst 403); ohne Kontext, lokalen Betrieb oder Sicherheitsprotokoll gibt es die Seiten nicht (404). Die Regeln setzt weiterhin `RoleMappings` durch, die Oberfläche ruft nur auf. Diese Seiten zeigen Rollen, Rechte und Zuordnungen, keine Konten; spätere Seiten («Zuweisungen», «Plattformbetrieb», «Vorschläge», Auskunft) zeigen die stabile Referenz des Kontos, nie Namen oder Adressen (F86 c). Nach der Datenschutzprüfung: Der Core verbietet das Zwischenspeichern der Seiten und verlangt eine Sitzung (CSRF-Schutz); das Einbetten in fremde Seiten verhindern die Sicherheits-Kopfzeilen der Gruppe `web`; freigeben und ablehnen kann nur, wer die Version lesen darf; die Vorschau nennt je Recht Bezeichnung, Schlüssel und den Vermerk «besonders schützenswert». Die Matrix zeigt auch mit `access.roles.read` allein den Stand der Zuordnung und die Modulrollen | Im Test |
| F66 | **OFFEN** (#154, weitere Teile und Entscheide): (a) Seiten für Delegation, Vererbungsbaum, Rollenvergleich, Vorschau der betroffenen Konten und Protokoll (Zuweisungen, Genehmigung, Kontosperre, Inspektor, Überprüfung und Export: F68, F70, F72); (b) Gestaltung mit den Bausteinen aus EduKSX-UI statt schlichtem HTML und Prüfung nach den UI-Richtlinien (WCAG 2.1 AA); (c) Einbindung in Ident (Ident #38); (d) ob der Core für die ändernden Schritte selbst einen frischen zweiten Faktor verlangt (heute Sache der Middleware des Moduls; verwandt mit F62 d); (e) ob `access.mappings.read` zu `access.approvals.approve` gehört (`board.president` gibt heute über diese Seiten nichts frei, weil das Leserecht fehlt; Änderung an der Vorlage E27 über EduKSX-Architektur); (f) Aufbewahrung verworfener, abgelehnter und abgelöster Versionen (gehört zu F56) und ein Schritt «verwerfen» | Offen |
| F67 | Gemeinsame Rechteverwaltung, zweiter Teil (#154): Seiten für die eigenen Rollen der Schule: Liste mit Elternrolle und Stand, neue Rolle (als Entwurf mit Freigabe durch eine zweite Person oder sofort aktiv), Einzelseite mit Wirkungsanzeige (abgeleitete Rollen, Anzahl offener Zuweisungen, Nennung in der Zuordnung) und den Schritten Freigeben, Ablösen mit Nachfolgerolle, Zurücknehmen, Migrieren, Archivieren, Sperren und Sperre aufheben (mit Wirkung vorab). Lesen verlangt `access.roles.read`, jeder Schritt das Recht des Bausteins; unbekannte Schlüssel ergeben 404. Die Seiten zeigen Anzahlen, keine Konten | Im Test |
| F68 | Gemeinsame Rechteverwaltung, dritter Teil (#154): Seite für Zuweisungen. Es gibt keine Liste aller Konten: Die Seite zeigt die Zuweisungen eines Kontos erst, wenn dessen Kennung eingegeben wurde; die Kennung steht nie in der Adresse (Übergabe im Formular, Anzeige aus der Sitzung für genau einen Aufruf). Jede Einsicht steht im Sicherheitsprotokoll (`Assignments::listFor()`), ebenso der Blick auf die offenen Anträge (`Assignments::pending()`, nur mit `access.approvals.approve` oder `access.approvals.review`). Erfassen, genehmigen, ablehnen, sperren, entsperren und entziehen laufen über die Regeln des Bausteins (zweite Person, Vergabebefugnis, letzter Organisations-Admin); die Seite prüft selbst nichts zusätzlich und bindet jede Zuweisung an die Organisation des Kontexts. Geltungsbereiche `pupil` und `relation` zeigt die Seite nie an und bietet sie nicht zur Vergabe an (F24, O11). Die Grundlage ist ein kurzer Freitext ohne Angaben zu Dritten (Hinweis am Feld) Abgewiesene Einsichtsversuche stehen mit `denied` im Protokoll; Eingaben mit Grundlage legt die Seite bei Fehlern nicht in die Sitzung; wer Zuweisungen nicht ansehen darf, erhält bei einem abgewiesenen Schritt eine neutrale Meldung. Das Datum «gültig bis» schliesst den genannten Tag ein | Im Test |
| F69 | **OFFEN** (#154, Seite für Zuweisungen, aus der Datenschutzprüfung): (a) Offene Anträge zeigen Konto-Kennung und Werte der Geltungsbereiche (ohne `pupil`/`relation`) allen mit `access.approvals.review` oder `access.approvals.approve`, organisationsweit; Erforderlichkeit bestätigen oder Werte nur bei `approve` zeigen; (b) Grundlage als Freitext (200 Zeichen, Hinweis am Feld) oder als Auswahlliste mit Referenz | Offen |
| F70 | Gemeinsame Rechteverwaltung, vierter Teil (#154): Seite «Rechte-Inspektor» (Konto, Recht und Geltungsbereich eingeben; Antwort mit Entscheid, Grund, Bedingungen, Wegen und den Zuweisungen des Kontos) und Kontosperre auf der Seite für Zuweisungen (sperren, Sperre aufheben). Die Inspektor-Anfrage kommt per POST und die Antwort direkt zurück: Das geprüfte Konto steht weder in der Adresse noch in der Sitzung. Verlangt `access.inspector.use`; jede Abfrage steht im Sicherheitsprotokoll, auch die abgewiesene (F61). Die Liste der Zuweisungen des Kontos erscheint nur mit `access.assignments.read`; ein Geltungsbereich ausser `organization` verlangt einen Wert. Die Kontosperre läuft über `AccessLocks` (niemand hebt die eigene Sperre auf; die Sperre eines Organisations-Admins hebt auch das Schulpräsidium auf, E72); Geltungsbereiche `pupil` und `relation` lassen sich nicht abfragen | Im Test |
| F71 | **OFFEN** (#154, Inspektor und Kontosperre, aus der Datenschutzprüfung): (a) Das Schulpräsidium kann die Sperre eines Organisations-Admins (E72) über die Seite nur aufheben, wenn es `access.assignments.read` und `access.assignments.suspend` hat; sonst bleibt der Befehl `eduksx:admin-entsperren`. Eigenes Formular mit Eingabe der Kennung und neutraler Antwort, oder beim Befehl belassen (verwandt mit F66 e) – **entschieden am 28.12.2026: eigenes Formular, siehe F130 (#422)**; (b) Kontosperre an `access.assignments.read` binden (wer nur sperren darf, erkennt sonst am Ergebnis den Sperrstand) und nur für Konten mit Zuweisung zulassen (Tippfehler) | Offen |
| F72 | Gemeinsame Rechteverwaltung, fünfter Teil (#154): Seite «Jährliche Überprüfung» (Zuweisungen, die im laufenden Durchgang noch zu bestätigen sind, mit Frist; bestätigen je Zuweisung, nie die eigene) und Export der Matrix als CSV oder XLSX auf der Seite der Matrix (R10: Rollen und Rechte, keine Personen). Die Überprüfung verlangt `access.reviews.manage` (`Assignments::reviewsDue()`; Einsicht mit Anzahl im Sicherheitsprotokoll, auch abgewiesen), der Export `access.matrix.export` (`MatrixExport`). Das Schulpräsidium bestätigt die Zuweisung eines Organisations-Admins oder einer genehmigenden Stelle (E48) über die Seite nur, wenn es `access.reviews.manage` hat (wie F71 a) | Im Test |
| F73 | **OFFEN** (#154, jährliche Überprüfung, aus der Datenschutzprüfung): Die Seite zeigt allen mit `access.reviews.manage` organisationsweit Konto-Kennungen und Werte der Geltungsbereiche (ohne `pupil`/`relation`) aller noch zu bestätigenden Zuweisungen; das ist eine Ausnahme von «keine Liste aller Konten» (F68). Erforderlichkeit für R9 bestätigen oder einschränken (Werte ausblenden, seitenweise zeigen); verwandt mit F69 a | Offen |
| F74 | Gemeinsame Rechteverwaltung, Schlussprüfung der Oberfläche (#154): Endgültige Schritte (Antrag ablehnen, Zuweisung entziehen, Rolle archivieren) verlangen eine ausdrückliche Bestätigung im Formular (WCAG 3.3.4), auch serverseitig. Die Navigation zeigt nur Seiten, die die Person mit ihren Rechten öffnen kann (`AccessAdmin::navigation()`). Schaltflächen in Tabellen tragen den Bezug zur Zeile im zugänglichen Namen; die Seite für Zuweisungen zeigt den Sperrstand des Kontos und nur den passenden Schritt; Validierungsmeldungen nennen die Feldbezeichnungen der Seite | Im Test |
| F75 | **OFFEN** (#154, Oberfläche, aus der Schlussprüfung): (a) Meldungen der Bausteine (`AssignmentRefused`, `MappingRefused` usw.) erscheinen in jeder Sprache deutsch; Übersetzung über Codes; (b) Fehler am Feld kennzeichnen (`aria-invalid`, WCAG 3.3.1) und Statusmeldung fokussieren; (c) leere Zustände für Matrix und Zuordnung; (d) Inspektor: Eingaben «Recht» und «Bereich» nach einem Fehler erhalten. Gehört zur Gestaltung mit EduKSX-UI (F66 b) | Offen |
| F76 | Aufbewahrung im Sicherheitsprotokoll (#188, zweiter Teil; Entscheide vom 18.12.2026, DB-Standard A7a über EduKSX-Architektur #238): Jede Aktion gehört über ihren Anfang zu einer Kategorie nach E40 (`Security\SecurityRetention`: `security` 12 Monate, `roles`, `approvals`, `sensitive`, `emergency` je 5 Jahre; einstellbar unter `eduksx.security_log.retention`, eigene Aktionen des Moduls unter `categories`). Nach Ablauf wird der Eintrag zur **leeren Hülle** (Hash, Verweis auf den Vorgänger, Hash-Version und Löschmarke `erased_at` bleiben, alles andere ist gelöscht); Hüllen am Anfang der Kette werden entfernt. `SecurityLog::verify()` nimmt Hüllen an und nennt ihre Anzahl. Jeder Lauf mit Wirkung schreibt `security_log.pruned` mit der Anzahl je Kategorie, ohne IDs. Die Werte sind Vorgaben ab Werk, keine Rechtsauskunft | Im Test |
| F77 | Frist ab dem Ende-Eintrag (#188, Entscheid 2 vom 18.12.2026): In `roles` und `approvals` läuft die Frist ab dem Eintrag, der das Ende desselben Ziels festhält (`access.assignment.revoked`, `.rejected`, `.expired`, `access.delegation.ended`, `access.supplement.ended`; erweiterbar unter `end_actions`). Zuweisungen tragen dafür ihre ID als Ziel; für abgelaufene Zuweisungen schreibt `eduksx:zuweisungen-pruefen` einmal den Ende-Eintrag `access.assignment.expired`. Einträge ohne Ziel laufen ab Ereignis. **OFFEN:** Das Ende steht zusätzlich in `security_target_ends`, damit es auch gilt, wenn der Ende-Eintrag vor den übrigen geleert wird (Halt, Vergessen). (a) Entschieden am 18.12.2026: Ohne Ende bleibt ein Eintrag höchstens 10 Jahre (`max_days`), fest; länger als 10 Jahre lässt sich keine Frist einstellen. (b) Entschieden am 18.12.2026 («Ja, jetzt nachziehen») und umgesetzt (#287): Auch die Einträge zu einer Version der Zuordnung (`access_mapping`), zu einem Stand des Manifests (`manifest_release`) und zu einer eigenen Rolle (`custom_role`) tragen ihr Ziel; die Delegation ist eine Zuweisung und trug es schon. Das Ende ist die Ablehnung, das Archivieren oder die Ablösung durch eine neuere Version; eine Ablösung hat keinen eigenen Eintrag und wird direkt festgehalten (`SecurityRetention::end()`). Ältere Einträge ohne Ziel laufen weiter ab Ereignis. Offene Versionen der Zuordnung enden, sobald eine andere veröffentlicht wird; abgewiesene Versuche laufen ab Ereignis. **OFFEN:** Ein Entwurf, nach dem nie wieder eine Version veröffentlicht wird, hat kein Ende und bleibt bis zur Obergrenze von 10 Jahren. `security_target_ends` trägt nur Art, ID und Zeitpunkt und bleibt bis 20 Jahre nach dem Ende; nimmt ein Modul unter `end_actions` Konten als Ziel, räumt das Vergessen diese Tabelle nicht. Die Folgenabschätzung nennt die Kategorie `holds`, die Anträge und diese Tabelle noch nicht (F80 d) | OFFEN |
| F78 | Halt (#188, Entscheid 3 vom 18.12.2026): `Security\SecurityHolds::place()` nimmt eine benannte Auswahl von Einträgen einer Organisation (einzelne Einträge, eine handelnde Person oder ein Ziel, wahlweise mit Zeitraum) von der Löschung aus. Pflicht sind Geschäftsnummer (ein Aktenzeichen ohne Leerzeichen, keine Namen), Anlass (Vorfall, Gesuch, Verfahren) und ein Datum der Überprüfung höchstens ein Jahr voraus; `extend()` verlängert, `release()` hebt auf. Setzen, Verlängern und Aufheben stehen im Protokoll, ohne Geschäftsnummer. Der tägliche Befehl meldet Halte mit fälliger Überprüfung auch im Anwendungsprotokoll; ein aufgehobener Halt bleibt ein Jahr als Nachweis. **OFFEN:** (a) Entschieden am 18.12.2026: Den Halt setzt, verlängert und hebt auf, wer ein eigenes Recht dafür hat (Vorschlag `access.audit.hold`), und eine zweite Person bestätigt. Das Recht kommt über EduKSX-Architektur in die Vorlage (EduKSX-Architektur #243, dort RO8) und ist mit E76 und F83 umgesetzt: Die Oberfläche geht nur über `Access\AuditHolds`; `Security\SecurityHolds` selbst prüft weiterhin kein Recht und bleibt dem Core und dem täglichen Befehl vorbehalten. (b) Entschieden am 18.12.2026 und umgesetzt: Ein überfälliger Halt wirkt weiter und wird täglich gemeldet; ist die Überprüfung 30 Tage überfällig, schreibt der tägliche Befehl einmal je fälligem Datum `security_log.hold_escalated` und löst das Ereignis `Security\SecurityHoldOverdue` aus (nur IDs und Datum; das Modul benachrichtigt das Schulpräsidium). Der Eintrag ist der Merker: Scheitert die Meldung, entsteht keiner und der nächste Lauf versucht es wieder; ist er nach 12 Monaten geleert, wird ein immer noch überfälliger Halt erneut gemeldet. Jeder Halt endet spätestens 5 Jahre nach dem Setzen (`SecurityHolds::expire()`, Eintrag `security_log.hold_released` mit `cause: max_duration`); darüber hinaus lässt er sich nicht verlängern, es braucht einen neuen Halt mit neuer Begründung | OFFEN |
| F79 | Vergessen (#188, Entscheid 4 vom 18.12.2026): `SecurityLog::forget()` entfernt das Konto als handelnde Person und als Ziel und macht Einträge zur Hülle, in deren Angaben das Konto als ganzer Wert steht (Zahlen nur unter `id`, `…_id` oder `by`; in der Begründung nur, wenn die Kennung eine UUID ist), auch vor Ablauf der Frist. Einträge unter einem Halt bleiben bis zu dessen Ende; beim Aufheben wird genau das nachgeholt, was ohne Halt geschehen wäre. Die verantwortliche Person eines Halts wird ebenfalls entfernt. Jeder Lauf mit Wirkung schreibt `security_log.forgotten` mit Anzahlen, ohne Konto. Der Aufruf gilt über alle Organisationen der Instanz | Im Test |
| F80 | Grenzen der Kette und Kopie (#188, aus der Datenschutzprüfung zum zweiten Teil): Die Kopie im Anwendungsprotokoll trägt aus den Angaben nur noch Zählwerte, keine Kennungen. **OFFEN:** (a) Eine Hülle lässt sich in der Datenbank nicht von einem von Hand geleerten Eintrag unterscheiden. Der tägliche Prüfpunkt nennt die Anzahl der Hüllen, die Löschnachweise (`security_log.pruned`, `security_log.forgotten`) die Zugänge; der Abgleich ausserhalb der Datenbank ist heute Handarbeit (Automatik im Leitstand, allenfalls ein Hash mit Schlüssel). (b) `actor_ref` und `target_ref` sind Pseudonyme ohne Schlüssel: Wer eine Liste der Konten hat, kann nicht geleerte Einträge wieder zuordnen. (c) Frist und Schutz der Kopie im Protokollspeicher liegen beim Betrieb. (d) Die Folgenabschätzung nennt Hülle und Halt noch nicht | OFFEN |
| F81 | Lesen, Auskunft und Export (#188, dritter Teil; R43, E75): `Security\SecurityLogReader` liest immer für genau eine Organisation, gefiltert (Anfang der Aktion, Art der handelnden Stelle (#515), handelnde Person, Ziel, Ergebnis, Zeitraum) und seitenweise, ohne leere Hüllen. `Access\AuditLog::entries()` und `subject()` verlangen `access.audit.read`, `export()` verlangt `access.audit.export` und eine Begründung, jeweils für die ganze Organisation; jede Abfrage steht als `access.audit.viewed`, `.disclosed` oder `.exported` im Protokoll, auch der abgewiesene Versuch. Im Protokoll steht, wonach gefiltert wurde; sucht eine Abfrage nach einer Person oder einem Ziel, steht dieses als Ziel im Eintrag, damit die Suche nachvollziehbar ist. Ungültige Filter werden abgewiesen, nicht übergangen. Die Auskunft zu einem Konto nennt nur Zeitpunkt, Aktion, Rolle des Kontos und Ergebnis (bei Zusammenfassungen auch Anzahl, Beginn und letzten Zeitpunkt, F105 c), nur für Ziele der Art Konto, und sagt, ob sie vollständig ist; ein Konto ohne UUID wird als handelnde Person in den Angaben (`by`) gesucht. Ein Export fasst höchstens 5000 Einträge. `AccessAudit::toSecurityLog()` schliesst die protokollpflichtigen Zugriffsentscheide an (`access.decision.allowed`, `.denied`; 12 Monate nach E40). **OFFEN:** (a) Den zweiten Faktor vor dem Export verlangt die aufrufende Seite, der Baustein kann ihn nicht prüfen (wie F66 d). (b) Erledigt: Seite «Protokoll» der Rechteverwaltung (F82). (c) Ob die Auskunft an die betroffene Person mehr enthalten soll als diese vier Angaben und ob sie bei einem laufenden Verfahren eingeschränkt wird, entscheidet die Schule mit der Fachperson. (d) Entschieden am 18.12.2026 und umgesetzt: Erlaubte protokollpflichtige Zugriffe stehen einzeln im Protokoll (Ausnahme seit Version 1.42: fachliche Plattformrechte von Personen, E105). Gleiche Ablehnungen (Organisation, Akteur, Recht, Grund, Kontext) sind je Zeitfenster von 60 Minuten (`eduksx.security_log.denied_window_minutes`, 0 = einzeln) ein Eintrag: Die erste steht sofort im Protokoll, die Anzahl der Wiederholungen folgt als Eintrag mit `repeated` und `window_from`, wenn das Fenster abgeschlossen wird (nächste gleiche Ablehnung oder täglicher Befehl, `AccessAudit::flushDenied()`). Der Zähler liegt bis dahin im Cache des Moduls, mit den Angaben des Eintrags;  geht der Cache verloren, fehlt die Anzahl, nie die erste Ablehnung. Aus der Datenschutzprüfung: Der Schlüssel des Zählers ist ein Hash; die Zusammenfassung trägt die Angaben der ersten Ablehnung des Fensters. Wird ein Konto vergessen, verfallen seine offenen Zähler ohne Eintrag (`SecurityLog::forgetting()`). Höchstens 5000 Zähler sind gleichzeitig offen, darüber steht jede Ablehnung einzeln. **OFFEN:** Der Cache des Moduls braucht denselben Schutz wie das Sicherheitsprotokoll (Zähler liegen bis 48 Stunden mit Konto- oder Sitzungskennung dort); Gäste mit je neuer Sitzung werden nicht zusammengefasst (Zählung je Gastzugang wäre eine Erweiterung). (e) Exportdatei: Begründung als Aktenzeichen ohne Namen, Aufbewahrung und Löschung der Datei regelt die Schule. (f) Ein Recht mit Geltungsbereich Modul genügt für «ganze Organisation» wie bei den übrigen Rechten der Rechteverwaltung | OFFEN |
| F82 | Seite «Protokoll» der gemeinsamen Rechteverwaltung (#188, F66 a, F81 b): Adresse `protokoll`, sichtbar mit `access.audit.read`. Die Liste zeigt je Eintrag Zeitpunkt, Aktion, handelnde Stelle, Ziel und Ergebnis, nie Angaben oder Begründung, und filtert nach Anfang der Aktion, Ergebnis und Zeitraum; diese Filter stehen in der Adresse, eine Person nie. Die Auskunft zu einem Konto kommt per POST und direkt zurück: Das Konto steht weder in der Adresse noch in der Sitzung. Der Export erscheint nur mit `access.audit.export`, verlangt eine Begründung (höchstens 200 Zeichen) und eine frische Bestätigung mit dem zweiten Faktor (`Auth\StepUp`, höchstens 10 Minuten alt; damit ist F81 a für diese Seite umgesetzt) und übernimmt den Filter der Liste; eine unvollständige Datei sagt das in der letzten Zeile. Ein ungültiger Filter wird gemeldet, nicht übergangen. Alle Antworten tragen `Cache-Control: no-store`; ohne das Recht bleibt die Antwort 403 und der Versuch steht im Protokoll. **OFFEN:** (a) Erledigt: Seite «Halt» (F83). (b) Suche nach einem Ziel oder einer handelnden Person in der Liste ist bewusst nicht angeboten; dafür dient die Auskunft. Aus der Datenschutzprüfung: Fragt eine Person ohne Recht nach einer Auskunft, steht der abgewiesene Versuch im Protokoll, das eingegebene Konto aber nur, wenn es eine UUID ist (sonst als `access.audit.viewed` ohne Ziel), damit niemand freien Text ins Protokoll schreibt. Ein Export ohne frischen zweiten Faktor steht als `access.audit.exported` mit Ergebnis `failed` im Protokoll. (c) Die Bestätigung mit dem zweiten Faktor gilt je Sitzung: Das Modul verwirft sie bei Abmeldung und Kontowechsel (`StepUp::forget()`); die Meldung nennt noch keinen Weg zur Bestätigung. (d) Die Begründung des Exports ist Freitext; Namen verhindert nur der Hinweis (wie F81 e). (e) Konten ohne UUID erscheinen in der Liste nur mit der Art der handelnden Stelle | OFFEN |
| F83 | Halt mit eigenem Recht und zweiter Person (#188, letzter Teil; E76, F78 a): `Access\AuditHolds::request()` nimmt einen Antrag zum Setzen, Verschieben oder Aufheben entgegen, `confirm()` führt ihn aus, `reject()` lehnt ihn ab oder zieht ihn zurück; alle drei und die Übersicht (`overview()`) verlangen `access.audit.hold` für die ganze Organisation. Bestätigen kann nur eine andere Person als die antragstellende; je Halt ist höchstens ein Antrag offen. Die Angaben des Antrags (Geschäftsnummer, Anlass, Auswahl, Datum der Überprüfung) liegen in der Tabelle `security_hold_requests` (Hilfstabelle) und werden mit dem Entscheid geleert; offene Anträge verfallen nach 30 Tagen, entschiedene nach einem Jahr, bestätigte frühestens mit dem Ende ihres Halts (täglicher Befehl; F83 b). Wird ein Konto vergessen, fallen offene Anträge weg, die es gestellt hat oder deren Auswahl es nennt; in entschiedenen Anträgen wird es als antragstellende und entscheidende Person entfernt. Hat die antragstellende Person das Recht nicht mehr, lässt sich ihr Antrag nur noch ablehnen. Beim Verschieben und Aufheben nennt die Übersicht Geschäftsnummer und Anlass des Halts. Im Protokoll stehen `access.audit.hold_requested`, `.hold_confirmed`, `.hold_rejected` und `.holds_viewed`, ohne Geschäftsnummer. Seite «Halt» der gemeinsamen Rechteverwaltung: Adresse `protokoll/halt`, sichtbar mit dem Recht; sie zeigt offene Anträge und laufende Halte und nimmt Anträge und Entscheide nur mit frischer Bestätigung des zweiten Faktors an (`Auth\StepUp`). Alle Antworten tragen `Cache-Control: no-store`; ohne das Recht bleibt die Antwort 403 und der Versuch steht mit der Aktion des Pfads im Protokoll, ebenso ein Schritt ohne frischen zweiten Faktor (`failed`), jeweils ohne Eingaben. **OFFEN** (aus der Datenschutzprüfung): (a) Die zweite Person setzt der Core nur im lokalen Betrieb durch; mit Ident ist sie Sache von Ident bzw. des Moduls, bis dort ein gleichwertiger Ablauf besteht (`Security\SecurityHolds` ist dafür offen). Entschieden mit Ident #93 (EduKSX-Architektur PR 261, §8a RO11, HI1–HI12): Auch im Betrieb mit Ident bleibt der Ablauf aus Antrag und Bestätigung im Core; Recht und Person kommen aus dem Claim von Ident. Ein Halt auf dem Protokoll von Ident selbst setzt ein Befehl des Betriebs mit einer zweiten Person des Betriebs. Umgesetzt mit E102 a–c, F102 (Core #320, Im Test). (b) Entschieden am 18.12.2026 («Bis zum Ende des Halts», EduKSX-Architektur #250, dort DB-E25) und umgesetzt: Die Einträge zum Halt (`access.audit.hold_*`, `security_log.hold_*`) bilden die Kategorie `holds`; ihre Frist von 12 Monaten läuft ab dem Ende des Halts. Bestätigte Anträge bleiben in `security_hold_requests`, solange ihr Halt läuft; mit seinem Ende enden auch sie. Ein abgelehnter, zurückgezogener, verfallener oder beim Vergessen verworfener Antrag endet sofort; seine Einträge laufen ab dann die Frist der Kategorie (`retention.holds`, ab Werk gleich der Grundfrist), die Zeile bleibt ein Jahr. Abgewiesene und gescheiterte Versuche laufen immer ab Ereignis. Der Eintrag zur Meldung an das Präsidium zählt als Merker zwölf Monate; danach wird ein immer noch überfälliger Halt erneut gemeldet (F78 b). Das Vergessen eines Kontos wirkt unverändert. (c) Ab Werk haben nur zwei Rollen das Recht: Hat eine Person beide, braucht die Schule eine zweite berechtigte Person; zwei Konten derselben Person verhindert der Code nicht. Entschieden mit Ident #93 (RO11): Hat nur eine Person das Recht, bestätigt allein das Schulpräsidium (wie E84 h); umgesetzt mit E102 d (Core #320, Im Test). (d) Entschieden am 18.12.2026 («Nur für Schritte»): Die Übersicht zeigt Geschäftsnummern und die Auswahl ohne frischen zweiten Faktor; nur die Schritte verlangen ihn. (e) Die ID eines Ziels ist Freitext ohne Leerzeichen und `@`; Namen verhindert nur der Hinweis (wie F82 d). (f) Die Folgenabschätzung nennt Halt und Anträge noch nicht (F80 d) | OFFEN |
| F84 | Plattformrollen im lokalen Betrieb (#292, E82): `Access\PlatformAssignments` mit eigener Tabelle `access_platform_assignments` (ohne Organisation; die zweite Person ist auch als Regel der Datenbank gesichert). Betriebsrolle ist die Plattformrolle aus `eduksx.access_platform.operator_role`; `php artisan eduksx:plattformbetrieb <konto> --auftrag=…` setzt sie, solange weniger als zwei wirksam, beantragt oder gesperrt sind. Plattformrolle ist nur eine Modulrolle, deren Rechte alle im Kontext `platform` liegen. `LocalClaim::forPlatform()` stellt den Claim in der Form von `eduksx_platform` aus (höchstens 5 Minuten, verlässt den Core nie). Sperre, Entsperren und Entzug stehen sofort im Sperrstand der Plattform. Im Sicherheitsprotokoll stehen nur die ID der Zuweisung und der Schritt (`access.platform.*`, ohne Organisation), auch abgewiesene Versuche; die Frist läuft ab dem Ende der Zuweisung (E40). Die Auftragsreferenz hat keine Leerzeichen und mindestens eine Ziffer, damit kein Name hineinpasst. (a) Die Frische des zweiten Faktors prüft die Seite «Plattformbetrieb» selbst (F86). (b) Auskunft je Konto: F129 a; Löschung nach Fristablauf, beim Vergessen des Kontos nach F104 a. (c) Die Folgenabschätzung nennt die Tabelle (E95 l). Offen: (d) Ende des lokalen Bestands beim Anschluss an Ident: entschieden in EduKSX-Architektur (KONZEPT-ROLLEN §8p, PE1–PE8), Umsetzung in #563; gelöscht wird nach Fristablauf auch dann | E82, E41, E61, E62, E65, R45; Datenschutzprüfung 18.12.2026 | Im Test; d Offen (#563) |
| F85 | Übernahme bestehender Rollen (#292, E83): `Access\RoleProposals` mit Tabelle `access_role_proposals`; Quelle der Konten ist `Access\RoleTakeoverSource` des Moduls, die Zuordnung steht in `eduksx.access_takeover.map`. `php artisan eduksx:rollen-uebernehmen --auftrag=… [--probe]` nennt nur Anzahlen. Bestätigen ruft `Assignments::request()` bzw. `PlatformAssignments::request()`; es gibt keinen Weg an deren Regeln vorbei. Was unter demselben Auftrag abgelehnt wurde, legt ein Wiederholungslauf nicht nochmals an. Die bisherige Rolle wird mit dem Entscheid oder Verfall aus dem Vorschlag entfernt; entschiedene und verfallene Vorschläge bleiben 1 Jahr als Nachweis. Im Sicherheitsprotokoll stehen nur die ID des Vorschlags und die Auftragsreferenz (`access.proposal.*`), auch Einsicht und abgewiesene Versuche. Verfall und Löschung laufen auch ohne lokalen Betrieb weiter. Anleitung für Module: `docs/ANLEITUNG-ROLLENMODELL.md`. (a) Vor dem Anlegen informiert die Schule die betroffenen Personen; der Core liefert den Mustertext (F129 b). (b) Die Auftragsreferenz von `eduksx:erster-admin` hat ebenfalls keine Leerzeichen (F129 c). (c) Seiten für Vorschläge und Plattformbetrieb: F86 | E83, E29, E32, E33; Datenschutzprüfung 18.12.2026 | Im Test |
| F86 | Seiten «Plattformbetrieb» und «Vorschläge» (#321, E82, E83, F84 a, F85 c): `Http\Controllers\AccessPlatformController` unter `plattform` zeigt beantragte, wirksame und gesperrte Plattformrollen und die Vorschläge für Plattformrollen; Antrag, Bestätigung, Ablehnung, Überprüfung, Wiederaufnahme und Entzug laufen über `Access\PlatformAssignments`. Die Seite prüft die wirksame Betriebsrolle und bei jedem Schritt, auch beim Ablehnen, die Frische des zweiten Faktors selbst (`Auth\StepUp`); ohne sie zeigt sie keine Daten. `AccessProposalsController` unter `vorschlaege` zeigt dem Organisations-Admin (`access.assignments.create` für die ganze Organisation) nur die Vorschläge der eigenen Organisation; fremde und solche der Plattform gibt es für ihn nicht (404). Eingaben stehen nie in der Sitzung oder der Adresse; abgewiesene Versuche stehen mit der Aktion des Pfads im Sicherheitsprotokoll, unter der Organisation der handelnden Person und ohne Ziel. (a) Die Bestätigung mit dem zweiten Faktor nimmt weiterhin das Modul entgegen; ihre Echtheit ist ein Prüfpunkt des Moduls (F129 d). (b) Organisation im Kontext des Plattformbetriebs: entschieden mit E91 a. (c) Beide Seiten zeigen die stabile Referenz des Kontos und die bisherige Rolle; nachgeführt in F65; das Modul schliesst sprechende Kennungen aus (F129 d). (d) Zweiter Faktor auf der Seite «Vorschläge»: entschieden mit E91 b. (e) Abgewiesene Aufrufe: entschieden mit E91 c (F91) | E82, E83, E41, E55, F65, F84, F85; Datenschutzprüfung 18.12.2026 | Im Test |
| F87 | Eingeschränkte Bearbeitung (#318, E84): `Access\AccessManifest` prüft die feste Kombination des Rechts `<ressource>.restrict_processing` (E84 b) und dass ab Werk nur `governance.subject_access` es erhält; `RoleMapping::problems()` gibt es nie `org_admin` oder `ict.system_admin` (E84 f). `Access\ProcessingRestrictions`: `restrict()`, `review()`, `requestLift()`, `confirmLift()`, `rejectLift()` (auch Zurückziehen), `inspect()` mit den Zweckkategorien `lift_review`, `subject_request`, `correction`; `openForAuthority()` und `confirmLiftAsApprovingAuthority()` für E84 h, lokal und mit Ident (E102 e). Jeder Schritt prüft zuerst das Recht und `<ressource>.read` im Geltungsbereich des Datensatzes, dann die Angaben. Der Datensatz wird nur mit seiner technischen ID (UUID oder Zahl) genannt, die Geschäftsnummer enthält mindestens eine Ziffer; Namen verhindert sonst nur der Hinweis. Tabelle `processing_restrictions` (Hilfstabelle; Zeile gelöscht mit dem Aufheben oder mit dem Datensatz, `forgetRecord()`); Ereignisse `ProcessingRestricted`, `ProcessingRestrictionLifted`, `ProcessingRestrictionReviewDue` nur mit IDs; Fehlercode `processing_restricted` (403) für Schreibzugriffe (B13 EB3). Zeitplan: offene Anträge verfallen nach 30 Tagen (03:55), Überprüfung gemeldet am Datum und nach 30 weiteren Tagen ein zweites Mal (07:35). Protokoll `access.processing.*` in der Kategorie `sensitive` (E84 g); wird ein Konto vergessen, verfallen seine offenen Anträge mit Eintrag ohne Konto. Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen». Die offenen Punkte a bis f sind mit Version 1.32 entschieden bzw. umgesetzt; Stand je Punkt im Abschnitt «Entscheide 1.32» (E93, Core #330) | Im Test; c bis e Offen (Core #338, #339) |
| F88 | Fachliche Plattformrolle in der leichten Stufe (#326, E87, E88): `Access\AccessManifest` prüft `functional_platform_roles` (FP1, FP2); `Access\PlatformAssignments::grant()` vergibt ohne zweite Person, `sight()` hält die Sichtung durch den Plattformbetrieb fest, `overview()` nennt `tier` und `sighted` (wer nur vergeben darf, sieht nur die leichte Stufe). Das Plattformrecht der Rechteverwaltung nennt `eduksx.access_platform.grant_ability` (Kontext `platform`, `category: access`, in keiner fachlichen Rolle). «Kontrollrecht» heisst: ein Plattformrecht mit `category: governance`. Ereignis `Access\PlatformRoleGranted` (nur ID). Tabelle `access_platform_assignments` mit `tier` (`standard`, `light`), `sighted_at`, `sighted_by_id`; die Datenbank verlangt die zweite Person weiter für `standard` und verbietet in `light` die Selbstvergabe. Überprüfen, Entsperren und Entziehen einer Rolle der leichten Stufe darf der Plattformbetrieb oder, wer vergeben darf; überprüfen und entsperren nie die Person, die vergeben hat. Offen: (a) Die Meldung (FP6) wirkt nur, wenn das Modul auf `PlatformRoleGranted` hört; der tägliche Lauf meldet ungesichtete Vergaben noch nicht. (b) Die Trennung von Vergabe und Kontrolle stützt sich auf `category: governance`; jedes Leserecht auf das Sicherheitsprotokoll muss so eingestuft sein, Leserechte auf anderem Weg (Datenbank, Befehl, Ident) prüft der Plattformbetrieb organisatorisch. (c) Ob eine Kontoreferenz bei `grant()` ein Servicekonto ist, erkennt der Core nicht; das Modul prüft es vorher (FP8). (d) Bewerbung mit Begründung (FP4) und Verlängerung vor Ablauf fehlen; kein Modul baut eine Bewerbung, bevor die Löschfrist der Begründung und das Protokoll ohne Begründungstext (A16) umgesetzt sind; verlängern heisst bis dahin neu vergeben. (e) Bei höchstens 12 Monaten Gültigkeit fällt die jährliche Überprüfung mit dem Ablauf zusammen. (f) Entzieht der Plattformbetrieb eine Rolle nach einer Beanstandung, prüft er auch die Rolle der Person, die vergeben hat (sonst ist eine sofortige Neuvergabe möglich). (g) Die Kennzeichnung durchläuft im Plattformkontext keinen Freigabeschritt wie R29; sie gilt mit dem Update des Moduls. (h) Auskunft und Löschung je Konto umfassen auch `sighted_by_id` (F84 b) | E87, E88, E41, E82, R6, R45; Datenschutzprüfung 18.12.2026 | Im Test; a–h Offen |
| F89 | Bekanntgaben an Stellen ohne Anmeldung (#317; Abschnitt «Geltungsbereiche und Bedingungen», E81): `Security\Disclosures::record()` hält eine Bekanntgabe vor der Herausgabe als `disclosure.made` fest, mit Kanal (`interface`, `export`), Recht, Modul, Typ der Grundlage (`law`, `order`, `consent`, `contract`), Verweis der Grundlage (Muster `quelle:verweis`, ohne Leerzeichen, nur wenn die Maskierung ihn unverändert lässt), Kategorie der empfangenden Stelle aus festem Katalog (Behörden, Schule, Private; ein Modul ergänzt nur unter `module.<modul>.…`) und den Referenzen der Datensätze (höchstens 100) oder, ohne Referenzen, der Anzahl (mindestens 5). Nie Angaben zur empfangenden Person, kein Freitext; eine Angabe ausserhalb dieser Felder weist das Sicherheitsprotokoll ab, ebenso jeden direkten Eintrag `disclosure.*` ohne diese Prüfung. Scheitert die Übergabe, hält `failed()` das mit Verweis auf den Eintrag fest (`disclosure.failed`). Kategorie `sensitive` (ab Werk 5 Jahre); die Kopie im Anwendungsprotokoll trägt nur Zahlen. Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen». **OFFEN:** (a) Auskunft über Bekanntgaben nach Referenz eines Datensatzes und ihre Einschränkung bei Polizei, KESB oder laufenden Verfahren (Folgenabschätzung O15). (b) Steht die UUID eines vergessenen Kontos in einer Bekanntgabe, wird der Eintrag zur leeren Hülle; Grundlage und Kategorie gehen vor Ablauf verloren (O16). (c) Mindestanzahl 5 einer Zusammenfassung ohne Referenzen ist **ZU PRÜFEN** (O17). (d) Dass Exporte und Schnittstellen den Baustein aufrufen, setzt erst das Manifest mit `audit` durch (Etappe 2c, #157) | Abschnitt «Geltungsbereiche und Bedingungen», E33, E40, E81; Datenschutzprüfung 18.12.2026 | Im Test; a–d Offen |
| F90 | Notfallzugriff im neuen Rollenmodell (#316; R8, E42, E79, E90): `Access\EmergencyGrants::start()` verlangt eine Plattformrolle aus `eduksx.emergency.start_roles` (Recht `access.emergency.start`, ab Werk die Betriebsrolle), nur Personen, frischen zweiten Faktor und aktuellen Sperrstand der Plattform; 1 bis 60 Minuten, Anlass aus festem Satz (`incident`, `outage`, `data_recovery`, `support_request`), Auftragsreferenz ohne Leerzeichen mit mindestens einer Ziffer, keine Verlängerung, je Konto und Organisation höchstens ein laufender Zugriff (eindeutiger Index). Tabelle `access_emergency_grants` (Hilfstabelle); die Auftragsreferenz steht nur dort, nie im Protokoll. `AccessCheck::decideEmergency()` erlaubt nur im Umfang, in der Organisation des Zugriffs, mit frischem zweitem Faktor und mit den Referenzen der Datensätze (auch bei `sensitive`); jede Nutzung steht als `access.emergency_used` mit Recht und Referenzen im Protokoll, ohne Eintrag kein Zugriff (E68). Abgelehnte Nutzungen schreibt die Prüfung nicht. Sperre des Plattformkontos oder Verlust der Startrolle beendet den Zugriff im Minutenlauf oder bei der nächsten Nutzung (Art «entzogen»); ein nur veraltetes Token wird verweigert, ohne zu entziehen. Mehr als 3 Starts je Konto und Organisation in 24 Stunden gehen an ISV und Datenschutz. Ereignis `EmergencyGrantChanged` (Beginn, Ende, Ablauf, Entzug, häufige Starts, überfällige und kritische Sichtung) mit Empfängerrollen; Plattformkonto nur als Kennung, nie Referenz oder Datensätze; im lokalen Betrieb mit nicht besetzten Rollen, und sind weder ISV noch Datenschutz besetzt, geht die Meldung sofort ans Präsidium. Sichtung mit dem neuen Recht `access.emergency.review` (ab Werk ISV und Datenschutz, Kontrollgruppe E47), nie durch das auslösende Konto (auch als Regel der Datenbank), einmalig, Ergebnis `appropriate`, `not_appropriate` oder `unclear`; die beiden letzten gehen ans Präsidium mit Hinweis auf einen Halt (E76). Überfällige Sichtung wird täglich einmal ans Präsidium gemeldet; sichten geht auch danach. Protokoll `access.emergency_*` in der Kategorie `emergency` (5 Jahre); die Zeile wird 5 Jahre nach Ende gelöscht, wenn gesichtet oder gemeldet und kein Halt der Organisation läuft. Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen». **OFFEN:** (a) Ersatz, wenn das Präsidium nicht besetzt ist (Stellvertretung); mit Ident kennt der Core die Besetzung nicht, die Pflicht liegt beim Modul. (b) Optionaler Geltungsbereich im Umfang (z. B. Klasse) und verbindliche Namensregel für Exporte im Manifest. (c) `access.emergency.review` nie zusammen mit Vergaberechten auch in eigenen Rollen der Schule (R25, E47). (d) Befristung des alten Notfallzugriffs mit Datum und Ausschluss, dass ein Konto beide Wege nutzt (E90 c, O7). (e) Mit Ident prüft das Modul das Recht zur Sichtung und übergibt `$authorized`; ob der Core einen Nachweis oder einen frischen zweiten Faktor verlangt, ist zu entscheiden. (f) Zustellung der Meldungen und deren Protokoll liegen beim Modul; ein Zustellfehler steht als `access.emergency_notice_failed` im Protokoll. (g) Halte gelten je Organisation, nicht je Zugriff. (h) Seite für die Sichtung in der Rechteverwaltung fehlt | R8, E42, E47, E68, E76, E79, E90; Datenschutzprüfung 18.12.2026 | Im Test; a–h Offen |
| F91 | Seite «Plattformbetrieb» ohne Organisation, zusammengefasste Ablehnungen (#334, E91): `AccessAdmin::account()` liefert das handelnde Konto auch ohne Organisation; das Modul darf sie in `AccessAdmin::using()` leer lassen, `context()` verlangt sie für alle anderen Seiten weiterhin. `AccessAudit::deniedOnce()` schreibt die erste Ablehnung (Aktion, Akteur, Grund) eines Zeitfensters sofort und zählt Wiederholungen; den Abschluss schreibt `flushDenied()` (täglicher Befehl) oder die nächste Ablehnung nach Ablauf, unter derselben Aktion mit `repeated` und `window_from`. Genutzt für Ablehnungen von `Access\PlatformAssignments` ohne Ziel und auf der Seite; Ablehnungen mit Ziel stehen immer einzeln. Der Schlüssel des Zählers ist ein Hash; wird ein Konto vergessen, verfallen seine Zähler in jedem Prozess (`SecurityLog::forgetting()`, im ServiceProvider registriert); scheitert der erste Eintrag, verfällt das Fenster. Die Einträge der Plattform tragen keine Organisation. (a) Die Anzahl der Wiederholungen wird erst beim Abschluss des Fensters sichtbar und geht mit dem Cache verloren, nie die erste Ablehnung; die Meldung ab einer Schwelle ist mit F141 g umgesetzt (#298). (b) Die Zähler teilen die Obergrenze von 5000 offenen Zählern mit den Zugriffsentscheiden; darüber steht jede Ablehnung einzeln (bestätigt, F129 e). (c) Ein fehlender zweiter Faktor wird je Aktion über verschiedene Ziele hinweg zusammengefasst; das Ziel steht dann nicht im Eintrag (bestätigt, F129 e) | E91, E41, E82, R45, F81 d, F86; Datenschutzprüfung 18.12.2026 | Im Test; Schwelle zu a Offen (#298) |
| F96 | Sicherheitsprotokoll der Plattform (#343; RO16 PP1–PP12, E41, E47, R45): Klasse `Access\PlatformAudit`. (1) Feste Rechte `access.platform_audit.read` (Liste), `.disclose` (Auskunft an die betroffene Person) und `.export`; sie stehen nicht im Manifest, weil Namen dort `<ressource>.<aktion>` lauten, sondern der Core prüft sie selbst (`AccessCheck::decidePlatformAudit()`: nur Personen, aktueller Sperrstand, frischer zweiter Faktor, nur Modus `platform` oder `hybrid`, immer im Protokoll). Definiert ein Modul diese Namen oder die Rolle selbst, meldet `AccessManifest::problems()` einen Fehler. (2) Eigene Plattformrolle `platform_information_security` («Informationssicherheit der Plattform») mit genau diesen Rechten, immer Standardstufe (Antrag und zweite Person, E41); wer sie hat, darf keine Rollen vergeben (E47). (3) Jede Abfrage verlangt einen Zweck (`incident`, `subject_access`, `supervision`) und eine Geschäftsnummer nach dem Muster der Auftragsreferenz (ohne Leerzeichen, mit Ziffer, höchstens 50 Zeichen, nie Namen); beide stehen im Protokolleintrag der Abfrage, ungültige Werte nie. (4) Liste und Export nur ohne Organisation; Filter nur Aktion, Ergebnis, Zeitraum (keine Suche nach Personen); Angaben nur aus einer festen Liste, Werte nur Ja/Nein, Zahl, UUID oder Code; Kennungen ohne UUID (z. B. Anmeldename) erscheinen nicht, `reason` nur bei Einträgen `access.audit.*`. (5) Funktionstrennung: Betriebsrolle und Rolle (2) schliessen sich gegenseitig aus, auch bis 12 Monate nach Ende (Karenz je Konto), geprüft bei Antrag, Bestätigung, Einrichtung der Betriebsrolle und bei jedem Zugriff. (6) Auskunft zu zweit (nur wenn niemand die Rolle (2) wirksam hat): eine Person des Betriebs legt einen Vorgang an, eine zweite bestätigt (beide frischer zweiter Faktor, nie dieselbe Person); Hilfstabelle `access_platform_audit_requests`, kein Freitext, die Zeile wird bei Bestätigung, Ablehnung oder nach 24 Stunden gelöscht (stündlicher Lauf); Protokoll `access.audit.disclosure_*` mit Frist `sensitive`. (7) Nach jedem Export und jeder Auskunft Ereignis `PlatformAuditReported` (Art, Zweck, Anzahl) ohne Konto, Person oder Geschäftsnummer; `PlatformAudit::accesses()` zählt je Art und Zweck für die Überprüfung. (8) Ein abgelehnter Entscheid mit ungültiger Organisation steht ohne Organisation mit `organization_invalid: true`, der Wert nie. (9) Die Auskunft enthält die Einträge zu den Plattformrollen des Kontos (Ziel `platform_assignment`); `complete` ist falsch, wenn die Frist der Zuweisungen kürzer ist als die Frist `roles`. (10) Schalter `eduksx.access_platform.audit_enabled` (`EDUKSX_PLATFORM_AUDIT_ENABLED`), ab Werk aus: Ohne ihn weist der Core Liste, Auskunft, Export und Auskunft zu zweit ab; die Systemprüfung `platform_audit` meldet fehlenden Empfänger des Ereignisses, offene Vorgänge und den Zustand. Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen» (Plan G1–G9, Code H1–H3). **OFFEN:** (a) Klärung vor dem Einschalten (PP12); bis dahin gibt die Schule Auskunft auf ihrem Weg. (b) Mit Ident setzt Ident die Karenz bei der Vergabe durch (PP10); der Core kennt dann nur das Token. (c) Karenz gilt je Konto, nicht je Person; eine Person mit zwei Konten bestätigt der Betrieb organisatorisch (Folgenabschätzung O24). (d) Frist der Exportdatei beim Modul (PP11). (e) Empfänger der Meldung neben dem Betrieb («auftraggebende Stelle») ZU PRÜFEN. (f) Dauer der Karenz 12 Monate ZU PRÜFEN (#22, Frage 21) | RO16 PP1–PP12, E41, E47, R45; Datenschutzprüfung 18.12.2026 | Im Test; a–f Offen |
| F98 | Claims aus dem Token von Ident (#221; R7, R18, R38, E52–E56): Anbieterart `ident` (`Federation\ProviderKind::Ident`), höchstens ein solcher Anbieter je Installation, verlangt `offline_access`; nur diese Art erhält ein Refresh-Token. Nach der Anmeldung hält `Access\IdentClaims` einen Zustand im Cache, AES-256-GCM-verschlüsselt mit einem Schlüssel aus APP_KEY und einem zufälligen Griff (HKDF-SHA256, 256 Bit); in der Sitzung steht nur der Griff, neu bei Anmeldung, Step-up und Erneuerung. Der Zustand enthält nur Anbieter, Konto, die Claims `iss`, `sub`, `aud`, `azp`, `exp`, `iat`, `sid`, `auth_time`, `eduksx_roles`, `eduksx_platform`, vom Faktor des Anbieters nur das Ergebnis (`amr` = `mfa`, #402), das Refresh-Token und den Hash der Nonce; kein Access-Token, kein `eduksx_orgs`, Profilangaben nie. Je Anfrage (Middleware `eduksx.ident-claims`) liest `RoleClaim::read()` bzw. `PlatformClaim` die Claims und gibt sie über `AccessGates::registerFromRequest()` an die Prüfung. Erneuerung über das Refresh-Token 30 Sekunden vor Ablauf (R18: Token höchstens 5 Minuten) und bei abweichender Konfigurationsversion (E56, höchstens einmal je Minute), nur bei aktuellem Sperrstand (R38); ist er veraltet oder schlägt die Erneuerung fehl, gilt der Zustand nicht mehr und privilegierte Rechte werden verweigert (`state_stale`, `refresh_failed`). Abweichendes Subjekt oder abweichende Organisation beim Erneuern beendet die Sitzung. Bei Step-up und neuer Anmeldung widerruft der Core das bisherige Refresh-Token (RFC 7009), bei der Erneuerung ersetzt es die Rotation des Anbieters; ein neues, das er nach gescheiterter Bestätigung, Anmeldung oder Erneuerung nicht behält, ebenso (#405), auch aus einer Antwort ohne ID-Token oder wenn die Sitzung während der Erneuerung endet (#409). Step-up (R7) beim Anbieter über `GET {präfix}/{anbieter}/bestaetigen` mit `prompt=login`, `max_age=0`; gilt nur bei gleichem Subjekt und gleicher Organisation, mit `mfa` in `amr` (seit #402; Zitadel liefert kein `acr`) und `auth_time` nicht vor dem Start (60 s Toleranz); ohne `second_factor` beim Anbieter gibt der Core den Faktor nicht an die Prüfung weiter. Gelöscht wird der Zustand bei Abmeldung, Ablauf der Sitzung, Fehler, Sperre und Löschung des Kontos (Ereignisse von Ident) und Löschung der Organisation, das Refresh-Token wird dabei beim Anbieter widerrufen, ausser bei Ereignissen von Ident (dort ohne Griff nicht lesbar; die Ungültigkeit ist Sache von Ident, P221-9 offen, #409); Lebensdauer höchstens 12 Stunden. Protokoll nur mit festen Codes (`claims.discarded`, `step_up.succeeded`, `step_up.failed`), ohne Subjekt, Organisation oder Token; Subjekt und Organisation im Index nur als HMAC. Test-Anbieter `Testing\FakeIdent` nur in Tests. Datenschutzprüfung vom 18.12.2026: «unbedenklich mit Auflagen» (P221-1–P221-14, `docs/PLAN-OIDC-CLIENT-2026-12.md` §10). **OFFEN:** (a) Lebensdauer des Refresh-Tokens höchstens so lang wie die Sitzung, Rotation und Ungültigkeit bei Sperre legt Ident fest (Ident #36, P221-9). (b) Jedes Modul nennt den Cache-Speicher des Zustands in seinem eigenen Datenschutzdokument (P221-7). (c) `membership.removed_by_ident` löscht den Zustand nicht; die Rolle fällt mit der nächsten Erneuerung weg (spätestens nach 5 Minuten). (d) Ende-zu-Ende-Test mit Ident erst mit Ident #36 (PR 104) und Zitadel auf test | R7, R18, R38, E52–E56; PLAN-OIDC P3a; Datenschutzprüfung 18.12.2026 | Im Test; a–d Offen |

## Entscheide 1.50

Zugangsrolle ausdrücklich gekennzeichnet (Core #493). Grundlage ist die Präzisierung von GR1 in EduKSX-Architektur `docs/KONZEPT-ROLLEN.md`
§8j vom 23.12.2026 (#361); Freigabe der Umsetzung per Kachel am 23.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E114 | Zugangsrolle ist nur die Modulrolle, die das Manifest mit `access_role` kennzeichnet. «Ohne Rechte» ist ihre Eigenschaft, kein Erkennungsmerkmal. Ohne die Angabe führt das Modul keine. Ersetzt die Erkennung aus F111 a | Im Test (Core #493) |
| F114 a | **Prüfung:** Die Angabe nennt genau eine Modulrolle ohne Rechte, nicht in einem Modul der Plattform und nur an Funktionsrollen der Gruppe `staff`. Jede andere Modulrolle ohne Rechte ist nur an Funktionsrollen unter `governance.*` zulässig, im Manifest wie in der Zuordnung einer Schule; eine an keine Funktionsrolle gehängte ist ein Fehler | Im Test (Core #493) |
| F114 c | **Konto (GR1, GR5):** Rollen ohne Rechte ausser der Zugangsrolle begründen für sich kein Konto: Nennt das Token nur solche (`ModuleAssignment::$opensAccount` falsch), entsteht keines; ein bestehendes meldet sich damit an | Im Test (Core #493) |
| F114 b | **Bestehende Stände:** Geprüft wird das Manifest des Moduls und jede neue Zuordnung. Eine früher freigegebene Fassung oder veröffentlichte Zuordnung bleibt gültig; ihre Rechte wirken weiter (F111 b) | Im Test (Core #493) |

## Entscheide 1.51

Sperre auch für die gelöste Identität (Core #497). Grundlage sind EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` VK4, VK5, VK14 a bis d,
`docs/KONZEPT-ROLLEN.md` GR5 und GR11 und `docs/KONZEPT-BESTANDSABGLEICH.md` BA17 vom 23.12.2026 (#375 bis #377); Freigabe der
Umsetzung per Kachel am 23.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E115 | Löst die Kontoverwaltung, eine Änderung am Konto oder der Bestandsabgleich die Verknüpfung eines Kontos, entsteht für diese Identität bis zur Freigabe kein neues Konto. Die Person sieht dieselbe Meldung wie bei OA8 | Im Test (Core #497) |
| F115 a | **Verweis:** HMAC über Aussteller und Subjekt mit eigenem Schlüssel, in keinem Protokoll. Gelöscht mit der genutzten Freigabe oder dem Konto, spätestens 12 Monate nach dem Lösen (Frist ZU PRÜFEN); die Sperre des Kontos selbst bleibt. Seit 1.52 verbraucht nur die Verknüpfung mit dem bisherigen Konto die Freigabe (E116) | Im Test (Core #497) |
| F115 b | **Nach der Freigabe:** ersetzt durch E116 (bisher wählte die Person auf der Hinweisseite zwischen dem neuen und dem bisherigen Konto) | Im Test (Core #497) |
| F115 c | **Anlässe (VK14):** zusätzlich `password_login` (Geschäftsnummer Pflicht), `kept` und die Anlässe der Registry. Wer auslöst, gibt nicht selbst frei; beim Bestandsabgleich, wer einen gehaltenen Lauf freigegeben hat, während das Lösen schon angekündigt war; zählt der Vermerk für die Notbremse neu, gilt die Bestätigung nicht mehr; beginnt nur die Frist neu (Wiederherstellung, Stand-Kennung), bleibt sie vermerkt (#517). `kept` steht auch ohne Verknüpfung im Protokoll | Im Test (Core #497) |
| F115 d | **Kontoverwaltung (VK5):** Ohne anderen zulässigen Anmeldeweg löst sie nicht direkt; ausgenommen sind ruhende Konten, bei denen das Lösen klärt, wem das Konto gehört (VK8, VK10). Löst sie dort eine von mehreren Verknüpfungen, kann die Identität einer anderen Person gehören; sie ist nicht gesperrt (VK4 c) | Im Test (Core #497) |
| F115 e | **Zurückspielen einer Sicherung:** Die Frist zählt ab dem Lösen. Das Ruheregister führt nie die Kennung einer Identität; unter Umständen gilt danach nur die Sperre des Kontos | Im Test (Core #497) |
| F115 f | **Angekündigtes Lösen (BA17):** Bis dahin meldet sich über Ident nur an, wer wieder eine Rolle hat. Der Abgleich je Konto verlangt `ManagesIdentityLinks`, weil sonst niemand freigeben könnte | Im Test (Core #497) |

## Entscheide 1.52

Nach der Freigabe nur das bisherige Konto (Core #497). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` VK4 a bis c, Nachtrag
vom 23.12.2026 (#380), entschieden per Kachel am selben Tag.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E116 | Hat die Kontoverwaltung die neue Verknüpfung freigegeben, verknüpft die Person nur mit dem bisherigen Konto. Eine Wahl zwischen bisherigem und neuem Konto gibt es nicht, auch nicht auf der Hinweisseite. Ein neues entsteht erst, wenn das bisherige gelöscht oder der Verweis abgelaufen ist | Im Test (Core #497) |
| F116 a | **Anderes bestehendes Konto:** Solange die Sperre besteht, wird auch die Verknüpfung mit einem anderen Konto abgewiesen, vor und nach der Freigabe (`identity_blocked`). Ausnahme seit 1.53: das andere Konto nach VK4 d (F117 d) | Im Test (Core #497) |
| F116 b | **Konto ohne eigenes Anmeldemittel (VK4 b):** Bestätigung oder neues Konto durch eine zweite Person der Kontoverwaltung siehe E117 | Im Test (Core #500) |

## Entscheide 1.53

Zugang nach der Freigabe über die Kontoverwaltung (Core #500). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` VK4 b und d vom
23.12.2026 (#380, #382); Freigabe der Umsetzung per Kachel am selben Tag.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E117 | Kann eine Person ihr bisheriges Konto nicht selbst bestätigen, fordert sie nach der Anmeldung über Ident einen Code an und nennt ihn der Kontoverwaltung. Eine weitere Person dort bestätigt damit das bisherige Konto oder gibt ausdrücklich ein neues frei. Wirksam wird das mit der nächsten Anmeldung derselben Identität | Im Test (Core #500) |
| F117 a | **Wer entscheidet:** frischer Faktor, Recht zur Kontoverwaltung, nie am eigenen Konto und nie, wer gelöst, den Anlass ausgelöst, das Lösen durch den Abgleich bestätigt oder die Freigabe erteilt hat. Ist nicht bekannt, wer gelöst hat (Sperren von vor #500 und aus dem Ruheregister), entscheidet niemand | Im Test (Core #500) |
| F117 b | **Anfrage:** nur HMAC-Werte von Identität und Code, höchstens 7 Tage und nie länger als die Freigabe. Ein neues Lösen oder eine neue Freigabe hebt einen früheren Entscheid auf. Kommt die Anfrage nicht von der gelösten Identität, etwa nach einem neuen Konto in Ident, sieht die Kontoverwaltung das und bestätigt es ausdrücklich | Im Test (Core #500) |
| F117 c | **Neues Konto:** Das bisherige bleibt gesperrt, und das Modul gibt es beim Anlegen in Prüfung und Löschung (`RetiresAccounts`); sonst entsteht kein neues. Rechte gehen nicht über | Im Test (Core #500) |
| F117 d | **Falsch verknüpftes Konto (VK4 d):** Die erste Person nennt bei der Freigabe das richtige Konto, die zweite stimmt genau diesem zu, die Person bestätigt es selbst. Das Modul prüft Organisation und Zustand (`RedirectsLinks`), der Core alles Übrige, bei jedem Schritt erneut. Verfällt die Freigabe, entfallen Angabe des Zielkontos und Zustimmung; die Sperre der Identität bleibt nach VK4 (Auslegung mit EduKSX-Architektur vom 23.12.2026) | Im Test (Core #500) |
| F117 e | **Protokoll zu zwei Konten:** je Konto ein eigener Eintrag mit gemeinsamer Vorgangsnummer. So nennt die Auskunft nur das eigene Konto, und das Löschen eines Kontos wirkt auf seine Einträge | Im Test (Core #500) |
| F117 f | **Nur ohne eigenes Anmeldemittel:** Hat das bisherige Konto eines, weist der Core die Bestätigung durch die Kontoverwaltung ab; die Person bestätigt selbst. Ein neues Konto lässt sich auch dann freigeben. Auslegung von VK4 b mit EduKSX-Architektur vom 23.12.2026 | Im Test (Core #500) |

## Entscheide 1.54

Dienste mit Token von Ident (Core #445, #446, #449, #454). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8i (RO26, DT1 bis DT8),
beschlossen per Kachel vom 22.12.2026. Umgesetzt nach dem Auftrag von Markus vom 23.12.2026 («alles selber entscheiden»); die Punkte F118 b, d
und e hat der Core danach selbst festgelegt.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E118 | Ein Dienst mit Token von Ident erhält einzelne Scopes statt einer Modul- oder Plattformrolle, nie beides. Zulässig sind nur Scopes aus dem Steckbrief, deren Rechte im Manifest Dienste zulassen, nie `sensitive`, `elevated`, Freigabe oder `system`. Jede Vergabe ist befristet: höchstens 12 Monate, im Plattformkontext 90 Tage; das ersetzt dort für Dienste die halbjährliche Überprüfung (E41). Eine Verlängerung ist ein neuer Antrag mit zweiter Person. Vergabe und Frist führt Ident | Im Test (Core #449) |
| F118 a | **Form des Tokens (DT1):** genau ein Kontext, `actor` = `service`, `modules` leer. Im Kontext einer Organisation nennt `eduksx_orgs` genau diese, im Plattformkontext keine. Mit Name, E-Mail-Adresse, Sprache oder `amr` gilt das Token nicht | Im Test (Core #449) |
| F118 b | **Organisationen der Instanz:** Ein Token gilt nur für eine Organisation, die die Instanz nennt (`organizations`) oder das Modul bestimmt (`IdentServiceTokens::organizationsUsing()`). Ohne Angabe gilt keines; der Plattformkontext braucht einen eigenen Schalter (`platform`). Die Antwort ist dieselbe wie bei jedem ungültigen Token | Im Test (Core #445) |
| F118 c | **Sperrstand (DT7):** Eine Sperre des Dienstes oder des Moduls gilt sofort. Ist der Stand veraltet (R38), unbekannt oder ausgeschaltet, gibt es keinen Zugang (`503`), strenger als bei Personen, weil ein Dienst keine laufende Arbeit einer Person unterbricht. Kein Abgleich der Konfigurationsversion aus dem Token (E56): Der Scope nennt das Recht direkt. Der erste Aufruf für eine zulässige, noch unbekannte Organisation nimmt sie in den Abgleich auf, mit denselben Folgen wie die erste Anmeldung einer Person (F108) | Im Test (Core #454) |
| F118 d | **Protokoll (E33, E47):** Jeder zugelassene Zugriff mit einem Fachrecht ist ein eigener Eintrag in `service_account_audit` mit Dienst, Organisation, Scope und Zeitpunkt, geschrieben vor der Antwort. Technische Zugriffe stehen einmal je Dienst, Organisation und Stunde. Architektur DT7 nennt dafür das Sicherheitsprotokoll; der Core führt die Einträge im Protokoll der Servicekonten, das keine Personen nennt, aber auch keinen Halt kennt. Nachtrag in EduKSX-Architektur OFFEN. Das gilt für Dienste mit Token von Ident und für Servicekonten gleich. Technisch ist ein Scope nur, wenn alle seine Rechte im Manifest `category: technical` haben und weder `sensitive` noch `elevated` noch `audit`; ohne Manifest nennt sie das Modul (`technical_scopes`). Im Zweifel gilt er als Fachrecht. Nie Token, Adresse, Pfad oder Inhalte | Im Test (Core #446) |
| F118 e | **Frist der Zugriffe:** 12 Monate, mit einem besonders schützenswerten Recht (`sensitive`) 5 Jahre, wie im Sicherheitsprotokoll (E40, E81); danach entfernt sie der tägliche Lauf. Einträge zur Verwaltung, abgewiesene Aufrufe von Servicekonten und eigene Einträge des Moduls löscht der Core nicht | Im Test (Core #446) |
| F118 f | **Weiterhin Aufgabe des Moduls:** den Datensatz gegen `ServiceCaller::$organizationId` prüfen. Der Core lässt nur zu, für welche Organisation der Dienst überhaupt anfragt | Im Test (Core #445) |

## Entscheide 1.55

Rechteübersicht der Person (Core #506). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8l (RO29, RU1 bis RU8), beschlossen per
Kachel vom 23.12.2026. Die Punkte F119 b bis g hat der Core bei der Umsetzung festgelegt.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E119 | Jedes Modul zeigt der angemeldeten Person ihre Rollen mit den wirksamen Rechten, getrennt davon ruhende, abgelaufene und noch nicht gültige lokale Rollen, und Mitarbeitenden ausgegraut die Rollen, die das Manifest mit `overview_roles` kennzeichnet. Der Core rechnet (`RightsOverview`), das Modul liefert nur Texte (`DescribesRights`), die Darstellung kommt aus EduKSX-UI | Im Test (Core #506) |
| F119 a | **Grenzen (RU7):** keine Angabe von aussen; Konto und Claims stammen aus der Sitzung und den Quellen der Gates. Nicht für Gäste, Servicekonten und Anfragen ohne Sitzung. 60 Aufrufe je Konto und Minute; die Überschreitung steht einmal je Minute im Sicherheitsprotokoll (`access.overview.limited`), der gewöhnliche Aufruf nie | Im Test (Core #506) |
| F119 b | **Wirksame Rechte:** dieselben Bedingungen wie bei der Prüfung (freigegebener Stand, Sperrstand, Vererbung, Delegation, Geltungsbereich, Grundrecht bei erhöhtem Schutz). Der zweite Faktor gilt wie bei `AccessGates::shows()` als bestätigt, weil ihn erst die Aktion verlangt | Im Test (Core #506) |
| F119 c | **Beginn einer Rolle aus Ident:** bleibt leer. `valid_from` im Token dient nur der Wartefrist und nennt höchstens den Tag vor 30 Tagen (MX22); als «gültig ab» wäre er falsch | Im Test (Core #506) |
| F119 d | **Sperren nennt die Übersicht nie (RU3):** Eine gesperrte Rolle fehlt bei den eigenen und auch bei den ausgegrauten Rollen; dass eine früher gezeigte Rolle fehlt, bleibt sichtbar. Ausgegraute Rollen und nicht wirksame Einträge hängen nicht von der Sperre ab, sonst wäre sie daran erkennbar. Anträge erscheinen nicht | Im Test (Core #506) |
| F119 e | **Mitarbeitende (RU5):** Der Core erkennt sie an der Funktionsrolle eines geltenden Eintrags (Gruppe `staff`), bei eigenen Rollen einer Schule in Ident am Bereich im Schlüssel. Nicht dazu gehören Behörden, Governance und `org_admin` ohne weitere Funktion | Im Test (Core #506) |
| F119 f | **Vergebbar:** Ausgegraut erscheint eine Rolle nur, wenn eine Funktionsrolle sie erhält und mindestens ein Recht freigegeben ist. Die angepasste Zuordnung in Ident kennt der Core nicht; dort gilt die Vorlage des Manifests. Eine ruhende oder abgelaufene Rolle kann zugleich ausgegraut stehen: Die Person hat sie nicht mehr, und die Stelle kann sie neu vergeben | Im Test (Core #506) |
| F119 g | **Version des Manifests:** `overview_roles` zählt weder zum freigegebenen Stand noch zum Fingerabdruck; eine Änderung der Liste verlangt keine neue Freigabe. Das Modul nennt sie in seinen Änderungshinweisen | Im Test (Core #506) |
| F119 h | **Ruhen nach dem Zurückspielen:** Das Ruheregister nennt keinen Grund; die Übersicht leitet ihn aus dem heutigen Stand ab (verknüpft, von Ident geführt, sonst Übergangsfrist abgelaufen) | Im Test (Core #506) |
| F119 i | **Rolle ohne wirksames Recht:** steht mit leerer Liste, etwa bei veraltetem Sperrstand oder vor der Freigabe der Rechte. So bleibt erkennbar, dass die Rolle besteht, ohne ein Recht zu versprechen | Im Test (Core #506) |

## Entscheide 1.56

Einstieg in die Rechteverwaltung und leichte Stufe auf der Seite «Plattformbetrieb» (Core #507). Die Regeln der leichten Stufe bleiben
unverändert (E87, E88; EduKSX-Architektur RO13); neu ist nur, dass die Oberfläche sie anbietet.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E120 | `/rechte` führt auf die erste Seite, die das Konto öffnen darf; ohne jedes Recht bleibt es bei 403. «Plattformbetrieb» öffnet auch, wer das Plattformrecht der Rechteverwaltung hat (`grant_ability`), und zeigt dann nur fachliche Plattformrollen | Im Test (Core #507) |
| F120 a | **Schritte ohne Betriebsrolle:** vergeben, überprüfen, wieder aufnehmen, entziehen und eine ruhende Rolle neu vergeben, je nur bei der leichten Stufe und mit frischem zweitem Faktor. Wer vergeben hat, überprüft und entsperrt nicht selbst (FP5) | Im Test (Core #507) |
| F120 b | **Plattformbetrieb:** bestätigt auf der Seite, dass er eine Vergabe gesichtet hat (FP6). Vergeben in der leichten Stufe kann er nur mit dem Recht dazu | Im Test (Core #507) |
| F120 c | **Mit Ident:** Es zählen dieselben Rollen wie bisher (MX8, MX11): in einer Sitzung über Ident die aus dem Token. In einer lokalen Sitzung neben Ident öffnet die Seite für die leichte Stufe nicht | Im Test (Core #507) |

## Entscheide 1.57

Rollen im Modul vergeben, gespeichert in Ident (Core #509). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8m (VM1 bis VM23), beschlossen per
Kachel vom 23.12.2026; VM22 und VM23 sind dort noch zu bestätigen. Die Punkte F121 b bis i hat der Core bei der Umsetzung festgelegt.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E121 | Das Manifest nennt mit `assignable_roles` freiwillig die Modulrollen, die eine Schule für die Vergabe im Modul freigeben kann. Der Core bringt die Seite «Rollen vergeben» mit (`ModuleRoles`, `rechte/rollen-vergeben`): geben, entziehen, aussetzen, Aussetzung aufheben. Entschieden, bestätigt und gespeichert wird jeder Schritt in Ident; lokale Zuweisungen bleiben, wie sie sind | Im Test (Core #509) |
| F121 a | **Manifest (VM3, VM18, VM19):** nur Rollen mit dem Geltungsbereich der Organisation, keine der nach RU5 ausgeschlossenen, keine mit `sensitive` oder erhöhtem Schutz. Der Schlüssel zählt zum Fingerabdruck. Vergebbar ist eine Rolle erst, wenn sie auch in `released.assignable_roles` steht; entfernt wirkt sofort | Im Test (Core #509) |
| F121 b | **Recht (VM4, VM22 b):** Der Core kennt es nicht und leitet aus der Antwort von Ident nie eines ab. Darum sieht den Einstieg, wer eine Sitzung über Ident hat; ob die Person vergeben darf, sagt die Seite. Nie in einer lokalen Sitzung, mit einem Notfallkonto oder an der eigenen Person | Im Test (Core #509) |
| F121 c | **Modulzuweisung im Token (VM20):** gilt bei Rechten wie jede andere, gibt aber keine Befugnis in der Rechteverwaltung und zählt nicht als Funktion der Mitarbeitenden (F119 e). Kommt eine Rolle aus Funktion und Modul, nennt die Rechteübersicht die Funktion | Im Test (Core #509) |
| F121 d | **Ausgesetzte Rollen (VM11, VM21):** kein Recht. Mit lauter ausgesetzten Rollen bleibt die Anmeldung möglich, ein neues Konto entsteht nicht. Steht eine Rolle zugleich als Eintrag, gilt der Eintrag; gemeldet wird das im Betriebsprotokoll nur mit dem Modul. Eine Aussetzung ist eine Sperre mit Ende, kein frei konfigurierbares Verbot (R2) | Im Test (Core #509) |
| F121 e | **Abfrage (VM8, VM22 k):** nur Konten, die das Modul nennt, höchstens 100 je Abfrage und 30 Abfragen je Konto und Minute; nichts davon wird gespeichert. Antwortet Ident mit 403, erneuert der Core das Token einmal, höchstens einmal je Minute, und fragt einmal nochmals. Scheitert die Erneuerung bei Ident, enden die Rechte wie bei jeder anderen Erneuerung. Eine Antwort mit unerwarteter Form gilt ganz nicht | Im Test (Core #509) |
| F121 f | **Weiterleitung:** nur zu Ident selbst (gleicher Host, `https`). Den Ausgang zeigt nur die Sitzung, die den Schritt angestossen hat, und nur einmal | Im Test (Core #509) |
| F121 g | **Protokoll (VM14):** `access.module_role.started` und `access.module_role.finished` mit handelndem Konto, Art des Schritts, Ergebnis und Referenz in Ident; nie die betroffene Person, die Rolle oder der Grund. Die Suche steht nie in der Adresse | Im Test (Core #509) |
| F121 h | **Entzug (VM22 h):** Meldet Ident eine Kennung als entzogen, endet nur diese Zuweisung. Das Konto ruht deswegen nicht und wird nicht gesperrt; das nächste Token führt die übrigen Rollen unter neuer Kennung | Im Test (Core #509) |
| F121 i | **Herkunftsabfrage (VM23 a):** Für eine Modulzuweisung nennt Ident keine Funktionsrolle. Der Core nimmt die Antwort nur an, wenn sie zur Art des Eintrags im Token passt, und hält sie nie vor | Im Test (Core #509) |
| F121 j | **Offen:** Stelle «Verwaltung des Moduls» neben der Rechteverwaltung in der Rechteübersicht (RU6, braucht ein Feld in EduKSX-UI); eigener frischer zweiter Faktor für die Ansicht (heute verlangt ihn erst der Schritt in Ident) | Offen |

## Entscheide 1.58

Benutzerverwaltung (Core #95). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3c (ZF1 bis ZF7), §3d (PP6, PP-O5) und §5. Die Punkte
F122 b bis h hat der Core bei der Umsetzung und nach der Datenschutzprüfung festgelegt; bestätigt per Kachel vom 25.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E122 | Drei Rechte in der Organisation: `accounts.view` (feste Feldliste), `accounts.lock` (sperren, entsperren) und `accounts.reset_factor` (zweiten Faktor zurücksetzen, als zweite Person bestätigen). Alle sind privilegiert; das Modul nennt sie in seinem Manifest. Ergänzt E100 und erledigt F99 c | Im Test (Core #95) |
| F122 a | **Zweite Person (PP6):** nur bei privilegierten Konten, Antrag 7 Tage. Beim Bestätigen gelten alle Regeln nochmals, und die erste Person muss das Recht noch haben. Wird sie gesperrt, verfallen ihre Vorgänge | Im Test (Core #95) |
| F122 b | *(seit 0.15.0 gilt F137.)* **Rang (ZF2):** Zurücksetzen nur bei weniger Rechten, sperren auch bei gleich vielen. Nie das eigene Konto, ein Notfallkonto oder das letzte Konto der Verwaltung | Im Test (Core #95) |
| F122 c | **Kein Umweg:** Bis die Person den neuen Faktor über den Link eingerichtet hat, öffnet das Passwort allein keine Sitzung, auch nach Verfall des Links (`mustUseLink()`). Wird das Konto nach dem Zurücksetzen privilegiert, gilt der Link ohne zweite Person nicht | Im Test (Core #95) |
| F122 d | **Postfach nie allein:** Link und Passwort oder Link und persönlich übergebener Code. Nach einem Zurücksetzen des Passworts per Mail geht es 7 Tage nur mit Code, nach einer fremden Änderung der Adresse 7 Tage gar nicht | Im Test (Core #95) |
| F122 e | **Protokoll:** `accounts.*` mit handelndem und betroffenem Konto, Vorgang und Grundschlüssel; 1 Jahr. Ohne Protokoll kein Zurücksetzen und kein Entsperren; Sperren geht immer | Im Test (Core #95) |
| F122 f | **Sperrgrund:** vier feste Schlüssel, kein Freitext; sichtbar nur mit `accounts.lock` | Im Test (Core #95) |
| F122 g | **Begrenzung (ZF7):** höchstens fünf Vorgänge je handelnder Person in 24 Stunden, auch als zweite Person | Im Test (Core #95) |
| F122 h | **Auf dem Server (ZF2):** `eduksx:zweiter-faktor` für Konten, die sich in der Benutzerverwaltung nicht zurücksetzen lassen (F137 g); schriftlicher Auftrag, immer mit Code; seit F136 mit zweiter Person | Im Test (Core #95, #555) |

## Entscheide 1.59

Übertritt (Core #527). Grundlage ist EduKSX-Architektur `docs/KONZEPT-IDENT.md` §3d (I19, UT1 bis UT13), beschlossen per Kachel vom
24.12.2026. Der Core legte im Übertritt nie Zuweisungen von selbst an; am Code kommt nur der Geltungsbereich für Fall C dazu.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E123 | Im Fall A entstehen Zuweisungen nicht mehr automatisch: Die Registry schlägt vor, die Rechteverwaltung der Schule bestätigt (UT5). Führung, Meldung und Ende richten sich nach UT1, UT3 und UT8 | Im Test (Core #527) |
| F123 | **Geltungsbereich im Fall C (UT7, Architektur #427):** eigener Typ `transition_case` mit zufälliger Kennung. Kein anderer Typ schliesst ihn ein, auch `transition` nicht: Zugriff gibt nur die Zuweisung für genau diesen Schulwechsel. Die Kennung ist ein Pseudonym; keine Seite der Rechteverwaltung zeigt sie oder stellt sie zur Wahl, ein Enddatum ist Pflicht. Der Zugang ohne Konto bleibt an `pupil` oder `transition_class` gebunden (R13) | Im Test (Core #527) |

## Entscheide 1.60

Zwei Lücken aus der Übernahme von 0.13.0-beta.1 im Glossary (Core #544, #545). Umgesetzt im Auftrag von Markus vom 26.12.2026, alles für
0.13.0 Nötige noch zu erledigen.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F124 a | **Notfallkonten ohne Ident (ergänzt F108 p, MX10):** Auch ohne angeschlossenes Ident erhält ein Notfallkonto keine Zuweisung, weder in einer Organisation noch auf der Plattform. Eine bestehende wirkt nicht, zählt weder als letzter Organisations-Admin noch als Betriebsrolle und lässt sich entziehen. Es wirkt nur die feste Rolle | Im Test (Core #544) |
| F124 b | **Zugang aus dem Modul (ergänzt F108 s, MX15):** Ein Modul meldet Zugang, der ohne Zuweisung im Core entsteht, mit `Service\ReportsModuleAccess`. Der Core fragt erst, wenn er selbst keinen Zugang kennt. Sperre, Notfallkonto und der ungeklärte Stand nach dem Zurückspielen gehen vor | Im Test (Core #545) |
| F124 c | **Nachtrag im Konzept:** MX10 nennt in EduKSX-Architektur nur den Betrieb neben Ident; F124 a ist strenger | Offen |

## Entscheide 1.61

Drei Lücken der lokalen Zuweisungen (Core #429), aufgefallen beim Bau der Zuweisungen in EduKSX-Ident #36. Freigegeben von Markus am
28.12.2026. F125 c (Auskunftsrolle) hat der Core bei der Umsetzung festgelegt.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F125 a | **Überprüfung ab Beginn (präzisiert F25):** Eine Zuweisung gehört erst ab ihrem Beginn zur jährlichen Überprüfung (R9, E28). Wurde sie vor dem 1. Juni erfasst und beginnt danach, ist sie noch im selben Durchgang zu bestätigen. Gesperrt wird frühestens 30 Tage nach ihrem Beginn; die weiteren 30 Tage nach E48 schliessen daran an. Entschieden von Markus per Kachel am 28.12.2026 | Im Test (Core #429) |
| F125 b | **Enddatum (ergänzt F11):** Eine eigene Rolle verlangt ein Enddatum, wenn eine Rolle ihrer Elternkette es verlangt. Ein offener Antrag ohne dieses Enddatum lässt sich nicht genehmigen, er ist neu zu stellen | Im Test (Core #429) |
| F125 c | **Funktionstrennung (ergänzt E47, F13):** Eine eigene Rolle zählt wie ihre Elternkette, in beiden Richtungen. Unter `governance.subject_access` setzt sie eine Rolle der Schulverwaltung voraus und bleibt zugleich eine Kontrollrolle, weil die Schule ihr weitere Rechte zuordnen kann | Im Test (Core #429) |
| F125 d | **Bestand:** Wirksame und gesperrte Zuweisungen, die gegen diese Regeln verstossen, meldet der tägliche Lauf je Zuweisung und Grund einmal (`access.assignment.expiry_missing`, `access.assignment.combination_forbidden`, Ereignis `AssignmentRuleViolated`). Sie bleiben unverändert wirksam; die Schule entzieht sie oder vergibt sie neu. Vorbereitete Kombinationsverbote (`eduksx.access_combinations`) meldet der Lauf nicht | Im Test (Core #429) |

## Entscheide 1.62

Eine Lücke der angepassten Zuordnung (Core #552), aufgefallen bei Core #429. Freigegeben von Markus per Kachel am 28.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F126 a | **Ausschluss folgt der Elternkette (ergänzt E84 f, F87):** Auch eine eigene Rolle unter `ict.system_admin` erhält das Recht der eingeschränkten Bearbeitung nie über die Zuordnung. Ein offener Entwurf damit lässt sich nicht mehr veröffentlichen | Im Test (Core #552) |
| F126 b | **Bestand:** Eine schon veröffentlichte Zuordnung, die dagegen verstösst, meldet der tägliche Lauf je Version einmal (`access.mapping.restriction_forbidden`, Ereignis `MappingRuleViolated`). Sie bleibt wirksam, bis die Schule eine neue veröffentlicht | Im Test (Core #552) |

## Entscheide 1.63

Kontokennungen in den übrigen Tabellen des Core (Core #398, ergänzt F104 c). Freigegeben von Markus am 28.12.2026.

| F127 a | **Archivangebote und Verbindungen für den E-Mail-Versand:** Beim Vergessen eines Kontos erhalten sie dieselbe Ersatzreferenz wie die Tabellen der Rechteverwaltung (F104 a). In den Einstellungen ist die Spalte vom Typ UUID, dort wird sie leer | Im Test (Core #398) |
| F127 b | **Servicekonten:** Verantwortliche Person und ihr Protokoll (`actor_id`, Angaben `person` und `previous`) erhalten eine Ersatzreferenz (führt ein Modul die Spalte als UUID oder mit Fremdschlüssel, wird sie leer), ein offener Vorschlag an die Person fällt weg. Eine Neubesetzung wird nicht erzwungen (Entscheid von Markus per Kachel am 28.12.2026) | Im Test (Core #398) |
| F127 c | **Meldung:** Jedes aktive Servicekonto, das so seine verantwortliche Person verliert, meldet das Ereignis `ServiceAccountResponsibleLost`. Es steht in der Systemprüfung `service_accounts`, bis eine neue Person annimmt. Ist `check_responsible` eingeschaltet, beginnt sofort die Frist nach F108 s; sonst läuft das Servicekonto ohne Frist weiter | Im Test (Core #398) |

## Entscheide 1.64

Erkennung von Exportrechten bei erhöhtem Schutz (Core #296, ergänzt E77 d). Entschieden von Markus per Kachel am 28.12.2026: eigene Eigenschaft im Manifest statt Namensregel.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F128 a | **Eigenschaft `export` (wahr/falsch):** Pflicht bei jedem Recht mit `elevated`, dessen Aktion nicht `read_protected` oder `write_protected` ist. Mit `true` verlangt das Recht `step_up`, und ein erlaubter Zugriff steht als `access.decision.exported` 5 Jahre im Protokoll (E77 d, l). Bei allen anderen Rechten weist das Schema die Angabe ab: Ein Leserecht wird nie nebenbei zum Export, dafür braucht es ein eigenes Recht (DB-Standard B2b, RS4) | Im Test (Core #296) |
| F128 b | **Im Zweifel Export:** Fehlt die Angabe, ist das Manifest ungültig, und das Recht gilt als Export. Beginnt die Aktion mit `export`, lässt sich `false` nicht setzen. Der Notfallzugriff schliesst jedes solche Recht aus (E113) | Im Test (Core #296) |
| F128 c | **Schemaversion:** Bleibt 2. Ein bestehendes Exportrecht braucht die Angabe neu; es gilt danach als geändertes Recht und wartet auf die Freigabe nach E39 | Im Test (Core #296) |

## Entscheide 1.65

Plattformrollen im lokalen Betrieb, Reste aus F84, F85, F86 und F91 (Core #365). Freigegeben von Markus per Kachel am 28.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F129 a | **Auskunft je Konto (F84 b):** Die Auskunft zu einem Konto nennt neben den Einträgen des Protokolls seine Plattformrollen und Vorschläge in jedem Stand, solange die Zeile aufbewahrt wird: Rolle, Stand, Auftragsreferenz und Zeitpunkte, die bisherige Rolle nur bei offenen Vorschlägen. Die Schule sieht nur Vorschläge der eigenen Organisation, die Plattform nur Plattformrollen und Vorschläge dafür (ab Werk aus wie das Protokoll der Plattform, PP12). War das Konto mit mehreren Personen verknüpft, sagt die Auskunft das auch für diese Angaben. Wer beantragt, bestätigt oder entzogen hat, steht nicht darin (E95 h). Recht, Zweck, zweite Person und Protokoll wie bisher (`AuditLog::subject()`, `platformSubject()`, `PlatformAudit::confirmDisclosure()`) | Im Test (Core #365) |
| F129 b | **Information vor der Übernahme (F85 a):** Der Core liefert den Mustertext `docs/MUSTERINFORMATION-ROLLENUEBERNAHME.md`; die Schule passt ihn an und informiert, bevor die Vorschläge angelegt werden. Das System verschickt nichts | Im Test (Core #365) |
| F129 c | **Auftragsreferenz (F85 b):** `eduksx:erster-admin` verlangt dieselbe Form wie die Plattformbefehle: ohne Leerzeichen, mindestens eine Ziffer, höchstens 50 Zeichen | Im Test (Core #365) |
| F129 d | **Prüfpunkte für Module (F86 a, c):** Das Modul belegt mit einem Test, dass die Bestätigung mit dem zweiten Faktor nur nach einer echten Prüfung gesetzt wird, und dass die Referenz des Kontos nichts über die Person verrät (keine Namen, Adressen, Personalnummern). Beide stehen in der Prüfliste der `ANLEITUNG-ROLLENMODELL.md` | Im Test (Core #365) |
| F129 e | **Zusammengefasste Ablehnungen (F91 b, c):** Die gemeinsame Obergrenze von 5000 offenen Zählern bleibt; darüber steht jede Ablehnung einzeln. Fehlt der zweite Faktor, wird je Aktion über Ziele hinweg zusammengefasst | Erledigt (bestätigt am 28.12.2026) |

## Entscheide 1.66

Seite «Schulpräsidium» der gemeinsamen Rechteverwaltung (Core #422). Umfang und F71 a entschieden von Markus per Kachel am 28.12.2026. Ob die Bestätigung durch das Schulpräsidium datenschutzrechtlich genügt, beurteilt die Fachperson noch (EduKSX-Architektur, Prüfauftrag Datenschutz, Frage 20).

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F130 a | **Seite `schulpraesidium`:** Nur wer `board.president` für die ganze Organisation und nicht delegiert hat (mit Ident aus dem geprüften Token), sieht sie; alle anderen erhalten 403, und der Versuch steht im Protokoll. In der Navigation steht sie nur für diese Person; mit Ident verlinkt das Modul die Seite (`eduksx.access.authority`), wie die Seite «Halt» | Im Test (Core #422) |
| F130 b | **Bestätigen als zweite Person (E84 h, E102 d, HI6):** Halt und Aufheben der eingeschränkten Bearbeitung, lokal und mit Ident. Die Regeln der Bausteine gelten unverändert. Beim Halt zeigt die Seite Schritt, Anlass, Art der Auswahl und Termine, beim Aufheben Geschäftsnummer und Zeitpunkt; nie einen Eintrag, einen Datensatz oder eine Person. Anträge erscheinen nur, wenn das Schulpräsidium zuständig ist: lokal nicht bei einer zweiten Person mit dem Recht oder in der Sperrfrist; mit Ident steht das erst beim Bestätigen fest (Besetzung, IA8), die Liste zeigt dort alle offenen Anträge. Steht das Schulpräsidium selbst in der Auswahl eines Halts, erscheint der Antrag nicht, und die Meldung bleibt neutral. Hat das Schulpräsidium das Recht für den Halt selbst, verweist die Seite auf «Halt» | Im Test (Core #422) |
| F130 c | **Organisations-Admin entsperren (E72, F71 a), nur lokal:** Eingabe der Kennung, frischer zweiter Faktor der angemeldeten Person, höchstens 10 Versuche je Minute. Entsperrt wird nur ein gesperrtes Konto mit der Rolle Organisations-Admin, wenn kein anderes wirksam ist, und nie das eigene; ein eigenes Recht zum Entsperren zählt auf diesem Weg nicht. Es ist der einzige Weg des Schulpräsidiums: `AccessLocks::resumeAccount()` verlangt immer `access.assignments.suspend` | Im Test (Core #422) |
| F130 d | **Neutrale Antwort:** Dieselbe Meldung, ob entsperrt wurde oder nicht. Der Unterschied steht nur im Protokoll: `access.account.resumed`, sonst `access.authority.unlock_refused` ohne die eingegebene Kennung. Nur eine falsche Form (E-Mail-Adresse, Name) wird gemeldet | Im Test (Core #422) |
| F130 e | **Beurteilung durch die Fachperson (Frage 20)** | Offen |

## Entscheide 1.67

Wechsel der Einstufung von «erhöhter Schutz» zu «besonders schützenswert» (E77 p, Core #297). Freigegeben von Markus per Kachel am 28.12.2026; keine neuen Entscheide, nur Festlegungen der Umsetzung.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F131 a | **Erkennung:** `ManifestReleases::reclassified()` vergleicht den freigegebenen Stand mit dem Manifest: Eine Modulrolle verliert `<ressource>.*_protected`, und `<ressource>.*_sensitive` kommt neu dazu, auch in einer anderen Modulrolle oder erst mit einem späteren Update (der Stand vermerkt das weggefallene Recht unter `@dropped`; der Vermerk gibt nie ein Recht). Behält das Modul beide Rechte unverändert und verschiebt nur ein Feld, erkennt der Core das nicht; das Modul meldet es dann selbst | Im Test (Core #297) |
| F131 b | **Meldung vor dem Wirksamwerden:** Das Ereignis `RightsReclassified` nennt altes und neues Recht, Modulrollen und Funktionsrollen. Es kommt je freigegebenen Stand und Inhalt einmal, mit dem Antrag auf Freigabe oder mit dem täglichen Lauf (`eduksx:zuweisungen-pruefen`), je nachdem, was zuerst läuft. Das alte Recht fällt schon mit dem Update weg (R29); das neue wartet immer auf eine zweite Person. Als gemeldet gilt der Wechsel erst, wenn das Ereignis ohne Fehler durchlief (`access.manifest.reclassified` im Protokoll); vorher lässt sich der Antrag nicht bestätigen, und der tägliche Lauf versucht es wieder | Im Test (Core #297) |
| F131 c | **Delegationen und Zuweisungen:** Mit der Freigabe enden alle Delegationen der betroffenen Funktionsrollen, auch offene Anträge, als Ganzes. Ob das alte Recht delegierbar war, hält der Stand nicht fest; im Zweifel endet die Delegation und wird neu beantragt. Zuweisungen bleiben unverändert | Im Test (Core #297) |
| F131 d | **Von selbst freigeben:** Gibt die Organisation normale Rechte von selbst frei, bleibt der Wechsel vermerkt, bis das neue Recht freigegeben ist. Ein Recht `*_sensitive` wird nie von selbst freigegeben, auch wenn das Modul es falsch einstuft | Im Test (Core #297) |
| F131 e | **Grenzen:** Nur lokal mit `eduksx.access_mappings.enabled`. Mit Ident führt Ident Freigabe und Delegationen; die Umsetzung dort ist nicht Teil von #297 | Offen (EduKSX-Ident) |

## Entscheide 1.68

Art der Sperre bei Servicekonten (EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8h MX15 a bis e, Core #560). Freigegeben von Markus per Kachel am
30.12.2026; keine neuen Entscheide, nur Festlegungen der Umsetzung.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F132 a | **Art der Sperre:** Vorübergehend ist eine Sperre nur, wenn das Modul mit `Service\ReportsTemporaryLock` ihren Beginn nennt. Ohne Angabe, mit einem Zeitpunkt in der Zukunft oder bei einer Sperre im Sperrstand (Ident, Rechteverwaltung) gilt sie als verfügt und sperrt sofort (MX15 a, d) | Im Test (Core #560) |
| F132 b | **Ruhen:** Das Servicekonto bleibt eingeschaltet, erhält aber kein neues Token, und Aufrufe werden abgewiesen. Es beginnt 24 Stunden nach dem Beginn der Sperre oder sofort, wenn die letzte vorübergehende Sperre höchstens 7 Tage her ist, und endet mit dem nächsten Aufruf oder dem täglichen Lauf nach dem Ende der Sperre. Eine Sperre, deren Beginn wechselt, zählt als Wiederholung. Der Core bemerkt eine Sperre mit dem Aufruf `ServiceResponsibles::lockChanged()` des Moduls, sonst erst mit dem nächsten Aufruf des Dienstes oder dem täglichen Lauf. Wird das Konto der verantwortlichen Person gelöscht, während der Dienst ruht, ruht er weiter | Im Test (Core #560) |
| F132 c | **Heikle Dienste:** Scopes aus `privileged_scopes` oder `sensitive_scopes` und Servicekonten ohne Organisation ruhen sofort. Fehlt eine der beiden Listen, gilt jeder Scope als heikel | Im Test (Core #560) |
| F132 d | **Stellvertretung:** Vorschlag und Annahme in zwei Schritten wie F108 s, mit denselben Prüfungen; die Tokens bleiben gültig. Solange sie wirksamen Zugang hat und nicht gesperrt ist, ruht der Dienst nicht. Sie verhindert weder die Sperre nach F132 a noch die Frist bei verlorenem Zugang. Übernimmt sie die Verantwortung oder wird ihr Konto gelöscht, endet sie; übernimmt eine Drittperson, bleibt sie. Ihre Rechte für die Scopes prüft der Core wie bei der verantwortlichen Person nur bei der Annahme, danach Zugang und Sperre. Die Listen des Core zeigen ihr das Servicekonto nicht | Im Test (Core #560) |
| F132 e | **Frist daneben:** Verliert die Person den Zugang, läuft die Frist aus F108 s auch während einer vorübergehenden Sperre | Im Test (Core #560) |
| F132 f | **Protokoll und Meldung:** Einträge `service.responsible_locked`, `service.rests`, `service.resumed`, `service.responsible_unlocked` und das Ereignis `ServiceAccountResponsibleLocked` nennen nie Grund oder Person. Sie stehen im Protokoll der Servicekonten (`service_account_audit`), höchstens 12 Monate. Der Zeitpunkt der letzten Sperre wird nach 7 Tagen geräumt, bei ausgeschaltetem Servicekonto mit dem nächsten täglichen Lauf | Im Test (Core #560) |
| F132 g | **Mit Ident:** `v2/access-state` meldet die Art der Sperre nicht; solche Sperren wirken sofort, bis Ident sie als festen Wert liefert | Offen (EduKSX-Ident) |

### Ruheregister kürzen

EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8h MX6, Nachtrag b und c (Core #559). Freigegeben von Markus per Kachel am 30.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F133 a | **Angabe des Betriebs:** `EDUKSX_REST_REGISTER_BACKUP_DAYS` nennt das Alter der ältesten Sicherung, die sich noch zurückspielen lässt. Gekürzt wird nach dieser Zeit, nie unter 30 Tagen und nie unter der Aufbewahrung der Sicherungen des Core, dazu ein Tag Reserve. Ohne Angabe kürzt der Core nichts, meldet es täglich im Anwendungsprotokoll und in der Systemprüfung `rest_register`, und im Betrieb bleiben lokale Rollen neben Ident aus (F108 q) | Im Test (Core #559) |
| F133 b | **Was bleibt:** jüngere Einträge samt ihrem Vorgänger und jeder Eintrag, dessen Zustand noch gilt (ruht, verknüpft, von Ident geführt). Alles andere fällt weg, auch zu gelöschten Konten und abgebrochenen Schritten | Im Test (Core #559) |
| F133 c | **Sicherungen bleiben brauchbar:** Das Register entsteht neu; die letzte alte Zeile bleibt notfalls ohne Inhalt als Marke, und ab ihr behält jede Zeile ihre frühere Kennung. So erkennt der Core weiterhin jede Sicherung innerhalb der Frist. Eine ältere weist `eduksx:wiederherstellen` ab; auf jedem anderen Weg bleibt der lokale Teil gesperrt, und es hilft nur `--alles-ruhen` | Im Test (Core #559) |
| F133 d | **Sicherheit des Laufs:** Bei offenem Pflichtlauf, Rückstand der Datenbank oder unlesbarem Register ändert er nichts. Scheitert er, gilt das bisherige Register. Endet der Prozess mitten im Ersetzen, sperrt der Core, und der nächste tägliche Lauf oder `--anwenden` holt das bisherige zurück. Das ersetzte wird sofort gelöscht, abgelöste (`alt-…`) nach derselben Frist. Im Sicherheitsprotokoll stehen nur Anzahlen | Im Test (Core #559) |
| F133 e | **Nach «alles ruhen»:** `eduksx:erster-admin` setzt die erste Person der Rechteverwaltung neu ein, weil ruhende Zuweisungen dabei nicht zählen. Zwei Personen für `--alles-ruhen`: F136. Die Schulen informiert das Modul (Ereignis `CommandRun`) oder der Betrieb von Hand; der Befehl erinnert daran | Im Test (Core #559, #555) |

### Geltungsbereich per Verweis

EduKSX-Architektur `docs/KONZEPT-IDENT.md` IA14 und IA16, Schemas SP24 und SP26 (Core #561). Freigegeben von Markus per Kachel am 30.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F134 a | **Kein Recht ohne Auflösung:** Ein Eintrag mit `scopes_by_reference` gibt kein Recht, bis der Core ihn über `v2/access-assignment` aufgelöst hat. Die Antwort muss die Bereiche des Tokens unverändert nennen, dazu `pupil` oder `relation`; sonst gilt sie nicht. In der Rechteverwaltung zählt ein solcher Eintrag nie als Befugnis für die ganze Organisation | Im Test (Core #561) |
| F134 b | **Wann der Core fragt:** nur, wenn kein anderer Weg genügt, das Recht `pupil` oder `relation` zulässt, das Modul diesen Bereich des Objekts nennt und die übrigen Bereiche passen; dazu für die eigene Rechteübersicht. Nach einem Fehlschlag fragt er 10 Sekunden lang nicht erneut, für diese Zuweisung oder, wenn Ident nicht antwortet, für keine | Im Test (Core #561) |
| F134 c | **Speichern:** Der Verweis steht nur in den verschlüsselten Claims der Sitzung (#221), nie in Protokoll, Meldung oder Anzeige. Vorgehaltene Geltungsbereiche sind verschlüsselt, gelten höchstens bis zum Ablauf des Tokens und werden stündlich aufgeräumt | Im Test (Core #561) |
| F134 d | **Beendete Zuweisungen:** Der Core gibt daraus nie ein Recht, weder in der bisherigen noch in der verkürzten Form. Lokal nennt die Herkunft 30 Tage lang nur Zustand und Ende, danach nichts | Im Test (Core #561) |
| F134 e | **Mindestversion:** Ein Modul versteht das Feld ab `standards.core` 0.15.0. Ältere Versionen weisen das ganze Token ab; Ident liefert solche Einträge darum nur an Module, die mindestens 0.15.0 nennen | Im Test (Core #561), Offen (EduKSX-Ident #230) |
| F134 f | **Lokal ohne Ident:** Zuweisungen mit `pupil` oder `relation` stellt der Core weiterhin nicht aus (F24) | Offen |
| F134 g | **Anmeldung:** Auch ein noch nicht aufgelöster Eintrag zählt als Zuweisung zum Modul; die Person kann sich anmelden, hat ohne Auflösung aber kein Recht daraus | Im Test (Core #561) |

### Lokale Rollen an Ident übergeben

EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8n UE1 bis UE13 und `docs/KONZEPT-IDENT.md` IA12 (Core #528). Freigegeben von Markus per Kachel am
24.12.2026; keine neuen Entscheide, nur Festlegungen der Umsetzung.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F135 a | **Baustein:** `RoleHandover` mit der Seite `rechte/uebergabe`. Die Vorschau zeigt je Konto und Rolle, was übergeben würde und was nicht, mit Grund. Die Person wählt aus; danach leitet das Modul zur Bestätigung mit Passkey zu Ident. Den Entscheid der Schule erfährt das Modul nicht | Im Test (Core #528) |
| F135 b | **Wer (UE2):** nur in einer Sitzung über Ident mit zweitem Faktor, aktuellem Stand und dem Recht zum Zuweisen für die ganze Organisation. Nie lokal, nie mit Notfallkonto und nie, solange nach dem Zurückspielen einer Sicherung der Pflichtlauf aussteht (F108 n) | Im Test (Core #528) |
| F135 c | **Was (UE4, UE5):** Kennung in Ident, Modulrolle, Organisation, letzter Tag. Übergeben werden aktive Zuweisungen und jene, die höchstens 90 Tage ruhen (Dauer ZU PRÜFEN; ohne Vermerk des täglichen Laufs zählt der Tag, ab dem sie nicht mehr wirken), je Konto und Rolle die am längsten gültige. Nie übergeben werden Notfall- und Servicekonten, nicht verknüpfte Konten, Gesperrtes, Abgelaufenes, Entzogenes, Beantragtes und Delegiertes | Im Test (Core #528) |
| F135 d | **Nie mehr als bisher:** Eine Zuweisung zu einem Teil der Schule (Klasse, Standort) wird nicht übergeben, weil Ident diese Bereiche des Moduls nicht kennt. Ebenso wenig Rollen, die lokal nur geerbt waren: Ihr Name liesse in Ident mehr Rechte vermuten; oder Rollen, für die hier noch ein Recht auf die Freigabe wartet. Als Enddatum gilt der letzte ganze Tag in der Zeitzone der Schule. Sind einer Organisation in Ident mehrere im Modul zugeordnet, gibt es keine Übergabe | Im Test (Core #528) |
| F135 e | **Personen:** Die Namen nennt das Modul mit `RoleHandover::using()`, nur für Mitarbeitende und ohne Personen, deren Bearbeitung eingeschränkt ist. Wer dort fehlt, erscheint nicht und wird nie übergeben | Im Test (Core #528) |
| F135 f | **Schalter (UE11, UE13):** ab Werk aus. Es braucht die Schule in `EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS` und ein eigenes Dienst-Token (`EDUKSX_IDENT_HANDOVER_TOKEN`) nur mit dem Scope `ident:access.proposals` | Im Test (Core #528) |
| F135 g | **Protokoll (UE10):** `access.handover.started` mit handelndem Konto, Anzahl, Ergebnis und Referenz der Übergabe, nie mit betroffenen Personen oder Rollen. Der Core speichert keine Übergabe, und lokale Zuweisungen ändern sich nicht (UE8) | Im Test (Core #528) |
| F135 h | **Plattformrollen** sind nicht enthalten: Das Austauschformat verlangt eine Organisation. Sie kommen mit dem Plattformbetrieb über Ident (Architektur §8o PE5) | Offen (Core #563) |
| F135 i | **Module ohne Schule beim Konto (UE5, GR6, BA17):** Dort gibt es keine Übergabe, auch nicht auf direktem Weg. Vor dem Anschluss an Ident steht auf der Seite «Zuweisungen», dass die Schule die Rollen in Ident neu vergibt, ohne Konten oder Schulen zu nennen | Im Test (Core #633) |

### Nachweis bei heiklen Befehlen auf dem Server

EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8o SB1 bis SB7 (Core #555). Freigegeben per Kachel am 30.12.2026; keine neuen Entscheide, nur
Festlegungen der Umsetzung.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F136 a | **Auftrag und Kürzel (SB2):** Alle Befehle in F136 b verlangen `--auftrag` und `--kuerzel` (2 bis 8 Buchstaben und Ziffern, kein Name). Fehlt etwas oder ist es unzulässig, geschieht nichts | Im Test (Core #555) |
| F136 b | **Zwei Personen (SB3):** `erster-admin`, `admin-entsperren`, `plattformbetrieb`, `manifest-freigeben`, `notfallkonto anlegen` und `zuruecksetzen`, `notfallkonto-rolle` (setzen), `zweiter-faktor`, `sperre-aufheben`, `ruheregister --alles-ruhen` und `--freigeben`. **Eine Person** genügt, wo ein Schritt nur Rechte wegnimmt oder nichts wirksam macht: `notfallkonto sperren` und `entfernen`, `notfallkonto-rolle --entfernen`, `rollen-uebernehmen` | Im Test (Core #555) |
| F136 c | **Ablauf:** Der erste Aufruf beantragt, der zweite mit anderem Kürzel, denselben Angaben und `--bestaetigen` führt aus. Der Antrag gilt 7 Tage und für eine Ausführung; weist der Befehl den Schritt ab, bleibt er offen. Beim Manifest gilt er nur für den Stand, der beantragt wurde | Im Test (Core #555) |
| F136 d | **Ausnahme:** Die erste Einrichtung geht in Entwicklung und Test mit einer Person (`erster-admin`, `plattformbetrieb`, `manifest-freigeben`, `notfallkonto anlegen`, `notfallkonto-rolle`). `staging` zählt wie in F108 j als Test | Im Test (Core #555) |
| F136 e | **Protokoll (SB5):** Einträge `….command.requested`, `confirmed`, `executed`, `denied`, `failed` mit Befehl, Schritt, Auftrag, Kürzel und interner ID des Kontos. Unzulässige Angaben und unbekannte Konten stehen nie darin. Frist nach Art des Schritts: Rechteverwaltung 5 Jahre (Abgewiesenes 12 Monate), Konten und Notfallkonten 1 Jahr | Im Test (Core #555) |
| F136 f | **Meldung (SB5):** jeder Lauf an die Funktionsadresse (`EDUKSX_COMMAND_CONTACT`, sonst Benutzerverwaltung, sonst Notfallkonten), Schritte an Notfallkonten immer an deren zwei Adressen; ohne Konto, Kürzel und Auftrag. Ausserhalb von Test geht ohne Adresse kein Schritt zu zweit. Das Modul hört auf `CommandRun` und meldet der Schule, was sie wissen muss | Im Test (Core #555) |
| F136 g | **Notfall:** Ein Notfallkonto sperren geht auch ohne Adresse und bei gestörtem Protokoll (NK4) | Im Test (Core #555) |
| F136 h | **Manifest (SB7):** `operator_role` und `grant_ability` stehen im Manifest und werden geprüft. Die Konfiguration gilt nur noch, solange das Manifest nichts nennt; bei Widerspruch gilt keine | Im Test (Core #555) |
| F136 i | **Weitere Befehle zu zweit (Kachel vom 31.12.2026, «Ja, alle vier zu zweit»):** `anmeldemodus local`, `passkey-durchsetzung off`, `passkey-pflicht off`, `verknuepfungen-pruefen --loesen` und `--geklaert` sowie die Entscheide in `bestandsabgleich` (`--freigeben`, `--verwerfen`, `--vermerke-aufheben`, `--schwelle`) brauchen Auftrag, Kürzel und eine zweite Person. Beim Bestandsabgleich nennt der Aufruf beide Personen mit `--person`; ein Entscheid steht darum bei beiden im Sicherheitsprotokoll. `passkey-pflicht off` geht als Notausgang auch, wenn sich das Protokoll nicht schreiben lässt; der Fehler wird gemeldet | Im Test (Core #617) |
| F136 j | **Grenze (SB1, SB4):** Persönliche Anmeldung am Server und den monatlichen Abgleich mit dem Anmeldeprotokoll stellt der Betrieb sicher; das Kürzel ist kein Beweis (Folgenabschätzung Risiko 48) | Offen (Betrieb) |

Rang eines Kontos beim Sperren und Zurücksetzen (EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` ZF2, ZF6, ZF8 bis ZF10, Core #554). Freigegeben von
Markus per Kachel am 30.12.2026; keine neuen Entscheide, nur Festlegungen der Umsetzung. F122 b und die Dauer in ZF6 gelten damit nicht mehr wie bisher.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F137 a | **Rang (ZF8):** `Accounts\AccountRank` leitet ihn aus dem Manifest ab: 1 kein privilegiertes Recht, 2 privilegiertes, besonders schützenswertes oder erhöht geschütztes Recht oder Kontrollrecht, 3 `accounts.*`, ändernde und genehmigende `access.*`, `org_admin` und Verwaltung der Servicekonten, 4 Plattformrolle, Notfallzugriff oder Notfallkonto. Ein unbekanntes Recht zählt als 2 | Im Test (Core #554) |
| F137 b | **Zeitraum:** höchster Rang der letzten 7 Tage über alle Organisationen, mit den Zuordnungen, die in dieser Zeit galten; auch ruhend, gesperrt, beantragt und künftig, dazu Rollenanträge des Moduls. Abgelehntes zählt nicht | Im Test (Core #554) |
| F137 c | **Ident:** Die Rechte eines verknüpften Kontos stehen nur im Token; ihr Stand gilt darum immer als unbekannt, mindestens Rang 3, auch 7 Tage nach dem Lösen oder dem Ende des Anschlusses | Im Test (Core #554) |
| F137 d | **Anschluss des Moduls:** `compareRights()` vergleicht `AccountRank::of()` beider Konten; `privileged` heisst mindestens Rang 2. Es zählt der höhere Rang aus Core und Modul; Rechte der Verwaltung fragt der Core zusätzlich mit `hasRight()`. Ein Konto mit Rechten in mehreren Organisationen, die der Core nicht kennt, meldet das Modul mit -1 | Im Test (Core #554) |
| F137 e | **Sperren (ZF9):** bis und mit Rang 3. Hat ein Konto Rechte in mehreren Organisationen, sperrt nur der Betrieb, weil die Sperre des Moduls überall gilt. Höchstens 50 Vorgänge je Person in 24 Stunden (`locks_per_day`) | Im Test (Core #554) |
| F137 f | **Entsperren (ZF9):** Als Sicherheitsvorfall zählt jeder Grund ausser Austritt, nicht mehr gebraucht und Wunsch der Person. Wer gesperrt hat, liest der Core aus dem Sicherheitsprotokoll; ist es nicht bekannt oder passt der Eintrag nicht zur jetzigen Sperre, bleibt der Betrieb. Ein Verdacht ersetzt bei einem gesperrten Konto den harmlosen Grund, nie umgekehrt | Im Test (Core #554) |
| F137 g | **Zurücksetzen (ZF10):** Rang 1 eine Person; Rang 2 zwei Personen, immer mit Link und Code, danach 7 Tage keine Änderung von Adresse oder Passwort durch eine der beiden. Rang 3 und 4, mehrere Organisationen oder keine zweite Person: Befehl | Im Test (Core #554) |
| F137 h | **Befehle:** neu `eduksx:konto-sperre` mit `--grund` (eine Person, auch bei gestörtem Protokoll) oder `--aufheben` (zwei Personen). `eduksx:zweiter-faktor` bleibt für jeden Rang bei zwei Personen: strenger als ZF10, dafür verrät der Befehl keinen Rang | Im Test (Core #554) |
| F137 i | **Meldungen und Abweisung:** Die Person erfährt Sperren und Entsperren ohne den Grund, ab Rang 2 auch die Funktionsadresse. Jede Abweisung wegen des Kontos lautet gleich und steht ohne Grund im Protokoll (`accounts.refused`), eine ausgefallene Meldung als `accounts.notice_failed` | Im Test (Core #554) |
| F137 j | **Sperren von Konten aus Ident (Kachel vom 31.12.2026, «Ja, so lassen»):** Ob ein solches Konto Rechte in mehreren Organisationen hat, weiss der Core nicht; die Kontoverwaltung kann es darum sperren, damit eine Notsperre möglich bleibt. Die Sperre gilt im Modul überall und lässt sich aufheben | ENTSCHIEDEN (Core #618) |

### Vertrag der Rechteverwaltung

Damit Ident die Rechteverwaltung mit der eigenen Datenhaltung nutzen kann (E55), sprechen Seiten und Bausteine nur noch mit einem Vertrag (Core #516). Konzept
angenommen von Markus per Kachel am 30.12.2026: Weg B, Vertrag je Schritt mit gemeinsamen Tests. Daten verschieben sich dadurch nicht:
Core und Ident behalten ihre Tabellen.

| Regel | Inhalt |
| --- | --- |
| GV1 | Jeder Aufruf nennt Organisation und handelndes Konto; beides kommt aus der Anmeldung, nie aus einer Eingabe |
| GV2 | Die Umsetzung prüft bei jedem Schritt Recht, eigenes Konto und zweite Person und sagt der Seite, welche Schritte möglich sind |
| GV3 | Abgewiesene Schritte haben feste Gründe aus einer gemeinsamen Liste, ohne Freitext |
| GV4 | Der Name einer Person ist freiwillig. Der Core kennt nur die Kennung; Ident darf den Namen der eigenen Schule liefern |
| GV5 | Die Zuordnung nennt das Modul, für das sie gilt (erst mit Schritt 4) |
| GV6 | Verlangt ein Schritt eine frische Anmeldung, meldet die Umsetzung das; den Weg bestimmt sie selbst |
| GV7 | Hat jemand anderes den Eintrag inzwischen geändert, wird der Schritt abgewiesen und die Liste neu geladen |

| Schritt | Inhalt | Wo | Status |
| --- | --- | --- | --- |
| 1 | Vertrag für Zuweisungen und Anträge, Umsetzung für die Tabellen des Core, gemeinsame Tests; die heutigen Seiten laufen darüber | Core 0.15.0 | Im Test (Core #516) |
| 2 | Vertrag für die jährliche Überprüfung | Core 0.15.0 | Im Test (Core #516) |
| 3 | Umsetzung in Ident und Erprobung | Ident #193 | Offen |
| 4 | Eigene Rollen und Zuordnung je Modul, nach der Erprobung | Core | Offen |
| 5 | Portal von Ident auf die gemeinsamen Bausteine umstellen | Ident | Offen |

Nicht Teil des Vertrags sind Inspektor, Protokoll, Halt, Schulpräsidium, Plattformbetrieb, Vorschläge, Zugehörigkeiten, Einladungen und die erste
Admin-Person. Auf Dauer gelten die Bausteine aus EduKSX-UI; die Seiten des Core bleiben, bis alle Module umgestellt sind.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F138 a | **Vertrag:** `Access\AssignmentDesk`, `@experimental`, bis Schritt 3 abgeschlossen ist. Ab Werk gilt `LocalAssignmentDesk` mit den Regeln aus `Assignments`; ein Modul bindet eine eigene Umsetzung im Container | Im Test (Core #516) |
| F138 b | **Gründe (GV3):** `Access\StepReason`, in vier Sprachen übersetzt. Die Seiten zeigen darum statt der bisherigen Einzeltexte je Grund einen festen Satz. Was fehlt (Enddatum, Grundlage), steht nur im Grund, wenn sonst alles stimmt | Im Test (Core #516) |
| F138 c | **Stand (GV7):** Jeder Schritt schickt den gesehenen Stand mit; im Core ist es `lock_version`. Ohne Stand geschieht nichts | Im Test (Core #516) |
| F138 d | **Angebotene Schritte (GV2):** Die eigene Sperre und die eigene ruhende Zuweisung bietet die Seite nicht mehr zum Aufheben an, eine Delegation nur, wer Delegationen verwaltet. Geprüft wird bei jedem Schritt trotzdem noch einmal | Im Test (Core #516) |
| F138 e | **Name (GV4):** Er steht nur auf der Seite, nie in Tabellen, Protokoll oder Sitzung | Im Test (Core #516) |
| F138 f | **Frische Anmeldung (GV6):** Der Weg ist immer eine Adresse derselben Anwendung; etwas anderes fällt weg | Im Test (Core #516) |
| F138 g | **Kontosperre:** gehört nicht zum Vertrag. Die Seite zeigt sie nur mit den Tabellen des Core | Im Test (Core #516) |
| F138 h | **Gemeinsame Tests:** `Testing\AssertsAssignmentDesk` prüft Rechte, Organisation, zweite Person, eigenes Konto, letzte Admin-Person, einzelne Kinder, Stand und das Protokoll der Einsichten. Ident nutzt denselben Trait | Im Test (Core #516) |
| F138 i | **Überprüfung:** eigener Vertrag `Access\ReviewDesk` mit denselben Regeln; die Umsetzung nennt Frist, fällige Einträge und welche davon die Person bestätigen kann. Gemeinsame Tests in `Testing\AssertsReviewDesk`. Wer eine eigene Umsetzung bindet, bindet beide Verträge | Im Test (Core #516) |

### Plattformrollen beim Anschluss an Ident

Was mit den lokalen Plattformrollen geschieht, wenn eine Instanz an Ident angeschlossen wird (EduKSX-Architektur `docs/KONZEPT-ROLLEN.md` §8p PE1 bis
PE8, Core #563). Freigegeben von Markus per Kachel am 30.12.2026; keine neuen Entscheide, nur Festlegungen der Umsetzung.

| Schritt | Inhalt | Status |
| --- | --- | --- |
| 1 | Wirkung am Stichtag: Ruhen, Verfall, Servicekonten, Karenz, Meldungen (PE4, PE5, PE6, PE8) | Im Test (Core #563) |
| 2 | Weg dorthin: Betriebsrolle im Übergang, Bestätigungen, Freigabe zu zweit, Prüfung beim Verknüpfen, Rückweg (PE1, PE2, PE3, PE7) | Im Test (Core #563) |

| Punkt | Inhalt | Status |
| --- | --- | --- |
| F139 a | **Stichtag:** `Access\PlatformCutover`; der Wechsel auf `mixed` oder `federated`, spätestens der 30. Tag nach dem Eintragen der Adresse von Ident. Der Beginn steht neu auch im Ruheregister, damit eine zurückgespielte Sicherung die Frist nicht neu startet. Bei Instanzen, die schon vor diesem Stand angeschlossen waren, fehlt der Eintrag; dort prüft der Betrieb nach dem Zurückspielen den Beginn von Hand | Im Test (Core #563) |
| F139 b | **Ruhen (PE4, PE7):** Rollen ohne Kennzeichnung nach PE6 ruhen auch dann, wenn der lokale Teil neben Ident ausgeschaltet ist; sonst wirkten sie nach dem Austragen von Ident wieder. Schon abgelaufene Rollen ruhen nicht. Wer Ident am Stichtag selbst austrägt, lässt vorher `eduksx:zuweisungen-pruefen` laufen: Festgehalten wird das Ruhen mit dem Wechsel und mit dem täglichen Lauf | Im Test (Core #563) |
| F139 c | **Fehler der Einstellungen:** Mit ungültigem Manifest, falschem Aussteller oder ohne Kontodienst wirkt eine Rolle nicht, ruht und verfällt aber nicht. Sie gilt wieder, sobald der Fehler behoben ist | Im Test (Core #563) |
| F139 d | **Offene Anträge und Vorschläge (PE5):** Sie verfallen mit dem Grund `ident` im Sicherheitsprotokoll, auch schon ruhende | Im Test (Core #563) |
| F139 e | **Servicekonten (PE6):** Zwischen Beginn und Stichtag entsteht keine neue Plattformrolle für sie. Das Ereignis `Service\ServicePlatformRoleEnding` kommt mit dem ersten täglichen Lauf nach dem Beginn. Am Stichtag ruht die Rolle; die bisherigen Tokens enden frühestens 14 Tage nach der Ankündigung, danach ausgestellte bleiben. Ein Token gilt immer ganz: Hat es noch andere Scopes, braucht der Dienst ein neues | Im Test (Core #563) |
| F139 f | **Meldungen (PE4, PE8):** Ereignis `Access\PlatformRoleRested` je Zuweisung, das Modul verschickt sie an die Person. Die Funktionsadresse der Befehle (`EDUKSX_COMMAND_CONTACT`) erhält vom Core nur Anzahl und Datum, ab dem 20. Tag täglich. Eine verlorene Meldung wird nicht nachgeholt; das Sicherheitsprotokoll nennt jede ruhende Rolle | Im Test (Core #563) |
| F139 g | **Sitzungen (PE4):** Beim Wechsel enden alle lokalen Sitzungen wie bisher. Am 30. Tag im Modus `local` beendet sie das Modul über `Federation\EndsFederatedSessions`, wenn es das anbietet. Ohne das bleibt die Person angemeldet, die Rolle wirkt aber ab der nächsten Anfrage nicht mehr | Im Test (Core #563) |
| F139 h | **Karenz (PP5, PE8):** Sie beginnt mit dem Ruhen und zählt auch unter der Kennung aus Ident. Beim Zugriff gilt sie in beide Richtungen: Wer lokal «Informationssicherheit der Plattform» hatte, kann 12 Monate lang nicht mit der Betriebsrolle aus Ident handeln. Dauer weiterhin ZU PRÜFEN (#22) | Im Test (Core #563) |
| F139 i | **Bestätigen (PE3):** Seite «Plattformbetrieb», Abschnitt «Wechsel zu EduKSX-Ident». Bestätigen kann, wer über Ident angemeldet ist, dort seit mindestens 7 Tagen die Betriebsrolle hat und den zweiten Faktor frisch bestätigt hat; das Token muss `valid_from` nennen. Gespeichert sind nur Konto, Zeitpunkt und Ablauf (`access_platform_cutover_marks`), höchstens 7 Tage und nie länger als die Rolle. Jeder Entzug und jede Sperre einer Zuweisung, einer Rolle oder des Moduls löscht beim Eintreffen alle Bestätigungen, weil das Modul nicht speichert, welche Zuweisung zählte; eine Kontosperre löscht nur die eigene. Auch das Aufheben belebt sie nicht wieder. Ist der Stand von Ident veraltet, zählt keine | Im Test (Core #563) |
| F139 j | **Freigeben (PE2):** `eduksx:ident-wechsel mixed` oder `federated`, immer zu zweit, auch in der Entwicklung. Der Befehl nennt nach dem Nachweis, welche Rollen ruhen und welche bleiben. Er verlangt zwei Bestätigungen, beide Notfallkonten und die 14 Tage alte Ankündigung an die Verantwortlichen der Servicekonten. Die Freigabe gilt 7 Tage für genau diesen Modus. Ob jeder Dienst schon ein Token von Ident hat, kann der Core nicht prüfen; er weist darauf hin | Im Test (Core #563) |
| F139 k | **Umschalten:** `AuthMode::switchTo()` prüft alles nochmals und verbraucht Freigabe und Bestätigungen in derselben Transaktion. Neue Gründe: `release_missing`, `operators_missing`, `services_unannounced`. Ohne lokalen Teil neben Ident (`local_with_ident` aus) oder ohne Betriebsrolle im Manifest braucht es keine Freigabe | Im Test (Core #563) |
| F139 l | **Verknüpfen (PE3):** Ein Konto mit lokaler Betriebsrolle, auch einer gesperrten, verknüpft sich erst, wenn sein eigenes Token die Betriebsrolle nennt (`operator_role_missing`). In der Sitzung steht bis zur Bestätigung nur ja oder nein. Konten, die schon vor dem Eintragen von Ident verknüpft waren («nur Anmeldung»), verlieren die lokale Rolle mit dem Eintragen; `eduksx:anmeldung-pruefen` nennt vorher ihre Anzahl | Im Test (Core #563) |
| F139 m | **Betriebsrolle im Übergang (PE1):** `eduksx:plattformbetrieb` setzt sie vom Eintragen bis zum Stichtag, solange weniger als zwei wirken, nie für verknüpfte Konten | Im Test (Core #563) |
| F139 n | **Rückweg (PE7):** 1. Modus auf `local`. 2. Adresse von Ident austragen. 3. Verknüpfung der beiden Personen lösen. 4. `eduksx:plattformbetrieb` für beide. Ruhende Rollen leben nicht wieder auf. Schritt 3 erzwingt der Core nicht: Bleibt die Verknüpfung, ruht die neue Rolle beim nächsten Anschluss | Im Test (Core #563) |
| F139 o | **Protokoll (PE8):** `access.cutover.confirmed` und `access.cutover.released` mit Anzahl je Rolle, 5 Jahre, abgewiesene Versuche 1 Jahr. Vermerke kommen nicht aus einer Sicherung zurück | Im Test (Core #563) |

## Entscheide 1.69

Passkey-Pflicht für lokale Konten (Core #424, Teil 1). Grundlage ist EduKSX-Architektur `docs/KONZEPT-ANMELDUNG.md` §3d. Vorgezogen von Markus per
Kachel am 28.12.2026. Die Punkte F140 a bis h hat der Core bei der Umsetzung und nach einer unabhängigen Prüfung festgelegt; bestätigt mit der Kachel zum Merge vom 31.12.2026.

| Punkt | Inhalt | Status |
| --- | --- | --- |
| E124 | Neues Recht in der Organisation: `accounts.passkey_exception` (Ausnahme von der Passkey-Pflicht erteilen und beenden, PP7). Es ist privilegiert; das Modul nennt es in seinem Manifest. Ergänzt E122 | Im Test (Core #424) |
| F140 a | **Einschalten (PP10):** ab Werk an, aber erst, wenn Funktionsadresse, zwei Notfallkonten und ein Verwaltungskonto mit benutztem Passkey bereit sind. Der Zeitpunkt steht in einer eigenen Tabelle, weil die Fristen davon abhängen. Einmal ausgeschaltet, schaltet der tägliche Lauf nie wieder ein | Im Test (Core #424) |
| F140 b | **Beginn der Frist (präzisiert PP10):** der späteste Zeitpunkt aus Einschalten, Anlegen des Kontos und Rückkehr aus dem Modus nur über Anbieter. Die 90 Tage bis zur Sperre zählen nach Entsperren oder Zurücksetzen neu | Im Test (Core #424) |
| F140 c | **Beleg beim ersten Einrichten (PP10):** Ein Einmalcode zählt nur, wenn er vor dem Einschalten bestand. Sonst braucht es Passwort und Link an die Adresse, die in den letzten 7 Tagen nicht geändert wurde. Ein gestohlenes Passwort allein genügt nie | Im Test (Core #424) |
| F140 d | **Brauchbarer Passkey:** Es zählt nur einer, der schon benutzt oder unter der Pflicht eingerichtet wurde. Neue verlangen immer die Prüfung der Person am Gerät | Im Test (Core #424) |
| F140 e | **Wiederherstellung (PP3, PP6):** Link und Wiederherstellungscode führen nur zum Einrichten, nie zu einer Sitzung. Ein Code gilt einmal; jede Änderung an den Faktoren beendet eine offene Einrichtung | Im Test (Core #424) |
| F140 f | **Ausnahme (PP7):** höchstens 90 Tage, nie für das eigene Konto und nur für Konten mit Rang 1 nach F137 (ZF8 gilt auch für PP7). Es wird kein Grund erfasst. Sie endet von selbst, wenn das Konto privilegiert wird oder einen Passkey einrichtet | Im Test (Core #424) |
| F140 g | **Sperre nach der Frist:** Grund `no_passkey`, kein Sicherheitsvorfall nach F137 f; Entsperren allein öffnet nichts, danach braucht es ein Zurücksetzen. Das letzte Konto der Verwaltung wird nie gesperrt | Im Test (Core #424) |
| F140 h | **Nach dem Ausschalten:** Wer nur noch einen Passkey hat, meldet sich weiter damit an; das Passwort allein öffnet nichts | Im Test (Core #424) |
| F140 i | **Nachtrag im Konzept:** F140 b und c präzisieren PP10 in EduKSX-Architektur | Offen |
| F140 j | **Folgt:** Verknüpfen mit Passkey (PP8) und Lernende (PL1 bis PL13); umgesetzt mit F143 a bis e | Im Test (Core #424) |
| F140 k | **Ausschalten auf dem Server:** `eduksx:passkey-pflicht off` verlangt Auftrag, Kürzel und eine zweite Person (F136 i) | Im Test (Core #617) |

## Entscheide 1.70

**Protokoll und Aufbewahrung (0.16.0).** Grundlage sind AI3 und DT7 der EduKSX-Architektur sowie die Freigaben vom 31.12.2026. Alle Fristen und Festlegungen zum Datenschutz sind vorläufig, bis die Fachperson Datenschutz sie prüft (EduKSX-Architektur #22).

| Nr. | Festlegung | Status |
| --- | --- | --- |
| F141 a | **Zweck bei erhöhtem Schutz (E77 k):** Die Zweckkategorie des Rechts genügt. Ein Zweck je Zugriff würde den Schulalltag bremsen und führt erfahrungsgemäss zu Blindeingaben; Rechte `*_protected` sind bereits nach Zweck geschnitten (E77 r). Entscheid Markus 31.12.2026. **ZU PRÜFEN** durch die Fachperson (EduKSX-Architektur #22) | Im Test (Core #300) |
| F141 b | **Protokoll der Schule (AI3):** Jede Liste, Auskunft und jeder Export nennt `Security\AuditPurpose`: Vorfall, Auskunft an eine Person oder Aufsicht, dazu eine Geschäftsnummer ohne Leerzeichen und mit mindestens einer Ziffer, damit kein Name hineingerät. Beides steht im Eintrag der Abfrage. Die Seite merkt sich die Wahl 60 Minuten in der Sitzung, gebunden an Konto und Organisation. An- und Abmeldungen stehen nur auf ausdrückliche Wahl im Export; ob sie gewählt wurden, steht im Eintrag. Zu den An- und Abmeldungen gehören auch erneute Bestätigungen (`mfa.step_up`, `step_up.*`). | Im Test (Core #436) |
| F141 c | **Dienste (DT7):** Die Schule sieht mit `access.audit.read` nur Zugriffe auf eigene Daten, Export mit `access.audit.export`. Einträge der Verwaltung von Servicekonten gehören dem Betrieb. Besonders schützenswerte Zugriffe nennen höchstens 100 Referenzen oder Auswahl und Anzahl; fehlt beides, wird die Antwort zurückgehalten. Löschen nur über die Fristen, ein Halt gilt auch hier. Nennt ein Dienst die Datensätze in Blöcken, gibt jeder Aufruf einen Eintrag. Auch abgewiesene Aufrufe mit Token aus Ident gehören der Schule. | Im Test (Core #301, #558) |
| F141 d | **Auskunft zu einem Datensatz:** Zeitpunkt, Aktion, Recht, Zweckkategorie, Empfängerkategorie und Ergebnis; ob eine Person oder ein Dienst handelte, nie welche Person. Sie nennt den Umfang: nur Einträge mit dieser Referenz, Massenabrufe von Diensten nur als Anzahl. Ob die handelnde Person genannt werden darf und wann eine Auskunft aufgeschoben wird, ist **ZU PRÜFEN** (DSFA O15) | Im Test (Core #299) |
| F141 e | **Geschützter Wert (Architektur §5 GW1–GW6):** `Access\ProtectedValues`. Das Modul legt je Leserecht die Felder fest, damit das Recht der einen Feldgruppe nie ein Feld der anderen zeigt. Besonders schützenswerte Felder verlangen immer den frischen zweiten Faktor (höchstens 15 Minuten) und einen Zweck aus der festen Liste. Der Eintrag `access.decision.allowed` bzw. `.sensitive` entsteht vor dem Lesen des Werts und nennt Feld und Zweck. Bei eingeschränkter Bearbeitung wird nichts angezeigt. Abweisungen fasst F81 d je Feld zusammen. Die Kopie im Anwendungsprotokoll nennt nur Art und Anzahl. Fristen und Vorlage der Rollen **ZU PRÜFEN** (EduKSX-Architektur #22). Ein Feld in beiden Feldgruppen oder ein Leserecht ohne Schutzstufe zeigt keinen Wert. | Im Test (Core #556) |
| F141 f | **Löschung bei eingeschränkter Bearbeitung (E84, DB-Standard B13 EB6 a–g, DB-E38):** Das Modul fragt vor jedem Löschen `Access\RestrictedDeletions`. Während der Einschränkung wird nicht gelöscht. War die Löschfrist am Tag des Aufhebens abgelaufen, läuft einmal eine Nachfrist von 30 Tagen; bei einer erneuten Einschränkung mit neuer Geschäftsnummer ruht der Rest. Verlängern nur mit einem Grund aus der festen Liste; nach Fristablauf höchstens 90 Tage und mit zweiter Person, sonst bleibt das bisherige Datum, und die Überprüfung wird wie bisher nach 30 Tagen dem Schulpräsidium gemeldet, neu mit der Geschäftsnummer. Alle Schritte stehen im Sicherheitsprotokoll, ohne Freitext. Bestehende Einschränkungen haben im Core schon ein Datum (EB6 g). Kleine Organisationen und Höchstdauer **ZU PRÜFEN** (EduKSX-Architektur #22, Frage 17). Nachfrage und neue Einschränkung nehmen auf PostgreSQL dieselbe Sperre je Datensatz. Grenze: Von einer abgelaufenen Löschfrist weiss der Core erst nach der ersten Nachfrage, deshalb fragt der Löschlauf des Moduls täglich. | Im Test (Core #523) |
| F141 g | **Auffälliges melden:** `Security\Alerts`, ab Werk aus (`EDUKSX_ALERTS`). (1) Fehlanmeldungen in 15 Minuten: 10 je Konto, 30 je Adresse, 100 im Modul, an den Betrieb. (2) In 60 Minuten je Konto 200 verschiedene Datensätze mit erhöhtem Schutz oder 50 besonders schützenswerte, an die Schule; Exporte zählen nicht. (3) In 60 Minuten je Konto 20 gleiche Ablehnungen oder 10 verschiedene Datensätze, an die Schule, bei der Plattform an den Betrieb; Störungen und eine fehlende Bestätigung zählen nicht. (4) Jede wirksame Zuweisung von Organisations-Admin, einer Plattformrolle oder einer Rolle, die eine zweite Person verlangt; Zuweisungen in Ident meldet Ident. Höchstens eine Meldung je Muster und Konto in der Stunde, ohne Name, Konto, Adresse, Datensatz, Feld oder Suchbegriff; ein Eintrag `alert.*` mit Konto und Anzahl, 12 Monate. Zweck ist allein, Missbrauch und Angriffe zu erkennen: keine Rangliste, keine Übersicht je Person. Zähler nur im Zwischenspeicher mit HMAC, höchstens 24 Stunden. Entscheid Markus 31.12.2026. Schwellen **ZU PRÜFEN** (EduKSX-Architektur #22). Speichern ohne Referenz zählt nicht als geöffneter Datensatz, Lesen ohne Referenz je Anfrage einmal. | Im Test (Core #298, #385) |
| F141 h | **Kontosperre:** Nach 10 Fehlanmeldungen in 15 Minuten nimmt der Core für diese Eingabe 15 Minuten lang kein Passwort an, egal von welcher Adresse; auch für Eingaben ohne Konto, damit sich bestehende Konten nicht erraten lassen. Passkey und Ident bleiben offen, Notfallkonten sind ausgenommen. Die Sperre endet von selbst; die Person erhält eine Mail, der Betrieb eine Meldung. Auffälliges Lesen sperrt nichts: Ein Mensch prüft. Entscheid Markus 31.12.2026. Was nur bei einem bestehenden Konto geschieht (Eintrag, Mail, Verknüpfung der Zähler), läuft nach der Antwort. Die Sperre gilt mit eigenem Zähler auch beim Einrichten eines Passkeys (F140 c). | Im Test (Core #385) |
| F141 i | **Ungewohnte Umgebung (Weg B, «Merkmal und Land»):** Zufallszahl in einem Cookie; auf dem Server je Konto ein eigener Prüfwert, der Ländercode und der Monat der letzten Anmeldung, spätestens nach 180 Tagen gelöscht, höchstens 20 je Konto und Art. Das Land nennt der Server des Betriebs; der Core speichert die IP-Adresse nicht und fragt keinen externen Dienst. Nur die Person erhält eine Mail, höchstens eine je Tag, nie bei der ersten Anmeldung. Entscheid Markus 31.12.2026 (entgegen der Empfehlung ohne Land). **ZU PRÜFEN** (EduKSX-Architektur #22). `SignInEnvironment::describe()` nennt für ein Auskunftsbegehren Art, Land und Monat. | Im Test (Core #385) |

## Entscheide 1.71

**Nacharbeiten für 0.17.0.** Freigabe von Markus vom 31.12.2026. Grundlage sind KONZEPT-ANMELDUNG AU3, AU4 und ZF11, API-GUIDELINE C10 und die Nachträge zu UT9 und RO21 der EduKSX-Architektur. Was AU4, UE5 und C10 betrifft, steht dort seit Pull Request #511.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| F142 a | **Prüfweg der Anfrage (ZF11):** Ab Rang 2 nennt die Kontoverwaltung beim Zurücksetzen und Entsperren, wie sie die Anfrage geprüft hat: persönlich oder mit Rückruf auf eine schon vorher bekannte Nummer. Nur dieser Wert steht im Protokoll, nie eine Nummer. Für eigene Schritte des Moduls (Adresse, Passwort) gilt `requestChecked()` | Im Test (Core #626) |
| F142 b | **Störung des Anmeldedienstes (AU3):** Antwortet der Anbieter nicht oder meldet er selbst einen Fehler, sagt die Meldung, dass es nicht an der Person liegt, und nennt die Stelle aus `EDUKSX_SIGN_IN_SUPPORT`, nie eine Person. Über Konten verrät sie nichts | Im Test (Core #627) |
| F142 c | **Zugang ohne Konto (R13, UT9, RO21 c):** Der Core weist privilegierte, besonders schützenswerte und erhöht geschützte Rechte für Gäste immer ab, auch wenn das Manifest etwas anderes sagt. Die einzige beschlossene Ausnahme, abgebende Lehrpersonen nach UT9, kommt erst mit #570 (Entscheid Markus 31.12.2026: zuerst nur abweisen). Eltern ohne Brief: Der Zugangscode verfällt beim Umstellen, danach gilt der Weg nach E70 | Im Test (Core #630); Ausnahme und Umstellen mit F145: Im Test (Core #570) |
| F142 d | **Bestandsabgleich, Status `unknown` (BA20):** Eine Ablehnung des Moduls gilt nur für das letzte Konto der Verwaltung, höchstens eines je Organisation. Scheitert Schritt 1, folgt für das ganze Konto kein Schritt 2 | Im Test (Core #623) |
| F142 e | **Übergabe an Ident ohne Schule beim Konto (UE5):** In diesen Modulen gibt es die Übergabe nicht; die Schule vergibt die Rollen in Ident neu, und die Seite «Zuweisungen» sagt es vor dem Anschluss | Im Test (Core #633) |
| F142 f | **Rückweg von Ident (AU4):** `eduksx:ident-rueckweg`, zu zweit, frühestens nach fünf Arbeitstagen oder bei Einstellung, mit Feststellung des Betriebs und Entscheid der Schulleitung. Alle Konten der Organisation sind gesperrt, bis die Schule sie abgeglichen hat, danach jedes bis zur Prüfung der Identität und zum Umstellen auf Passwort. Ausgenommen sind nur Notfallkonten. Ruhende Rollen bleiben ruhend. Weder ein Token noch ein Ereignis, der Bestandsabgleich oder eine Sicherung stellt die Führung durch Ident wieder her; das Ruheregister kennt dafür die Art `returned`. Löschungen aus Ident werden nur vermerkt | Im Test (Core #632) |
| F142 g | **`anmeldemodus local`** weist der Core ab, solange Ident eine Organisation führt. Ausnahme: Module, die den Rückweg nicht gehen können (ohne Kontoverwaltung des Core, ohne lokale Zuweisungen oder ohne Schule beim Konto), behalten den bisherigen Notausgang zu zweit. Präzisiert mit F144 g | Entschieden am 01.01.2027 ([Architektur #513](https://github.com/MarkusKeller8200/EduKSX-Architektur/issues/513)); Im Test (Core #632, #645) |
| F142 h | **Testmatrix (C10 Nr. 5):** `Testing\AssertsRouteMatrix` prüft jede Route eines Moduls ohne Anmeldung, mit zu tiefer Rolle und mit fremder Kennung; eine Route ohne Angabe lässt den Test scheitern | Im Test (Core #631) |
| F142 i | **Sicherheitsprotokoll auf PostgreSQL:** Einträge entstehen nacheinander (Sperre bis zum Abschluss der Transaktion). Vorher scheiterten unter Last einzelne an der Kette der Prüfwerte | Im Test (Core #619) |

## Entscheide 1.72

**Nacharbeiten für 0.18.0.** Freigabe von Markus vom 01.01.2027. Grundlage sind KONZEPT-ANMELDUNG §3d PP8 und §3e, KONZEPT-ROLLEN AI8 und KONZEPT-SELBSTHOSTING §4.2 der EduKSX-Architektur. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen; ihre Auflagen sind eingearbeitet.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E125 | Neue Rechte in der Organisation: `accounts.student_passkey_duty` (Passkey-Pflicht für Lernende ein- und ausschalten, PL1) und `accounts.student_passkey_confirm` (Einrichtung und Zurücksetzen in den eigenen Klassen bestätigen, PL9). Neues Recht der Instanz: `system.update` (Update anstossen). `student_passkey_duty` und `system.update` sind privilegiert; das Modul nennt alle im Manifest. Ergänzt E124 | Im Test (Core #424, #98) |
| F143 a | **Verknüpfen (PP8):** Hat ein Konto unter der Pflicht einen brauchbaren Passkey, bestätigt nur dieser das Verknüpfen mit einem Anbieter. In der Frist ohne Passkey genügt das Passwort, bei privilegierten Konten mit dem zweiten Faktor | Im Test (Core #424) |
| F143 b | **Lernende, Geltung (PL1, PL6):** je Organisation oder Gruppe, ab Werk aus. Ausgenommen sind Konten mit privilegierten Rechten: Eine Lehrperson darf sie nicht bestätigen, und ihr zweiter Faktor bleibt Pflicht | Im Test (Core #424) |
| F143 c | **Kennzahl (PL9, PL10):** sechs Ziffern, 15 Minuten, nur in der Sitzung des Geräts. Nach drei falschen verfallen alle offenen Anfragen des Kontos. 10 Rücksetzungen und 100 erste Einrichtungen je Lehrperson und Tag; 30 Anfragen je Konto und Stunde, davon 8 je Adresse. Die Zahlen sind vorläufig (EduKSX-Architektur #22) | Im Test (Core #424) |
| F143 d | **Erster Passkey (PL10):** entsteht nur nach der Bestätigung durch die Lehrperson, auch wenn das Modul eine Seite «Passkey hinzufügen» anbietet. Weitere richtet die lernende Person selbst ein | Im Test (Core #424) |
| F143 e | **Zusammenfassung (PL9):** täglich an die Schule, auch ohne Häufung, ohne Namen und Konten; danach vergisst der Vermerk die Lehrperson. Das Sicherheitsprotokoll kennt sie ein Jahr lang | Im Test (Core #424) |
| F143 f | **Gelöschte Organisation (AI8):** Die Weisung steht mit der Löschung fest. Herausgegeben oder gelöscht wird erst danach, zu zweit und ohne laufenden Halt. Die Ausnahmen ohne Weisung verlangen zwei Personen der Informationssicherheit der Plattform und ihren Schalter (PP12) | Im Test (Core #437); Aufbewahrung nach Auftragsende **ZU PRÜFEN** (EduKSX-Architektur #22) |
| F143 g | **Update anstossen:** nur beim Selbst-Hosting, ab Werk aus (Entscheid Markus 01.01.2027). Der Core legt nur einen Auftrag mit Version ab, ohne Person und ohne Image; prüfen, sichern und austauschen ist Sache des Update-Dienstes der Suite | Im Test (Core #98); Update-Dienst: Offen (Suite) |
| F143 h | **Zweiter Faktor (§3):** `Auth\TwoFactor` ist der gemeinsame Ablauf, `Auth\PurposeConfirmation` die Bestätigung für genau einen Abruf. Module bauen dafür nichts Eigenes mehr | Im Test (Core #594) |

## Entscheide 1.73

**Gemeinsame Bausteine für 0.19.0.** Freigabe von Markus vom 01.01.2027. Grundlage sind KONZEPT-ANMELDUNG AU4, der DB-Standard (B1, B3, B5) und KONZEPT-PLATTFORM S4 der EduKSX-Architektur. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen; ihre Auflagen sind eingearbeitet.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E126 | Keine neuen Rechte. Löschlauf, Umzug, Beenden aller Sitzungen und Notausgang gibt es nur auf dem Server, mit Auftrag und Kürzel. Der Umzug in eine Datenbank mit Daten und alles zum Notausgang verlangen zwei Personen. Ergänzt §8o | Im Test (Core #595, #596, #645) |
| F144 a | **Ereignisse senden (S4):** Ein Ereignis nennt Art und Kennungen, nie Inhalte. Der Empfänger holt die Daten mit seinen eigenen Rechten. Zugestellte verfallen nach 30 Tagen, alle andern nach 90 | Im Test (Core #591) |
| F144 b | **Trennung im Modell (B1):** Ohne Organisation kein Zugriff. Vorbei führen nur `inOrganization()` und `acrossOrganizations()`; ein Test im Modul verlangt eine Begründung. Eine Zeile wechselt ihre Organisation nie | Im Test (Core #592) |
| F144 c | **Löschlauf (B3):** Frist und Sperren bestimmt das Modul. Die Frist wird beim Löschen nochmals geprüft, die eingeschränkte Bearbeitung geht vor, ohne Protokoll wird nichts gelöscht. Der Nachweis nennt Art und Anzahl, nie eine Person | Im Test (Core #595) |
| F144 d | **Umzug der Datenbank:** ganz oder gar nicht, ohne Sitzungen. Der Nachweis steht in der neuen Datenbank | Im Test (Core #596) |
| F144 e | **Alle Sitzungen beenden:** eine Person genügt, denn es öffnet nichts. Tokens von Servicekonten und Zugangslinks bleiben gültig | Im Test (Core #596) |
| F144 f | **Mailserver:** eine Regel beim Speichern und beim Verbinden. Die Meldung zu einer Testmail ist fester Text, nie die Antwort des Servers | Im Test (Core #598, #609) |
| F144 g | **Notausgang (AU4):** Für Module ohne Rückweg gelten dieselben fünf Arbeitstage oder die Einstellung, zwei Entscheide und zwei Personen. Mit Ident verknüpfte Konten und lokale Konten mit Verwaltungsrechten sind gesperrt, auch für den Passkey, bis zwei Personen jedes einzeln freigeben; danach folgen Prüfung der Identität und Lösen der Verknüpfung. Nur die Rückkehr zu Ident hebt die Sperren sonst auf. Präzisiert F142 g | Im Test (Core #645) |
| F144 h | **Grenze zu F144 g:** Lokale Konten mit Verwaltungsrechten, die beim Wechsel nicht aktiv sind, erkennt der Core nicht. Der Betrieb prüft sie selbst | Im Test (Core #645) |

## Entscheide 1.74

**Zugang ohne Konto für Version 0.20.0.** Freigabe von Markus vom 01.01.2027 (Core #570). Grundlage sind KONZEPT-IDENT UT9 a bis h und KONZEPT-ROLLEN RO21 c der EduKSX-Architektur. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen; ihre Auflagen sind eingearbeitet. Version 1.73 mit E126 und F144 ist für Version 0.19.0 vorgesehen.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E127 | Neues Recht in der Organisation: `guest_access.sensitive_entry` (Erfassung besonders schützenswerter Angaben ohne Konto einschalten und als zweite Person bestätigen, UT9 g). Das Modul nennt es im Manifest als privilegiert | Im Test (Core #570) |
| F145 a | **Link tauschen:** Der alte Link gilt nicht mehr, Sitzungen und offene Einmalcodes enden, eine Sperre bleibt. Der Zugangscode aus dem Brief gilt weiter. Der neue Link geht nie über den Kanal des Zugangscodes | Im Test (Core #570) |
| F145 b | **Werte je Zweck:** Fristen und Grenzen lassen sich je Zweck einstellen, nur strenger als die Obergrenzen. Zwischen zwei Codes liegen mindestens 30 Sekunden | Im Test (Core #570) |
| F145 c | **Einmalcode erst beim Senden:** Das Modul erhält beim Anfordern nur eine Kennung; der Code entsteht im Auftrag, der ihn verschickt. Ein Wiederholen ersetzt den vorherigen Code | Im Test (Core #570) |
| F145 d | **Was für die Sperre zählt** (ändert E103 c; Entscheid Markus 01.01.2027, Kachel «Nur Versuche aus der Anmeldung»): nur Versuche von jemandem, der die Anmeldung begonnen hat, und Versuche gegen einen Code der Verwaltung. Alle andern scheitern immer und stehen mit `counted: no` im Protokoll. So sperrt niemand mit dem Link allein einen fremden Zugang, ausser mit falschen Zugangscodes. Anfragen je Adresse begrenzt das Modul | Im Test (Core #570) |
| F145 e | **Zusätzlicher Code in der Sitzung** vor heiklen Schritten: höchstens 15 Minuten, nur in dieser Sitzung. Als zweiter Kanal gilt nie E-Mail und nie der Kanal des Links; SMS und Telefon zählen als derselbe | Im Test (Core #570) |
| F145 f | **Prüfzeichen:** Der Zugangscode hat 13 Zeichen, das letzte ist ein Prüfzeichen. Ein Tippfehler zählt nicht als Fehlversuch. Codes mit 12 Zeichen aus früheren Versionen gelten nicht mehr | Im Test (Core #570) |
| F145 g | **Handelnde Person:** Jede Verwaltungshandlung nennt im Protokoll, wer sie ausgelöst hat | Im Test (Core #570) |
| F145 h | **Ausnahme für abgebende Lehrpersonen (UT9):** ab Werk aus. Zwei Personen mit dem Recht nach E127 in dieser Klasse schalten gekennzeichnete Rechte je Zugang ein, jede Lehrperson einzeln ablehnbar; unbestätigte Anträge verfallen nach 14 Tagen. Der Core verlangt die Rolle `transition.teacher`, die eigene Klasse, genau ein Kind je Anfrage und den Code nach F145 e. Die Rechte heissen `create` oder enden auf `_own`; ob ein Eintrag von der Lehrperson stammt, prüft das Modul, weil der Core es nicht weiss. Nachtrag: lesen und drucken innerhalb der Klasse siehe F151. Ändert sich das Recht im Manifest, braucht es eine neue Freigabe | Im Test (Core #570); Einsatz mit echten Daten: **ZU PRÜFEN** (EduKSX-Architektur #22) |

## Entscheide 1.75

**Datenschutz im Betrieb für Version 0.21.0.** Freigabe von Markus vom 01.01.2027 (Core #648, #649, #653, #654, #656, #662), vier Punkte per Kachel. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen; ihre Auflagen sind eingearbeitet.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E128 | Keine neuen Rechte. Das Löschregister wird nur auf dem Server angewendet; der Notfallweg verlangt eine Geschäftsnummer | Im Test (Core #653) |
| F146 a | **Zurückgespielte Datenbank:** Der Core bemerkt, wenn die Datenbank die letzten Löschungen nicht kennt, und hält das Modul an. Er wendet das Register nie von selbst an. Weiter laufen nur Lebenszeichen und die Läufe, die Rechte beenden | Im Test (Core #653) |
| F146 b | **Notfallweg:** Ein fehlendes, gekürztes oder unlesbares Register wird beiseitegelegt und neu begonnen. Ältere Sicherungen sind danach gesperrt. Was fehlte, gleicht eine Person ab | Im Test (Core #653) |
| F146 c | **Tage:** Beginn und Ende einer Zuweisung gelten in der Zeitzone der Schule, das Ende «bis und mit». Bestehende Enden um 23:59:59 UTC bleiben (Entscheid Markus 01.01.2027, Kachel «Stehen lassen»). Filter in Protokoll und Halt: F148 b | Im Test (Core #654) |
| F146 d | **Ausnahmen im Protokoll:** nur Art und Stelle; der Text maskiert und gekürzt nur bei befristetem Debug der Organisation (Entscheid Markus 01.01.2027, Kachel «Nur Art und Stelle, Text befristet») | Im Test (Core #649) |
| F146 e | **Mails auf dev und test:** von selbst umgeleitet, in der Produktion nie (Entscheid Markus 01.01.2027, Kachel «Ja, von selbst») | Im Test (Core #648) |
| F146 f | **Angemeldete Seiten:** Der Browser bewahrt sie ab Werk nicht auf, auch nicht in der Sitzung ohne Konto (Entscheid Markus 01.01.2027, Kachel «Ja, ab Werk») | Im Test (Core #656) |

## Entscheide 1.76

**Papierkorb, Auskunft und Inhaltsregeln für Version 0.21.0.** Freigabe von Markus vom 01.01.2027 (Core #657, #658, #659), drei Punkte per Kachel. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen; ihre Befunde sind eingearbeitet.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E129 | Keine neuen Rechte im Core. Papierkorb, Auskunft und zurückgehaltener Teil fragen das Recht beim Modul ab; ohne diese Angabe gibt es keine Auskunft durch die Administration, und niemand sieht den zurückgehaltenen Teil | Im Test (Core #657, #658) |
| F147 a | **Auskunft:** Nur gemeldete Felder erscheinen, der Konformitätstest meldet Lücken (Entscheid Markus 01.01.2027, Kachel «Gemeldete Felder, Test meldet Lücken») | Im Test (Core #658) |
| F147 b | **Andere Personen:** ersetzt; Kennungen einzelner Kinder in Zuweisungen nie mit Wert. Sperren zum Schutz anderer hinterlassen in der Auskunft und in ihrem Protokolleintrag keine Spur (DB-Standard B2b AS2 bis AS4) | Im Test (Core #658) |
| F147 c | **Zwei Fassungen:** Die Administration sieht nur ihre Organisation, nicht den Anbieter einer Verknüpfung, nicht die Anmeldeumgebungen. Niemand erstellt als Administration eine Auskunft über sich selbst | Im Test (Core #658) |
| F147 d | **Nachweis:** Jede Ausgabe und jeder abgewiesene Versuch stehen im Sicherheitsprotokoll, 5 Jahre, ohne Inhalt | Im Test (Core #658) |
| F147 e | **Papierkorb:** 30 Tage, einstellbar nur in der Umgebung. Sehen verlangt das Recht der Art, Wiederherstellen dazu ein eigenes der Administration (neu mit F150 f); bei eingeschränkter Bearbeitung nur sehen | Im Test (Core #657) |
| F147 f | **Inhaltsregeln:** ab Werk nur melden, keine Meldeadresse (Entscheid Markus 01.01.2027, Kachel «Nein, Module entfernen ihre Adresse»); Trusted Types dabei (Kachel «Jetzt, ab Werk nur melden») | Im Test (Core #659) |

## Entscheide 1.77

**Nacharbeiten für Version 0.21.0.** Freigabe von Markus vom 01.01.2027 per Kachel «#666, #667 und #669 in 0.21.0». Eine unabhängige Datenschutzprüfung hat die Umsetzung am 01.01.2027 gelesen: nichts Blockierendes, Hinweise eingearbeitet.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| F148 a | **Meldung ohne Mailversand** (ergänzt F136 f): Gibt der Versandweg nichts hinaus, warnen Befehl und Systemseite. Schritte mit zwei Personen werden in der Produktion abgewiesen, auch bei Notfallkonten und bei den Notausgängen in F136 i, wie ohne Funktionsadresse (Entscheid Markus 01.01.2027, Kachel «Abweisen»). Ein Notfallkonto sperren geht weiterhin immer (F136 g). Die Meldung zum Stichtag der Plattformrollen gilt ohne Mailversand als nicht gesendet und wird beim nächsten Lauf wiederholt | Im Test (Core #667, #672) |
| F148 b | **Tage in Protokoll und Halt** (ergänzt F146 c): Filter und Zeitraum eines Halts zählen ganze Tage in der Zeitzone der Schule. Ein bestätigter Halt behält die Einträge, die er erfasst hat; ein offener Antrag gilt ab dem Update in Schweizer Zeit. Zeitpunkte erscheinen weiterhin in UTC | Im Test (Core #669) |

## Entscheide 1.78

**Bausteine für Module und kleine Punkte, Version 0.22.0.** Auftrag von Markus vom 02.01.2027. Eine unabhängige Datenschutzprüfung hat die Umsetzung am 02.01.2027 gelesen: ein blockierender und drei wichtige Befunde, alle behoben.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E130 | Keine neuen Rechte. Die Wiederholung einer Anfrage und die Werkzeuge für KI-Assistenten stützen sich auf die Rechte der Route bzw. auf Scopes | Im Test (Core #651, #655) |
| F149 a | **Rollenanträge:** Offene verfallen nach 30 Tagen, verfallene werden nach weiteren 30 Tagen gelöscht. Entschiedene behalten ihre Frist | Im Test (Core #678) |
| F149 b | **Export des Plattformprotokolls** (PP11, ändert F96 d): Der Core legt die Datei nirgends ab und nennt das Datum, bis zu dem sie gelöscht sein muss, 7 Tage nach API-Standard C9. Jede Kategorie ohne Organisation hat eine Frist, ein Test hält das fest | Im Test (Core #683) |
| F149 c | **Wiederholte Anfragen:** ganze Antwort verschlüsselt, 24 Stunden (Entscheid Markus 02.01.2027, Kachel «Ganze Antwort, verschlüsselt»). Ausgenommen sind Antworten mit besonders schützenswertem Scope und solche, die das Modul ausnimmt: Dort bleibt nur, dass die Anfrage ausgeführt ist | Im Test (Core #655) |
| F149 d | **KI-Assistenten:** ab Werk aus, nur lesend. Personendaten nur mit Scope, je Werkzeug freigegeben und mit Eintrag im Protokoll; besonders schützenswerte Daten nie. Die Anmeldung von Personen und schreibende Werkzeuge brauchen je einen eigenen Entscheid (API-Standard D5) | Im Test (Core #651) |

## Entscheide 1.79

**Folge-Issues aus EduKSX-Architektur 0.12.0.** Auftrag von Markus vom 02.01.2027, alle Issues ohne Dritte freizugeben und umzusetzen (Core #676, #677, #679 bis #681, #686; #678, #682 und #683 siehe 1.78). Die Regeln der Administrationsseiten sind dort per Kachel beschlossen (KONZEPT-ADMINSEITEN §4.3). Eine unabhängige Datenschutzprüfung hat #677, #679 bis #681 und #686 am 02.01.2027 gelesen: nichts Blockierendes, sieben Auflagen, alle umgesetzt.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E131 | Neue Rechte für Lernende: `accounts.student_password_switch` und `accounts.student_password_confirm`. Jede Administrationsseite hat ihr eigenes Recht, Schritte teils ein zweites (`manage_ability`); zwei Seiten teilen sich keines | Im Test (Core #677, #679 bis #681) |
| F150 a | **Rollenanträge** (ändert F149 a): Auch entschiedene sind nach 30 Tagen gelöscht, mehr gilt nie. Der Grund kommt aus einer festen Auswahl und entfällt mit dem Entscheid | Im Test (Core #679) |
| F150 b | **Laufende Organisation:** Die Seiten zeigen nur die Organisation der Anfrage. Nennt das Modul für das Konto eine andere, antworten sie mit 403 | Im Test (Core #679) |
| F150 c | **Keine Eingaben in der Sitzung:** Nach einem Fehler gehen nur die Meldungen zurück, nie die Eingaben | Im Test (Core #679 bis #681) |
| F150 d | **Auskunft:** Identität geprüft, zweite Person bei besonders schützenswerten oder zurückgehaltenen Angaben und ab Rang 2, auch wenn sie erst nach dem Gesuch dazukommen. Die Datei entsteht nur in der Antwort. Der Entscheid über die Herausgabe steht im Protokoll. Ohne gültiges Datum der Folgenabschätzung gesperrt, auch in der API | Im Test (Core #681) |
| F150 e | **Vertretung:** Gesuche einer Vertretung weist die Seite ab, weil der Core Sperren gegenüber der Vertretung nicht kennt (DB-Standard B2b AS5). Sie laufen ausserhalb | Im Test (Core #681) |
| F150 f | **Papierkorb** (ändert F147 e): Wiederherstellen verlangt `eduksx.trash.restore_ability`, allein in einer eigenen Rolle, die keine Vorlage vergibt. Seite und API prüfen dasselbe | Im Test (Core #681) |
| F150 g | **Kleine Zahlen:** Die Löschvorschau zeigt 1 bis 4 als «< 5» und das älteste Datum nur als Monat und Jahr ab 5 Personen | Im Test (Core #681) |
| F150 h | **Nur die neuste Freigabe gilt:** Eine Freigabe an einem Gerät hebt ältere desselben Kontos auf. Ohne Funktionsadresse der Schule gibt es keine | Im Test (Core #677) |
| F150 i | **Adresse aus Ident:** Nur eine angeforderte Adresse kann als entzogen gelten. An eine entzogene gehen keine Meldungen zu Passkeys und Anmeldung | Im Test (Core #686) |

## Entscheide 1.80

**Rückseite ohne Konto lesen und drucken.** Freigabe von Markus vom 02.01.2027 per Kachel «Ja, freigeben» (Core #690). Grundlage ist KONZEPT-IDENT UT9 mit dem Nachtrag vom 02.01.2027.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E132 | Keine neuen Rechte im Core. Die Rechte `<ressource>.read_class` und `<ressource>.print_class` legt das Modul im Manifest an | Im Test (Core #690) |
| F151 | **Sicht und Druck innerhalb der Klasse** (ändert F145 h): Ein gekennzeichnetes Recht darf neu auch `read_class` und `print_class` heissen; ändern lässt sich weiterhin nur selbst Erfasstes. Alle Bedingungen von F145 h gelten, auch ein Kind je Anfrage und je Abruf ein Eintrag im Protokoll. Eine bestehende Freigabe wächst nicht mit, die Schule beendet sie und beantragt alle Rechte zusammen neu. Ob Sicht und Blatt nur Angaben der abgebenden Lehrpersonen und keine gesperrten enthalten (SV1) und wie das Blatt entsteht (UT9 i bis l), prüft das Modul, weil der Core es nicht weiss. Das Modul legt `print_class` erst an, wenn es UT9 d, g und j umgesetzt hat | Im Test (Core #690); Einsatz mit echten Daten: **ZU PRÜFEN** (EduKSX-Architektur #22) |

## Entscheide 1.81

**Zusatzrolle «Prüfung der eigenen Lieferung».** Auftrag von Markus vom 02.01.2027: «B alles zusammen. Sorge dafür dass es das fehlende in Core gibt» (EduKSX-Registry #1031, Core #698). Grundlage ist KONZEPT-REGISTRY RS12 d in EduKSX-Architektur.

| Nr. | Festlegung | Status |
| --- | --- | --- |
| E133 a | **Zusatzrolle** `transition.delivery_reviewer`: optional, immer besonders schützenswert, mit Grundlage und Ende. Sie gilt nur neben einer eigenen, nicht delegierten und befristeten Zuweisung von `transition.administration` oder `transition.administration_head` mit demselben Übertritt und derselben Schulgemeinde | Im Test (Core #698) |
| E133 b | **Vergabe:** nur lokal, für Personen mit Konto, auf Antrag (`Assignments::requestSupplement()`) und mit Bestätigung einer zweiten Person. Keine Delegation, keine eigene Rolle darunter, keine Übergabe an Ident, kein Zugang ohne Konto. Ein Token von Ident mit dieser Rolle weist der Core ab | Im Test (Core #698) |
| E133 c | **Zweiter Faktor:** Das Konto muss bei Antrag, Bestätigung, Fortsetzen und in jeder Wirkung einen haben. Auskunft gibt die Kontoverwaltung des Moduls; ohne Auskunft gilt: keiner. Jedes geschützte Recht der Zusatzrolle verlangt im Manifest `step_up`, `expiry_required`, `audit` und `actors: ["person"]` | Im Test (Core #698) |
| E133 d | **Ende:** Endet die Grundzuweisung oder wird sie gesperrt, endet die Zusatzrolle im selben Schritt (`access.supplement.ended`). Trägt nur noch eine Grundzuweisung mit früherem Ende, endet sie mit dieser (`access.supplement.shortened`). Sie lebt nie von selbst wieder auf. Der tägliche Lauf räumt den Rest; bei fehlerhaften Einstellungen von Ident beendet er nichts | Im Test (Core #698) |
| E133 e | **Bestehende Wege:** Der Notfallzugriff bleibt unverändert. Ob er auch diese Angaben öffnen darf (RS12 a), ist nicht entschieden | **ZU PRÜFEN** (EduKSX-Architektur #22) |
| F152 | **Nur über die Zusatzrolle:** Ihre Modulrollen hat keine andere Funktionsrolle. Ihre geschützten Rechte (besonders schützenswert, privilegiert, erhöhter Schutz, Export) hat im Bereich `transition` keine andere Rolle, auch keine eigene. Der Core prüft das im Manifest, in der Zuordnung, bei `assignable_roles` und bei jedem Zugriff. Die aufnehmende Schule darf dieselben Rechte über ihre Rollen haben (RS12 a) | Im Test (Core #698) |

**Pflichten des Moduls**, weil der Core den Stand der Lieferung nicht kennt (Status je Modul: Offen):

- Zusatzrolle beim Abschluss der Lieferung entziehen und den Stand bei jedem Abruf prüfen.
- Vor Anzeige und Export je Zweck neu bestätigen lassen, höchstens 10 Minuten gültig. Das Step-up des Core gilt 15 Minuten und zählt die Anmeldung mit; es genügt dafür nicht.
- In der Kontoverwaltung nur einen wirklich eingerichteten zweiten Faktor melden.
- Nur den gelieferten Stand der eigenen Schulgemeinde zeigen, nichts unter einer Sperre.
- Export mit eigener Bestätigung und Wahl der Felder; je Abruf und Export ein Eintrag im Protokoll.
- Rechte nur über `AccessCheck` oder das Gate prüfen, nie am Namen einer Modulrolle.

## Ausblick

**Diese Erweiterungen sind in der Architektur vorbereitet, aber nicht beschlossen.** Modulrollen aus Einzelrechten, automatische Zuweisung aus Stammdaten, Gruppen aus Entra ID, SCIM-Provisionierung, befristete privilegierte Rechte auf Abruf (Just-in-Time), beantragbare Rechtepakete, Konfigurationsvorlagen je Schultyp, Auswertung ungenutzter Rechte, feinere API-Scopes und feldbezogene Rechte.
