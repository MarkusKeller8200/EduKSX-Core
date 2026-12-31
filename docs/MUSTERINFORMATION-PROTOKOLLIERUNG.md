# Musterinformation: Protokollierung der Zugriffe (für Mitarbeitende)

Stand: 2026-12-18 · Grundlage: [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) Abschnitt «Sicherheitsprotokoll» (R43, E33, E40, E42,
E47, E75), F76, F81; Bausteine `Security\SecurityLog`, `Security\SecurityRetention`, `Access\AuditLog` (#188, #157) ·
Issue #242 · Status der Vorlage: **Im Test**

**Hinweis für das Organ (nicht Teil des Textes für die Mitarbeitenden):**

- Der Text unten ist ein Muster. Das öffentliche Organ, das EduKSX einsetzt, ist für die Information seiner
  Mitarbeitenden verantwortlich. Es ergänzt die Stellen in `[eckigen Klammern]`, streicht, was nicht zutrifft, und passt
  den Text an. Das Projekt gibt keine Rechtsauskunft.
- **Personalrecht:** Das Organ prüft selbst, ob die Protokollierung mit dem Personalrecht und den Vorgaben zur
  Überwachung am Arbeitsplatz vereinbar ist, ob die Personalvertretung zu beteiligen ist und ob eine Weisung oder
  Dienstvorschrift nötig ist. Diese Prüfung ersetzt der Mustertext nicht (O5 der Folgenabschätzung).
- Die Aufbewahrungsfristen sind Vorgaben ab Werk (E40) und keine Rechtsauskunft. Hat das Organ sie angepasst
  (`eduksx.security_log.retention`), setzt es die eigenen Werte ein. Das Organ bestätigt die Fristen vor dem
  Produktivbetrieb (O4).
- Offene Punkte im Konzept, die den Text betreffen, sind unten in «Offene Punkte» aufgeführt. Wo ein Punkt entschieden
  wird, ist der Text nachzuführen.
- Keine Personendaten in den Text aufnehmen.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. Vorbelegung für das Organ: «Offen».

---

## Mustertext für Mitarbeitende

### Information zur Protokollierung in [Name des Systems bzw. Moduls]

Wenn Sie in [Name des Systems] arbeiten, schreibt das System bestimmte Vorgänge in ein **Sicherheitsprotokoll**. Mit
diesem Text erfahren Sie, was protokolliert wird, wozu, wie lange, wer es lesen darf und welche Rechte Sie haben.
Verantwortlich ist [Name des Organs, Kontakt].

#### 1. Wozu dient das Protokoll?

Das Protokoll dient der **Sicherheit und der Nachvollziehbarkeit**: Es soll zeigen, wer wann welche Rechte vergeben oder
entzogen hat, welche heiklen Zugriffe stattfanden und warum ein Zugriff abgelehnt wurde. So lassen sich Missbrauch,
Fehler und Sicherheitsvorfälle erkennen und klären.

Es dient **nicht** der Kontrolle Ihrer Leistung oder Ihres Verhaltens. Das System führt bewusst kein lückenloses
Protokoll Ihrer Arbeit. Eine Auswertung zur Leistungs- oder Verhaltenskontrolle ist [nicht zulässig / nur unter den
Bedingungen der Weisung ... des Organs]. Rechtsgrundlage: [vom Organ einzutragen].

#### 2. Was wird protokolliert?

Protokolliert werden:

- **Abgelehnte Zugriffe:** wenn jemand etwas tun wollte, wozu das Recht fehlte.
- **Heikle Zugriffe:** Zugriffe mit Rechten, die besonders geschützt sind oder ausdrücklich ein Protokoll verlangen,
  sowie Bekanntgaben und Exporte. Bei Angaben mit erhöhtem Schutz steht jeder einzelne Zugriff im Protokoll, mit der
  technischen Kennung der betroffenen Datensätze, nie mit dem Inhalt.
- **Rechteverwaltung:** alle Vorgänge, die Rechte betreffen: Rollen zuweisen, ändern, entziehen, sperren, beantragen,
  genehmigen oder ablehnen, Stellvertretungen, Überprüfungen.
- **Notfallzugriff** des Plattformbetriebs und die Sichtung danach.
- **Zugriffe von Gästen** (Zugang ohne Konto) und **von Servicekonten** mit Fachrechten.
- **Sicherheitsereignisse:** Sperren, fehlgeschlagene Prüfungen, auffällige Zugriffe.
- **Zugriffe auf das Protokoll selbst:** Wer es ansieht, Auskunft gibt oder exportiert, steht ebenfalls darin.

Arbeiten Sie mit einem fachlichen Recht der Plattform (z. B. Redaktion), steht der erste Zugriff einzeln im
Protokoll; gleiche Wiederholungen innerhalb einer Stunde folgen als ein weiterer Eintrag mit Anzahl, Beginn und letztem
Zeitpunkt. Gezählt werden auch Prüfungen, die das System für die Anzeige einer Seite macht. Das dient der Sicherheit und Nachvollziehbarkeit, nicht
der Kontrolle von Leistung oder Verhalten.

[Nur wenn eingeschaltet:] Das System meldet **auffällige Vorgänge** in kurzer Zeit an eine Funktionsadresse der Schule oder des
Betriebs: viele gescheiterte Anmeldungen, viele geöffnete geschützte Datensätze, viele abgelehnte Zugriffe und neue erhöhte
Rechte. Die Meldung nennt keinen Namen. Die gezählten Vorgänge liegen höchstens 24 Stunden in einem Zwischenspeicher. Eine
Meldung ist kein Vorwurf: Ein Mensch prüft, ob es eine Erklärung gibt. Es entsteht keine Rangliste und keine Übersicht je Person.

[Nur wenn eingeschaltet:] Melden Sie sich zum ersten Mal in einem neuen Browser [oder aus einem anderen Land] an, erhalten **Sie
selbst** eine Mail. Dafür legt das System eine Zufallszahl in einem Cookie ab und speichert dazu einen Prüfwert [, das Land] und den
Monat Ihrer letzten Anmeldung, höchstens 180 Tage lang. Es speichert dafür keine IP-Adresse. Schule und Verwaltung erfahren davon nichts.

**Nicht protokolliert** werden gewöhnliche, erlaubte Zugriffe auf Ihre tägliche Arbeit, etwa das Öffnen einer
Klassenliste mit einem normalen Recht. Auch Inhalte der Fachdaten, Passwörter, Codes, Zugangslinks und Geheimnisse
gehören nie ins Protokoll.

Ein Eintrag enthält: Zeitpunkt, Art des Vorgangs, die handelnde Person (als technische Kennung), das Ziel des Vorgangs
(z. B. ein Konto oder eine Rolle), das Ergebnis (erlaubt, abgelehnt) und bei Bedarf einen kurzen Grund. [Das Organ
ergänzt, falls es weitere Angaben ablegt.] Das Protokoll ist gegen nachträgliche Änderungen geschützt (verkettet und
prüfbar).

#### 3. Wie lange wird aufbewahrt?

Die Einträge werden nach festen Fristen selbsttätig gelöscht. Vorgaben ab Werk, die [Name des Organs] [übernommen /
wie folgt angepasst hat: ...]:

| Art des Eintrags | Aufbewahrung | Die Frist beginnt |
| --- | --- | --- |
| Zugriffsentscheide, Sperren und Sicherheitsereignisse (auch Zugriffe mit erhöhtem Schutz, ausser Exporten) | 12 Monate | mit dem Ereignis |
| Rollen und Zuweisungen | 5 Jahre | mit dem Ende der Zuweisung bzw. der Ablösung der Version |
| Freigaben und Stellvertretungen | 5 Jahre | mit dem Ende der freigegebenen Zuweisung oder Stellvertretung |
| Bekanntgaben, Exporte, erlaubte Zugriffe mit besonders schützenswerten Rechten (z. B. Einsicht in Förderplanung oder Gesundheitsangaben) | 5 Jahre | mit dem Ereignis |
| Notfallzugriff | 5 Jahre | mit dem Ereignis |
| Systemereignisse | 12 Monate | mit dem Ereignis |

Nach Ablauf wird ein Eintrag bis auf eine technische Spur gelöscht, die nur die Unversehrtheit der Kette belegt; sie
enthält keine Angaben zu Ihnen. Solange ein Sicherheitsvorfall, ein Auskunftsgesuch oder ein Verfahren läuft, bleiben
die betroffenen Einträge über die Frist hinaus erhalten. Ohne klares Ende der Zuweisung bleibt ein Eintrag höchstens
10 Jahre.

#### 4. Wer darf das Protokoll lesen?

Das Protokoll ist besonders geschützt. Gelesen wird nur in der **eigenen Organisation** und nur mit einem eigenen Recht;
die übliche Verwaltung hat es nicht:

- **Ansehen:** [Datenschutzverantwortliche, Informationssicherheitsverantwortliche (ISV) und Revision / Kontrollstelle],
  nach den Vorgaben ab Werk.
- **Exportieren:** nur [Datenschutzverantwortliche und ISV], mit zweitem Faktor und schriftlicher Begründung (z. B. einem
  Aktenzeichen). Eine Exportdatei umfasst höchstens 5000 Einträge; [das Organ regelt Aufbewahrung und Löschung der
  Datei].
- **Nicht** lesen darf das Protokoll, wer Rechte vergibt (z. B. [Organisations-Admin]). Kontrolle und Vergabe liegen
  nie bei derselben Person.
- Jede Abfrage nennt einen festen Zweck (Vorfall, Auskunft an eine Person, Aufsicht) und eine Geschäftsnummer. An- und
  Abmeldungen stehen nur auf ausdrückliche Wahl in einem Export.
- Jeder Blick ins Protokoll steht selbst im Protokoll, auch ein abgewiesener Versuch. Das Protokoll wird nicht an
  Vorgesetzte zur Leistungsbeurteilung weitergegeben. [Das Organ regelt, wann es Vorgesetzten oder der Personalstelle
  offensteht, etwa bei einem Verdacht auf Missbrauch.]
- Den **Notfallzugriff** des Plattformbetriebs melden wir [den Organisations-Admins, der ISV und der bzw. dem
  Datenschutzbeauftragten]; er wird innert 5 Arbeitstagen gesichtet. Er dauert höchstens 60 Minuten und umfasst nur
  einzelne, ausdrücklich genannte Rechte, nie einen Export. Jede Nutzung steht mit dem Recht und den Referenzen der
  eingesehenen Datensätze im Protokoll. Bleibt die Sichtung aus oder ergibt sie Bedenken, erfährt es [das
  Schulpräsidium].

#### 5. Ihre Rechte

Sie können bei [Name des Organs, Kontakt] nach den Vorgaben des Gesetzes über die Information und den Datenschutz des
Kantons Zürich unter anderem verlangen:

- **Auskunft:** [Das Organ gibt auf Anfrage eine Auskunft aus dem Protokoll.] Das System liefert dafür eine Übersicht zu
  Ihrem Konto: Zeitpunkt, Art des Vorgangs, Ihre Rolle dabei (handelnd oder betroffen) und Ergebnis, bei
  zusammengefassten Zugriffen auch Anzahl, Beginn und letzten Zeitpunkt. Sie nennt nichts
  über Dritte und sagt, ob sie vollständig ist und welchen Umfang sie hat: Einträge dieser Schule. Den Teil ohne Schule
  holt die Schule beim Plattformbetrieb; Einträge anderer Schulen verlangen Sie dort. Gescheiterte
  Anmeldungen über einen Anbieter nennen kein Konto und lassen sich niemandem zuordnen. «Vollständig» heisst: nichts
  abgeschnitten; abgelaufene Einträge sind gelöscht. [Ob Sie zusätzliche Angaben erhalten und ob die Auskunft bei einem
  laufenden Verfahren eingeschränkt wird, entscheidet das Organ im Einzelfall.]
  Zu einem einzelnen Datensatz (z. B. den Angaben zu Ihrem Kind) kann das Organ zeigen, wann Personen oder Dienste auf
  besonders geschützte Angaben zugegriffen haben und wann sie bekannt gegeben wurden, ohne Inhalt und ohne Namen.
- die **Berichtigung** unrichtiger Angaben; geschützte Einträge lassen sich nicht ändern, Sie können aber eine
  Stellungnahme beilegen lassen,
- die **Löschung** oder Sperrung, soweit sie nicht mehr nötig sind und keine Aufbewahrungspflicht besteht.

Wenden Sie sich dazu an [Kontakt des Organs]. Bei Fragen oder Beschwerden können Sie sich auch an die
Datenschutzbeauftragte bzw. den Datenschutzbeauftragten des Kantons Zürich wenden: [Kontakt]. [Weitere Rechte nach
Personalrecht, z. B. Mitwirkung der Personalvertretung: vom Organ zu ergänzen.]

#### 6. Fragen

[Kontaktstelle, Telefon, E-Mail, Erreichbarkeit]

---

## Abgleich mit dem umgesetzten Protokoll

Quelle: Konzept «Sicherheitsprotokoll», F76 bis F81, `src/Security/SecurityRetention.php`, `src/Access/AuditLog.php`,
`src/Access/AccessAdministration.php`, `config/eduksx.php` (`security_log`).

| Aussage im Text | Grundlage | Status |
| --- | --- | --- |
| Protokollumfang: Ablehnungen, privilegierte und besonders schützenswerte Zugriffe, Bekanntgaben, Exporte, `access.*`, Notfallzugriff, Gäste, Servicekonten, Rechte mit `audit`; übrige erlaubte Zugriffe nicht einzeln; fachliche Plattformrechte zusammengefasst | E33, E105; `AccessAudit::toSecurityLog()` (`access.decision.allowed`, `.denied`, `.sensitive`, `.exported`) | Im Test |
| Keine Inhalte, Codes, Links, Geheimnisse im Protokoll | Konzept «Sicherheitsprotokoll», `SecurityLog` | Im Test |
| Meldung auffälliger Vorgänge ohne Namen; Mail an die Person bei einer ungewohnten Umgebung; vor dem Einschalten informieren (Schwellen und Merkmal **ZU PRÜFEN**) | F140 g bis i; `Security\Alerts`, `Auth\SignInEnvironment` (#298, #385) | Im Test |
| Fristen 12 Monate bzw. 5 Jahre je Kategorie | E40; `SecurityRetention::DAYS` | Im Test |
| Zugriffe mit besonders schützenswerten Rechten 5 Jahre, Zugriffe mit erhöhtem Schutz 12 Monate | E81, E77 l; `access.decision.sensitive` in Kategorie `sensitive` (#315) | Im Test |
| Frist ab Ende der Zuweisung bei Rollen und Freigaben; höchstens 10 Jahre ohne Ende | F76; `FROM_END`, `MAX_DAYS` | Im Test |
| Nach Ablauf bleibt eine leere Hülle ohne Angaben zur Person | F76; `SecurityRetention::CONTENT` | Im Test |
| Auskunft: Schule gibt sie, Plattformbetrieb liefert den Teil ohne Schule zu (**ZU PRÜFEN** durch die Fachperson Datenschutz) | #434; `scope` in der Auskunft | Im Test |
| Halt bei Vorfall, Auskunftsgesuch oder Verfahren | F78; `SecurityHolds` | Im Test |
| Bekanntgaben an Stellen ohne Anmeldung (z. B. Volksschulamt, KESB): erfasst werden Grundlage (Typ und Verweis), Art der empfangenden Stelle und die Referenzen der Datensätze, nie Angaben zur empfangenden Person; Aufbewahrung 5 Jahre; Auskunft nach Datensatz noch offen (O15) | F89; `Security\Disclosures` (#317) | Im Test |
| Lesen nur eigene Organisation, mit `access.audit.read`; Export mit `access.audit.export`, Begründung, zweitem Faktor | R43, E75, F81; `AuditLog` | Im Test |
| Leserechte ab Werk: Datenschutz, ISV, Revision; Export nur Datenschutz und ISV; nicht Organisations-Admin | E75; `AccessAdministration::TEMPLATE` | Im Test |
| Jede Abfrage nennt Zweckkategorie und Geschäftsnummer; An- und Abmeldungen nur auf ausdrückliche Wahl im Export | F140 b; `AuditPurpose` (Core #436) | Im Test |
| Auskunft zu einem Datensatz: Zugriffe auf Felder mit erhöhtem Schutz, Bekanntgaben, Dienste; ohne Inhalt und ohne handelnde Person | F140 d; `AuditLog::record()` (Core #299) | Im Test |
| Zugriffe von Diensten auf die Daten der eigenen Schule | F140 c; `AuditLog::services()` (Core #558) | Im Test |
| Jede Abfrage steht im Protokoll, auch abgewiesene | F81 (`access.audit.viewed`, `.disclosed`, `.exported`) | Im Test |
| Auskunft zu einem Konto: Zeitpunkt, Aktion, Rolle, Ergebnis, bei Zusammenfassungen Anzahl und Zeitraum; sagt, ob vollständig | F81, F105 c; `AuditLog::subject()` | Im Test |
| Export höchstens 5000 Einträge | F81 | Im Test |
| Notfallzugriff: Meldung und Sichtung innert 5 Arbeitstagen | E42 | Im Test |
| Kontrolle und Vergabe nie bei derselben Person | E47 | Im Test |
| Anmeldung über einen Anbieter (OIDC): `login.*`, `identity.*`, `logout.succeeded`, `step_up.*` mit Zeitpunkt, Anbieter, interner Konto-ID, Fehlercode und «Faktor vom Anbieter ja/nein»; nie Subjekt, Domäne, `acr`/`amr`, E-Mail-Adresse, Token oder IP; Aufbewahrung 1 Jahr | Core #220, #353; `FederationAudit` | Im Test |
| Anmeldung über Ident mit bekannter Schule: Zeitpunkte von Anmelden, Abmelden, Verknüpfen und Bestätigen stehen im Protokoll der Schule; lesen dürfen sie Personen mit `access.audit.read`, nie zur Leistungs- oder Verhaltenskontrolle. Gescheiterte Anmeldungen ohne bekannte Schule liest nur die Plattform | Core #428; O5 | Im Test |

## Offene Punkte

Diese Punkte betreffen den Text und sind noch nicht entschieden; der Text nennt sie als «vom Organ zu regeln».

| Nr. | Punkt | Quelle | Status |
| --- | --- | --- | --- |
| P1 | Vereinbarkeit mit dem Personalrecht, Beteiligung der Personalvertretung | O5 der Folgenabschätzung; Organ | Offen |
| P2 | Fristen durch das Organ bestätigen oder anpassen | O4, Konzept «Offen je Etappe» | Offen |
| P3 | Umfang der Auskunft an die betroffene Person und Einschränkung bei laufendem Verfahren | F81 (c) | Offen |
| P4 | Aufbewahrung und Löschung der Exportdatei | F81 (e) | Offen |
| P5 | Seite «Protokoll» in der Rechteverwaltung: bis dahin liest nur, wer den Baustein aufruft | F81 (b) | Offen |
| P6 | Wer einen Halt setzen darf und ob es eine zweite Person braucht | F78 | Offen |

## Verlauf

- 2026-12-18: Bekanntgaben mit Grundlage und Kategorie der Stelle (F89, #317).
- 2026-12-18: Zugriffe mit besonders schützenswerten Rechten 5 Jahre, mit erhöhtem Schutz 12 Monate (E81, #315).
- 2026-12-18: angelegt (#242), nachdem das Zugriffsprotokoll (#157, #188) umgesetzt ist.
