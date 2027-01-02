# Musterinformation: Zugang ohne Konto

Stand: 2027-01-02 · Grundlage: Baustein `Access\GuestAccess`, [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) Version 1.80 (R13, E44,
E70, E71, E103, F145, F151) · Issue #243 · Status der Vorlage: **Im Test**

**Hinweis für das Organ und die Module (nicht Teil des Textes für die Betroffenen):**

- Der Text unten ist ein Muster. Das öffentliche Organ, das EduKSX einsetzt, ist für die Information der Betroffenen
  verantwortlich. Es ergänzt die Stellen in `[eckigen Klammern]`, streicht, was auf den eigenen Einsatz nicht zutrifft,
  und prüft die Angaben zu Rechtsgrundlage und Rechten selbst. Das Projekt gibt keine Rechtsauskunft.
- Der Text stimmt mit dem Baustein `GuestAccess` überein: Frist höchstens 90 Tage, Einmalcode 8 Zeichen und höchstens
  10 Minuten gültig, Zugangscode 13 Zeichen, jeder Zugriff protokolliert, Sperre nach Fehlversuchen. Stellt das Organ
  die Werte in `eduksx.guest_access` kürzer ein (Laufzeit, Sitzungsdauer, Fehlversuche), passt es den Text an.
- **Zwei Varianten:** Wo der Code erst auf Anforderung in der laufenden Anmeldung entsteht und an dieselbe Adresse wie
  der Link geht (E70), gilt Variante A. Wo Eltern einen Zugangscode im Brief erhalten (E71), gilt Variante B. Sie
  schliessen sich je Zugang aus: Solange ein Zugangscode gilt, gibt es keine Einmalcodes ausser dem, der in Variante B
  nach dem Zugangscode entsteht (E103).
- **Variante B seit E103:** Der Zugangscode genügt nie allein; jede Anmeldung braucht zusätzlich einen Einmalcode über
  einen zweiten Kanal: E-Mail oder SMS (entschieden 21.12.2026). Das Modul hält dafür je Zugang genau eine Adresse und
  löscht sie mit dem Ende des Zugangs (E103 e). Eltern ohne E-Mail und SMS erhalten den Einmalcode bei Bedarf
  persönlich oder am Telefon von der Schule (E103 f).
- **Lernende:** Lernende erhalten vorerst keinen eigenen Zugang ohne Konto; der Zugang läuft über die Eltern. Module
  schreiben deshalb keine Information an Lernende und stellen für sie keine Zugänge aus. Die Anpassung des Konzepts
  läuft über EduKSX-Architektur (#235).
- Keine Personendaten in den Text aufnehmen; Namen, Adressen und Fristen setzt das Modul beim Versand ein.
- Das Modul stellt die Information zu, wenn es den Zugang ausstellt, und legt sie jederzeit abrufbar ab.

Status an jedem Punkt: Offen · In Arbeit · Im Test · Erledigt 🟢. Vorbelegung für das Organ: «Offen».

---

## Mustertext für Betroffene

### Information zu Ihrem Zugang ohne Konto

Sie haben von [Name der Schule bzw. des Organs] einen Zugang zu [Name des Moduls] erhalten, ohne dass Sie ein eigenes
Konto anlegen mussten. Mit diesem Text erfahren Sie, was dabei mit Ihren Angaben geschieht, wie Sie Ihren Zugang
schützen und welche Rechte Sie haben.

**Wer diesen Zugang erhält:** Eltern bzw. Erziehungsberechtigte und abgebende Lehrpersonen. Kinder und Jugendliche
erhalten keinen eigenen Zugang; ihre Angelegenheiten laufen über die Eltern.

#### 1. Wozu dient der Zugang?

Der Zugang dient nur diesem Zweck: [Zweck, z. B. «Angaben zum Übertritt Ihres Kindes einsehen und ergänzen» bzw.
«Angaben zur Klasse im Übertritt an die aufnehmende Schule übergeben»]. Er gibt Ihnen genau die Rechte, die dafür nötig
sind, und nur für [Klasse bzw. Kind, Übertritt]. Er gibt Ihnen keine weitergehenden Rechte und keinen Zugang zu anderen
Daten. Verantwortlich für die Bearbeitung ist [Name des Organs, Kontakt]. Rechtsgrundlage: [vom Organ einzutragen].

#### 2. Wie lange gilt der Zugang?

Der Zugang gilt bis [Datum], höchstens aber 90 Tage ab dem Ausstellen. Er endet früher, wenn der Zweck erfüllt ist,
[Name des Organs] ihn widerruft oder Sie ihn nicht mehr brauchen. Nach dem Ende können Sie sich nicht mehr anmelden.
Eine Sitzung endet ausserdem, wenn Sie [30 Minuten] nichts tun, und nach höchstens [4 Stunden]; danach melden Sie sich
neu an. Wenn Sie fertig sind, melden Sie sich mit «Abmelden» ab.

#### 3. Was wird gespeichert und protokolliert?

- **Gespeichert** sind: Ihr Zugang (eine technische Kennung), sein Zweck, die Rechte und der Bereich, für den er gilt,
  die Frist, die Art, wie Link und Code zugestellt wurden (z. B. «E-Mail» oder «Brief», ohne die Adresse), und
  Zeitpunkte der Nutzung. Link und Codes sind nur in verschlüsselter Form (als Hash) gespeichert und für niemanden
  lesbar, auch nicht für die Verwaltung.
- **Protokolliert wird jeder Zugriff** mit diesem Zugang: Ausstellen, Anfordern und Zustellen eines Codes, jede
  Anmeldung, jeder Fehlversuch, Sperre und Entsperrung, Widerruf, sowie Zugriffe auf Daten in der Sitzung. Das
  Protokoll nennt die technische Kennung des Zugangs und der Sitzung, nicht Ihren Namen, und nie Link, Code oder Adresse.
- Das Protokoll dient der Sicherheit und der Aufklärung von Missbrauch, nicht der Kontrolle Ihres Verhaltens. Es wird
  [Dauer gemäss Einstellung des Organs] aufbewahrt und danach gelöscht. Wer es lesen darf: [Rollen gemäss Organ, z. B.
  Datenschutz- und Sicherheitsverantwortliche].
- Ihre Adresse (E-Mail, Telefonnummer oder Postadresse), an die [Name des Organs] Link und Code schickt, verwendet es nur
  dafür und behält sie nicht länger als nötig.

#### 4. So schützen Sie Ihren Zugang

Ihr Zugang besteht aus einem **Link** und einem **Code**. Wer beides hat, kommt in Ihren Zugang hinein. Deshalb:

- Geben Sie Link und Code **nie weiter**, auch nicht an Verwandte, Lehrpersonen oder Mitarbeitende der Schule.
  Mitarbeitende fragen nie nach Ihrem Code.
- **Variante A (Code auf Anforderung):** Der Link kommt per [E-Mail/SMS]. Den Code verlangen Sie erst, wenn Sie sich
  anmelden, indem Sie auf der Seite «Code senden» wählen. Er geht an dieselbe Adresse wie der Link, ist 8 Zeichen lang,
  gilt **einmal** und höchstens **10 Minuten**. Wer Ihr Postfach oder Ihr Telefon lesen kann, kann damit Link und Code
  sehen; schützen Sie diese Geräte und löschen Sie die Nachricht, wenn Sie fertig sind. Fordern Sie keinen Code an, wenn
  Sie sich nicht anmelden wollen.
- **Variante B (Zugangscode im Brief):** Den Link erhalten Sie per [E-Mail/SMS], den **Zugangscode** (13 Zeichen) in
  einem **separaten Brief** oder persönlich, nie zusammen mit dem Link. Der Zugangscode gilt bis zum Ende des Zugangs,
  aber **nie allein**: Nach dem Zugangscode erhalten Sie bei jeder Anmeldung zusätzlich einen **Einmalcode** (8 Zeichen)
  per [E-Mail/SMS] an die eine Adresse, die Sie der Schule dafür angegeben haben. Die Schule nutzt diese Adresse nur dafür
  und löscht sie, wenn der Zugang endet, spätestens nach 90 Tagen. Der Einmalcode gilt **einmal** und höchstens **10 Minuten**
  und nur in der Anmeldung, in der Sie den Zugangscode eingegeben haben. Den Einmalcode erhalten Sie nie per Brief.
  Haben Sie keine E-Mail-Adresse und kein Mobiltelefon, erhalten Sie den Einmalcode bei Bedarf von [Kontakt der Schule]
  persönlich oder am Telefon; er gilt dann höchstens [10] Minuten, einmal und nur zusammen mit dem Zugangscode. Die
  Schule fragt Sie nie nach dem Zugangscode. Bewahren Sie den Brief sicher
  auf und vernichten Sie ihn nach dem Ende des Zugangs.
- Öffnen Sie den Link nur in Ihrem eigenen Gerät und Browser, nicht an einem fremden oder öffentlichen Computer. Teilen
  Sie ihn nicht in Chats, sozialen Medien oder Foren und fügen Sie ihn nicht in Dokumente ein.
- **Sperre:** Wird ein Code während der Anmeldung mehrmals falsch eingegeben, sperrt sich der Zugang automatisch. Das schützt vor Raten. Ein
  Tippfehler im Zugangscode wird meist sofort erkannt und zählt nicht. Wer den Link kennt, kann den Zugang in Variante B durch falsche
  Zugangscodes sperren; [Name des Organs] entsperrt ihn oder stellt Ihnen einen neuen Link aus.
- **Auf Wunsch ohne Brief:** Möchten Sie keinen Brief, stellt [Name des Organs] Ihren Zugang auf Variante A um. Der Zugangscode gilt dann nicht mehr.
  Wer Ihr Postfach lesen kann, kann damit Link und Code sehen.
- **[Nur für abgebende Lehrpersonen, wenn eingeschaltet] Besonders schützenswerte Angaben:** Bevor Sie solche Angaben erfassen, lesen oder drucken, geben Sie
  nochmals einen Code ein. Sie erhalten ihn per SMS, am Telefon oder persönlich, nie per E-Mail; er gilt höchstens 15 Minuten. Sie sehen, was Sie selbst
  erfasst haben. Gibt die Schule es frei, sehen Sie auch die Einträge anderer abgebender Lehrpersonen derselben Klasse, und diese sehen Ihre. Jeder
  Zugriff steht im Protokoll.
- **[Nur, wenn der Druck freigegeben ist] Rückseite drucken:** Drucken Sie nur an einem Drucker der Schule, lassen Sie das Blatt nicht liegen und behalten
  Sie keine Kopie oder Datei. Fehldrucke und ersetzte Blätter vernichten Sie sofort. Geben Sie das Blatt nur Erziehungsberechtigten, für die keine
  Zustellsperre gilt. Unterschrieben geht es persönlich oder verschlossen und als vertraulich bezeichnet an [aufnehmende Schule]. Dort öffnen es nur
  Schulleitung, schulische Heilpädagogik und Sekretariat.

#### 5. Wenn etwas schiefgeht: Sperre und Ersatz

Melden Sie sich bei [Kontakt, Telefon und E-Mail] **sofort**, wenn

- Sie Link oder Code verloren haben oder eine Nachricht dazu an die falsche Person ging,
- Sie vermuten, dass jemand anderes Ihren Zugang benutzt hat,
- Sie eine Nachricht mit Link oder Code erhalten, die Sie nicht angefordert haben,
- Ihr Zugang gesperrt ist.

[Name des Organs] kann den Zugang sofort **sperren oder widerrufen**; laufende Sitzungen enden damit. Bei Verdacht, dass
ein Zugangscode bekannt wurde, stellt [Name des Organs] zuerst einen **neuen Zugangscode** aus; der alte gilt ab dann
nicht mehr, und laufende Sitzungen enden. Erst danach wird der Zugang wieder freigegeben. Bei einem Ersatz erhalten Sie
einen neuen Link bzw. neuen Code über den vereinbarten Weg. Die Ausstellung, Sperre und der Ersatz sind für Sie
kostenlos.

#### 6. Löschung

Mit dem Ende des Zugangs (Frist, Widerruf) entfallen sofort die Rechte, der Bereich und die Grundlage, die an ihm
hängen. Die übrigen technischen Angaben bleiben noch [30 Tage] für die Nachvollziehbarkeit erhalten und werden dann
gelöscht; Sitzungen werden zusammen mit ihnen gelöscht. Auf Verlangen löscht [Name des Organs] den Zugang früher,
soweit keine Aufbewahrungspflicht entgegensteht. Das Protokoll wird nach Ablauf seiner Aufbewahrungsfrist gelöscht
(Ziffer 3).

#### 7. Ihre Rechte

Sie können bei [Name des Organs] nach den Vorgaben des Gesetzes über die Information und den Datenschutz des Kantons
Zürich unter anderem verlangen:

- **Auskunft** darüber, welche Daten über Sie bearbeitet werden,
- die **Berichtigung** unrichtiger Daten,
- die **Löschung** oder Sperrung von Daten, soweit sie nicht mehr nötig sind,
- eine **Beschränkung** der Bekanntgabe Ihrer Daten, wo das Gesetz es vorsieht.

Wenden Sie sich dazu an [Kontakt des Organs]. Bei Fragen oder Beschwerden können Sie sich auch an die
Datenschutzbeauftragte bzw. den Datenschutzbeauftragten des Kantons Zürich wenden: [Kontakt]. [Das Organ prüft diesen
Abschnitt und ergänzt ihn nach dem geltenden Recht.]

#### 8. Fragen

[Kontaktstelle, Telefon, E-Mail, Erreichbarkeit]

---

## Abgleich mit dem Baustein `GuestAccess`

Zur Prüfung der Aussagen im Mustertext. Quelle: `src/Access/GuestAccess.php`, `config/eduksx.php` (`guest_access`).

| Aussage im Text | Grundlage im Baustein | Status |
| --- | --- | --- |
| Zugang gilt höchstens 90 Tage; das Organ kann kürzen | `MAX_DAYS = 90`, `max_days` (E44) | Im Test |
| Einmalcode: 8 Zeichen, gilt einmal, bei Anforderung höchstens 10 Minuten | `CODE_LENGTH = 8`, `ON_DEMAND_TTL = 600`, `code_ttl` (E70) | Im Test |
| Code auf Anforderung darf über denselben Kanal gehen, je Zugang wählbar | `requestCode()`, `$codeOnDemand` (E70) | Im Test |
| Zugangscode: 13 Zeichen mit Prüfzeichen, nur per Brief oder persönlich, gilt mehrfach bis zur Frist | `ACCESS_CODE_LENGTH`, `typo()` (F145 f), `ACCESS_CODE_CHANNELS` (E71) | Im Test |
| Neuer Zugangscode ersetzt den alten, beendet Sitzungen, auch bei gesperrtem Zugang | `accessCode()` (E71) | Im Test |
| Zugangscode nie allein: je Anmeldung zusätzlich ein Einmalcode über einen zweiten Kanal, nie per Brief, höchstens 10 Minuten, nur in derselben Anmeldung | `verifyAccessCode()`, `redeem(..., $challenge)`, `SECOND_FACTOR_CHANNELS` (E103) | Im Test (Core #391) |
| Fehlversuche beider Codes während der Anmeldung führen zur Sperre | `failed()`, `lock_after` (E103 c) | Im Test (Core #391) |
| Einmalcode nur per E-Mail oder SMS | `SECOND_FACTOR_CHANNELS` (E103 b) | Im Test (Core #391) |
| Eine Adresse je Zugang, nur für den Einmalcode, gelöscht mit dem Ende des Zugangs | E103 e, Pflicht des Moduls (Registry #322) | Im Test |
| Ohne E-Mail und SMS: Einmalcode der Schule persönlich oder am Telefon, nur mit Zugangscode | `handoverCode()`, `redeemHandover()`, `HANDOVER_CHANNELS` (E103 f) | Im Test (Core #391) |
| Nur Versuche aus der begonnenen Anmeldung zählen für die Sperre | `redeem()`, `failed()` (F145 d) | Im Test (Core #570) |
| Neuer Link, der Zugangscode aus dem Brief bleibt | `replaceLink()` (F145 a) | Im Test (Core #570) |
| Auf Wunsch ohne Brief | `endAccessCode()` (RO21 c, E103 g) | Im Test (Core #570) |
| Zusätzlicher Code vor besonders schützenswerten Angaben, höchstens 15 Minuten, nie per E-Mail | `GuestStep`, `GuestEntries` (UT9, F145 e, h) | Im Test (Core #570) |
| Einträge der Klasse lesen und Rückseite drucken, nur nach Freigabe durch zwei Personen | Rechte `read_class`, `print_class` (UT9, F151); Papier und Blatt: Modul | Im Test (Core #690) |
| Sperre nach Fehlversuchen, Entsperren durch die Verwaltung | `lock_after`, `lock()`, `unlock()` | Im Test |
| Sitzung endet nach Untätigkeit (Vorgabe 30 Minuten) und nach höchstens 4 Stunden | `session_idle = 1800`, `session_max = 14400` | Im Test |
| Sperre, Widerruf und Ablauf wirken auf laufende Sitzungen | `session()` prüft bei jeder Anfrage (R13, E56) | Im Test |
| Jeder Zugriff wird protokolliert; ohne Protokoll kein Zugang | `SecurityLog`, E44, E68 | Im Test |
| Protokoll enthält nur Kennungen, nie Link, Code oder Adresse | `log()`, Regeln im Kopf der Klasse | Im Test |
| Link und Codes nur als Hash gespeichert | `tokenHash()`, `codeHash()` | Im Test |
| Nach Ende entfallen Rolle, Bereich und Grundlage; Hülle bleibt 30 Tage | `purge()`, `retention_days = 30` | Im Test |
| Löschung auf Verlangen sofort | `forget()`, `forgetOrganization()` | Im Test |
| Lernende ohne eigenen Zugang | E80; `GuestAccess::excluded()`, `issue()` weist Rollen des Bereichs `pupil` ab, bestehende Zugänge laufen nicht weiter und werden im täglichen Lauf widerrufen (#314) | Im Test |

Die Aufbewahrungsfrist des Protokolls (Ziffer 3) und die Rechtsgrundlage (Ziffer 1) hängen vom Organ ab (O3, O4) und
bleiben im Text offen. Die Folgenabschätzung (O6, Risiko 6) verweist auf diesen Text.

## Verlauf

- 2027-01-02: Einträge derselben Klasse lesen, Rückseite drucken, Regeln zum Papier (#690).
- 2027-01-01: Zugangscode mit Prüfzeichen, Zählung der Versuche, Link tauschen, Weg ohne Brief, zusätzlicher Code (#570).
- 2026-12-21: Variante B an E103 angepasst: Zugangscode nur zusammen mit einem Einmalcode je Anmeldung (#391).
- 2026-12-18: Lernende ohne Zugang ohne Konto im Baustein umgesetzt (E80, #314).
- 2026-12-18: angelegt (#243).
