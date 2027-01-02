# Anleitung: Modul auf das Rollenmodell umstellen (ohne Ident)

Stand: 18.12.2026 · gehört zu [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) (Etappen 6 und 6b, E32, E82, E83) · #292

Diese Anleitung führt ein Modul vom bisherigen Rollenmodell (Standardrollen, `Abilities`) auf das Rollenmodell nach
Schema 2, im lokalen Betrieb ohne Ident. Sie ist eine Arbeitsanleitung, kein Konzept: Die Regeln stehen im
Rollenkonzept. Kein Schritt hier ersetzt die Datenschutzprüfung des Moduls (Rechtsgrundlage, Information der
Betroffenen, Folgenabschätzung).

Jeder Schritt hat einen Status für das eigene Umstellungs-Issue des Moduls: Offen, In Arbeit, Im Test, Erledigt.

## Übersicht

| Nr. | Schritt | Ergebnis | Status |
| --- | --- | --- | --- |
| 1 | Manifest unter `eduksx.access` schreiben | `AccessManifest::problems()` liefert `[]` | Offen |
| 2 | Tabellen veröffentlichen und migrieren | Sicherheitsprotokoll, Sperrstand, Zuweisungen | Offen |
| 3 | Schalter setzen | lokaler Betrieb eingeschaltet, in Produktion eigens bestätigt | Offen |
| 4 | Sicherheitsprotokoll anschliessen | `AccessAudit::toSecurityLog()` | Offen |
| 5 | Gates registrieren | `AccessGates::register()` mit lokalem Claim | Offen |
| 6 | Erste Rollen auf schriftlichen Auftrag setzen | Organisations-Admin, Plattformbetrieb | Offen |
| 7 | Bestehende Rollen als Vorschläge übernehmen | Vorschläge, von der Schule bestätigt | Offen |
| 8 | Täglichen Befehl einplanen | Überprüfung, Sperren, Verfall | Offen |
| 9 | Bisheriges Modell entfernen | nur noch Schema 2 | Offen |

## 1. Manifest

Das Manifest steht in `config/eduksx.php` unter `access` (Aufbau und Regeln: Klasse `Access\AccessManifest`).

- `schema` ist `2`. Solange die Angabe fehlt, gilt das bisherige Modell unverändert weiter (E32).
- `mode`: `organization` für Module, die nur in einer Organisation arbeiten; `hybrid`, wenn es daneben Rechte der
  Plattform gibt (z. B. die globale Redaktion); `platform` für reine Plattformmodule.
- Im Modus `hybrid` nennt jedes Recht seinen `context` (`organization` oder `platform`). Rechte der Plattform haben
  keine Geltungsbereiche, sind mindestens `privileged` und verlangen `step_up` (E65).
- Ein Recht auf Felder mit erhöhtem Schutz trägt `elevated: true` (E77). Heisst es anders als `read_protected` oder `write_protected`, sagt
  `export` (true oder false), ob es Felder bekannt gibt, z. B. als Datei. Mit `export: true` ist `step_up: true` Pflicht (F128).
- Eine Modulrolle mischt Rechte der Plattform und der Organisation nie (R45).
- `function_roles` ordnet Funktionsrollen des Katalogs den Modulrollen zu; Plattformrollen stehen dort nie.
- **Zugangsrolle (#470, #493, E109, E114):** höchstens eine Modulrolle ohne Rechte, z. B. `'member' => []`, gekennzeichnet mit
  `'access_role' => 'member'`, nur an Funktionsrollen der Mitarbeitenden. Andere Rollen ohne Rechte sind nur für `governance.*` zulässig. Ihre Personen erhalten bei der ersten Anmeldung über Ident ein Konto mit den Grundrechten, sobald die
  Schule das in Ident freigegeben hat. Nur für Module mit Grundrechten, nie für besonders schützenswerte Daten (GR10).
  Ruhen, Mitteilung, Übernahme und Löschung, wenn die Rolle entfällt, führt das Modul (GR8), ebenso die Angaben beim Konto.
  Den blossen Entzug der Funktionsrolle meldet `AccountLifecycle` nicht; das Modul braucht darum die Frist ohne Anmeldung.

- **Rechteübersicht (#506, E119):** `'overview_roles' => ['subject_lead']` ist freiwillig und nennt fachliche Modulrollen, die Mitarbeitende
  auch dann ausgegraut sehen, wenn sie sie nicht haben. Nie Plattformrollen, Rollen für die Governance, Rechteverwaltung, Technik, Betrieb oder
  Datensicherung. Erst ergänzen, wenn Ident den Schlüssel kennt; Änderungen der Liste gehören in die Änderungshinweise des Moduls.
- **Rollen im Modul vergeben (#509, E121):** `'assignable_roles' => ['editor']` ist freiwillig und nennt fachliche Modulrollen, die die Verwaltung
  des Moduls an einer Schule selbst vergeben kann. Er zählt zum freigegebenen Stand: Die Schule gibt jede neue Rolle in Ident frei. Erst
  ergänzen, wenn Ident den Schlüssel kennt; auch eine leere Liste sagt Ident, dass der Core des Moduls die neuen Felder im Token versteht.

Prüfen: `AccessManifest::problems(config('eduksx.access'))` muss eine leere Liste liefern. Im Konformitätstest des
Moduls hält das `assertAccessManifestConforms()` fest (Trait `Testing\AssertsConformance`); vor dem Umschalten das vorbereitete Manifest als
Argument mitgeben.

## 2. Tabellen

```bash
php artisan vendor:publish --tag=eduksx-security-migrations
php artisan vendor:publish --tag=eduksx-access-state-migrations
php artisan vendor:publish --tag=eduksx-access-assignment-migrations
php artisan migrate
```

Ohne Sicherheitsprotokoll ändert die Rechteverwaltung nichts (E33). Die Tabellen der Zuweisungen enthalten nur
technische Referenzen der Konten, nie Namen oder Adressen.

## 3. Schalter

| Schlüssel | Bedeutung |
| --- | --- |
| `EDUKSX_ACCESS_STATE=true` | Sperrstand einschalten |
| `EDUKSX_ACCESS_STATE_LOCAL=true` | lokaler Betrieb ohne Ident |
| `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION=true` | lokalen Betrieb in Produktion eigens bestätigen (E59) |
| `EDUKSX_ACCESS_STATE_LOCAL_WITH_IDENT=true` | lokale Zuweisungen neben Ident (E108); im Betrieb nur mit allen Bedingungen aus «Vor dem Einsatz im Betrieb» unten |
| `EDUKSX_REST_REGISTER_KEY`, `EDUKSX_REST_REGISTER_PATH` | Ruheregister: eigener Schlüssel und eigene Ablage ausserhalb der Anwendung |
| `EDUKSX_REST_REGISTER_BACKUP_DAYS` | Alter der ältesten Sicherung in Tagen, die sich noch zurückspielen lässt, an jedem Ort; danach kürzt der Core das Ruheregister, frühestens nach 30 Tagen (#559). Im Betrieb Pflicht |
| `EDUKSX_SERVICE_ACCOUNTS_CHECK_RESPONSIBLE=true` | verantwortliche Person jedes Servicekontos prüfen (F108 s) |
| `eduksx.access_platform.emergency_role` | eigene Plattformrolle der Notfallkonten, nur technische Rechte (F108 p) |
| `EDUKSX_ACCESS_MAPPINGS=true` | anpassbare Zuordnung, eigene Rollen und Freigabe des Manifests (freiwillig) |
| `EDUKSX_COMMAND_CONTACT` | Funktionsadresse, die jeden Lauf eines heiklen Befehls gemeldet erhält (#555); ohne sie gilt jene der Benutzerverwaltung, sonst jene der Notfallkonten. Dazu gehört ein eingerichteter Mailversand: Mit `MAIL_MAILER=array` oder `log` gehen Schritte mit zwei Personen in der Produktion nicht (#667) |
| `operator_role` im Manifest | Plattformrolle, deren Inhaberinnen und Inhaber der Plattformbetrieb sind (nur `hybrid` und `platform`) |
| `eduksx.access_takeover.map` | Zuordnung der bisherigen Rollen für Schritt 7 |

Zugangsdaten und Schlüssel trägt die oder der Projektverantwortliche selbst ein; sie stehen nie im Repository.

## 4. Sicherheitsprotokoll anschliessen

Im `AppServiceProvider` des Moduls: `AccessAudit::toSecurityLog();`. Gleiche erlaubte Zugriffe einer Person
mit einem fachlichen Plattformrecht (`category: functional`) stehen je Stunde einmal im Protokoll, mit Anzahl
(`eduksx.security_log.allowed_window_minutes`, E105); in einer offenen Transaktion bleibt jeder Zugriff einzeln. Ohne angeschlossenes Protokoll verweigert die
Zugriffsprüfung protokollpflichtige Zugriffe (E68); dazu gehört jedes Recht der Plattform.

## 5. Gates registrieren

```php
$faktor = fn (): ?int => ((int) session(StepUp::SESSION)) ?: null;   // Zeitpunkt der letzten Bestätigung, Unix-Zeit
AccessGates::register(
    fn ($user) => LocalClaim::forAccount($organisation, $konto($user), $faktor()),
    fn ($user) => LocalClaim::forPlatform($konto($user), $faktor()),   // nur hybrid und platform
);
```

- `$konto($user)` liefert die stabile Referenz, die das Modul auch in den Zuweisungen verwendet, nie die Adresse;
  `$organisation` ist die Organisation der laufenden Anfrage.
- Der zweite Wert ist der Zeitpunkt der letzten Bestätigung mit dem zweiten Faktor in dieser Sitzung (Unix-Zeit);
  der Baustein `Auth\StepUp` führt ihn in der Sitzung. Ohne ihn gibt kein privilegiertes Recht frei.
- Der Claim gilt höchstens fünf Minuten und wird je Anfrage neu ausgestellt; er wird nie gespeichert.
- Ein Recht der Plattform prüft das Gate ohne Objekt: `Gate::allows('terms.publish_global')`. Ein Recht der
  Organisation nimmt das Objekt oder seine Geltungsbereiche: `Gate::allows('terms.update', $term)`.
- **Zuweisung zu einem einzelnen Kind (#561, F134):** Gilt ein Recht auch für ein einzelnes Kind oder eine Beziehung, stehen `pupil` bzw. `relation`
  in seinen `scope_types`, und das Modul nennt sie bei den Geltungsbereichen des Objekts. Das Token nennt das Kind nie; der Core löst den Verweis auf. Das Modul liest
  `ClaimEntry::$scopes` dafür nicht selbst und speichert `$scopesByReference` nirgends. Voraussetzung ist `standards.core` ab 0.15.0 im Steckbrief.
- Nur für die Anzeige eines Knopfs oder Menüpunkts: `AccessGates::shows('terms.update', $term)` statt `Gate::allows()` oder
  `@can` (E107). Das ergibt keinen Eintrag im Sicherheitsprotokoll und gibt nichts frei. In der Aktion und vor dem Laden
  von Daten steht immer `Gate::authorize('terms.update', $term)`; dazu gehört ein Test, der die Aktion ohne Recht verweigert.

### Rechteübersicht der Person (#506, E119)

Jedes Modul mit Anmeldung zeigt der Person im eigenen Konto ihre Rollen. Der Core rechnet, das Modul liefert Texte:

```php
RightsOverview::using(new AccessTexts);   // im Provider; setzt Access\DescribesRights um
return Inertia::render('konto/rechte', [
    'data' => RightsOverview::current(),                    // Baustein RightsOverview aus EduKSX-UI
    'hint' => AccessSession::hint($request),                // warum Rollen fehlen, z. B. abgelaufene Anmeldung bei Ident
]);
```

- `DescribesRights` nennt Bezeichnung und Beschreibung je Modulrolle, die Grundrechte, den Namen der Schule und die Kontaktangabe der
  vergebenden Stelle. Die Kontaktangabe ist eine Funktionsadresse oder ein Link mit `https`, nie eine persönliche Adresse; ändern darf sie nur, wer
  das Recht der Rechteverwaltung hat, und jede Änderung steht im Sicherheitsprotokoll des Moduls.
- In einer Sitzung über Ident erhalten `organizationName()` und `assigningContact()` die Kennung der Organisation in Ident. Führt das
  Modul eigene Kennungen, ordnet es sie dort zu.
- `RightsOverview::current()` nimmt keine Angaben entgegen. Es braucht die Gates aus diesem Abschnitt und eine Sitzung; Gäste, Dienste und
  Anfragen ohne Anmeldung erhalten 403, zu viele Aufrufe 429.
- Ein Test im Modul hält fest, dass `RightsOverview::problems()` leer ist: Sonst fehlt einer Rolle die Bezeichnung.
- Das Risiko bei einem übernommenen Konto gehört in die Folgenabschätzung des Moduls (RU7).

### Rollen im Modul vergeben (#509, E121)

Für Schulen, die Ident führt. Die Seite zeigt an und stösst an; Ident prüft, lässt bestätigen und speichert:

```php
ModuleRoles::using(new SchoolPeople);     // im Provider; setzt Access\ListsModulePeople um
RightsOverview::using(new AccessTexts);   // Bezeichnungen der Rollen, wie oben
```

- Die Seite `rechte/rollen-vergeben` bringt der Core mit (`eduksx.access_admin.enabled`). Mit dem Baustein aus EduKSX-UI baut das Modul sie
  selbst: `ModuleRoles::people()` liefert die Daten, `start()` die Adresse bei Ident, `outcome()` den Ausgang nach der Rückkehr.
- Voraussetzungen: `assignable_roles` im Manifest, `eduksx.access_state.ident_url` und Dienst-Token, Sicherheitsprotokoll und
  `ResolveIdentClaims`. In Ident sind die Schnittstelle eingeschaltet, die Rollen freigegeben und das Recht einer Funktion zugeordnet.
- Ident antwortet nur kurz nach einer eigenen Lieferung für die angemeldete Person. Voraussichtlich zählt dafür nur ein Zugriffstoken als JWT;
  die Anwendung des Moduls in Zitadel entsprechend einstellen und auf test erproben.
- Content-Security-Policy: `form-action` um die Adresse von Ident ergänzen, sonst hält der Browser die Weiterleitung an.
- `ListsModulePeople` nennt nur Personen mit Konto an dieser Schule, nie Lernende oder Erziehungsberechtigte. Den Suchtext nicht protokollieren.
  Die Rollen aus der Antwort nie speichern, puffern oder exportieren.
- `return_path` ist ein Pfad im Modul ohne Personendaten. Bei eigener Oberfläche die Suche nie in die Adresse schreiben.
- Module, die die Schule beim Konto nicht führen (heute das Glossary), sind in Ident ausgeschlossen (VM8).
- Vergabe und Aussetzung gehören in die Folgenabschätzung des Moduls (VM16).

### Zusatzrolle «Prüfung der eigenen Lieferung» (#698, E133)

Für Module mit Übertritt, deren abgebende Schulverwaltung AHV-Nummer und besondere Angaben der eigenen Lieferung prüft:

```php
Assignments::requestSupplement($grundzuweisung, 'transition.delivery_reviewer', $bis, 'uebertritt-2027', $antragstellend);
Assignments::approve($id, $zweitePerson);
```

- Im Manifest eine eigene Modulrolle nur unter `transition.delivery_reviewer` anlegen. Ihre geschützten Rechte tragen `step_up`, `expiry_required`, `audit` und
  `actors: ["person"]` und stehen bei keiner anderen Rolle im Bereich `transition`.
- Rechte auf `_protected` tragen `elevated: true`, `sensitive: false`, `export` und ein Grundrecht derselben Ressource (`base_ability`, E77), das die Person ebenfalls hat,
  etwa `delivery_lists.read`. Die Anfrage nennt dabei die betroffenen Datensätze (`records`, UUID oder ULID). Alle anderen geschützten Rechte tragen `sensitive: true` und `approval: true`. Ein vollständiges Beispiel steht in `SupplementaryRolesTest`.
- Den zweiten Faktor meldet `Accounts\ManagedAccounts`; führt das Modul ihn anders, `SupplementaryRoles::secondFactorUsing()` setzen. Die Rolle
  `transition.delivery_reviewer` schaltet die Schule zuerst ein (optional).
- Die Pflichten des Moduls stehen in [KONZEPT-ROLLEN.md](KONZEPT-ROLLEN.md) bei E133. Die wichtigste: beim Abschluss der Lieferung `Assignments::revoke()` aufrufen.

### Lokale Rollen an Ident übergeben (#528, F135)

Für Schulen, die neu Ident führt und deren Rollen das Modul bisher selbst geführt hat. Ab Werk aus:

```php
// im Provider: Namen der Mitarbeitenden dieser Schule; wer fehlt, wird nie übergeben
RoleHandover::using(fn (string $organisation, array $konten): array => User::staffOf($organisation)->whereKey($konten)->pluck('name', 'id')->all());
```

- `EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS` nennt die eingeschalteten Schulen, `EDUKSX_IDENT_HANDOVER_TOKEN` ein eigenes Dienst-Token nur mit dem Scope
  `ident:access.proposals`. In Ident muss die Übergabe für diese Schule und dieses Modul freigegeben sein.
- Erst einschalten, wenn die Voraussetzungen erfüllt sind (Architektur §8n UE13): Aufgabe und Rechtsgrundlage der Schule, Folgenabschätzung von
  Ident und Modul, Information der Mitarbeitenden. Vorher nur mit erfundenen Daten erproben.
- In `using()` auch jene Personen weglassen, deren Bearbeitung eingeschränkt ist (`ProcessingRestrictions`). Das allgemeine Dienst-Token des Moduls wird
  für die Übergabe nicht angenommen.
- Die Seite `rechte/uebergabe` bringt der Core mit. Mit eigener Oberfläche: `RoleHandover::overview()` für die Vorschau, `start()` für die Adresse bei Ident.
- Content-Security-Policy: `form-action` um die Adresse von Ident ergänzen, sonst hält der Browser die Weiterleitung an.
- In Modulen ohne Schule beim Konto (`ident_reconciliation.per_account`) gibt es die Übergabe nicht (#633). Vor dem Anschluss weist die Seite
  «Zuweisungen» darauf hin, dass die Schule die Rollen in Ident neu vergibt; mit eigener Oberfläche: `RoleHandover::reassignmentNotice()`.
- Nach dem Einschalten von Ident bleiben 90 Tage: Länger ruhende Rollen vergibt die Schule in Ident neu.
- Es gibt keine Rückkehr ins Modul und keine Rückmeldung zum Entscheid. Die neue Rolle kommt mit der nächsten Anmeldung.

### Mit Anmeldung über Ident (#221)

```php
// config/eduksx.php: Anbieter der Art ident (verlangt offline_access selbst)
'providers' => ['ident' => ['kind' => 'ident', 'issuer' => env('EDUKSX_IDENT_ISSUER'), 'client_id' => env('EDUKSX_IDENT_CLIENT'), 'second_factor' => true]],
// bootstrap/app.php: nach StartSession und SessionTimeout
$middleware->web(append: [\EduKSX\Core\Http\Middleware\ResolveIdentClaims::class]);
// AppServiceProvider::boot()
AccessGates::registerFromRequest();
```

- Der Core liest die Claims aus dem Token von Ident, erneuert sie nach höchstens 5 Minuten (R18) und bei einer neuen
  Konfigurationsversion (E56) und legt sie in die Anfrage. Das Modul braucht keinen eigenen Code zum Lesen des Tokens.
- Scheitert die Erneuerung, verweigern die Gates; `request()->attributes->get(IdentClaims::FAILURE)` nennt den festen
  Code (zum Beispiel für den Hinweis «bitte neu anmelden»).
- Nennt das erneuerte Token eine andere Organisation, endet die Sitzung, und die Middleware leitet mit Hinweis zur Anmeldeseite (OA6).
  Die Anmeldeseite zeigt dafür `session(Federation::FAILURE)` an.
- Gilt das Konto bei Ident nicht für diese Anwendung, zeigt die Anmeldeseite neben dem Hinweis `session(Federation::OTHER_ACCOUNT)` als Link
  «Mit einem anderen Konto anmelden» (`eduksx::auth.federation_other_account`, #508). Sonst nimmt der Anmeldedienst wieder dieselbe Sitzung.
- Führt die Installation mehrere Organisationen, zeigt das Modul die Organisation der Sitzung auf jeder Seite, vor allem dort, wo jemand
  schreibt oder exportiert (OA9). `IdentClaims::sessionOrganization($request)` nennt die Kennung; den Namen dazu nimmt das Modul aus
  seinen eigenen Daten. Null heisst: lokale Sitzung (auch neben Ident), nur Plattformrollen oder kein gültiger Zustand; dann zeigt das Modul,
  was es für lokale Konten vorsieht. Wechseln geht nur mit einer neuen Anmeldung (OA6), ein Umschalter gehört nicht in das Modul. Die Kennung
  dient der Anzeige und bleibt auch zwischen Ablauf und Erneuerung des Tokens stehen; über Rechte entscheiden weiterhin die Gates.
- Ohne Rolle für dieses Modul gibt es keine Anmeldung über Ident (OA5). Nutzt das Modul Ident vorerst nur zum Anmelden und
  Verknüpfen, setzt es `EDUKSX_FEDERATION_LOGIN_ONLY=true` und lässt `eduksx.access_state.ident_url`
  leer. Ein eigener Block `federation` braucht dafür den Schlüssel `login_only`; Ident führt die Anwendung ebenfalls als «nur Anmeldung».
- Konten aus Ident: Das Kontomodell setzt `Federation\OffersAccount` um. Core zeigt vor dem Anlegen die Hinweisseite und fordert Name
  und Adresse erst nach der Bestätigung an (GR6, FA8). `accountNotice()` gibt null zurück, wenn die Installation die Organisation nicht führt oder
  sie gesperrt ist; die Texte nennen Zweck, Einsicht, Frist, Auskunft und den Datenschutzhinweis der Schule. In
  `provisionWithProfile()` nur speichern, was GR6 nennt.
- Ändert die Schule später Name oder Adresse in Ident, fragt Core die Person bei der nächsten Anmeldung (FA9). Dafür setzt das Kontomodell
  `Federation\RefreshesProfile` um und meldet mit `ProfileRefresh::maintained()`, was im Modul selbst gepflegt wird.
- Meldet die Prüfung `step_up_required`, gibt `ResolveIdentClaims::stepUp($request)` die Antwort: im Browser zur
  Bestätigung bei Ident, bei API-Aufrufen 423.
- Pflicht im Modul (Auflage P221-7): den Cache-Store im eigenen Datenschutzdokument nennen; ist es ein Datenbank-Cache,
  gehört er ins Löschkonzept. Kein Cache mit Klartext-Sicherung.
- Tests: `Testing\FakeIdent` stellt Ident nach (nur erfundene Werte, nur in Tests). `eduksx.access_state.ident_url` dabei setzen:
  Ohne Adresse gilt kein Token von Ident (E110).
- Verlangt eine Freigabe durch eine zweite Person, dass sie ihr Recht schon eine Weile hat, prüft das Modul nach der
  erlaubten Entscheidung `$claim->heldFor($decision, 7)`, bei Plattformrechten am `PlatformClaim`. Den Tag aus dem Token weder
  speichern noch protokollieren. Solange Ident ihn nicht liefert, ist die Antwort immer `false`; ab der Verknüpfung zu
  zählen ist nur auf test erlaubt (E111).
- Ändert eine andere Person die E-Mail-Adresse eines Kontos oder setzt sie den zweiten Faktor zurück, ruft das Modul immer in derselben
  Transaktion `LinkManagement::unlinkAfterChange()` auf und benachrichtigt die bisherige Adresse (E112).
- Dasselbe gilt beim Umstellen eines Kontos auf Passwort (`PASSWORD_LOGIN`, mit Geschäftsnummer in `reference`), beim Behalten eines
  Kontos, das Ident als gelöscht meldet (`KEPT`, danach `IdentReconciliation::forgetAccount()`), und in der Registry beim Gemeindewechsel
  und beim Wechsel in die oder aus der Primar-Verwaltung (`LinkManagement::MODULE_CAUSES`, im Steckbrief nennen; E115).
- Bei einer verlangten Löschung behält das Modul ein Konto nur mit benannter Aufbewahrungspflicht und einem Grund aus einer festen Liste;
  wann das zulässig ist, regelt sein Löschkonzept (VK14 c, zu prüfen). Den Entscheid hält der Core als `identity.account_kept` fest.
- Die Nachricht nach dem Lösen (`linkChanged()`) nennt die Folge: bis zur Freigabe keine neue Verknüpfung und kein neues Konto, die
  zuständige Stelle und den Weg zur Auskunft; nie die handelnde Person.
- Hat ein Konto keinen anderen zulässigen Anmeldeweg, weist `unlinkFor()` mit `unlink_no_other_login` ab. Die Seite bietet dann das
  Umstellen auf Passwort an, wo der Modus es zulässt; das Passwort setzt die Person selbst (VK5).
- Die Auskunft an die Person nennt auch `IdentityLinks::blocksOf($konto)`: seit wann das Konto gesperrt ist und bis wann für die
  gelöste Identität kein neues Konto entsteht (VK4).

### Zugang nach dem Lösen über die Kontoverwaltung (#500, E117)

Nach der Freigabe bestätigt die Person ihr bisheriges Konto selbst. Kann sie das nicht, etwa ohne Passwort, geht es so. Einschalten mit
`eduksx.federation.link_requests` = `true`, sobald das Modul die Seite der Kontoverwaltung hat; ab Werk aus:

1. Auf der Bestätigungsseite fordert sie einen Code an. Eine eigene Seite des Moduls zeigt den Knopf, wenn
   `FederatedLogin::mayRequestConfirmation($request)` wahr ist, ruft `requestConfirmation($request)` auf und zeigt den Code einmal.
2. Die Person nennt den Code der Kontoverwaltung. Diese prüft, wer sie ist, ausserhalb des Systems.
3. Eine weitere Person der Kontoverwaltung gibt ihn beim Konto ein. `LinkManagement::linkRequest()` zeigt vorher, ob die Anfrage von der
   gelösten Identität kommt (`previous`); sonst deutlich darauf hinweisen und `otherIdentity: true` nur nach ausdrücklicher Wahl setzen.
4. Sie bestätigt das Konto (`confirmLink()`) oder gibt ein neues frei (`allowNewAccount()`). Danach meldet sich die Person neu an.

War die Identität irrtümlich mit dem falschen Konto verknüpft, nennt schon die Freigabe das richtige (`releaseTo()`); die zweite Person stimmt mit
`agreeToTarget()` zu, und die Person bestätigt dieses Konto selbst. Das falsch verknüpfte Konto danach mit `release()` für seine Person freigeben.

| Pflicht des Moduls | Baustein |
| --- | --- |
| Neues Konto: das bisherige sperren, Sitzungen beenden, in Prüfung und Löschung geben; nie Rechte übertragen | `RetiresAccounts::retireAccount()` |
| Eindeutige Adresse je Konto: beim Anlegen am bisherigen Konto freigeben, sonst gilt die Adresse als vergeben | `IdentityLinks::replacedAccount()` |
| Anderes Konto: gleiche Organisation, aktiv, nicht gesperrt, nicht in Löschung | `RedirectsLinks::mayRedirectLink()` |
| Nachrichten `confirmed`, `new_account`, `corrected` und `target`; die letzten zwei ohne Angaben zum anderen Konto | `ManagesIdentityLinks::linkChanged()` |
| `hasOtherLogin()` ist wahr, solange sich die Person mit einem eigenen Mittel anmelden oder es selbst zurücksetzen kann; dann weist `confirmLink()` ab (`confirm_by_person`) | `ManagesIdentityLinks::hasOtherLogin()` |
| Meldungen zu `confirm_by_other`, `confirm_by_person`, `link_request_unknown`, `link_request_other_identity` und `link_target_refused` | Seite der Kontoverwaltung |
| Eigener Abschluss, der Konten anlegt: nach dem Anlegen in derselben Transaktion verknüpfen | `IdentityLinks::linkNewAccount()` statt `link()` |

Eine Schule braucht dafür zwei Personen mit dem Recht zur Kontoverwaltung. Bei Sperren von vor diesem Update ist nicht bekannt, wer gelöst
hat; dort geht nur die Bestätigung durch die Person selbst.

### Neue Rechte erst nach der Freigabe in Ident (#468, E113)

Rollen aus Ident geben nur Rechte, die die Schule in Ident freigegeben hat; Plattformrollen nur, was der Plattformbetrieb genehmigt hat.
Alle übrigen Rechte der Rolle wirken weiter.

1. Ident läuft mindestens mit 0.4.0-beta.5 und kennt das freigegebene Manifest des Moduls.
2. Migration übernehmen (`--tag=eduksx-access-state-migrations`), `php artisan eduksx:zugriffsstand` starten, mit `--status` prüfen. Steht
   dort «ohne freigegebenen Stand der Rechte», gibt in dieser Organisation keine Rolle aus Ident ein Recht.
3. Nach jedem Update mit neuen oder geänderten Rechten: Manifest in Ident freigeben lassen. Bis dahin nennt der Entscheid
   `not_released`; das Modul zeigt die betroffene Funktion nicht an.
4. Eigene Tests: `AccessState::applyState([..., 'released' => ReleasedState::of()])`, mit einem früheren Manifest als Angabe der
   Stand vor dem Update.

### Gesperrte Konten wecken, Module mit fester Schule (#502, GR11)

Sperrt das Modul ein Konto nach `removeMembership()` selbst und bewahrt es bis zur Prüfung auf, setzt das Kontomodell zusätzlich
`Federation\WakesMemberships` um. Der Abgleich je Zugehörigkeit fragt diese Konten mit an.

| Pflicht des Moduls | Baustein |
| --- | --- |
| Nur Konten nennen, die wegen einer Meldung von Ident gesperrt sind; keine mit abgeschlossener Prüfung oder verlangter Löschung | `lockedMemberships()` |
| Je Anlass den Zeitpunkt festhalten, auch wenn das Konto schon gesperrt ist, und in einem Schritt prüfen und wecken; andere Sperren bleiben | `wakeMemberships()` |
| Frist und Prüfung mit dem Wecken beenden, die Person benachrichtigen; Rechte erst mit dem nächsten Token (MX2) | im Modul |

`unknown` wirkt auch hier: Konto gesperrt, nach der Bestätigung `delete()` (BA6).

### Ausnahmen im Bestandsabgleich (#484, #496, #623, BA19, BA20)

Beides ist freiwillig; ohne Angabe gilt alles wie bisher. Zuerst die Migration übernehmen (`--tag=eduksx-ident-reconciliation-migrations`).

| Fall | Baustein | Pflicht des Moduls |
| --- | --- | --- |
| Ein Austritt in Ident zählt für eine Zugehörigkeit nicht, etwa bei einer Partner-Organisation oder solange Ident die Organisation nicht führt | `Federation\IgnoresDepartures::onlyUnknownCounts()` | Diese Zugehörigkeiten selbst beenden: Der Abgleich bemerkt dort auch einen echten Austritt nicht. `unknown` wirkt weiterhin |
| Ein Konto soll offen bleiben, obwohl Ident es nicht mehr bestätigt, etwa das letzte der Verwaltung | `throw new Federation\SuspensionDeclined` in `suspend()` bzw. `rest()`, bevor etwas geändert ist | Im Modul dokumentieren, welche Konten das sind, und jeden Fall mit der Schule klären. Bis dahin bleibt der Zugang offen |
| Dasselbe, wenn Ident das Konto nicht mehr kennt (`unknown`) | `throw SuspensionDeclined::lastAdministrator()`, nur für das letzte Konto der Verwaltung | Jede andere Ablehnung gilt hier als Fehler, sonst unterbliebe eine verlangte Löschung. Je Organisation gibt es höchstens ein letztes Konto |

Die Systemprüfung nennt je die Anzahl. Eine Ablehnung hält den Pflichtlauf nach dem Zurückspielen nicht offen, jede andere Ausnahme schon. Nach einer Ablehnung
oder einem Fehler folgt für das ganze Konto kein zweiter Schritt, auch nicht für eine andere Organisation. Ohne Sicherheitsprotokoll lässt sich nichts ablehnen.

### Bestandsabgleich ohne gespeicherte Schule (#488, BA17)

Für Module, die die Schule nicht beim Konto speichern (Konto bei der ersten Anmeldung, GR6). `per_account` = `true` in
`config/eduksx.php` unter `ident_reconciliation`, Kontomodell mit `Federation\RestsAccounts`:

| Pflicht des Moduls | Baustein |
| --- | --- |
| Konten aus Ident und vorbestehende unterscheiden | `createdFromIdent()` |
| Ruhen: Sitzungen beenden, keine Anmeldung, keine Anzeige, keine Benachrichtigung ausser der Mitteilung mit Frist | `rest()` |
| Vorbestehendes Konto: Sitzungen aus Ident sofort beenden (das Konto ruht nicht) | `ManagesIdentityLinks::endingLink()` oder `backchannel_logout` eingeschaltet |
| Übernahme des Kontos durch die Person: in einer Transaktion zuerst den Vermerk entfernen, prüfen, ob das Konto noch besteht, dann Herkunft und Verknüpfung ändern | `IdentReconciliation::forgetAccount()`, danach das Modul |
| Ruhende Konten wecken, die Ident als `active` bestätigt, auch nach einem Ereignis (#495). Dafür je Anlass zum Ruhen den Zeitpunkt festhalten, auch wenn das Konto schon ruht, und in einem Schritt prüfen und wecken | `wakeResting()` |
| Aufwachen, wenn sich die Person mit einer Rolle wieder anmeldet | `wake()` |
| Sitzung, lokale Anmeldung und «Angemeldet bleiben» prüfen das Ruhen zusätzlich zu `isSuspended()` und `loginBlocked()` | eigener Status; `IdentReconciliation::isResting()` kennt nur das Ruhen aus dem Abgleich |
| Löschung auf Verlangen, auch ohne Anmeldung der Person | im Modul, danach `IdentityLinks::forgetAccount()`, `IdentReconciliation::forgetAccount()`, `SecurityLog::forget()` |

Ident muss die Form für das Modul erlauben, sonst meldet die Systemprüfung `form_not_allowed`. Lief der Abgleich vorher mit
Organisation, vor dem Umstellen die Vermerke aufheben (`eduksx:bestandsabgleich --vermerke-aufheben`, zu zweit, siehe «Erste Rollen»), sonst bleiben Zugehörigkeiten im
Ruhen.

### Adresse von Ident austragen oder ändern (#476, E110)

Nur der Betrieb, mit schriftlichem Auftrag und einer zweiten Person. Ohne `EDUKSX_IDENT_URL` übernimmt das Modul keine Meldungen
und keine Rollen aus Ident; bestehende Sperren gelten weiter.

1. Offene Sperren vorher in Ident klären. Danach die Adresse austragen; der nächste Lauf von `eduksx:zugriffsstand` vermerkt den
   Unterbruch im Sicherheitsprotokoll. Läuft der Planer nicht, den Befehl von Hand starten.
2. Eine stehen gebliebene Sperre aufheben: `php artisan eduksx:sperre-aufheben <organisation> <konto> --auftrag=<nummer>
   --durch=<konto-id> --bestaetigt-durch=<konto-id> --kuerzel=<kürzel>`, danach die Bestätigung (Abschnitt 6). Zwei verschiedene Personen, keine davon das gesperrte Konto; nur Konto-IDs, keine Namen.
3. Beim Wiedereintragen meldet `eduksx:zugriffsstand`, solange ein Abgleich fehlt. Bis dahin gelten keine Rollen aus Ident, und
   verknüpfte Konten melden sich auch lokal nicht an. Notfallkonten bleiben bedienbar. Hängt der Abgleich an einer Organisation,
   die Ident nicht mehr kennt, stellt das Modul sie mit `IdentTransitions::release()` klar oder löscht sie.
4. Bei einer anderen Adresse zuerst austragen, den Lauf abwarten, dann die neue eintragen: So gilt der alte Stand nicht weiter.

### Lokale Zuweisungen neben Ident (#442, E108)

Mit `EDUKSX_ACCESS_STATE_LOCAL_WITH_IDENT=true` (zusätzlich zu `EDUKSX_ACCESS_STATE_LOCAL=true`) behalten lokale Konten ihre
Rollen, wenn Ident angeschlossen ist. In jeder Sitzung gilt genau eine Quelle: das Token von Ident oder die lokalen
Zuweisungen. Die Gates entscheiden das selbst.

| Pflicht des Moduls | Baustein |
| --- | --- |
| Migrationen **mit dem Update** übernehmen und ausführen, auch ohne den Schalter: Fehlen sie, scheitert jede Zugriffsprüfung | `vendor:publish --tag=eduksx-access-state-migrations` und `--tag=eduksx-access-assignment-migrations`, dann `migrate` |
| Der Person sagen, warum Funktionen fehlen oder dass sie sich neu anmelden muss | `AccessSession::hint()` |
| Organisation von Hand einer Organisation in Ident zuordnen, mit eigener Rechteprüfung und zweitem Faktor, nie über den Namen; vorher die Konten ohne Verknüpfung zeigen (weder speichern noch exportieren) und bestätigen lassen (MX19) | `IdentTransitions::withoutIdent()`, `lead()`, `release()` |
| In `mixed`: bestätigen, dass Externe ausserhalb des Core keine Verwaltungsrechte haben | `ExternalPrivileges` am Resolver der Konten |
| Zweiten Faktor bei der lokalen Anmeldung verlangen, wenn der Core es sagt | `AuthMode::requiresSecondFactor()` |
| Kurze Leerlaufzeit für Externe mit Rolle | Middleware `SessionTimeout` |
| Ruhende Zuweisungen in der Auskunft nennen | `DormantAssignments::of($konto)` |
| Beim Löschen eines Kontos: Verknüpfungen lösen, bevor das Konto im Protokoll vergessen wird | `IdentityLinks::forgetAccount()`, dann `SecurityLog::forget()` |
| Organisation klarstellen, die Ident nicht kennt, wenn der Core einen Stand von Ident dazu hat; mit eigener Rechteprüfung und zweitem Faktor | `IdentTransitions::release()` |
| Eigene Prüfungen ausserhalb einer Sitzung: verknüpfte Konten als privilegiert behandeln | `LocalStanding::countsAsPrivileged()` |

Beim Verknüpfen ruhen alle lokalen Zuweisungen des Kontos. Sie kommen nur über die Seite «Rechte» als neue Vergabe
durch eine andere Person zurück.

**Weitere Pflichten (zweiter Teil, F108 m bis F108 s):**

| Pflicht des Moduls | Baustein |
| --- | --- |
| Die Seiten der Rechteverwaltung mit der Middleware für das Token von Ident laden, sonst zählen dort keine Rechte aus Ident | Middleware `eduksx.ident-claims` (`ResolveIdentClaims`) |
| Wer eine Anmeldung ohne zweiten Faktor selbst abweist (`Federation::completeUsing()`): den festen Grund verwenden, damit die Person erfährt, was fehlt | `FederationFailed::because('factor_missing')` |
| Mit `isLocked()` nur echte Sperren melden, nie eine Drosselung nach Fehlversuchen: Jede gemeldete Sperre hält die Servicekonten dieser Person sofort an, ausser sie ist als vorübergehend gemeldet | `AccountResolver::isLocked()` |
| Beginn einer rein automatischen, vorübergehenden Sperre melden; im Zweifel null (#560). Beim Sperren und Entsperren den Core sofort prüfen lassen | `Service\ReportsTemporaryLock` am `AccountResolver`, `ServiceResponsibles::lockChanged()` |
| Scopes mit besonders schützenswerten Personendaten nennen; ohne Liste ruht jedes Servicekonto bei jeder Sperre sofort | `eduksx.service_accounts.sensitive_scopes` |
| Meldung bei einer vorübergehenden Sperre an die Rechteverwaltung weitergeben, ohne Grund und ohne Person | Ereignis `ServiceAccountResponsibleLocked` (nur IDs) |
| Oberfläche für die Stellvertretung, empfohlen bei heiklen Scopes | `ServiceAccounts::proposeDeputy()`, `acceptResponsibility()`, `removeDeputy()` |
| Meldung zu Beginn der Frist und bei der Sperre eines Servicekontos an die Rechteverwaltung weitergeben | Ereignis `ServiceAccountResponsibleLost` (nur IDs) |
| Der Person melden, dass ihre Plattformrolle seit dem Anschluss an Ident ruht: nur Rolle, Datum und Kontaktstelle (#563) | Ereignis `Access\PlatformRoleRested` |
| Beim Moduswechsel die Gründe `release_missing`, `operators_missing` und `services_unannounced` erklären (#563) | `Federation\AuthModeRefused::$reason` |
| Der verantwortlichen Person melden, dass Plattformrolle und Tokens eines Servicekontos enden und der Dienst ein Token von Ident braucht (#563) | Ereignis `Service\ServicePlatformRoleEnding` (nur IDs) |
| Oberfläche für den Wechsel der verantwortlichen Person | `ServiceAccounts::proposeResponsible()`, `acceptResponsibility()` |
| Zugang ohne Zuweisung im Core melden, etwa für Admins aus der Mitgliedschaft; sonst läuft neben Ident die Frist (#545) | `Service\ReportsModuleAccess` am `AccountResolver` |
| Privilegierte Scopes nennen; ohne Liste gelten alle als privilegiert (7 Tage) | `eduksx.service_accounts.privileged_scopes` |

#### Rückweg nach einem dauerhaften Ausfall von Ident (#632, KONZEPT-ANMELDUNG AU4)

Kein Mittel gegen einen kurzen Ausfall. Status: Im Test. Voraussetzung ist die Kontoverwaltung des Core (`ManagedAccounts`, `ModeAccounts`), lokale Zuweisungen
und die Migration `--tag=eduksx-access-assignment-migrations`. Module ohne Schule beim Konto können ihn nicht gehen.

1. Der Betrieb stellt den Ausfall schriftlich fest (mindestens fünf Arbeitstage oder Einstellung), die Schulleitung entscheidet schriftlich.
2. Zwei Personen führen aus, mit der ID der Organisation **in diesem Modul**:

   ```bash
   php artisan eduksx:ident-rueckweg <organisation> --auftrag=<entscheid> --feststellung=<nummer> --ausfall-seit=<JJJJ-MM-TT> --kuerzel=<kürzel 1>
   php artisan eduksx:ident-rueckweg <organisation> --auftrag=<entscheid> --feststellung=<nummer> --ausfall-seit=<JJJJ-MM-TT> --kuerzel=<kürzel 2> --bestaetigen
   ```

   Bei einer Einstellung `--eingestellt` statt `--ausfall-seit`. Danach sind alle Konten der Organisation gesperrt, ausser Notfallkonten. Eine Mail
   geht an niemanden; die Schule informiert.

   **Dauer** (gemessen am 01.01.2027 mit erfundenen Konten auf PostgreSQL 17, ohne Netz dazwischen): 500 Konten 4 Sekunden, 2000 Konten 17 Sekunden,
   6000 Konten 56 Sekunden, also rund 10 Millisekunden je Konto; der Speicherbedarf bleibt gleich. Dazu kommt, was `ManagedAccounts::lock()` im Modul tut.
   Solange der Befehl läuft, warten andere Einträge ins Sicherheitsprotokoll; als Zeitfenster genügen auch bei einer grossen Schule 15 Minuten.

   **Abbruch:** Alles geschieht in einer Transaktion. Scheitert der Lauf, ist nichts geändert, und die zweite Person wiederholt denselben Befehl. Wurde der
   Prozess hart beendet (Neustart des Servers), ist die Bestätigung verbraucht: Beide Schritte nochmals ausführen, mit denselben Angaben.
3. Die Schule gleicht ihre Konten mit der Personalliste ab. Danach derselbe Befehl nur mit `--abgeglichen`, `--auftrag` und `--kuerzel`, wieder zu zweit.
4. Erste Person der Rechteverwaltung: Konto auf Passwort umstellen, `eduksx:konto-sperre --aufheben`, `eduksx:erster-admin`.
5. Jedes weitere Konto: Identität prüfen, auf Passwort umstellen (`LinkManagement::unlinkAfterChange()` mit `PASSWORD_LOGIN`), entsperren. Rollen vergibt eine
   andere Person neu.

- **Im Modul:** `hasOtherLogin()` gibt für ein Konto, für das `AuthMode::returnsToLocal($id)` zutrifft, true zurück, sobald es ein Passwort hat. Sonst lässt es sich nicht umstellen.
- **Nach dem Zurückspielen einer Sicherung von vorher** fehlen Kontosperren und Modus; anmelden kann sich bis dahin nur ein Notfallkonto. Schritte 2 und 3
  wiederholen. Die Systemprüfung «Ruheregister» meldet den offenen Abgleich.
- **Kommt Ident zurück,** gilt nur die Zuordnung von Hand (`IdentTransitions::lead()`), und erst nach dem Abgleich.
- Konten, die Ident schon vorher gesperrt hat, lassen sich im Modul nur entsperren, wenn es `unlockable` setzt. Sonst gilt die Person als ausgetreten.

#### Notausgang für Module, die den Rückweg nicht gehen können (#645, KONZEPT-ANMELDUNG AU4)

Für Module ohne Kontoverwaltung des Core, ohne lokale Zuweisungen oder ohne Schule beim Konto. Status: Im Test. Es gelten dieselben Regeln wie beim Rückweg;
Migration `--tag=eduksx-federation-migrations`.

1. Der Betrieb stellt den Ausfall schriftlich fest, die verantwortliche Stelle entscheidet schriftlich. Zwei Personen führen aus:

   ```bash
   php artisan eduksx:anmeldemodus local --konto=<id> --auftrag=<entscheid> --feststellung=<nummer> --ausfall-seit=<JJJJ-MM-TT> --kuerzel=<kürzel 1>
   php artisan eduksx:anmeldemodus local --konto=<id> --auftrag=<entscheid> --feststellung=<nummer> --ausfall-seit=<JJJJ-MM-TT> --kuerzel=<kürzel 2> --bestaetigen
   ```

   Bei einer Einstellung `--eingestellt` statt `--ausfall-seit`. Alle Sitzungen enden. Gesperrt sind alle Konten, die mit Ident verknüpft sind, auch für den
   Passkey, dazu lokale Konten mit Verwaltungsrechten. Lokale Konten, die dabei nicht aktiv sind, kann der Core nicht erkennen: selbst prüfen.
2. Konten mit der Personalliste abgleichen, dann einzeln freigeben, wieder zu zweit: `eduksx:anmeldemodus --freigeben=<id> --auftrag=<abgleich>`. Die Liste zeigt `--ids`.
3. Die Kontoverwaltung prüft die Identität und löst die Verknüpfung. Für das erste Konto der Kontoverwaltung geht das auf dem Server mit
   `--freigeben=<id> --verknuepfung-loesen`. Neue Rechte vergibt immer eine andere Person.
4. Die Sperren enden erst mit der Freigabe oder mit dem Wechsel zurück zu Ident. Ein anderer Anbieter hebt sie nicht auf.

#### Vor dem Einsatz im Betrieb

1. Eigene Plattformrolle für Notfallkonten im Manifest anlegen und als `emergency_role` eintragen. Danach je Notfallkonto
   `php artisan eduksx:notfallkonto-rolle <konto> --auftrag=<nummer> --kuerzel=<kürzel>`, bestätigt nach Abschnitt 6; entfernen mit `--entfernen`.
   Führt das Modul seine Notfallkonten über den Core (README, «Notfallkonten»), setzt und entzieht `eduksx:notfallkonto` die Rolle mit.
   Andere Zuweisungen an ein Notfallkonto weist der Core ab und lässt bestehende nicht wirken, auch ohne Ident (#544).
2. Schlüssel mit `php artisan eduksx:ruheregister --schluessel` erzeugen, getrennt vom Schlüssel des Löschregisters
   aufbewahren und mit einer eigenen Ablage eintragen. Diese Ablage darf nie zusammen mit der Datenbank zurückgespielt werden.
   Dann `php artisan eduksx:ruheregister --einrichten`.
   `EDUKSX_REST_REGISTER_BACKUP_DAYS` eintragen und bei jeder längeren Aufbewahrung **vorher** erhöhen: Eine Sicherung, die älter ist, lässt sich danach nur
   noch über den Notfallweg zurückspielen.
3. Bestandsabgleich und Prüfung der verantwortlichen Personen einschalten, `EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION=true` setzen.
4. `php artisan eduksx:zugriffsstand --status` nennt, was noch fehlt; `php artisan eduksx:ruheregister` prüft das Register.

Frühere Schlüssel bleiben in `eduksx.rest_register.previous_keys`, solange alte Zeilen lesbar sein müssen.

#### Nach dem Zurückspielen einer Sicherung

`eduksx:wiederherstellen` beendet zuerst alle Sitzungen in der Datenbank oder in Dateien (AB10) und wendet dann Löschregister und Ruheregister
selbst an. Scheitert ein Schritt, bleibt der Wartungsmodus an, und die Meldung nennt den Stand der Sitzungen.
Liegen Sitzungen anderswo, zum Beispiel in Redis, meldet es der Befehl; dann beendet sie der Betrieb oder ein eigener Schritt mit
`BackupRestore::after()`. Liegen sie im Cookie, endet jede Sitzung mit einem neuen, noch nie verwendeten Namen in `SESSION_COOKIE` (`config/session.php` muss den Wert lesen, danach den Konfigurationscache neu bauen); `APP_KEY` dafür nicht wechseln,
sonst sind verschlüsselte Daten nicht mehr lesbar. Bietet das Modul «Angemeldet bleiben» an, leert dieser Schritt auch `remember_token`, sonst meldet ein altes Cookie wieder
an. Der App-Schlüssel (`APP_KEY`) liegt nie in derselben Sicherung wie die Datenbank: Mit ihm wären verschlüsselte
Anmeldezustände lesbar. Bei einem Weg ohne diesen Befehl:

1. `eduksx:loeschregister --anwenden`, dann `eduksx:ruheregister --anwenden`. Mit Ident holt der Lauf jede Minute das zweite
   nach. Bis dahin kann eine seither entzogene feste Rolle eines Notfallkontos wirken; darum vor der ersten Anfrage anwenden.
2. Der Pflichtlauf des Bestandsabgleichs gibt die lokalen Zuweisungen wieder frei. Ohne Ident oder Abgleich prüft eine Person
   Sperren, Austritte und gelöschte Konten seit der Sicherung und gibt frei: `eduksx:ruheregister --freigeben --auftrag=<nummer> --kuerzel=<kürzel>`, bestätigt nach Abschnitt 6.
3. Konten, deren Verknüpfung seit der Sicherung gelöst wurde, gibt die Kontoverwaltung zum neuen Verknüpfen frei
   (`LinkManagement::release()`). War ein solches Konto in Ident erst nach der Sicherung gesperrt worden, die Sperre im Modul
   von Hand setzen: Ohne Verknüpfung ordnet der Core sie keinem Konto mehr zu.
4. Tokens der Servicekonten durchsehen: Seither widerrufene können wieder gelten. Mit der Freigabe sperrt der Core
   Servicekonten ohne verantwortliche Person sofort, wenn der Beginn der Frist nicht bekannt ist.

Endete der Server mitten im Kürzen, zuerst `eduksx:ruheregister --anwenden` ausführen: Der Befehl holt das bisherige Register zurück.
Danach ist der Pflichtlauf offen wie nach jedem Anwenden.

Meldet der Befehl, dass das Register nicht zur Datenbank passt, fehlt oder beschädigt ist, bleibt nur
`eduksx:ruheregister --alles-ruhen --auftrag=<nummer> --kuerzel=<kürzel>`, bestätigt nach Abschnitt 6; die Schulen müssen es sofort erfahren. **Das lässt sich nicht umkehren:** Jede lokale Rolle vergibt danach
eine andere Person neu. Erscheint dabei eine Warnung, zusätzlich die Rollen der Notfallkonten neu setzen und die Verknüpfungen mit
Ident von Hand prüfen. Das bisherige Register bleibt im Unterordner `alt-…`, bis der tägliche Lauf es nach derselben Frist löscht.
Weil auch die Rollen der Rechteverwaltung ruhen, setzt danach `eduksx:erster-admin` ihre erste Person auf schriftlichen Auftrag der Schule neu ein; sie vergibt die übrigen.
Ist das Register verloren oder beschädigt oder fehlt der Schlüssel, erkennt der Core nicht, ob eine Sicherung zurückkam: Servicekonten ohne verantwortliche Person
erhalten dann die normale Frist; bitte von Hand durchsehen.

**Ident ausschalten:** Schlüssel und Ablage des Ruheregisters behalten. Fehlt der Schlüssel, wirken nur noch Notfallkonten, und
niemand kann sich neu mit Ident verknüpfen. Ein Lösen in dieser Zeit steht nicht im Register: Nach dem nächsten Zurückspielen
diese Verknüpfungen von Hand prüfen.

## 6. Erste Rollen

**Heikle Befehle (#555, F136)** verlangen die Geschäfts- oder Beschlussnummer des schriftlichen Auftrags und das persönliche Kürzel der Person am
Server. Ausserhalb von Entwicklung und Test braucht es zwei Personen, jede mit eigener Anmeldung am Server: Die erste beantragt, die zweite führt
denselben Befehl innert 7 Tagen mit ihrem Kürzel und `--bestaetigen` aus. Jeder Lauf steht im Sicherheitsprotokoll und geht an die Funktionsadresse.

```bash
php artisan eduksx:erster-admin <organisation> <konto> --auftrag=<nummer> --kuerzel=<kürzel 1>
php artisan eduksx:erster-admin <organisation> <konto> --auftrag=<nummer> --kuerzel=<kürzel 2> --bestaetigen
php artisan eduksx:plattformbetrieb <konto> --auftrag=<nummer> --kuerzel=<kürzel>
```

Dasselbe gilt für `admin-entsperren`, `manifest-freigeben`, `notfallkonto anlegen` und `zuruecksetzen`, `notfallkonto-rolle`, `zweiter-faktor`, `konto-sperre --aufheben`,
`sperre-aufheben`, `ruheregister --alles-ruhen` und `--freigeben` sowie, seit 0.17.0 (#617), für `anmeldemodus local`, `passkey-durchsetzung off`, `passkey-pflicht off`,
`verknuepfungen-pruefen --loesen` und `--geklaert`, `ident-rueckweg` und die Entscheide in `bestandsabgleich`. Dort nennt jeder Aufruf beide Personen: `--person=<uuid 1> --person=<uuid 2>`. Nur Auftrag und Kürzel, aber keine zweite Person, brauchen `konto-sperre --grund`, das Sperren und
Entfernen eines Notfallkontos, das Entfernen seiner Rolle und `rollen-uebernehmen`. Der Betrieb gleicht die Einträge monatlich mit dem
Anmeldeprotokoll des Servers ab, durch eine Person, die keinen dieser Befehle ausgeführt hat.

- `eduksx:erster-admin` setzt den ersten Organisations-Admin einer Organisation (E25, E54); alle weiteren vergibt
  die Schule selbst.
- `eduksx:plattformbetrieb` setzt die Betriebsrolle der Plattform, solange weniger als zwei wirksam sind (E82). Jede
  weitere Plattformrolle beantragt der Plattformbetrieb (`PlatformAssignments::request()`), und eine zweite Person
  bestätigt sie (`approve()`); beides verlangt eine frische Bestätigung mit dem zweiten Faktor. Plattformrollen gelten
  höchstens 12 Monate und werden halbjährlich überprüft (`review()`).
- **Wechsel zu EduKSX-Ident (#563), höchstens 30 Tage nach dem Eintragen der Adresse:** Status: Im Test.
  1. Zwei Personen erhalten die Betriebsrolle in Ident, verknüpfen danach ihr Konto und warten 7 Tage.
  2. Beide melden sich über Ident an und bestätigen auf der Seite «Plattformbetrieb» ihre Betriebsrolle.
  3. `php artisan eduksx:ident-wechsel mixed --auftrag=<nummer> --kuerzel=<kürzel>` (oder `federated`) zeigt, was ruht; die zweite Person bestätigt.
  4. Innert 7 Tagen in der Oberfläche umschalten.
  - Zurück: Modus auf `local`, Adresse von Ident austragen, beide Verknüpfungen lösen, dann `eduksx:plattformbetrieb` für beide.
- **Seite «Plattformbetrieb» (#321):** Mit `eduksx.access_admin.enabled` bringt der Core die Seite `rechte/plattform`
  mit (Übersicht, Antrag, Bestätigung, Überprüfung, Wiederaufnahme, Entzug, Vorschläge für Plattformrollen). Sie prüft
  die Betriebsrolle und die Frische des zweiten Faktors bei jedem Schritt selbst (`Auth\StepUp`). Status: Im Test.
- **Ohne Organisation (#334):** Für die Seite «Plattformbetrieb» darf `AccessAdmin::using()` die Organisation leer
  lassen (`'organization' => null`); alle anderen Seiten der Rechteverwaltung verlangen sie weiterhin. Status: Im Test.
- **Echtheit der Bestätigung:** Die Bestätigung mit dem zweiten Faktor nimmt weiterhin das Modul entgegen
  (`StepUp::verifyUsing()`); dass sie echt ist, gehört in Test und Review des Moduls. Status: Offen.
- **Kennungen:** Beide Seiten zeigen die stabile Referenz des Kontos und die bisherige Rolle. Das Modul liefert als
  Referenz nie einen Namen oder eine Adresse. Status: Offen (Prüfung je Modul).
- **Zweiter Faktor bei eigenen Aufrufen:** Wer die Methoden ausserhalb der Seite aufruft, übergibt bei `$freshFactor`
  ausschliesslich `StepUp::isFresh($request)`, nie einen festen Wert. Produktiv ist dafür die Seite des Core
  vorgesehen. Status: Im Test.
- Die Auftragsnummer enthält keine Leerzeichen und mindestens eine Ziffer, z. B. `GS-2026-17`.

### Fachliche Plattformrolle (leichte Stufe)

Eine Plattformrolle ohne unmittelbare Aussenwirkung, etwa die Moderation von Vorschlägen, darf eine Person der
Rechteverwaltung ohne zweite Person vergeben (E87, E88; Architektur KONZEPT-ROLLEN RO13):

1. Im Manifest kennzeichnen: `'functional_platform_roles' => ['moderation']`. Das Schema weist die Kennzeichnung ab,
   wenn ein Recht der Rolle nicht im Kontext `platform` liegt, nicht `category: functional` ist oder `sensitive`,
   `elevated`, `approval` oder die Schutzklasse `system` trägt. Was das Schema nicht prüfen kann (keine Personendaten
   Dritter über den Anzeigenamen hinaus, keine Suche oder Liste über Beitragende, kein endgültiges Löschen, keine
   Aussenwirkung), hält die Datenschutzprüfung des Moduls je Rolle fest.
2. Das Plattformrecht der Rechteverwaltung im Manifest nennen: `'grant_ability' => 'users.manage'`
   (Kontext `platform`, `category: access`). Die Rolle mit diesem Recht vergibt der Plattformbetrieb nach E41.
   Wer zusätzlich ein Kontrollrecht hat (`category: governance`, etwa das Lesen des Sicherheitsprotokolls), vergibt
   nicht.
3. Vergeben: auf der Seite `rechte/plattform` (#507) oder mit `PlatformAssignments::grant($konto, 'moderation', $bis, $wer, StepUp::isFresh($request))`. Sofort
   wirksam, höchstens 12 Monate, nur an Personen, nie an sich selbst. Servicekonten erhalten jede Plattformrolle mit
   `request()` und `approve()`. `/rechte` führt jede Person auf die erste Seite, die ihr offen steht.
4. Melden: Das Modul hört auf `PlatformRoleGranted` und meldet die Vergabe dem Plattformbetrieb; dieser sichtet sie auf
   derselben Seite oder mit `sight()` (in `overview()` steht `sighted`). Wer vergeben darf, sieht in `overview()` nur die Rollen der leichten
   Stufe und überprüft oder entzieht sie (`review()`, `revoke()`), jährlich; ohne Überprüfung ist die Rolle 30 Tage
   nach der Frist gesperrt.

## 7. Bestehende Rollen übernehmen

Keine bisherige Rolle wird still übernommen (E83):

1. Zuordnung nennen, z. B. `'admin' => 'org_admin'`, `'editor' => 'pedagogy.teacher'`,
   `'global_editor' => ['platform' => 'global_editor']`.
2. Quelle binden: eine Klasse, die `Access\RoleTakeoverSource` erfüllt und je Konto und bisheriger Rolle einen Eintrag
   liefert (Organisation, stabile Referenz des Kontos, Schlüssel der bisherigen Rolle).
3. Probelauf: `php artisan eduksx:rollen-uebernehmen --auftrag=<nummer> --kuerzel=<kürzel> --probe` nennt nur Anzahlen.
4. Anlegen: derselbe Befehl ohne `--probe`. Er lässt sich wiederholen: Was schon offen oder bestätigt ist oder unter
   demselben Auftrag abgelehnt wurde, legt er nicht nochmals an.
5. Bestätigen: Der Organisations-Admin sieht die offenen Vorschläge auf der Seite `rechte/vorschlaege`
   (`RoleProposals::open()`), bestätigt jeden einzeln und wählt dabei den Geltungsbereich (`confirm()`); daraus entsteht
   eine gewöhnliche Zuweisung mit allen Regeln. Vorschläge für Plattformrollen bestätigt der Plattformbetrieb auf der
   Seite `rechte/plattform` (`confirmPlatform()`), danach eine zweite Person.
6. Offene Vorschläge verfallen nach 30 Tagen. Bis das Modul umgeschaltet ist, gilt das bisherige Modell weiter.

Vor dem Anlegen informiert die Schule die betroffenen Personen; der Core verschickt nichts. Mustertext:
[MUSTERINFORMATION-ROLLENUEBERNAHME.md](MUSTERINFORMATION-ROLLENUEBERNAHME.md).

## 8. Täglicher Befehl

`php artisan eduksx:zuweisungen-pruefen` täglich einplanen: Überprüfung zum Schuljahreswechsel, Sperre nach versäumter
Überprüfung (auch der Plattformrollen), Meldung bestehender Zuweisungen, die gegen eine Regel der Vergabe verstossen,
Meldung unzulässiger Zuordnungen, Verfall offener Vorschläge, Löschung nach Ablauf der Aufbewahrung. Das Modul
hört auf die Ereignisse `AssignmentReviewOverdue`, `AssignmentRuleViolated`, `LastOrgAdminSuspended`, `MappingRuleViolated`,
`PlatformReviewOverdue` und
`PlatformRoleGranted` und verschickt
die Meldungen. Löschen und Verfall laufen auch nach einem späteren Wechsel zu Ident weiter, bis die Tabellen leer sind.

## 9. Bisheriges Modell entfernen

Erst wenn die Tests je Rolle zeigen, dass niemand mehr Rechte hat als vorher: `Abilities::registerGates()` und
`assertRolesConform()` entfernen (dafür `assertAccessManifestConforms()`), die Rollen-Rechte-Matrix neu erzeugen (`php artisan eduksx:rollen-rechte`) und die
Datenschutzdokumentation des Moduls nachführen.

## Prüfliste vor dem Umschalten

| Punkt | Status |
| --- | --- |
| Manifest gültig, Test im Modul | Offen |
| Jede Rolle hat höchstens die Rechte wie vorher (Test je Rolle) | Offen |
| Sicherheitsprotokoll angeschlossen, `php artisan eduksx:sicherheitsprotokoll` läuft | Offen |
| Erste Rollen mit Auftragsnummer gesetzt | Offen |
| Test: `StepUp` gilt nur nach einer echten Prüfung des zweiten Faktors, nie durch einen blossen Aufruf der Seite (F129 d) | Offen |
| Die Referenz des Kontos ist eine zufällige Kennung, nie Name, Adresse oder Personalnummer (F129 d) | Offen |
| Betroffene Personen vor der Übernahme informiert (Mustertext, F129 b) | Offen |
| Vorschläge angelegt und von der Schule bestätigt | Offen |
| Täglicher Befehl eingeplant | Offen |
| Datenschutzdokumentation des Moduls nachgeführt | Offen |
