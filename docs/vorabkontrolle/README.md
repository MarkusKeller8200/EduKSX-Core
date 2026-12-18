# Unterlagen für die Vorabkontrolle – Ident und Rollenmodell

Stand: 2026-12-18 · Erstellt von: Claude (Entwurf, #244) · Geprüft durch Fachperson: **OFFEN** ·
Freigabe durch die verantwortliche Stelle: **OFFEN**

Dieses Paket bereitet die Unterlagen vor, die ein öffentliches Organ im Kanton Zürich (Schule bzw. Schulgemeinde) der
Datenschutzbeauftragten zur Vorabkontrolle vorlegt, wenn es EduKSX im Plattformbetrieb mit EduKSX-Ident einsetzt.
Ident und das Rollen- und Berechtigungsmodell des Core werden als **ein Paket** vorbereitet (Entscheid
Projektverantwortliche:r, 18.12.2026; [Ident #42](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/42),
Folge-Issue [Ident #68](https://github.com/MarkusKeller8200/EduKSX-Ident/issues/68)).

**Was das Paket ist und was nicht:** Es ist eine Arbeitshilfe des Projekts und keine Rechtsberatung. Das Einreichen
und jede rechtliche Wertung bleiben beim öffentlichen Organ und bei der Datenschutzbeauftragten. Die Unterlagen
enthalten keine Personendaten und keine Einzelheiten zur Absicherung des Betriebs; solche Angaben ergänzt das Organ
mit dem Betrieb in seiner eigenen, nicht öffentlichen Fassung.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. «Im Test» heisst hier: als Entwurf zur Prüfung
vorgelegt.

## 1. Bestandteile

Nach dem Merkblatt «Vorabkontrolle» der Datenschutzbeauftragten des Kantons Zürich (V 3.1, Oktober 2025) gehören zur
Einreichung vier Unterlagen.

| Nr. | Unterlage | Wo | Wer füllt aus | Status |
| --- | --- | --- | --- | --- |
| 1 | Datenschutz-Folgenabschätzung auf dem Formular der Datenschutzbeauftragten | [FORMULAR-DSFA.md](FORMULAR-DSFA.md) (Inhalte je Feld, zum Übertragen) | Projekt bereitet vor, Organ übernimmt, ergänzt und unterschreibt | Im Test |
| 2 | Informationssicherheits- und Datenschutzkonzept (ISDS-Konzept, nach Hermes) | [ISDS-KONZEPT.md](ISDS-KONZEPT.md) | Projekt bereitet vor, Organ und Betrieb ergänzen | Im Test |
| 3 | Rechtsgrundlagenanalyse | [VORLAGE-RECHTSGRUNDLAGENANALYSE.md](../VORLAGE-RECHTSGRUNDLAGENANALYSE.md) (Vorlage des Projekts, #241) | Organ | Offen |
| 4 | Bei Auslagerung: Nachweis der Geheimhaltungspflichten und Vertragsentwurf | [Vorlage Auftragsbearbeitung](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/vorlagen/AUFTRAGSBEARBEITUNG-ZH.md) (EduKSX-Architektur) | Organ mit Betrieb | Offen |

Als Beilagen dienen die ausführlichen Fassungen, aus denen das Formular zusammengezogen ist:

| Beilage | Wo | Status |
| --- | --- | --- |
| Folgenabschätzung zum Rollenmodell (28 Risiken, offene Punkte O1–O14) | [DATENSCHUTZ-FOLGENABSCHAETZUNG.md](../DATENSCHUTZ-FOLGENABSCHAETZUNG.md) | Im Test |
| Folgenabschätzung von Ident | [EduKSX-Ident, DATENSCHUTZ-FOLGENABSCHAETZUNG.md](https://github.com/MarkusKeller8200/EduKSX-Ident/blob/main/docs/DATENSCHUTZ-FOLGENABSCHAETZUNG.md) | Im Test (Entwurf mit den Risiken I1 bis I14, Ident #68) |
| Verzeichnis der Bearbeitungen von Ident | [EduKSX-Ident, DATENSCHUTZ-VERZEICHNIS.md](https://github.com/MarkusKeller8200/EduKSX-Ident/blob/main/docs/DATENSCHUTZ-VERZEICHNIS.md) | In Arbeit (Rechtsgrundlagen, Löschfristen und Datenort offen) |
| Rollenkonzept | [KONZEPT-ROLLEN.md](../KONZEPT-ROLLEN.md) | Im Test |
| Musterinformation zum Zugang ohne Konto | [MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md](../MUSTERINFORMATION-ZUGANG-OHNE-KONTO.md) (#243) | Im Test |
| Musterinformation für Mitarbeitende | #242 | Offen |

## 2. Fragen an die Datenschutzbeauftragte

Das Projekt kann diese drei Fragen nicht selbst entscheiden. Sie stehen ausformuliert in
[FORMULAR-DSFA.md, Beilage A](FORMULAR-DSFA.md#beilage-a-fragen-an-die-datenschutzbeauftragte), damit das Organ sie mit
der Einreichung stellen kann.

| Nr. | Frage | Herkunft | Haltung des Projekts | Status |
| --- | --- | --- | --- | --- |
| F1 | Ist die Vorabkontrolle nötig, und können Ident und Rollenmodell gemeinsam eingereicht werden? | O2 | Im Plattformbetrieb voraussichtlich nötig; ein Paket | Offen |
| F2 | Genügt beim Notfallzugriff des Plattformbetriebs die nachträgliche Sichtung, ohne vorgängige Freigabe durch eine zweite Person? | O7, E42 | E42 bleibt, bis die Antwort vorliegt | Offen |
| F3 | Treffen die Merkmale «automatisierte Einzelentscheidungen» und «systematische Überwachung» zu? | O8 | Beide eher nein | Offen |
| F4 | Erweitert die Datensicherung im Core (verschlüsselter Dump, Download nur für den Umzug einer Instanz, Löschregister) die Vorabkontrolle? Genügen 30 Tage Verbleib gelöschter Daten in Snapshots? | O13 | Ja, als Nachtrag im selben Paket; Download auf `prod` bleibt bis zur Antwort ausgeschaltet | Offen |

## 3. Was das Organ vor der Einreichung tut

| Nr. | Schritt | Status |
| --- | --- | --- |
| 1 | Aktuelles Formular «Datenschutz-Folgenabschätzung» bei der Datenschutzbeauftragten beziehen ([datenschutz.ch](https://www.datenschutz.ch)) und die Inhalte aus [FORMULAR-DSFA.md](FORMULAR-DSFA.md) übertragen | Offen |
| 2 | Felder in eckigen Klammern ausfüllen: Organ, Kontaktperson, Anzahl Betroffene, Termine, Unterschriften | Offen |
| 3 | Bewertung der Risiken mit einer Fachperson prüfen und zur eigenen machen (O1) | Offen |
| 4 | ISDS-Konzept mit dem Betrieb ergänzen: Systeme und Netz, Sicherung, Wiederherstellung, Notfallorganisation (nicht öffentliche Fassung) | Offen |
| 5 | Rechtsgrundlagenanalyse ausfüllen ([Vorlage](../VORLAGE-RECHTSGRUNDLAGENANALYSE.md), #241) | Offen |
| 6 | Vertrag über das Bearbeiten im Auftrag und Nachweis der Geheimhaltungspflichten beilegen | Offen |
| 7 | Zeitpunkt mit der Datenschutzbeauftragten vereinbaren: Die Vorabkontrolle findet in der Konzeptphase statt, spätestens vor dem Produktivbetrieb | Offen |

## 4. Grenzen dieses Entwurfs

| Punkt | Folge | Status |
| --- | --- | --- |
| Das Formular der Datenschutzbeauftragten lag beim Schreiben nicht im Original vor. Der Aufbau folgt einer beim Kanton veröffentlichten Fassung der Vorlage (Hermes-Vorlagen des Kantons Zürich) und den Merkblättern | Vor dem Übertragen den Aufbau mit dem aktuellen Formular vergleichen | Offen |
| Ident erfüllt das beschlossene Rollenmodell noch nicht: Das Token nennt die Rollen aller Module ohne Bezug zur Organisation (I1), Zugehörigkeiten bestätigt heute nur der Plattformbetrieb (I2), Konten ohne abgeschlossene Anmeldung haben keinen Löschweg (I13), ausserhalb von Edulog entstehen Konten ohne Rollenprüfung (I14) | Vor der Einreichung schliessen oder im Formular als geplante Massnahme mit Termin führen (N1) | Offen |
| Ident hält in `docs/DATENSCHUTZ.md` fest «keine besonderen Personendaten»; das Formular kreuzt das Merkmal vorsorglich an, weil Zuweisungen auf einzelne Lernende mit Etappe 3 bei Ident liegen werden | Beim Fertigstellen der Folgenabschätzung von Ident abgleichen (Ident #68) | Offen |
| Die Etappen 3 und 4 (Zuweisungen und Gegenstellen in Ident, externe Schulgemeinden) sind noch nicht gebaut | Die Unterlagen beschreiben das beschlossene Konzept; vor dem Produktivbetrieb werden sie gegen den gebauten Stand nachgeführt | Offen |
| Verweise meinen das bisherige IDG; das totalrevidierte IDG ist noch nicht in Kraft | Begriffe und Paragrafen vor der Einreichung prüfen (EduKSX-Architektur #234) | Offen |

## 5. Quellen

- Gesetz über die Information und den Datenschutz des Kantons Zürich (IDG, LS 170.4), § 10; Verordnung (IDV,
  LS 170.41), § 24 (bisheriges Recht)
- Datenschutzbeauftragte des Kantons Zürich: Merkblatt «Vorabkontrolle» (V 3.1, Oktober 2025), Merkblatt
  «Datenschutz-Folgenabschätzung» (V 2.1, Oktober 2025), Formular «Datenschutz-Folgenabschätzung»,
  [datenschutz.ch](https://www.datenschutz.ch)
- EduKSX-Architektur:
  [KONZEPT-DATENSCHUTZ-ZH](https://github.com/MarkusKeller8200/EduKSX-Architektur/blob/main/docs/KONZEPT-DATENSCHUTZ-ZH.md)

## 6. Verlauf

- 2026-12-18: angelegt als Entwurf (#244).
