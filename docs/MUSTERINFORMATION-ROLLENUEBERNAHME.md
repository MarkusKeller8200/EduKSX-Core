# Musterinformation: Übernahme bestehender Rollen (für Mitarbeitende)

Stand: 2026-12-28 · Grundlage: [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) E83, F85 a, F129; Baustein `Access\RoleProposals`
(#292, #365) · Status der Vorlage: **Im Test**

**Hinweis für die Schule (nicht Teil des Textes für die Mitarbeitenden):**

- Der Text ist ein Muster. Die Schule ist für die Information verantwortlich, ergänzt die Stellen in `[eckigen Klammern]` und streicht,
  was nicht zutrifft. Das Projekt gibt keine Rechtsauskunft.
- Die Schule informiert, **bevor** der Betrieb die Vorschläge anlegt (`eduksx:rollen-uebernehmen`). Das System verschickt nichts.
- **Auskunft:** Die Schule sieht in der Auskunft zu einem Konto nur ihre eigenen Vorschläge. Plattformrollen und Vorschläge dafür liefert der
  Plattformbetrieb; das ist ab Werk ausgeschaltet (`eduksx.access_platform.audit_enabled`), bis die Fachperson es beurteilt hat.
- Keine Namen und keine Rollen einzelner Personen in den Text aufnehmen.

## Mustertext für Mitarbeitende

### Neue Rollen in [Name des Moduls]

Am [Datum] stellt [Name der Schule] die Rechte in [Name des Moduls] um. Ihre bisherige Rolle wird durch eine neue ersetzt.

**Was passiert?** Das System schlägt für Ihr Konto eine neue Rolle vor. Der Vorschlag beruht auf Ihrer bisherigen Rolle. Er gilt nicht von
selbst: [Funktion der zuständigen Person] prüft ihn und bestätigt ihn oder lehnt ihn ab. Bei manchen Rollen muss eine zweite Person zustimmen.

**Was heisst das für Sie?** Sie müssen nichts tun. Bis zur Umstellung arbeiten Sie weiter wie bisher. Fehlt Ihnen danach ein Recht, melden
Sie sich bei [Kontakt].

**Welche Angaben werden verwendet?** Die technische Kennung Ihres Kontos, Ihre bisherige und die vorgeschlagene Rolle, die Nummer des
Auftrags und die Zeitpunkte. Dazu kommt, wer den Vorschlag geprüft hat.

**Wie lange bleiben sie?** Ein offener Vorschlag verfällt nach [30] Tagen. Mit dem Entscheid oder dem Verfall wird die bisherige Rolle aus
dem Vorschlag gelöscht. Der Vorschlag selbst wird ein Jahr nach dem Entscheid oder dem Verfall gelöscht. Für die neue Rolle und das Sicherheitsprotokoll gelten eigene
Fristen: [Verweis auf die Information zur Protokollierung].

**Ihre Rechte:** Sie können Auskunft über Ihre Angaben verlangen und falsche Angaben berichtigen lassen. Wenden Sie sich an [Kontakt].
Rechtsgrundlage: [von der Schule einzutragen].

## Abgleich mit der Umsetzung

| Aussage im Text | Grundlage | Status |
| --- | --- | --- |
| Nichts gilt von selbst; zweite Person bei sensiblen Rollen und Plattformrollen | E83; `RoleProposals::confirm()`, `confirmPlatform()` | Im Test |
| Verfall nach 30 Tagen (`eduksx.access_takeover.valid_days`, höchstens 90), Löschung 1 Jahr nach Entscheid oder Verfall | F85; `RoleProposals::validDays()`, `KEEP_DAYS` | Im Test |
| Bisherige Rolle wird mit Entscheid oder Verfall entfernt | F85; Regel der Datenbank | Im Test |
| Auskunft nennt die Vorschläge zum eigenen Konto, ohne prüfende Person | F129; `AuditLog::subject()` | Im Test |
| Wortlaut und Zeitpunkt der Information | Schule | Offen |
