<!-- Abgelegt am 18.12.2026 aus den Projektdateien. Originaltext des Arbeitsplans unverändert, danach die Prüfung gegen den Stand der Repos. -->

# Plan Core #317 – Pflichtangaben je Bekanntgabe im Sicherheitsprotokoll

Grundlage: KONZEPT-ROLLEN 1.24, Abschnitt «Geltungsbereiche und Bedingungen» (Z. 274: Stellen ohne Anmeldung, jede
Bekanntgabe mit Grundlage und Kategorie der empfangenden Stelle), Tabelle «Offen» (Z. 1027), Kategorie «Besonders
schützenswerte Daten und Bekanntgaben» (5 Jahre, E40). Heute gibt es im Core keinen Baustein für Bekanntgaben.

| Nr. | Massnahme | Status |
| --- | --- | --- |
| B1 | Neuer Baustein `Security\Disclosures` (`@api`): `record($organizationId, $channel, $ability, $basisType, $basis, $recipientCategory, $records, ?int $aggregateCount = null, ?Actor $actor = null)`. `channel` ist `interface` oder `export`, `ability` der Schlüssel des Rechts, über das die Daten fliessen; das Modul ergänzt der Core selbst. Schreibt `disclosure.made` mit Ergebnis `ok`, ohne Freitext (`reason` bleibt leer). Liefert die Event-ID. Das Modul gibt Daten erst nach erfolgreichem Eintrag heraus (wie E68). Scheitert die Herausgabe danach, schreibt `Disclosures::failed($organizationId, $eventId)` einen Folgeeintrag `disclosure.failed` (P6). | Offen |
| B2 | Pflichtangaben: `basis_type` aus `law`, `order`, `consent`, `contract` (P3); `basis` als Verweis ohne Leerzeichen, höchstens 100 Zeichen, gleiches Muster wie E49 (z. B. `vsg-zh:§12`, `kesb:2027/14`). `recipient_category` aus festem Katalog (B3). Fehlt eine Angabe oder ist sie ungültig, wird abgewiesen (`InvalidArgumentException`) und nichts geschrieben. | Offen |
| B3 | Katalog der Empfängerkategorien ab Werk: `authority.school_office` (Volksschulamt), `authority.youth_family` (kjz), `authority.child_protection` (KESB), `authority.police`, `authority.municipality` (Gemeindeamt), `authority.judiciary` (Gericht, Staatsanwaltschaft, Jugendanwaltschaft), `authority.social` (Sozialdienst), `authority.other`, `school.other` (andere Schule ausserhalb der Plattform), `private` (Privatperson oder Dritte, z. B. Rechtsvertretung, Versicherung). Kein `processor`: Bearbeiten im Auftrag ist keine Bekanntgabe (P4). Nur Stellen nach Art, keine Unterkategorien. Ein Modul ergänzt eigene Schlüssel über `eduksx.disclosures.recipient_categories` nur im eigenen Namensraum `module.<modul>.…`; Schlüssel des Core sind nicht überschreibbar; die Bezeichnung dient nur der Anzeige. | Offen |
| B4 | Keine Personendaten der empfangenden Person: weder Name, Adresse noch E-Mail. Der Eintrag nennt Kategorie, Typ und Verweis der Grundlage, Kanal, Recht, Modul, Anzahl und die Referenzen der Datensätze. Personenbezogene Bekanntgabe: Referenzen Pflicht (UUID oder ULID, 1 bis 100, wie E77 k); mehr Datensätze teilt das Modul auf, sonst Abweisung, nie stilles Abschneiden. Anonymisierte oder zusammengefasste Bekanntgabe (z. B. Statistik): nur mit `aggregateCount`, dann keine Referenzen (P2). Die Kopie im Anwendungsprotokoll enthält nur Aktion und Zählwerte; Masking verändert Grundlage und Kategorie nicht (Test, P1). Lesen nur mit `access.audit.read`, Export mit `access.audit.export` (E75, P1). | Offen |
| B5 | Durchsetzung auch beim direkten Schreiben: `SecurityLog::write()` weist jede Aktion mit Anfang `disclosure.made` ab, der die Pflichtangaben fehlen oder ungültig sind, und jede `disclosure.*` mit Freitext `reason`. So kann ein Modul den Vertrag nicht umgehen. | Offen |
| B6 | Aufbewahrung: Anfang `disclosure.` gehört zur Kategorie `sensitive` (5 Jahre ab Ereignis). | Offen |
| B7 | Konzept: Festlegung (F-Nummer vom Koordinator) im Abschnitt «Sicherheitsprotokoll» mit Vertrag, Katalog und Abweisung; Zeile «Bekanntgaben an Stellen ohne Anmeldung» (Z. 1027) auf «Im Test (Baustein); Durchsetzung über Manifest `audit` offen (Etappe 2c)» (P6). Version und Nummer laufen über den Koordinator. | Offen |
| B8 | Doku: Musterinformation Protokollierung (erfasst werden Grundlage, Kategorie der Stelle und Referenzen, nie Angaben zur empfangenden Person; Auskunft), Folgenabschätzung (Bestand mit Rückschluss auf besondere Personendaten, z. B. Kindesschutz; Frist ZU PRÜFEN; Auskunft nach Referenz #299 und Einschränkung bei Verfahren ZU PRÜFEN, P7, P8), CHANGELOG, Anleitung im Kopf der Klasse. | Offen |
| B9 | Tests: Abweisung ohne Grundlage, ohne oder mit unbekannter Kategorie, mit Leerzeichen/Name in der Grundlage, direktes `SecurityLog::record('disclosure.…')` ohne Angaben; Eintrag zeigt beide Angaben; Modul-Kategorie; Kategorie `sensitive`; keine ungültigen Referenzen im Eintrag. | Offen |

Nicht Teil von #317: ob ein Export mit erhöhtem Schutz (`access.decision.exported`) zusätzlich eine Bekanntgabe ist
(nur wenn die Daten an eine Stelle ausserhalb gehen; das entscheidet das Modul und ruft dann B1 auf), und die Regel
«Exporte und Bekanntgaben verlangen im Manifest immer `audit`» (Z. 1090, Etappe 2c).

## Datenschutzprüfung des Plans

Urteil privacy-reviewer: «unbedenklich mit Auflagen». P1 bis P6 und P8 sind oben eingearbeitet. P7 (Auskunft nach
Referenz, Einschränkung bei Polizei, KESB und Verfahren) bleibt **OFFEN** (#299, F81 c, Fachperson Datenschutz).

---

# Prüfung gegen den Stand der Repos (18.12.2026)

Die Statusspalten oben sind der Stand zum Planungszeitpunkt. Massgebend ist die folgende Prüfung.

## Prüfung plan-317.md (Core #317, Pflichtangaben je Bekanntgabe)

Stand: origin/main EduKSX-Core. Nur gelesen.

**Einstufung: Plan** (Massnahmen B1–B9 plus Datenschutzprüfung; Festlegung F89 im Konzept).

Issue Core #317: closed. PR #328 gemergt 18.12.2026 13:55 (Commit e2fceb2).

| Nr | Punkt | Status heute | Beleg |
| --- | --- | --- | --- |
| B1 | Baustein `Security\Disclosures::record()/failed()` | 🟢 Erledigt | `src/Security/Disclosures.php` Z. 100, 122 |
| B2 | Pflichtangaben, Abweisung | 🟢 Erledigt | `BASIS_TYPES` Z. 61, `InvalidArgumentException` |
| B3 | Katalog Empfängerkategorien, Modulnamensraum | 🟢 Erledigt | `CATEGORIES` Z. 64, Konfig `eduksx.disclosures.recipient_categories` |
| B4 | Keine Daten der empfangenden Person, Referenzen, `aggregateCount` | 🟢 Erledigt | `Disclosures` Z. 97–115 |
| B5 | Durchsetzung in `SecurityLog::write()` | 🟢 Erledigt | `SecurityLog.php` Z. 83 (`disclosure.`) |
| B6 | Kategorie `sensitive` | 🟢 Erledigt | `SecurityRetention.php` Z. 53 |
| B7 | Konzept: Festlegung, Zeile «Im Test (Baustein)» | 🟢 Erledigt | KONZEPT-ROLLEN Z. 1029, F89 |
| B8 | Doku Musterinformation, Folgenabschätzung, CHANGELOG | 🟢 Erledigt | MUSTERINFORMATION Z. 50/78, FOLGENABSCHAETZUNG Z. 68/76, CHANGELOG Z. 83 |
| B9 | Tests | 🟢 Erledigt | `tests/Feature/Security/DisclosuresTest.php` |

Zähler: Erledigt 9, Im Test 0, In Arbeit 0, Offen 0.

## Offen oder unklar
- P7 aus der Datenschutzprüfung: Auskunft nach Referenz, Einschränkung bei Polizei, KESB und Verfahren: **OFFEN** (#299, F81 c, Fachperson Datenschutz).
- Durchsetzung über Manifest `audit` für Exporte/Bekanntgaben bleibt Etappe 2c (OFFEN, bewusst nicht Teil).
- Frist der Bekanntgaben in der Folgenabschätzung ZU PRÜFEN.
