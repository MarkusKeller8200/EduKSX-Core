# Anleitung: Organisationen trennen, im Modell und in PostgreSQL (Row-Level Security)

Stand: 01.01.2027 · gehört zum DB-Standard (B1 Regel 4, B5, DB-E5) und zu PRUEFAUFTRAG-RLS §3.2 in EduKSX-Architektur · #566, #592

## Erste Schicht: das Modell (#592)

Der Trait `Eloquent\BelongsToOrganization` setzt die Organisation beim Anlegen und filtert beim Lesen. Massgebend ist
`OrganizationContext::current()`. Ohne Organisation wirft jeder Zugriff einen Fehler; eine Zeile wechselt ihre Organisation nie.
Die Tabelle braucht nur die Spalte `organization_id`, ein Modul steigt also ohne Migration um.

```php
final class Term extends Model { use BelongsToOrganization; }

OrganizationContext::run($id, fn () => Term::query()->create([…]));   // Befehl, je Organisation einzeln
Term::query()->inOrganization($id)->get();                            // andere Organisation, zum Lesen und Löschen
Term::query()->acrossOrganizations()->where(…)->delete();             // alle, nur für Läufe ohne Bezug zu einer Schule
```

- **Genau zwei Wege** führen an der laufenden Organisation vorbei: `inOrganization()` und `acrossOrganizations()`. Im Modul prüft
  `Testing\AssertsOrganizationScope` mit `assertOrganizationScope()`, dass es keinen dritten gibt, dass jede Stelle mit
  `acrossOrganizations()` begründet ist und dass kein Modell mit `organization_id` den Trait vergisst.
- **Aufträge** laufen mit der Organisation, die sie eingereiht hat, auch bei jeder Wiederholung; danach gilt wieder die vorherige.
  Ein ohne Organisation eingereihter Auftrag hat keine. Modelle in der Nutzlast lädt der Auftrag nur aus seiner Organisation.
- **Geladene Modelle** ändern und löschen nur in ihrer eigenen Organisation. `update()`, `increment()` und `upsert()` ändern
  `organization_id` nie; bei `upsert()` die änderbaren Spalten nennen. `OrganizationContext::run()` gibt keine Abfrage zurück, die erst danach liefe, z. B. `cursor()`.
- **Nicht erfasst:** `DB::table()`, `insert()`, neue Zeilen aus `upsert()`, die Methoden mit `Quietly` und die Prüfregeln `exists` und `unique`. Dort `organization_id` selbst angeben.
- **Reihenfolge in Anfragen:** Die Organisation steht vor dem Auflösen der Modelle aus der Adresse fest. Mit `eduksx.organization` ist
  das so; eine eigene Middleware gehört vor `SubstituteBindings`.
- `RowSecurity::run()` setzt `OrganizationContext` mit: Modell und Datenbank meinen immer dieselbe Organisation.

| Umstieg im Modul | Status |
| --- | --- |
| Eigenen Trait und eigenen Baustein für Aufträge durch die des Core ersetzen | Offen |
| Organisation überall über `OrganizationContext` setzen | Offen |
| Test mit `assertOrganizationScope()` anlegen | Offen |

## Zweite Schicht: PostgreSQL

Row-Level Security steht hinter dem Scope im Modell: Vergisst der Code einen
Filter, liefert PostgreSQL trotzdem nur Zeilen der eigenen Organisation, ohne Kontext gar keine. Sie ersetzt weder den Scope
noch die Prüfung der Rechte. Mit SQLite wirkt sie nicht.

Der Core stellt die Werkzeuge bereit und schaltet nichts von selbst ein. Jeder Schritt hat einen Status für das Issue des
Moduls: Offen, In Arbeit, Im Test, Erledigt.

| Nr. | Schritt | Ergebnis | Status |
| --- | --- | --- | --- |
| 1 | Zugänge einrichten | Anwendung ohne Sonderrechte | Offen |
| 2 | Geprüfte Organisation und Middleware | Anfragen laufen im Kontext | Offen |
| 3 | Aufträge und Befehle | Kontext auch im Hintergrund | Offen |
| 4 | Migration mit Richtlinien | Tabellen «Organisation» sind geschützt | Offen |
| 5 | Sicherung und Zurückspielen | eigene Zugänge, vollständige Sicherung | Offen |
| 6 | Prüfen | Konformitätstest und `eduksx:trennung-pruefen` grün | Offen |

## 1. Zugänge einrichten

`php artisan eduksx:datenbank-zugaenge <datenbank> --schema=<schema>` gibt das SQL aus. Der Core führt es nicht aus; das macht
einmal die Verwaltung des Datenbankservers. Bestehende Tabellen des Schemas gehen dabei an den Zugang `…_migrate` über.

| Zugang | Zweck | Umgeht die Trennung |
| --- | --- | --- |
| `<modul>_runtime` | Anwendung und Warteschlange | nein |
| `<modul>_migrate` | Migrationen, Eigentümer der Tabellen | nein |
| `<modul>_readonly` | Auswertung, nur lesen | nein |
| `<modul>_platform_backup` | Sicherung, nur lesen | ja |
| `<modul>_platform_migrate` | Datenmigration und Zurückspielen | ja |
| `<modul>_platform_admin` | protokollierte Abfrage über alle Organisationen | ja |

- Kennwörter der Zugänge `platform_…` stehen nie in der Umgebung der Anwendung, nur in jener des einzelnen Befehls.
- `search_path` in `config/database.php` weglassen: Er hängt an der Rolle. Hinter PgBouncer (`transaction`) träfe die
  Einstellung je Verbindung sonst eine fremde Verbindung.

## 2. Anfragen

Im ServiceProvider des Moduls, in `boot()`:

```php
RowSecurity::organizationUsing(
    fn (Request $request): ?string => $request->session()->get('organization_id'),         // gewählt
    fn (Authenticatable $account, string $id): bool => $account->isMemberOf($id),          // Mitglied?
);
Route::middleware(['web', 'auth', 'eduksx.organization'])->group(…);
```

- Ohne Mitgliedschaft antwortet die Middleware mit 403. Bei einem Dienst gilt die Organisation aus dem geprüften Token.
- Die Anfrage läuft in einer Transaktion. Aufrufe an fremde Dienste gehören nicht hinein, sondern in einen Auftrag oder in
  `DB::afterCommit()`. Dort gilt kein Kontext mehr; wer Daten braucht, ruft `RowSecurity::run()` auf.
- Nur auf Routen setzen, die geschützte Tabellen brauchen: Wer ins Sicherheitsprotokoll schreibt, hält dessen Ende bis zum
  Schluss der Anfrage. Andere Einträge warten so lange.
- Bricht PostgreSQL die Transaktion ab, sind auch Einträge im Protokoll weg. Die Antwort ist dann ein Fehler, und
  `database.request_aborted` hält fest, dass etwas fehlt.

## 3. Aufträge und Befehle

```php
public function middleware(): array { return [new OrganizationJob]; }     // $this->organizationId, sonst die des Auftrags
RowSecurity::run($organizationId, fn () => Term::query()->get());         // Befehl, je Organisation einzeln
```

Die Nutzlast trägt nur IDs: Eloquent-Modelle lädt Laravel vor der Middleware, also ohne Kontext. Auch `failed()` läuft ohne.

## 4. Migration

```php
Schema::create('terms', …);
RowSecurity::protect('terms');       // down(): RowSecurity::unprotect('terms')
```

- Eine Datenmigration über alle Organisationen läuft getrennt von der Änderung am Schema, mit dem Zugang `…_platform_migrate`
  (`RowSecurity::unfiltered()`). In derselben Migration wartete der zweite Zugang auf die Sperre des ersten.
- Views liest PostgreSQL mit den Rechten der Eigentümerin: mit `security_invoker = true` anlegen. Materialisierte Views kennen
  keine Richtlinie; sie enthalten keine Daten mehrerer Organisationen, die die Anwendung lesen darf.
- Vier Tabellen des Core sind ausgenommen (`RowSecurity::CORE_EXEMPT`), dort trennt weiterhin nur der Code:

| Tabelle | Grund |
| --- | --- |
| `access_assignments` | aus ihr ergibt sich erst, in welcher Organisation ein Konto etwas darf |
| `access_mappings`, `access_custom_roles` | bestimmen, welche Rechte eine Zuweisung gibt |
| `access_manifest_releases` | freigegebener Stand, wird mit den Rechten zusammen gelesen |

## 5. Sicherung

- `EDUKSX_BACKUP_CONNECTION` (Zugang `…_platform_backup`) und `EDUKSX_RESTORE_CONNECTION` (`…_platform_migrate`) nennen
  Verbindungen aus `config/database.php`. Ohne sie bricht die Sicherung ab, sobald eine Tabelle geschützt ist. So entsteht
  keine unvollständige Sicherung.
- Rückrufe in `ErasureRegister` und `BackupRestore::after()` erhalten zusätzlich den Namen der Verbindung und verwenden sie.

## 6. Prüfen

- Konformitätstest des Moduls: `$this->assertRowSecurityConforms()`. Er braucht PostgreSQL.
- Auf dem Server: `php artisan eduksx:trennung-pruefen`, nach jeder Einrichtung und nach jedem Update.
- `Security\AcrossOrganizations::run()` ist der einzige Weg der Anwendung über alle Organisationen: nur als Befehl, mit
  Auftrag und Zweck im Sicherheitsprotokoll.

## Lasttest

Gemacht am 31.12.2026 (#619) mit `tests/Integration/Database/RowSecurityLoadTest.php`: PostgreSQL 18 und PHP auf demselben Rechner mit
4 Kernen, 50 Organisationen mit je 400 Zeilen, 2,5 Sekunden je Fall. «Lesend» holt die 400 Zeilen der eigenen Organisation.
«Protokoll» liest gleich, schreibt einen Eintrag ins Sicherheitsprotokoll und arbeitet danach 20 ms weiter. Die Zahlen gelten für
diesen Rechner; aussagekräftig ist der Vergleich.

| Fall | gleichzeitig | ohne Richtlinie (Median / 95 %) | mit Richtlinie (Median / 95 %) |
| --- | --- | --- | --- |
| lesend | 1 | 0,6 / 0,8 ms | 1,4 / 1,8 ms |
| lesend | 8 | 1,9 / 3,0 ms | 4,1 / 5,4 ms |
| lesend | 16 | 3,7 / 5,8 ms | 8,1 / 11,6 ms |
| Protokoll | 1 | 28,5 / 30,9 ms | 28,5 / 30,5 ms |
| Protokoll | 8 | 26,2 / 28,3 ms | 194,5 / 217,4 ms |
| Protokoll | 16 | 35,7 / 41,1 ms | 390,0 / 459,8 ms |

- **Lesen:** Transaktion und Kontext kosten je Anfrage rund 1 ms, unter Last etwa das Doppelte der reinen Abfragezeit. Das ist vertretbar.
- **Protokollieren:** Mit Richtlinie läuft die ganze Anfrage in einer Transaktion und hält das Ende des Protokolls bis zum Schluss.
  Solche Anfragen laufen darum nacheinander, hier rund 40 je Sekunde für die ganze Installation. Einträge gehören ans Ende der
  Anfrage, und Routen mit vielen Einträgen nicht in die Middleware, solange sie keine geschützte Tabelle brauchen.
- **Gefundener Fehler, behoben:** Bei 8 und mehr gleichzeitigen Einträgen scheiterten einzelne, weil sie zu oft denselben letzten
  Eintrag lasen, mit und ohne Richtlinie. PostgreSQL reiht sie jetzt ein. Danach: kein Fehler, keine fremde Zeile, Kette ganz.

Wiederholen, mit PostgreSQL wie in `docs/TESTEN.md`:
`EDUKSX_TEST_LAST=1 DB_CONNECTION=pgsql vendor/bin/phpunit tests/Integration/Database/RowSecurityLoadTest.php`

## Grenzen und offene Punkte

| Punkt | Status |
| --- | --- |
| Vier Tabellen des Core ohne Richtlinie: bleiben ausgenommen (Entscheid Markus per Kachel, 31.12.2026) | Erledigt |
| Lasttest mit gleichzeitigen Anfragen, die protokollieren (#619): gemacht, siehe «Lasttest» | Erledigt |
| PgBouncer in der CI (#619): Beide Jobs mit PostgreSQL in `tests.yml` starten ihn, `PgBouncerTest` läuft dort mit | Im Test |
| Lasttest auf der Umgebung test mit dem ersten Modul, das umstellt | Offen |
| Erstes Modul umstellen | Offen |
