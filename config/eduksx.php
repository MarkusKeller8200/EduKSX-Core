<?php

return [
    /*
    | Modulschlüssel aus dem Modulregister (EduKSX-Architektur docs/REGISTER-MODULE.md): englisch, Kleinbuchstaben,
    | ohne Bindestrich, nie geändert. Benennt Fehlertypen, Tokens, Ereignisse und MCP-Werkzeuge (API-Standard G2).
    */
    'module' => env('EDUKSX_MODULE'),

    /*
    | Version des Moduls (SemVer) für Steckbrief, /health und Historie. Leer: Datei VERSION im Modul.
    */
    'version' => env('EDUKSX_VERSION'),

    /*
    | Anzeige der laufenden Version (#593, docs/GITHUB-ABLAUF.md): Stufe je Umgebung (dev, beta, rc, stabil; leer = dev),
    | künftige Version und Commit aus dem Build. `Platform\AppVersion::current()` liefert Version, Stufe und Build.
    */
    'release' => [
        'stage' => env('APP_STUFE'),
        'version' => env('APP_VERSION'),
        'commit' => env('APP_COMMIT'),
    ],

    /*
    | Steckbrief GET /.well-known/eduksx-module.json (Plattform S5, spec/v1/module-manifest.schema.json).
    | Öffentlich: keine Geheimnisse, Adressen relativ (z. B. /docs/api). `standards`: Versionen, die das Modul übernommen
    | hat (z. B. ['db' => '1.5', 'api' => '1.1.1']); leer = DB 1.2.1 / API 1.1.1 (E5).
    */
    'manifest' => [
        'name' => env('EDUKSX_MODULE_NAME'),
        'operation_mode' => 'central',          // central | isolated | internal
        'api_versions' => ['v1'],
        'scopes_offered' => [],                 // z. B. 'glossary:terms.read'
        'scopes_required' => [],
        'roles' => [],                          // Rollen für den Claim eduksx_roles, z. B. 'reader', 'editor'
        'events_emitted' => [],
        'events_consumed' => [],                // z. B. 'ident.user.deleted' – Ident stellt nur diese Arten zu
        'classification' => null,               // Stufe Kanton ZH: public | internal | confidential (DataClasses::highestLevel())
        'data_license' => null,
        'urls' => [
            // 'up' => '/up', 'health' => '/health' (Vorgabe), 'openapi' => '/openapi/v1.json', 'docs' => …,
            // 'metrics' => …, 'security_contact' => 'mailto:…'
        ],
        'ui' => null,                           // Plugin-Beschreibung (KONZEPT-PLUGINS), sonst null
    ],

    /*
    | Module für die Kopfzeile (Plattform S7 Stufe 1, #185): Liste ohne Ident, angezeigt mit dem Baustein
    | `ModuleSwitcher`. Je Eintrag `module` (Modulschlüssel), `name`, `url` (https) und optional `icon` (https). Nur
    | Angaben zum Modul, keine zur Person und keine Rollen. `Platform\ModuleList::build()` liefert sie nach
    | spec/v1/me-modules sortiert; ungültige Einträge fallen weg (die Kopfzeile bleibt bedienbar).
    */
    'modules_from_ident' => [               // S7 Stufe 2 (#232): Liste bei der Anmeldung über den Ident-Anbieter abrufen
        'url' => null,                      // Basisadresse von Ident (https); null = nur Stufe 1
        'timeout' => 2,                     // Sekunden (1 bis 2); die Anmeldung wartet höchstens so lange
    ],

    // Liste aus der Umgebung als JSON (#522), z. B. aus EduKSX-Suite; gesetzt gilt nur sie, nicht `modules`:
    // EDUKSX_MODULES='[{"module":"glossary","name":"Glossary","url":"https://glossary.example.ch"}]'
    // http ist nur für localhost erlaubt. Ungültige Angaben meldet die Systemprüfung `modules`, die Anwendung läuft weiter.
    'modules_env' => env('EDUKSX_MODULES'),

    'modules' => [
        // ['module' => 'glossary', 'name' => 'Glossary', 'url' => 'https://glossary.example.ch', 'icon' => 'https://…'],
    ],

    /*
    | Rechte und Rollen (KONZEPT-ROLLEN RO1, RO2): Recht `<ressource>.<aktion>` mit scope_action (read, write, delete,
    | admin), label, class (normal, privileged, system) und sensitive. Rollen: Liste von Rechten bzw. Rollennamen
    | (= alle Rechte dieser Rolle); mindestens reader, editor, admin. Ergibt `roles` und `abilities` im Steckbrief und
    | die Matrix docs/ROLLEN-RECHTE.md (php artisan eduksx:rollen-rechte).
    */
    'access' => [
        'abilities' => [
            // 'terms.read' => ['scope_action' => 'read', 'label' => 'Begriffe lesen'],
        ],
        'roles' => [
            // 'reader' => ['terms.read'], 'editor' => ['reader', 'terms.write'], 'admin' => ['editor', 'terms.publish'],
        ],
    ],

    /*
    | Vier-Augen-Vergabe sensibler Rollen (#49, optional): Rollen in `roles` werden nur über einen Antrag mit
    | Auftragsreferenz und Bestätigung durch eine zweite Person vergeben; leer = aus. Das Modul bindet
    | \EduKSX\Core\Access\RoleRequestAccounts. Tabelle: php artisan vendor:publish --tag=eduksx-role-request-migrations
    */
    'role_requests' => [
        'roles' => [],                          // z. B. ['admin', 'school_head', 'special_needs']
        'request_ability' => null,              // Recht zum Beantragen, z. B. 'users.manage'
        'confirm_ability' => null,              // Recht zum Bestätigen/Ablehnen, z. B. 'roles.confirm'
        'valid_days' => 30,                     // offener Antrag verfällt (#678), höchstens 30
        'approver_role_days' => 7,              // wer die eigene Rolle erst so kurz hat, bestätigt nicht
        'retention_days' => 30,                 // entschiedene Anträge löschen, höchstens 30 (#679)
        'expired_retention_days' => 30,         // verfallene Anträge löschen (#678), nie später als die entschiedenen
        'table' => 'role_requests',
    ],

    /*
    | Registrierung mit Einladung und Freigabe (#354, KONZEPT-ANMELDUNG §3b): Stufe, Fristen und Datenschutzhinweis
    | stehen in den Einstellungen `auth.*` (nur mit `auth.local`). Das Modul bindet
    | \EduKSX\Core\Accounts\AccountProvisioning und nennt die Rechte accounts.invite und accounts.approve im Manifest.
    | - display_name: Name bei der Selbstregistrierung erfragen, nur wenn die Freigabe ihn braucht (RG5)
    | - links: Pfade im Modul für Bestätigung und Aktivierung; der Token wird als letzter Teil angehängt
    | - limits: [Anzahl, Sekunden] je Adresse, Herkunft, einladender Person, Organisation (RG7)
    | - retention_days: abgeschlossene Zeilen ohne Personendaten, höchstens 30 (RG6)
    | Selbstregistrierung braucht eine echte Warteschlange (gleiche Antwortzeit, RG7; mit `sync` gilt nur Einladung)
    | und einen Spam-Schutz. Fehlgeschlagene Aufträge enthalten die Adresse verschlüsselt: queue:prune-failed
    | --hours=720 im Zeitplan des Moduls. allow_sync_queue nur für Tests.
    | Tabelle: php artisan vendor:publish --tag=eduksx-account-request-migrations
    */
    'account_requests' => [
        'table' => 'account_requests',
        'display_name' => false,
        'links' => [
            'confirm' => 'registrierung/bestaetigen',
            'activate' => 'konto/aktivieren',
        ],
        'limits' => [
            'registrations_per_address' => [3, 3600],
            'registrations_per_origin' => [10, 3600],
            'invitations_per_address' => [3, 86400],
            'invitations_per_actor' => [50, 86400],
            'invitations_per_organization' => [200, 86400],
        ],
        'retention_days' => 30,
        'allow_sync_queue' => false,
    ],

    /*
    | Benutzerverwaltung (#95, KONZEPT-ANMELDUNG §3c): `Accounts\AccountManagement`, Konten über die gebundene Schnittstelle ManagedAccounts.
    | - contact: Funktionsadresse, die jedes Zurücksetzen eines zweiten Faktors gemeldet erhält (ZF7); ohne sie geht es nicht
    | - link: Pfad der Seite «Zweiten Faktor einrichten» im Modul; der Token wird als letzter Teil angehängt
    | - locks_per_day: so viele Konten sperrt oder entsperrt eine Person innert 24 Stunden (#554)
    | Tabelle: php artisan vendor:publish --tag=eduksx-account-management-migrations
    */
    'account_management' => [
        'contact' => env('EDUKSX_ACCOUNT_CONTACT'),
        'link' => 'konto/zweiter-faktor',
        'passkey_link' => 'konto/passkey-einrichten',   // Seite zu den Links der Passkey-Pflicht (#424)
        'locks_per_day' => 50,
    ],

    /*
    | Heikle Befehle auf dem Server (docs/KONZEPT-ROLLEN.md F136, #555): `contact` ist die Funktionsadresse, die jeden Lauf gemeldet erhält,
    | auch den abgewiesenen. Ohne Angabe gilt `account_management.contact`, sonst `federation.emergency_contacts`; ausserhalb von
    | Entwicklung und Test geht ohne Adresse kein Schritt, der zwei Personen braucht.
    */
    'commands' => [
        'contact' => env('EDUKSX_COMMAND_CONTACT'),
    ],

    /*
    | Sperr- und Sicherheitsversionsstand (Rollenkonzept R38, E52; im Aufbau): lokale Kopie der Sperren und Entzüge.
    | `enabled` hängt Core an das Ereignis `ident.access.changed`; `local` = Betrieb ohne Ident, der lokale Stand gilt
    | unmittelbar. Ohne `ident_url` gelten weder Meldungen noch Rollen aus Ident (E110). In Produktion gilt `local` nur zusammen mit `local_production` (E59), sonst verweigert die Zugriffsprüfung. Mit `ident_url` und `token` gleicht Core jede Minute mit Ident ab. Tabellen: php artisan vendor:publish --tag=eduksx-access-state-migrations
    */
    'access_state' => [
        'enabled' => filter_var(env('EDUKSX_ACCESS_STATE', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'local' => filter_var(env('EDUKSX_ACCESS_STATE_LOCAL', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'local_production' => filter_var(env('EDUKSX_ACCESS_STATE_LOCAL_PRODUCTION', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,   // E59: lokal in Produktion eigens bestätigen
        // E108: lokale Zuweisungen neben Ident, je nach Sitzung. Ohne diesen Schalter führt mit `ident_url` allein Ident;
        // ausserhalb von Entwicklung und Test braucht er rest_register mit eigener Ablage, ident_reconciliation,
        // service_accounts.check_responsible und local_production; sonst bleibt er aus (F108 j)
        'local_with_ident' => filter_var(env('EDUKSX_ACCESS_STATE_LOCAL_WITH_IDENT', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'ident_url' => env('EDUKSX_IDENT_URL'),             // https://…; Abgleich jede Minute und Herkunftsabfrage
        'token' => env('EDUKSX_IDENT_TOKEN'),               // Dienst-Token des Moduls bei Ident (S2), nur in der Umgebung
        'origin_store' => env('EDUKSX_ACCESS_ORIGIN_STORE'),   // Cache-Store für vorgehaltene Geltungsbereiche (E53); null = Standard
    ],

    /*
    | Bestandsabgleich mit Ident (EduKSX-Architektur docs/KONZEPT-BESTANDSABGLEICH.md, #310): holt verpasste Löschungen
    | und Entzüge nach, in zwei Schritten (sofort sperren, nach 24 Stunden Bestätigung ausführen). Nur mit
    | `federation.ident_provider` und einem Kontomodell mit Federation\AccountReconciliation. Täglich ab einer je Instanz
    | festen Zeit zwischen 01:00 und 05:00 Uhr; `hourly` für Instanzen ohne eingehende Verbindungen (BA13). Eigenes
    | Dienst-Token mit Scope ident:accounts.status empfohlen; ohne gilt das Token des Sperrstands (braucht den Scope
    | dann zusätzlich). `delete_unknown`: Schritt 2 für «unknown» (Löschung) erst einschalten, wenn die Stabilität der
    | Subjekte in Ident geklärt ist (Konzept §4.4, Auflage C10); bis dahin bleiben diese Konten gesperrt.
    | Tabellen: php artisan vendor:publish --tag=eduksx-ident-reconciliation-migrations
    */
    'ident_reconciliation' => [
        'enabled' => filter_var(env('EDUKSX_IDENT_RECONCILIATION', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'ident_url' => env('EDUKSX_IDENT_RECONCILIATION_URL'),     // null = access_state.ident_url
        'token' => env('EDUKSX_IDENT_RECONCILIATION_TOKEN'),       // Dienst-Token der Instanz (BA5), nur in der Umgebung
        'hourly' => filter_var(env('EDUKSX_IDENT_RECONCILIATION_HOURLY', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'delete_unknown' => filter_var(env('EDUKSX_IDENT_RECONCILIATION_DELETE_UNKNOWN', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        // Tage, ab denen Systemprüfung und Lauf ungeklärt gesperrte Konten als Anzahl melden (#494); gelöscht wird deswegen nichts
        'unresolved_days' => env('EDUKSX_IDENT_RECONCILIATION_UNRESOLVED_DAYS', 60),
        // je Konto ohne Organisation fragen (BA17), wenn das Modul sie beim Konto nicht speichert; legt das Modul fest
        'per_account' => false,
    ],

    /*
    | Lokale Zuweisungen (docs/KONZEPT-ROLLEN.md E40; Access\Assignments): Beendete Zuweisungen löscht der Core nach
    | dieser Frist ab Ende der Zuweisung. Vorgabe ab Werk, keine Rechtsauskunft; die Organisation passt sie vor dem
    | Produktivbetrieb an ihre Vorschriften an.
    */
    'access_assignments' => [
        'retention_years' => 5,
    ],

    /*
    | Plattformrollen im lokalen Betrieb (docs/KONZEPT-ROLLEN.md E82; Access\PlatformAssignments): `operator_role`
    | und `grant_ability` gehören ins Manifest (`eduksx.access`, Architektur SB7, #555): Ident liest sie nur dort. Die Angaben
    | hier gelten nur, solange das Manifest sie nicht nennt; widersprechen sich beide, gilt keine. `operator_role`
    | nennt die Plattformrolle des Manifests, deren Inhaberinnen und Inhaber der Plattformbetrieb sind. Nur im Modus
    | `platform` oder `hybrid` und ohne Ident; ohne Angabe gibt es lokal keine Plattformrollen.
    | `grant_ability` nennt das Plattformrecht der Rechteverwaltung (category access), mit dem eine Person fachliche
    | Plattformrollen (`functional_platform_roles` im Manifest) ohne zweite Person vergibt (E87, E88); ohne Angabe gibt
    | es die leichte Stufe nicht. Wer ein Kontrollrecht (category governance) hat, vergibt nicht.
    | `emergency_role` nennt die eigene Plattformrolle der Notfallkonten mit nur technischen Rechten; gesetzt wird sie
    | nur mit `eduksx:notfallkonto-rolle` (Access\EmergencyRole, F108 p).
    | `audit_enabled` schaltet das Lesen des Sicherheitsprotokolls der Plattform ein (Access\PlatformAudit, Architektur
    | RO16; #343): erst, wenn Aufgabe und Grundlage des Lesens geklärt sind und die Folgenabschätzung nachgeführt ist
    | (PP12). Ab Werk aus; dann gibt es keine Liste, keine Auskunft und keinen Export der Plattform.
    */
    'access_platform' => [
        'operator_role' => null,
        'grant_ability' => null,
        'emergency_role' => null,
        'audit_enabled' => filter_var(env('EDUKSX_PLATFORM_AUDIT_ENABLED', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
    ],

    /*
    | Notfallzugriff des Plattformbetriebs im neuen Rollenmodell (docs/KONZEPT-ROLLEN.md E42, F90; Access\EmergencyGrants):
    | `start_roles` nennt die Plattformrollen mit dem Recht access.emergency.start (leer: die Betriebsrolle aus
    | `access_platform.operator_role`). `review_days`: Frist der Sichtung in Arbeitstagen (Mo–Fr) ab Ende, 1 bis 5;
    | die Organisation kann nur verkürzen.
    */
    'emergency' => [
        'start_roles' => [],
        'review_days' => 5,
    ],

    /*
    | Übernahme bestehender Rollen als Vorschlag (docs/KONZEPT-ROLLEN.md E83; Access\RoleProposals): `map` ordnet
    | jede bisherige Rolle einer Funktionsrolle des Katalogs zu, z. B. 'admin' => 'org_admin', oder einer Plattformrolle
    | des Manifests, z. B. 'global_editor' => ['platform' => 'global_editor']. Offene Vorschläge verfallen nach
    | `valid_days` (höchstens 90).
    */
    'access_takeover' => [
        'map' => [],
        'valid_days' => 30,
    ],

    /*
    | Vorbereitete Kombinationsverbote (docs/KONZEPT-ROLLEN.md «Funktionstrennung», R25): Paare von Funktionsrollen,
    | die dieselbe Person in einer Organisation nicht zugleich haben darf, z. B. [['finance.auditor', 'finance.clerk']].
    | Eigene Rollen zählen mit ihrer Elternkette. Ab Werk leer; die feste Trennung von Kontrolle und Verwaltung (E47)
    | gilt unabhängig davon.
    */
    'access_combinations' => [],

    /*
    | Geschützte Werte einzeln anzeigen (Access\ProtectedValues; EduKSX-Architektur KONZEPT-ROLLEN §5, #556): je Leserecht einer Feldgruppe die
    | Felder, bei besonders schützenswerten Feldern (`read_sensitive`) dazu die festen Zwecke. Alles als Codes, nie Freitext:
    | ['pupils.read_protected' => ['fields' => ['ahv_number']],
    |  'pupils.read_sensitive' => ['fields' => ['diagnosis'], 'purposes' => ['support_planning']]].
    */
    'protected_values' => [],

    /*
    | Anpassbare Zuordnung Funktionsrolle → Modulrollen je Organisation (docs/KONZEPT-ROLLEN.md «Anpassung durch die
    | Schule»; Access\RoleMappings). Nur im lokalen Betrieb; braucht die Tabelle `access_mappings`
    | (php artisan vendor:publish --tag=eduksx-access-assignment-migrations) und das Sicherheitsprotokoll.
    */
    'access_mappings' => [
        'enabled' => filter_var(env('EDUKSX_ACCESS_MAPPINGS', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
    ],

    /*
    | Zugang ohne Konto per Link und Einmalcode (docs/KONZEPT-ROLLEN.md R13, E38, E44; Access\GuestAccess). Nur Hashes;
    | der Baustein verschickt nichts, das Modul stellt Link und Code über verschiedene Kanäle zu. `max_days` kann die
    | 90 Tage nur kürzen; auch die übrigen Werte lassen sich nur strenger einstellen (Obergrenzen in GuestAccess).
    | Braucht das Sicherheitsprotokoll. Tabellen: php artisan vendor:publish --tag=eduksx-guest-access-migrations
    */
    'guest_access' => [
        'enabled' => filter_var(env('EDUKSX_GUEST_ACCESS', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'hash_key' => env('EDUKSX_GUEST_ACCESS_KEY'),   // Schlüssel für die Hashes der Codes (mind. 32 Zeichen); null = APP_KEY
        'max_days' => 90,                       // längste Laufzeit eines Zugangs, höchstens 90 (E44)
        'code_ttl' => 600,                      // Gültigkeit eines Einmalcodes in Sekunden
        'code_attempts' => 5,                   // Versuche je Code
        'code_interval' => 60,                  // Sekunden bis zum nächsten Code, mindestens 30
        'codes_per_day' => 10,                  // Codes je Zugang in 24 Stunden
        'lock_after' => 10,                     // Fehlversuche bis zur Sperre des Zugangs
        'session_idle' => 1800,                 // Sitzung endet nach so vielen Sekunden ohne Anfrage
        'session_max' => 14400,                 // längste Dauer einer Sitzung in Sekunden
        'retention_days' => 30,                 // leere Hülle abgelaufener und widerrufener Zugänge löschen nach so vielen Tagen
        'step_ttl' => 900,                      // zusätzliche Bestätigung in der Sitzung gilt so viele Sekunden, höchstens 900 (#570)
        // Werte je Zweck, nur innerhalb derselben Obergrenzen, z. B. ['transition.parent' => ['max_days' => 30, 'session_idle' => 900]]
        'purposes' => [],
        // Abgebende Lehrpersonen erfassen, lesen und drucken besonders schützenswerte Angaben ohne Konto (Architektur UT9, GuestEntries). Erst
        // einschalten, wenn Rechtsgrundlage, Folgenabschätzung, Vorabkontrolle und Information geklärt sind
        'sensitive_entry' => filter_var(env('EDUKSX_GUEST_SENSITIVE_ENTRY', false), FILTER_VALIDATE_BOOL),
    ],

    /*
    | Sicherer Abruf von Adressen, die jemand erfasst hat (#652, API-Standard G3; Fetch\SafeFetch), auch für KI-Aufrufe (#576). Ohne Aufruf
    | durch das Modul geschieht nichts. Erlaubt sind nur HTTPS, Port 443 und öffentliche Adressen.
    */
    'fetch' => [
        // Ausnahmen im eigenen Netz, mit Komma getrennt: «modell.intern» oder «modell.intern:11434»
        'internal_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('EDUKSX_FETCH_INTERNAL_HOSTS', ''))))),
        'allow_internal' => filter_var(env('EDUKSX_FETCH_ALLOW_INTERNAL', false), FILTER_VALIDATE_BOOL),   // nur Entwicklung: alle internen Ziele und http; im Betrieb ohne Wirkung
        'proxy' => env('EDUKSX_FETCH_PROXY'),   // z. B. http://proxy.schule.example:3128; er erhält die geprüfte IP-Adresse, nicht den Namen
    ],

    /*
    | Anmeldung über OIDC (docs/PLAN-OIDC-CLIENT-2026-12.md, KONZEPT-ANMELDUNG §2 und §4; im Aufbau, #216–#220).
    | Zusatzbereich, Vorgabe aus: das lokale Login bleibt Standard (AN1). `routes` legt die Routen unter `prefix` an
    | (Vorgabe `anmelden/extern`, getrennt von `auth.login_path`). Je Anbieter: `kind` (entra | google | generic | ident;
    | ident höchstens einmal, verlangt offline_access, #221),
    | `issuer` (https; bei Entra aus `tenant_id` gebildet, «common» verboten; bei Google fest https://accounts.google.com),
    | `client_id`, `scopes` (nur openid, profile, email; profile und email nur mit fachlichem Grund), `domains` (nur und
    | Pflicht bei Google: Workspace-Domänen, deren `hd` angenommen wird), `second_factor` (Faktor des Anbieters anerkennen,
    | Vorgabe false, bei Google nicht möglich; Ident und Entra: `amr` = `mfa`, bei Entra dafür `amr` und `auth_time` als optionale Claims in der
    | App-Registrierung eintragen; KONZEPT-ANMELDUNG FA1–FA7; Ident ausserhalb von test erst einschalten, wenn die
    | Erprobung nach docs/plan/PLAN-402-faktor-ueber-amr-2026-12.md G1 und G2 bestanden ist), `label`. Das Client-Geheimnis steht nie hier, sondern
    | verschlüsselt in den Einstellungen unter `federation.{anbieter}.client_secret`. Vor dem Einschalten von Google oder
    | Entra bei einer Schule: Vertrag, Datenstandort und Zugriff aus dem Ausland klären (FA7, ZU PRÜFEN).
    | Tabelle: php artisan vendor:publish --tag=eduksx-federation-migrations
    */
    'federation' => [
        'routes' => false,
        'prefix' => 'anmelden/extern',
        'middleware' => ['web'],
        'discovery_ttl' => 3600,                // Discovery vorhalten (Sekunden)
        'jwks_ttl' => 3600,                     // Schlüsselmenge vorhalten (Sekunden)
        'jwks_refresh_seconds' => 60,           // Sperrfrist für den Neuabruf bei unbekannter kid
        'leeway' => 60,                         // Toleranz bei exp/nbf/iat, höchstens 60 Sekunden
        'after_logout' => '/',                  // Pfad nach dem Abmelden (auch post_logout_redirect_uri beim Anbieter); nur Pfade
        'guard' => null,                        // Guard, bei dem AccountResolver::login() anmeldet; null = Standard
        // Stelle der Schule, an die sich eine Person bei einem Ausfall des Anmeldedienstes wendet, z. B. «Informatik der Schule, Telefon …»
        // (AU3, #627); keine Namen von Personen. Ohne Angabe sagt die Meldung nur «die zuständige Stelle Ihrer Schule»
        'support' => env('EDUKSX_SIGN_IN_SUPPORT'),
        // Zwei Funktionsadressen, mit Komma getrennt: Meldung bei jeder Änderung und Anmeldung eines Notfallkontos (NK5, #352)
        'emergency_contacts' => env('EDUKSX_EMERGENCY_CONTACTS'),
        'mixed_allowed' => false,               // Modus «mixed» (#189): nur Module mit öffentlicher Selbstregistrierung
        // OA5 (#487): Installation nutzt Ident nur zum Anmelden und Verknüpfen bestehender Konten, Rollen bleiben lokal; nur mit
        // leerem access_state.ident_url. Ohne diesen Eintrag weist Core ein Token von Ident ohne Rolle für dieses Modul ab
        'login_only' => filter_var(env('EDUKSX_FEDERATION_LOGIN_ONLY', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'profile_claims' => [],                 // #184 F2: an syncProfile() (nur email, given_name, family_name, name, locale; Zweck je Feld in DATENSCHUTZ.md)
        // ohne die Scopes profile und email beim Anbieter `ident` gibt es die profile_claims nur für ein neues Konto, nach der
        // Hinweisseite (FA8, #489; Kontomodell mit OffersAccount); mit den Scopes bei jeder Anmeldung, nur auf test
        'link_label' => null,                   // #455: 'email' zeigt beim Verknüpfen die bestätigte Adresse des Ident-Kontos (Zweck in DATENSCHUTZ.md); null = aus
        // Anfrage an die Kontoverwaltung nach dem Lösen (#500, VK4 b): erst einschalten, wenn das Modul die Seite dafür hat
        'link_requests' => false,
        // Abmeldung vom Anbieter annehmen (Back-Channel-Logout, #415): POST {prefix}/{anbieter}/abmeldung beim Anbieter
        // eintragen; braucht die Tabelle federation_logout_marks. Sitzungen über den Anbieter enden dann nach höchstens 24 Stunden
        'backchannel_logout' => false,
        'ident_provider' => null,               // Schlüssel des Anbieters für Ident (#184): Sperre, Löschung, Organisation aus S4 ans Modul (AccountLifecycle)
        // Passkey-Pflicht mit Ident (#396, #413; KONZEPT-ANMELDUNG §3d PM1–PM8): Stand off, ready, on nur über
        // Federation\PasskeyEnforcement, nie hier. Ausserhalb von test erst nach der Erprobung einschalten (PM7).
        'passkey_setup_url' => env('EDUKSX_PASSKEY_SETUP_URL'),   // https-Adresse beim Anmeldedienst zum Einrichten eines Passkeys (PM8)
        'passkey_alert_after' => 5,             // Störungen je Stunde bis zur Meldung an den Betrieb (PM3)
        'providers' => [
            // 'entra' => ['kind' => 'entra', 'tenant_id' => env('EDUKSX_ENTRA_TENANT'), 'client_id' => env('EDUKSX_ENTRA_CLIENT'), 'label' => 'Microsoft'],
            // 'google' => ['kind' => 'google', 'client_id' => env('EDUKSX_GOOGLE_CLIENT'), 'domains' => env('EDUKSX_GOOGLE_DOMAINS'), 'label' => 'Google'],
        ],
    ],

    /*
    | Archivangebot «anbieten, dann löschen» (DB-Standard B3, DB-E20; KONZEPT-DATENSCHUTZ-ZH §5): Pakete auf `disk`
    | unter `path`, Erinnerung nach `reminder_days` ohne Antwort. Nur für Module mit Geschäftsunterlagen; die Löschung
    | registriert das Modul mit ArchiveOffers::deleteUsing(). Tabelle: vendor:publish --tag=eduksx-archive-migrations
    */
    'archive_offers' => [
        'enabled' => false,                     // Erinnerungen im Zeitplan (eduksx:archivangebote)
        'disk' => null,                         // null = Standard-Disk; personenbezogen: verschlüsselt, nicht öffentlich
        'path' => 'archive-offers',
        'reminder_days' => 90,
        'table' => 'archive_offers',
    ],

    /*
    | Trennung der Organisationen in PostgreSQL (DB-Standard B1 Regel 4, B5; Database\RowSecurity, #566). platform_connection: Verbindung
    | aus config/database.php mit dem Zugang «platform_admin» für Security\AcrossOrganizations, nur in der Umgebung des Befehls setzen.
    */
    'database' => [
        'platform_connection' => env('EDUKSX_PLATFORM_CONNECTION'),
    ],

    /*
    | Datensicherung (KONZEPT-DATENSICHERUNG, #277, #278): Einzelsnapshot nach DB-Standard C2, ergänzt die Sicherung des
    | Betriebs. Schalter je Modul (SI9): `list` an; `create` (Schaltfläche), `download` und `restore_command` aus –
    | gesetzt nur in der Konfiguration bzw. vom Betrieb. `sensitive`: Modul mit besonders schützenswerten Personendaten;
    | dann gilt `download` nur zusammen mit `download_sensitive`. `self_hosted`: Selbst-Hosting, `download` bleibt aus (SI4).
    | - public_key: öffentlicher Schlüssel des Betriebs (X25519, base64) aus `php artisan eduksx:sicherung --schluesselpaar`;
    |   der private Schlüssel liegt nie auf dem Server
    | - path: Ablage der verschlüsselten Sicherungen; work_path: Zwischenstände (0700, nie im Web-Ordner, nicht in die
    |   Sicherung des Betriebs); operation_path: Ordner des Betriebs, nur lesend (SI8)
    | - environments: Erlaubnisliste der Umgebungen (dev, test, staging, prod), in denen eine Sicherung entstehen darf
    |   (SI18; staging ist eine eigene Stufe, nicht Entwicklung)
    | - skip_tables: flüchtige Tabellen, die nicht in den Dump gehören
    | - routes: Seite «Sicherungen» unter route_path. Dann ist middleware Pflicht und muss das Recht prüfen
    |   (`backups.read`, nur Plattformkontext, SI11), z. B. ['web', 'auth', 'can:backups.read']
    */
    'backups' => [
        'features' => ['list' => true, 'create' => false, 'download' => false, 'restore_command' => false],
        'sensitive' => false,
        'download_sensitive' => false,
        'self_hosted' => filter_var(env('EDUKSX_SELF_HOSTED', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'public_key' => env('EDUKSX_BACKUP_PUBLIC_KEY'),
        'path' => env('EDUKSX_BACKUP_PATH'),                    // null = storage/app/eduksx/sicherungen
        'work_path' => env('EDUKSX_BACKUP_WORK_PATH'),          // null = storage/app/eduksx/sicherungen-arbeit
        'operation_path' => env('EDUKSX_BACKUP_OPERATION_PATH'),
        'environments' => ['dev', 'test', 'staging', 'prod'],
        'skip_tables' => ['sessions', 'cache', 'cache_locks'],
        // Verbindungen aus config/database.php, nur mit Row-Level Security nötig (#566, DB-Standard B5): Zugang «platform_backup» zum
        // Lesen, «platform_migrate» zum Zurückspielen; Kennwörter nur in der Umgebung dieser Befehle, nie in jener der Anwendung
        'connection' => env('EDUKSX_BACKUP_CONNECTION'),
        'restore_connection' => env('EDUKSX_RESTORE_CONNECTION'),
        // Tabellen, die beim Zurückspielen im laufenden System bleiben, zusätzlich zu Sicherheitsprotokoll, Halten und
        // Sperrstand (BackupRestore::KEEP, SI15); in ein leeres Zielsystem (Umzug) kommen sie aus der Sicherung
        'keep_tables' => [],
        // Download (#280): Middleware mit Anmeldung, Recht und zweitem Faktor Pflicht, z. B.
        // ['web', 'auth', 'can:backups.download', 'eduksx.step-up']; Obergrenze der Aufträge je 24 Stunden (SI12)
        'download_middleware' => null,
        'download_limit' => 2,
        'retention_days' => 30,                                 // Sicherungen auf dem Server (SI14), höchstens 30
        'manifest_retention_days' => 365,                       // Manifest einer gelöschten Sicherung (SI14), höchstens 365
        'max_age_hours' => 26,                                  // Systemprüfung: letzte Sicherung zu alt
        'list_limit' => 50,
        'routes' => false,
        'route_path' => 'admin/sicherungen',
        'middleware' => null,
    ],

    /*
    | Löschregister ausserhalb der Datenbank (DB-Standard B3, #276): Ablage nur anhängend unter `path`, getrennt von den
    | Datenbanksicherungen (eigenes Volumen); jede Zeile verschlüsselt mit `key` (base64, aus
    | `php artisan eduksx:loeschregister --schluessel`). Frühere Schlüssel nach einem Wechsel unter `previous_keys`.
    | `targets`: Art → Ziele «tabelle.spalte» bzw. mit Bedingung «tabelle.spalte[spalte=wert]» (z. B.
    | data_changes.subject_id[subject_type=person] für die Historie), aus denen apply() nach einer Wiederherstellung
    | löscht; Module ergänzen eigene Arten mit ErasureRegister::targets().
    */
    'erasure' => [
        'key' => env('EDUKSX_ERASURE_KEY'),
        'previous_keys' => [],
        'path' => env('EDUKSX_ERASURE_PATH'),   // null = storage/app/eduksx/loeschregister
        'targets' => [
            'account' => ['access_assignments.subject'],
        ],
    ],

    /*
    | Wächter über das Löschregister (#653, Erasure\ErasureGuard; Migration eduksx-erasure-migrations): Kam die Datenbank aus einer
    | Sicherung zurück und ist das Register nicht angewendet, antwortet das Modul mit 503, Zeitplan und Warteschlange warten.
    | Ausnahmen: `paths` (Muster wie bei $request->is()), `tasks` (Namen geplanter Läufe; ab Werk nur solche, die Rechte beenden)
    | und `queue` (true: Warteschlange läuft weiter). Nur aufnehmen, was keine Personendaten zeigt oder ändert.
    */
    'erasure_guard' => [
        'enabled' => env('EDUKSX_ERASURE_GUARD', true),
        'paths' => ['health', 'up', 'metrics', 'robots.txt', '.well-known/*'],
        'tasks' => ['eduksx-debug-expire', 'eduksx-emergency-expire', 'eduksx-emergency-grants-expire'],
        'queue' => false,
    ],

    /*
    | Ruheregister der lokalen Zuweisungen neben Ident (Rollenkonzept F108 m; Access\RestRegister): Bau wie das
    | Löschregister, aber eigener Schlüssel (`php artisan eduksx:ruheregister --schluessel`) und eigene Ablage ausserhalb
    | des Speichers des Moduls. Pflicht für lokale Zuweisungen neben Ident im Betrieb. `backup_days`: Alter der ältesten Sicherung,
    | die sich noch zurückspielen lässt, an jedem Ort; danach kürzt der tägliche Lauf, frühestens nach 30 Tagen (#559).
    */
    'rest_register' => [
        'key' => env('EDUKSX_REST_REGISTER_KEY'),
        'previous_keys' => [],
        'path' => env('EDUKSX_REST_REGISTER_PATH'),   // null = storage/app/eduksx/ruheregister (nur Entwicklung und Test)
        'backup_days' => env('EDUKSX_REST_REGISTER_BACKUP_DAYS'),   // ohne Angabe wird nie gekürzt; Pflicht im Betrieb
    ],

    /*
    | Bereitschaft GET /health (S5, API D6). Kritische Prüfungen führen bei «fail» zu 503, die übrigen zu «degraded».
    */
    'health' => [
        'checks' => ['database', 'migrations', 'queue', 'storage'],
        'critical' => ['database', 'migrations'],
    ],

    /*
    | Routen von Core. Steckbrief, /health und /metrics nur, wenn ein Modulschlüssel gesetzt ist.
    */
    'routes' => [
        'manifest' => true,
        'health' => true,
        'metrics' => true,
    ],

    /*
    | Messwerte `GET /metrics` im Textformat von Prometheus (Plattform S5, #161). Ohne Token gibt es den Pfad nicht
    | (404) und es wird nichts gezählt. Das Token ist ein Geheimnis: mindestens 32 zufällige Zeichen, nur in der Umgebung.
    */
    'metrics' => [
        'token' => env('EDUKSX_METRICS_TOKEN'),
    ],

    /*
    | Empfang von S4-Ereignissen (Plattform S4, SP6). Aktiv, sobald ein Schlüssel gesetzt ist. Mehrere Schlüssel
    | durch Komma getrennt (Schlüsselwechsel). Tabelle: php artisan vendor:publish --tag=eduksx-events-migrations
    | Absender (`source` des Ereignisses) müssen genannt sein: ohne Eintrag wird jedes Ereignis mit 403 abgewiesen (#158).
    | Wer bewusst jeden Absender zulässt, setzt EDUKSX_EVENTS_SOURCES=* – die Signatur wird in jedem Fall geprüft.
    */
    'events' => [
        'path' => 'api/v1/platform-events',
        'keys' => array_values(array_filter(explode(',', (string) env('EDUKSX_EVENTS_KEYS', '')))),
        'sources' => array_values(array_filter(array_map(trim(...), explode(',', (string) env('EDUKSX_EVENTS_SOURCES', ''))))),   // leer = keiner, * = alle
        'tolerance' => 300,                     // Sekunden
        'max_bytes' => 262144,
        'rate_limit' => 600,                    // je Minute und Absender
        'retention_days' => 30,                 // Ereignis-IDs für die Idempotenz
    ],

    /*
    | Ausgehende S4-Ereignisse (#591): `Events\EventOutbox::record()` legt sie in der Transaktion der Änderung ab, der Zeitplan stellt
    | sie jede Minute zu. Empfänger: Name → url (https), keys (Signaturschlüssel, mindestens 32 Zeichen, aus der Umgebung) und types
    | (Arten, auch `registry.*`); oder im ServiceProvider `EventOutbox::recipientsUsing()`. `source`: Adresse des Moduls, leer = app.url.
    | Tabelle: php artisan vendor:publish --tag=eduksx-outbox-migrations
    */
    'outbox' => [
        'enabled' => false,
        'source' => null,
        'recipients' => [],                     // z. B. 'connect' => ['url' => env('…'), 'keys' => [env('…')], 'types' => ['registry.*']]
        'timeout' => 10,                        // Sekunden je Zustellung, höchstens 30
        'batch' => 200,                         // je Empfänger und Lauf
        'retention_days' => 30,                 // zugestellte; aufgegebene mindestens 90 Tage
    ],

    /*
    | Wiederholte API-Anfragen (#655, API-Standard B3): Middleware `eduksx.idempotency[:required]` je Route, Antworten verschlüsselt und
    | 24 Stunden. `lock_seconds`: So lange gilt eine Anfrage höchstens als laufend; länger als die längste Anfrage einstellen.
    | `max_bytes`: grössere Antworten werden nicht aufbewahrt. Tabelle: php artisan vendor:publish --tag=eduksx-idempotency-migrations
    */
    'idempotency' => [
        'lock_seconds' => 120,
        'max_bytes' => 1048576,
    ],

    /*
    | MCP-Server für KI-Assistenten (#651, API-Standard D5): `available` sagt, dass das Modul einen hat; die Einstellung `mcp.enabled`
    | schaltet ihn ein, ab Werk aus. Begrenzung je Minute: je Token und je Herkunft. `personal_tools`: Werkzeuge mit Personendaten, je
    | einzeln freigegeben und nur mit Vertrag zur Auftragsbearbeitung (API C4). Braucht das Paket laravel/mcp ab 1.2.
    */
    'mcp' => [
        'available' => false,
        'per_minute' => 60,
        'per_minute_origin' => 300,
        'personal_tools' => [],                 // z. B. ['registry_list_classes']
    ],

    /*
    | PDF lesen (#650): `Pdf\PdfText::read()` mit dem Programm pdftotext (Paket poppler-utils) auf dem eigenen Server. `enabled` nur für
    | die Systemseite: Dort steht dann, ob das Programm fehlt. Wird eine Grenze überschritten, gibt es keinen Text, nie nur einen Teil.
    | `min_characters`: Seiten mit weniger Zeichen gelten als ohne Text (Scan).
    */
    'pdf' => [
        'enabled' => false,
        'pdftotext' => env('EDUKSX_PDFTOTEXT', 'pdftotext'),
        'max_bytes' => 52428800,
        'max_pages' => 500,
        'max_output_bytes' => 20971520,         // Text mit Lage der Wörter, rund 180 000 Wörter; belegt etwa das Dreifache an Arbeitsspeicher
        'seconds' => 30,
        'memory_mb' => 512,
        'min_characters' => 25,
    ],

    /*
    | Historie data_changes (DB-Standard A7, B2). Tabelle: php artisan vendor:publish --tag=eduksx-history-migrations
    */
    'history' => [
        'table' => 'data_changes',
    ],

    /*
    | Basis der Fehlertypen (API-Standard A6). Gemeinsame Typen: {base}/{code}, modul-eigene: {base}/{module}/{code}.
    */
    'problem_base_url' => env('EDUKSX_PROBLEM_BASE_URL', 'https://docs.eduksx.ch/problems'),

    /*
    | Pfade, deren Fehler als application/problem+json kommen (Request::is-Muster).
    */
    'api_paths' => ['api/*'],

    /*
    | Löschlauf nach Fristen (#595): Arten meldet das Modul mit `Retention\RetentionRun::register()` an, der Befehl `eduksx:loeschlauf`
    | läuft dann täglich. `paused`: Schlüssel der Arten, die nur gezählt werden, z. B. solange eine Frist nicht bestätigt ist.
    */
    'retention' => [
        'enabled' => false,
        'paused' => [],
    ],

    /*
    | Auskunft durch die Administration (KONZEPT-ADMINSEITEN E4-5, #681). `assessed_on`: Tag (JJJJ-MM-TT), an dem das Modul seine
    | Folgenabschätzung für die Auskunft nachgeführt hat. Ohne gültiges Datum, auch bei einem in der Zukunft, sind Seite, Route und
    | `PersonalData::forAdministration()` gesperrt. Das Datum ersetzt die fachliche Prüfung nicht.
    */
    'disclosure' => [
        'assessed_on' => null,
    ],

    /*
    | Papierkorb (DB-Standard B3, #657): Tage bis zum endgültigen Löschen, für alle Arten gleich. Arten meldet das Modul mit
    | `Trash\Trash::register()` an; endgültig löscht der Löschlauf (`retention.enabled`). `restore_ability`: eigenes Recht der Administration
    | zum Wiederherstellen (KONZEPT-ADMINSEITEN E4-8). Es steht allein in seiner Rolle, die keine Vorlage vergibt; ohne Angabe geht es nicht.
    */
    'trash' => [
        'days' => env('EDUKSX_TRASH_DAYS', 30),
        'restore_ability' => null,
    ],

    /*
    | Einstellungen und Feature-Schalter (KONZEPT-STACK ST5): Schlüssel → Definition mit type (bool, int, choice, text,
    | email, url, secret), label, default, group, hint, min, max, unit, options, env. Ist die Umgebungsvariable `env`
    | gesetzt, gilt ihr Wert und die Einstellung ist in der Administration gesperrt.
    | Tabelle: php artisan vendor:publish --tag=eduksx-settings-migrations
    */
    'settings' => [
        'table' => 'settings',
        'definitions' => [
            // 'mcp.enabled' => ['type' => 'bool', 'label' => 'MCP-Server', 'default' => false, 'env' => 'APP_MCP'],
        ],
    ],

    /*
    | Erscheinungsbild der Schule (#597): Die Administration gibt Stil, Theme, Dichte usw. vor und bestimmt die wählbaren
    | Themes; die Wahl der Person bleibt im Browser. `defaults`: eigene Vorgaben ab Werk mit den Schlüsseln aus `@eduksx/ui`
    | (stil, moduleSymbols, theme, density, align, alignInHeader, reduceMotion, reduceTransparency).
    */
    'appearance' => [
        'enabled' => false,
        'defaults' => [],                       // z. B. ['stil' => 'campus', 'theme' => 'blau']
    ],

    /*
    | Protokollierung (KONZEPT-PROTOKOLLIERUNG): Kanal mit 'tap' => [\EduKSX\Core\Logging\UseEduksxFormat::class] in
    | config/logging.php. Weitere Feldnamen, deren Werte immer maskiert werden (zusätzlich zu E-Mail, Name, Token …).
    */
    'logging' => [
        'mask_keys' => [],
        // Protokollpaket für den Support (§9): öffentlicher Schlüssel (X25519, base64) aus
        // `php artisan eduksx:protokollpaket --keypair` beim Support; das Schlüsselpaar bleibt beim Support.
        'package' => [
            'public_key' => env('EDUKSX_SUPPORT_PUBLIC_KEY'),
            'sources' => null,                  // null = storage/logs; sonst Liste von Ordnern bzw. Dateien
            'directory' => null,                // null = storage/app/eduksx/protokollpakete
            'max_days' => 31,
            'max_bytes' => 20 * 1024 * 1024,
            'retention_days' => 30,
        ],
    ],

    /*
    | Bekanntgaben an Stellen ohne Anmeldung (Security\Disclosures, F89, #317): eigene Kategorien der empfangenden Stelle,
    | nur im Namensraum `module.<modul>.…`, Schlüssel → Bezeichnung für die Anzeige. Nie Name einer Person oder Abteilung.
    */
    'disclosures' => [
        'recipient_categories' => [],
    ],

    /*
    | Sicherheitsprotokoll (DB-Standard A7, hash-verkettet, Frist 1 Jahr nach DB-E15). Prüfpunkt täglich ins Protokoll.
    | Tabelle: php artisan vendor:publish --tag=eduksx-security-migrations
    */
    'security_log' => [
        'table' => 'security_events',
        // Grundfrist in Tagen (Kategorie `security`)
        'retention_days' => 365,
        // Fristen je Kategorie in Tagen (DB-Standard B9, Rollenkonzept E40): Vorgaben ab Werk, keine Rechtsauskunft.
        // `roles`, `approvals` und `holds` laufen ab dem Ende desselben Ziels; `holds` sind die Einträge zu einem Halt
        // (bis zu dessen Ende und danach diese Frist, DB-Standard A7a Regel 8).
        'retention' => [
            'roles' => 1825,
            'approvals' => 1825,
            'sensitive' => 1825,
            'emergency' => 1825,
            'holds' => 365,
        ],
        // Eigene Aktionen des Moduls: Anfang der Aktion → Kategorie (security, roles, approvals, sensitive, emergency, holds)
        'categories' => [],
        // Eigene Aktionen des Moduls, die das Ende ihres Ziels festhalten
        'end_actions' => [],
        // Obergrenze in Tagen für Einträge, deren Ziel noch kein Ende hat
        'max_days' => 3650,
        // Zeitfenster in Minuten, in dem gleiche abgelehnte Zugriffe desselben Kontos ein Eintrag mit Anzahl sind
        // (Rollenkonzept F81 d); 0 = jede Ablehnung einzeln
        'denied_window_minutes' => 60,
        // Dasselbe für gleiche erlaubte Zugriffe einer Person mit einem fachlichen Plattformrecht (Rollenkonzept E105);
        // alle übrigen protokollpflichtigen Zugriffe stehen immer einzeln. 0 = jeder Zugriff einzeln
        'allowed_window_minutes' => 60,
    ],

    /*
    | Mail-Protokoll ohne Inhalt (#53, KONZEPT-ADMIN AD11): Zeit, Art, maskierte Adresse, Ergebnis, Versandweg. Nie Inhalt,
    | Betreff, Links oder Fehlermeldungen. Aktiv, sobald die Tabelle angelegt ist:
    | php artisan vendor:publish --tag=eduksx-mail-migrations. `kinds`: Klassenname der Mail → Bezeichnung.
    | `namespaces`: Aufträge der Warteschlange, die als Mail gelten (Fehlschläge, Systemseite).
    */
    'mail_log' => [
        'enabled' => true,
        'table' => 'mail_log',
        'retention_days' => 90,
        'namespaces' => ['App\\Mail\\', 'App\\Notifications\\'],
        'kinds' => [
            // 'InvitationMail' => 'Einladung',
        ],
    ],

    /*
    | E-Mail-Versand (#85): Verbindungen (SMTP, Microsoft 365 über Graph, Google Workspace über die Gmail-API) mit
    | Standard, aktiv/inaktiv, Signatur und Testmail; Tabelle mit --tag=eduksx-mail-connection-migrations.
    | - environment: true = der Versand ist über die Umgebung eingestellt (MAIL_*), die Administration ist gesperrt
    | - routes: Endpunkte (JSON) unter path einschalten. Dann ist middleware Pflicht (Lesen) und muss die Rechte prüfen,
    |   z. B. ['web', 'auth', 'can:mail.view']; middleware_write (Anlegen, Ändern, Löschen, Testmail) ohne Angabe wie
    |   middleware (#117). [] = bewusst keine Middleware (nur Tests)
    | - default_requires_test: Standard-Verbindung wird erst nach erfolgreicher Testmail mail.default (#117)
    | - smtp_ca_file: eigene Zertifizierungsstelle für SMTP mit TLS (z. B. interner Mailserver oder Testumgebung, #99)
    | - smtp_private_hosts: SMTP-Server mit interner Adresse erlauben (Schulnetz, Testdienste); sonst nur öffentliche
    |   Adressen (#117, SSRF). smtp_ports: erlaubte Ports
    | - smtp_names_only: nur vollständige Servernamen, keine IP-Adressen (#609); gilt beim Speichern und beim Verbinden
    | - microsoft_app: App-Registrierung des Betriebs für «Mit Microsoft anmelden» (#695); leer = jede Verbindung nennt ihre eigene
    | - microsoft_return_path: Seite des Moduls nach der Anmeldung, mit ?mail_sign_in=<Ergebnis>&connection=<ID>
    | - microsoft_callback: Name der Route, zu der Microsoft zurückleitet; ein Modul mit eigenen Routen nennt hier seine
    | - endpoints: Adressen von Microsoft und Google; nur für Tests ändern (Attrappe in compose.test.yaml, #99)
    */
    'mail' => [
        'table' => 'mail_connections',
        'environment' => filter_var(env('EDUKSX_MAIL_ENVIRONMENT', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'routes' => false,
        'path' => 'admin/mail-connections',
        'middleware' => null,
        'middleware_write' => null,
        'default_requires_test' => true,
        'smtp_ca_file' => env('EDUKSX_MAIL_SMTP_CA_FILE'),
        'smtp_private_hosts' => filter_var(env('EDUKSX_MAIL_SMTP_PRIVATE_HOSTS', false), FILTER_VALIDATE_BOOL),
        'smtp_names_only' => filter_var(env('EDUKSX_MAIL_SMTP_NAMES_ONLY', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'smtp_ports' => [25, 465, 587, 2525],
        'microsoft_app' => [
            'client_id' => env('EDUKSX_MAIL_MICROSOFT_CLIENT_ID'),
            'client_secret' => env('EDUKSX_MAIL_MICROSOFT_CLIENT_SECRET'),
        ],
        'microsoft_return_path' => '/',
        'microsoft_callback' => 'eduksx.mail.microsoft.callback',
        'endpoints' => [
            'microsoft_login' => 'https://login.microsoftonline.com',
            'microsoft_graph' => 'https://graph.microsoft.com',
            'google_token' => 'https://oauth2.googleapis.com/token',
            'gmail' => 'https://gmail.googleapis.com',
        ],
    ],

    /*
    | Zeitzone der Schule (#654, Data\Days): In ihr beginnen und enden Tage wie «gültig bis und mit 31.07.». Gespeichert wird in UTC.
    */
    'timezone' => env('EDUKSX_TIMEZONE', 'Europe/Zurich'),

    /*
    | Umleitung auf dev und test (#648, Mail\MailRedirect): von selbst ein, in der Produktion immer aus. Empfänger ausserhalb der
    | erlaubten Domains gehen an `to`; ohne `to` entfallen sie. Domains mit Komma getrennt: «.example» = alle darunter,
    | «schule.ch» = genau diese, «a@schule.ch» = nur diese Adresse.
    */
    'mail_redirect' => [
        'enabled' => filter_var(env('EDUKSX_MAIL_REDIRECT', true), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'to' => env('EDUKSX_MAIL_REDIRECT_TO'),
        'allowed_domains' => env('EDUKSX_MAIL_ALLOWED_DOMAINS', '.example'),
    ],

    /*
    | Servicekonten (#51, KONZEPT-ADMIN AD16, Quelle Glossary): Token `<modul>_sa_…`, SHA-256, höchstens 365 Tage.
    | - scopes: Scope → Bezeichnung; leer = manifest.scopes_offered
    | - scope_abilities: Scope → Recht(e), die die anlegende Person dafür braucht; sonst jedes Recht mit diesem Scope
    | - ability: Recht zum Anlegen und Verwalten eigener Konten; manage_all_ability: alle Konten (null = keine Prüfung bzw.
    |   niemand)
    | - legacy_prefixes / legacy_scopes: alte Token-Präfixe und Scope-Namen, die weiter gelten (Glossary «gls_»);
    |   alte Scope-Namen werden transitiv aufgelöst (#291)
    | - stored_aliases: neuer Scope-Name → bisheriger, der beim Speichern mitgeht (Rücksprung auf die Vorversion, #291)
    | - models: eigene Modellklassen des Moduls (Unterklassen von ServiceAccount, ServiceAccountToken,
    |   ServiceAccountAudit; null = Core-Modell, #291)
    | Tabellen: php artisan vendor:publish --tag=eduksx-service-account-migrations
    */
    'service_accounts' => [
        // Zugriffstoken von Ident für Dienste (Client Credentials, #417), zusätzlich zu den Servicekonten und mit denselben
        // Scopes: Anbieter aus federation.ident_provider; audience = Zielgruppe der API dieses Moduls (`aud`)
        'ident' => [
            'enabled' => filter_var(env('EDUKSX_IDENT_SERVICE_TOKENS', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
            'audience' => env('EDUKSX_IDENT_SERVICE_AUDIENCE'),
            'per_minute' => 120,                // Abruflimit je Dienst
            // Organisationen dieser Instanz (IDs, mit Komma getrennt oder als Liste); bestimmt sie das Modul:
            // IdentServiceTokens::organizationsUsing(). Ohne Angabe gilt kein Token einer Organisation (#445)
            'organizations' => env('EDUKSX_IDENT_SERVICE_ORGANIZATIONS'),
            'platform' => false,                // Tokens des Plattformkontexts (ohne Organisation) annehmen
        ],
        // Scopes ohne Fachrechte, wo kein Manifest nach Schema 2 die Kategorie nennt: Zugriffe stehen einmal je Stunde statt
        // einzeln im Protokoll (E118, #446)
        'technical_scopes' => [],
        // Verantwortliche Person jedes Servicekontos täglich prüfen (F108 s, MX15); neben Ident im Betrieb Pflicht
        // (Service\ServiceResponsibles). Privilegierte Scopes: Frist 7 statt 30 Tage; null = alle
        'check_responsible' => filter_var(env('EDUKSX_SERVICE_ACCOUNTS_CHECK_RESPONSIBLE', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'privileged_scopes' => null,
        // Scopes mit besonders schützenswerten Personendaten: Bei jeder Sperre der verantwortlichen Person ruht das Servicekonto
        // sofort (MX15 c, #560); null = alle, damit wirkt die Schonfrist von 24 Stunden erst mit dieser Liste
        'sensitive_scopes' => null,
        'scopes' => [],
        'scope_abilities' => [],
        'ability' => null,
        'manage_all_ability' => null,
        'legacy_prefixes' => [],
        'legacy_scopes' => [],
        'stored_aliases' => [],
        'audit_months' => [],                   // Frist eigener Einträge (logUse) je Aktion in Monaten, sonst 12 (#301)
        'models' => [
            'account' => null,
            'token' => null,
            'audit' => null,
        ],
        'tables' => [
            'accounts' => 'service_accounts',
            'tokens' => 'service_account_tokens',
            'audit' => 'service_account_audit',
        ],
    ],

    /*
    | Zeitplan von Core: Debug-Ablauf (jede Minute), Prüfpunkt Sicherheitsprotokoll, Löschen alter Protokollpakete und
| alter Einträge im Mail-Protokoll.
    | Zeitplan von Core: Debug-Ablauf (jede Minute), Prüfpunkt Sicherheitsprotokoll, Löschen alter Protokollpakete.
    */
    'schedule' => true,

    /*
    | Anmeldung, Stufe 1 (KONZEPT-ANMELDUNG §3, AN5): `local` = Modul nutzt das lokale Login mit den Bausteinen von Core
    | (Einstellungen auth.*, Sicherheitsprotokoll). Liste bekannter Passwörter: Datei mit einem Passwort je Zeile.
    */
    'auth' => [
        'local' => filter_var(env('EDUKSX_AUTH_LOCAL', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'admin_paths' => ['admin', 'admin/*'],
        // Einstiegsseiten für Zugangslinks (#573, Access\GuestAccess): Muster wie bei admin_paths, z. B. 'zugang'. Nur öffentliche Seiten:
        // Nach Ablauf der Sitzung erscheinen sie ohne Anmeldung statt der Umleitung, die den Link im Fragment verlieren könnte
        'entry_paths' => [],
        'login_path' => '/anmelden',
        'password_blocklist' => env('EDUKSX_PASSWORD_BLOCKLIST'),
        'step_up_minutes' => 10,                // Step-up (#50): Bestätigung höchstens so alt, 1 bis 10 Minuten
        // Kontosperre (#385, Auth\LoginThrottle): nach so vielen Fehlversuchen im Fenster (Minuten) so lange (Minuten) kein Passwort;
        // failures 0 = keine Sperre
        'lock' => ['failures' => 10, 'window' => 15, 'minutes' => 15],
        // Passkey-Pflicht für lokale Konten (#424, §3d PP10): Der tägliche Lauf schaltet sie ein, sobald das Modul Accounts\PasskeyAccounts
        // bindet, ein Verwaltungskonto einen Passkey hat und beide Notfallkonten bereit sind. false = nur von Hand einschalten
        'passkey_required' => env('EDUKSX_PASSKEY_REQUIRED', true),
        // Passkeys (#351, KONZEPT-ANMELDUNG §3a): braucht web-auth/webauthn-lib und die Tabelle auth_passkeys.
        // rp_id: Domain ohne Schema (Vorgabe Host von app.url); origins: erlaubte Herkunft (Vorgabe aus app.url)
        'passkeys' => [
            'rp_id' => env('EDUKSX_PASSKEYS_RP_ID'),
            'rp_name' => null,                  // Vorgabe: Name im Steckbrief
            'origins' => [],
        ],
    ],

    /*
    | Gemeinsame Rechteverwaltung (docs/KONZEPT-ROLLEN.md, E55; Access\AccessAdmin): Seiten für Matrix und Zuordnung
    | aus dem Core. Nur im lokalen Betrieb mit `access_mappings.enabled`. Das Modul schaltet sie ein, legt die
    | Middleware fest (Anmeldung, zweiter Faktor) und nennt mit AccessAdmin::using(), wer in welcher Organisation
    | handelt. Jede Seite verlangt zusätzlich das passende `access.*`-Recht.
    */
    'access_admin' => [
        'enabled' => false,
        'path' => 'rechte',
        'middleware' => ['web', 'auth'],
    ],

    /*
    | Gemeinsame Seiten für Administration, System und Entwicklung (Architektur KONZEPT-ADMINSEITEN, #600; Admin\AdminPages). Ab Werk
    | aus: ohne `enabled` weder Route noch Menüeintrag. Je Seite: `ability` (Recht aus dem Manifest), `view` (Ansicht des Moduls) und bei
    | Bedarf `path`. Fehlt etwas, hält der Start an. Die Middleware muss die Anmeldung prüfen; dazu gehört, was das Modul unter `/admin`
    | sonst verlangt (zweiter Faktor, Claims von Ident).
    | single_organization: nur true, wenn die Instanz genau eine Organisation führt. Sonst brauchen Seiten zur ganzen Instanz ein Recht
    | im Kontext `platform` (ADS15). Bewusst ohne env().
    */
    'admin_pages' => [
        'middleware' => ['web', 'auth'],
        'single_organization' => false,
        'pages' => [
            // 'system' => ['enabled' => true, 'ability' => 'system.read', 'view' => 'admin/system'],
            // 'queue' => ['enabled' => true, 'ability' => 'queue.read', 'manage_ability' => 'queue.manage', 'view' => 'admin/warteschlange'],   // zweites Recht für die Schritte
            // 'schema' => ['enabled' => true, 'ability' => 'developer.read', 'view' => 'admin/datenbankschema',
            //     'public_path' => 'datenmodell', 'public_tables' => ['terms']],   // öffentlich nur diese Tabellen (ADS12)
            // 'api' => ['enabled' => true, 'ability' => 'developer.read', 'view' => 'api/scalar', 'swagger_view' => 'api/swagger', 'spec' => base_path('openapi/glossary-v1.json')],
            //     dazu: 'public' => false (keine Seiten ohne Anmeldung), 'write_in_production' => true (Ausprobieren darf schreiben)
        ],
    ],

    /*
    | Lokal geführte Rollen als Vorschläge an Ident übergeben (Architektur KONZEPT-ROLLEN §8n, #528), Seite `rechte/uebergabe`.
    | Ab Werk aus. `organizations`: nur diese Schulen (UUID, mit Komma getrennt), erst wenn die Voraussetzungen nach UE13 erfüllt sind.
    | `token`: eigenes Dienst-Token bei Ident nur mit dem Scope `ident:access.proposals`, nie das allgemeine Token des Moduls.
    | Dazu meldet das Modul die Namen der Mitarbeitenden mit `Access\RoleHandover::using()`.
    */
    'access_handover' => [
        'organizations' => env('EDUKSX_ACCESS_HANDOVER_ORGANIZATIONS', ''),
        'token' => env('EDUKSX_IDENT_HANDOVER_TOKEN'),
    ],

    /*
    | Step-up (#50, KONZEPT-ADMIN AD8): frische TOTP-Bestätigung vor heiklen Aktionen. Optional: `routes` = true legt die
    | Bestätigungsseite an (GET/POST `path`, Name `eduksx.step-up`); geschützt wird mit der Middleware `eduksx.step-up`
    | an den Routen, die das Modul wählt. `view`: eigene Ansicht (Vorgabe eduksx::step-up), `home`: Ziel ohne Rücksprung.
    | `own_factor`: Nach einer Bestätigung beim Anbieter (z. B. Ident) zusätzlich den eigenen Faktor verlangen, wenn das
    | Konto einen hat. Vorgabe aus: Die Bestätigung beim Anbieter genügt (KONZEPT-ANMELDUNG FA4, #427). Wirkt nur auf
    | Prüfungen über `Auth\StepUp`, nicht auf solche am Token von Ident. Mit Passkeys zuerst eine Ansicht einrichten, die
    | sie annimmt.
    */
    'step_up' => [
        'routes' => false,
        'path' => 'bestaetigen',
        'middleware' => ['web', 'auth'],
        'view' => 'eduksx::step-up',
        'home' => '/',
        'own_factor' => false,
    ],

    /*
    | Abruflimit «api» je Minute (API-Standard C5): je Token, sonst je Adresse.
    | - functions: Grenze je Minute für einzelne Funktionen (Middleware eduksx.throttle, #525), z. B.
    |   ['eduksx-access-assignments' => 60]. Ohne Angabe gilt der Wert an der Route.
    */
    'rate_limit' => [
        'api' => (int) env('EDUKSX_RATE_LIMIT_API', 120),
        'functions' => [],
    ],

    /*
    | Spam-Schutz für öffentliche Formulare (#97, Spam\SpamGuard): honeypot (Vorgabe, ohne externen Dienst),
    | turnstile (Cloudflare, nur mit beiden Schlüsseln, sonst honeypot) oder none. Zeitfenster in Sekunden zwischen
    | Anzeige und Absenden des Formulars.
    */
    'spam' => [
        'provider' => env('EDUKSX_SPAM_PROVIDER', 'honeypot'),
        'min_seconds' => (int) env('EDUKSX_SPAM_MIN_SECONDS', 3),
        'max_seconds' => (int) env('EDUKSX_SPAM_MAX_SECONDS', 7200),
        'turnstile' => [
            'site_key' => env('TURNSTILE_SITE_KEY'),
            'secret' => env('TURNSTILE_SECRET_KEY'),
        ],
    ],

    /*
    | Auffällige Zugriffe und Angriffe melden (#298, #385, Security\Alerts; docs/KONZEPT-ROLLEN.md F141 g bis i), ab Werk aus. Vor dem
    | Einschalten die Schule informieren (docs/MUSTERINFORMATION-PROTOKOLLIERUNG.md). contacts: Funktionsadressen des Betriebs,
    | mit Komma getrennt. Schwellen je Zeitfenster (minutes, 5 bis 1440); 0 schaltet eine Schwelle aus. Vorläufig, bis die Fachperson
    | Datenschutz sie beurteilt hat. new_environment: Mail an die Person bei einer Anmeldung in einem neuen Browser oder Land;
    | Tabelle: php artisan vendor:publish --tag=eduksx-sign-in-environment-migrations. country_header: Kopfzeile mit dem Ländercode, die
    | der eigene, als vertrauenswürdig eingetragene Proxy setzt; ohne sie zählt nur der Browser.
    */
    'alerts' => [
        'enabled' => filter_var(env('EDUKSX_ALERTS', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
        'contacts' => env('EDUKSX_ALERT_CONTACTS'),
        'sign_in_failures' => ['minutes' => 15, 'account' => 10, 'address' => 30, 'module' => 100],
        'protected_records' => ['minutes' => 60, 'elevated' => 200, 'sensitive' => 50],
        'denials' => ['minutes' => 60, 'same' => 20, 'records' => 10],
        'elevated_rights' => ['each' => 1],
        'new_environment' => true,
        'country_header' => env('EDUKSX_ALERT_COUNTRY_HEADER'),
    ],

    /*
    | Systemseite der Administration (#93, System\SystemOverview): eingebaute Prüfungen, zusätzliche Werte der Umgebung
    | ([Name, Gruppe, geheim, Bedeutung]) und Hinweis auf neuere Versionen (Opt-in je
    | Instanz: nur mit EDUKSX_UPDATE_CHECK=true und update_repo «owner/name»).
    | update_jobs: Update aus der Administration anstossen (#98), nur beim Selbst-Hosting mit dem Update-Dienst der
    | EduKSX-Suite. Sie setzt beide Werte; der Pfad ist der gemeinsame Ordner für Aufträge.
    */
    'system' => [
        'checks' => ['app_key', 'debug', 'url', 'secure_cookies', 'database', 'storage', 'mail', 'queue', 'health', 'backup', 'erasure', 'rest_register', 'ident_reconciliation', 'platform_audit', 'emergency_accounts', 'service_accounts', 'commands', 'modules', 'browser_permissions', 'content_policy', 'trash', 'alerts', 'outbox', 'admin_pages'],
        'environment' => [],
        'update_check' => filter_var(env('EDUKSX_UPDATE_CHECK', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        'update_repo' => env('EDUKSX_UPDATE_REPO'),
        'update_jobs' => filter_var(env('EDUKSX_UPDATE_JOBS', false), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
        'update_jobs_path' => env('EDUKSX_UPDATE_JOBS_PATH'),
    ],

    /*
    | Suchmaschinen (EduKSX-Architektur#177, KONZEPT-MODULVORLAGE §4.5 S5/S6, #209), ab Werk aus. Eingeschaltet liefert
    | Core `/robots.txt` und `/sitemap.xml` und setzt `X-Robots-Tag: noindex, nofollow` auf jede Antwort, die nicht in
    | den Suchindex darf. Indexiert wird nur in der Produktion und nur public_paths: Seiten ohne Anmeldung, Token oder
    | Code (Startseite, Info-, Hilfe-, Rechtsseiten), ohne Platzhalter oder Parameter. Adressen aus APP_URL.
    | asset_paths: Ordner mit Stilen und Skripten, die Suchmaschinen zum Darstellen der Seiten lesen dürfen.
    | setting: optional eine Einstellung (Wahr/Falsch) des Moduls, mit der die Instanz das Indexieren abschaltet.
    | Bewusst ohne env(): was öffentlich ist, legt das Modul fest, nicht die Instanz. Ausserhalb der Produktion trägt
    | jede Antwort `noindex` auch ohne enabled. Wichtig: `public/robots.txt` des Laravel-Gerüsts löschen, sonst liefert
    | der Webserver diese Datei statt der Route aus.
    */
    'search_index' => [
        'enabled' => false,
        'public_paths' => [],      // z. B. ['/', '/info', '/hilfe', '/rechtliches']
        'asset_paths' => ['/build/'],
        'setting' => null,
    ],

    /*
    | Sicherheitskopfzeilen (API-Standard C6, Plattform §6). Quellen sind https-Adressen ohne «*»; Ungültiges erlaubt nichts und steht in
    | der Systemprüfung `content_policy`.
    */
    'security_headers' => [
        'frame_src' => ["'self'"],     // was das Modul einbettet; ersetzt die Vorgabe
        'hsts' => 'max-age=31536000; includeSubDomains',
        // angemeldete Seiten bewahrt der Browser nicht auf (#656); gilt für die Gruppe «web», ausser für Antworten mit «public»
        'no_store_when_authenticated' => true,
        // Seiten, auf denen der Browser nach Mikrofon bzw. Standort fragen darf (#531, #562); ab Werk überall gesperrt.
        // Pfad oder Adresse der Route, einzeln genannt, ohne «*». Bewusst ohne env(): Das legt das Modul fest.
        'microphone_paths' => [],      // z. B. ['/diktat', '/sitzungen/{sitzung}/aufnahme']
        'geolocation_paths' => [],     // z. B. ['/stempeln']
        // Seiten, die andere Websites einbetten dürfen (#659), je mit diesen Websites. Nur zum Lesen, ohne Formulare und Schaltflächen
        'embeddable_paths' => [],      // z. B. ['/einbetten/{dokument}' => ['https://www.schule.example.ch']]
        // Inhaltsregeln (#530, #659): report = nur in der Konsole des Browsers melden, enforce = blockieren, off
        'content_policy' => env('EDUKSX_CONTENT_POLICY', 'report'),
        'script_policy' => env('EDUKSX_SCRIPT_POLICY'),   // früherer Name: `enforce` blockiert fremde Skripte weiter, bis content_policy auf enforce steht; die Systemprüfung weist darauf hin
        // Zusätzliche Quellen je Regel. Turnstile und die Anbieter der Anmeldung (form_action) kommen von selbst dazu
        'script_src' => [],            // auch 'sha256-…' mit Anführungszeichen
        'style_src' => [],             // auch 'sha256-…' mit Anführungszeichen
        'style_attributes' => false,   // true: HTML darf style="…" enthalten, z. B. für Diagramme
        'img_src' => [],               // z. B. ['https://wmts.geo.admin.ch']; data: und blob: sind erlaubt
        'font_src' => [],
        'connect_src' => [],           // auch wss://
        'media_src' => [],             // auch blob:
        'worker_src' => [],            // auch blob:
        'manifest_src' => [],
        'form_action' => [],           // Ziel von Formularen, auch nach einer Umleitung
        // Trusted Types (#659): Text wird im Browser nur über eine genannte Regel zu HTML oder Skript; gleiche Werte wie content_policy
        'trusted_types' => env('EDUKSX_TRUSTED_TYPES', 'report'),
        'trusted_type_policies' => [], // z. B. ['dompurify', "'allow-duplicates'"]
    ],

    /*
    | CORS-Voreinstellung (API-Standard C6), gilt, solange das Modul keine eigene config/cors.php hat:
    | öffentliche GET-Endpunkte für alle Herkünfte, ohne Cookies. Schreibende Endpunkte: eigene config/cors.php mit
    | einer Liste von Herkünften je Instanz, nie «*» mit Anmeldedaten.
    */
    'cors' => [
        'paths' => ['api/*'],
        'allowed_methods' => ['GET', 'HEAD', 'OPTIONS'],
        'allowed_origins' => ['*'],
        'allowed_origins_patterns' => [],
        'allowed_headers' => ['Accept', 'Accept-Language', 'Authorization', 'Content-Type', 'If-None-Match', 'X-Request-Id'],
        'exposed_headers' => ['ETag', 'EduKSX-Release', 'Retry-After', 'X-Request-Id'],
        'max_age' => 86400,
        'supports_credentials' => false,
    ],
];
