# Datensicherung im Core – heruntergeladene Kopien, Verzeichnis und Information

Stand: 2026-12-18 (Entwurf, #279) · Grundlage: EduKSX-Architektur `docs/KONZEPT-DATENSICHERUNG.md` (SI1–SI21,
BESCHLOSSEN), Rollenkonzept E78, Folgenabschätzung Risiken 24 bis 28.

Dieses Dokument enthält die Regel für heruntergeladene Kopien (SI20) und Textbausteine für das Verzeichnis der
Bearbeitungen und die Information der Organisationen. Die Textbausteine sind Vorlagen: Das öffentliche Organ prüft,
passt an und verantwortet sie. Es ist keine Rechtsauskunft.

## 1. Regel für heruntergeladene Kopien (SI20)

Der Download ist ab Werk aus. Der Betrieb schaltet ihn nur für den **Umzug einer Instanz** ein (SI10), im
Plattformkontext und nur, wenn der Betrieb aus mindestens zwei Personen besteht (SI4). In Registry bleibt er aus. Im
Selbst-Hosting bleibt er aus, weil die Schule dort auch den Schlüssel hält.

| Nr. | Regel | Wer | Status |
| --- | --- | --- | --- |
| K1 | **Zweck:** Eine Kopie wird nur für den Umzug einer Instanz heruntergeladen. Der Grund steht mit Geschäftsnummer im Sicherheitsprotokoll; das Feld nimmt nur eine Nummer oder einen kurzen Text auf und darf keine Namen enthalten (die Prüfung weist Adressen ab, Namen kann sie nicht erkennen) | Betrieb | Im Test (#280), Offen (Anleitung) |
| K2 | **Ablageort:** nur auf einem verschlüsselten Datenträger des Betriebs bzw. direkt im Zielsystem des Umzugs, nie in E-Mail, Chat, Ticket, privatem Speicher oder einem nicht freigegebenen Cloud-Dienst | Betrieb | Offen |
| K3 | **Frist:** Die Kopie wird gelöscht, sobald der Umzug geprüft ist, spätestens nach 30 Tagen | Betrieb | Offen |
| K4 | **Vernichtungsnachweis:** Datum, Kennung der Sicherung (aus der Liste, ohne Pfad), Geschäftsnummer und vernichtende Person im 1Password-Eintrag des Umzugs bzw. im Betriebsjournal | Betrieb | Offen |
| K5 | **Schlüssel:** Die Person, die herunterlädt, hält nicht den privaten Schlüssel (SI4). Die Kopie bleibt verschlüsselt, bis sie im Zielsystem per Befehl zurückgespielt wird; entschlüsselt wird nie auf einem Arbeitsplatz | Betrieb | Offen |
| K6 | **Schlüsselwechsel als zusätzlicher Schutz:** Alte Kopien werden erst unlesbar, wenn der alte private Schlüssel samt Notfallkopie vernichtet ist (MarKusSX-Operation `docs/DATENSICHERUNG-CORE.md` §4). Er ersetzt K3 und K4 nicht | Betrieb | Offen |
| K7 | **Verlust:** Geht eine Kopie oder ein Schlüssel verloren, gilt der Ablauf nach DB-Standard B13: Schlüssel sofort wechseln, alle Organisationen der Instanz benachrichtigen. Die Meldepflicht nach IDG ist **ZU PRÜFEN** (O13) | Betrieb, Organ | Offen |
| K8 | **Austritt einer Organisation:** Snapshots des Core enthalten ihre Daten bis zu ihrem Ablauf (höchstens 30 Tage), die Sicherung des Betriebs nach dessen Fristen (heute höchstens 6 Monate); Kopien fallen unter K3 (SI21). Im Vertrag über das Bearbeiten im Auftrag festhalten | Organ, Betrieb | Offen |

## 2. Textbaustein für das Verzeichnis der Bearbeitungen

> **Datensicherung des Moduls (Baustein des Core).** Zweck: Wiederherstellen nach Fehlern und Umzug einer Instanz.
> Bearbeitet werden alle Daten des Moduls als verschlüsselter Abzug (Dump); Dateien ausserhalb der Datenbank sichert der
> Betrieb separat. Verschlüsselung mit dem öffentlichen Schlüssel des Plattformbetriebs; den privaten Schlüssel hält der
> Betrieb getrennt vom Server. Aufbewahrung: Abzüge höchstens 30 Tage, Verzeichnis eines gelöschten Abzugs ohne Inhalt
> 1 Jahr; die Sicherung des Betriebs nach dessen Betriebskonzept (heute höchstens 6 Monate). Ein Download ist nur für den Umzug einer Instanz vorgesehen und ab Werk ausgeschaltet; heruntergeladene
> Kopien werden spätestens nach 30 Tagen nachweislich vernichtet. Endgültig gelöschte Personen werden in einem
> Löschregister (nur technische Kennung, Zeitpunkt und Grund) festgehalten, damit sie nach einem Zurückspielen gelöscht
> bleiben. Empfänger: keine; Bearbeitung durch den Plattformbetrieb im Auftrag.

| Punkt | Status |
| --- | --- |
| Textbaustein bereitgestellt | Im Test |
| Ins Verzeichnis jedes einsetzenden Organs übernommen | Offen (Organ) |

## 3. Textbaustein für die Information der Organisationen

> Das Modul erstellt regelmässig verschlüsselte Sicherungen seiner Datenbank. Sie enthalten die Daten aller
> Organisationen der Instanz und werden höchstens 30 Tage aufbewahrt; die Sicherung des Plattformbetriebs höchstens
> [Frist des Betriebs, heute 6 Monate]. Gelöschte Daten können bis dahin in einer Sicherung enthalten sein; nach einem Zurückspielen werden endgültig gelöschte Personen (Eintrag im
> Löschregister) vor der ersten Anfrage wieder gelöscht. Nur der
> Plattformbetrieb kann Sicherungen sehen, erstellen und zurückspielen, nie die Organisation selbst. Ein Abzug des
> Moduls verlässt den Server nur beim Umzug einer Instanz und wird danach vernichtet; die Sicherung des Betriebs liegt
> verschlüsselt bei [Anbieter des Betriebs, heute Infomaniak Swiss Backup, Schweiz]. Tritt Ihre Organisation aus, sind ihre Daten nach
> Ablauf dieser Fristen auch aus den Sicherungen entfernt.

| Punkt | Status |
| --- | --- |
| Textbaustein bereitgestellt | Im Test |
| In die Information der Organisationen und den Vertrag über das Bearbeiten im Auftrag übernommen | Offen (Organ, Betrieb) |

## 4. Verlauf

- 2026-12-18: angelegt als Entwurf (#279).
