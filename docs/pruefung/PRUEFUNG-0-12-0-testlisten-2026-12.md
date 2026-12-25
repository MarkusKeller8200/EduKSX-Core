# Testlisten für 0.12.0: was belegt ist und was fehlt (Dezember 2026)

Stand 23.12.2026, Code 39bef98 (0.12.0-beta.12). Die Liste zeigt je Issue auf `_3 Beta-Test`, womit die Testliste belegt ist.
Abhaken, Schliessen und Veröffentlichen entscheidet die projektverantwortliche Person; Gruppe A ist seit dem 24.12.2026 abgehakt.

Die Läufe `tests` und `postgres-17` zu diesem Stand sind grün. «Test» meint einen automatischen Test in `tests/`, bei Ident gegen einen
nachgebauten Dienst. «Auf test» meint eine Anmeldung in der Testumgebung mit echtem Ident und erfundenen Konten (Glossary, 23.12.2026;
EduKSX-Glossary, `docs/plan/PLAN-185-ETAPPE-2-2026-12.md`, Abschnitt 14).

| Gruppe | Anzahl | Status |
| --- | --- | --- |
| A: belegt, Testlisten abgehakt am 24.12.2026 | 28 | Erledigt 🟢 |
| B: ein kurzer Versuch auf test fehlt | 1 | Offen |
| C: vor 0.12.0 nicht belegbar | 5 | Offen |

Dazu kommt #465 (`triage`, gehört zu 0.11.0), siehe Gruppe C. «Erledigt 🟢» heisst hier: belegt.

## A: belegt

| Issue | Beleg | Status |
| --- | --- | --- |
| #435 Bestätigung ans Konto gebunden | `StepUpTest::test_bestaetigung_gilt_nur_fuer_das_eigene_konto` | Erledigt 🟢 |
| #441 Texte der Auskunft | `AccessAdminTest::test_audit_page_lists_discloses_and_exports`; Schreibweise der Ziele entschieden (UEBERGABE) | Erledigt 🟢 |
| #442 Rollen je Quelle | `LocalBesideIdentTest`: `test_local_account_keeps_its_roles`, `test_ident_session_uses_only_token`, `test_stale_ident_state_blocks_only_ident`. Auf test: lokale Betriebsrolle und alle fünf Plattformrollen aus Ident | Erledigt 🟢 |
| #445 Organisationen für Dienste | `IdentServiceTokensTest`: `test_nur_organisationen_dieser_instanz`, `test_plattformkontext_ist_eigens_einzuschalten`, `test_einrichtung_meldet_fehlende_angaben`. Ab Werk aus | Erledigt 🟢 |
| #446 Zugriffe von Diensten im Protokoll | `IdentServiceTokensTest`: `test_zugriffe_mit_fachrecht_stehen_einzeln_im_protokoll`, `test_technisch_ist_was_das_manifest_so_nennt`, `test_zugriffe_enden_nach_ihrer_frist` | Erledigt 🟢 |
| #449 Rollenkonzept zu Diensten | Rollenkonzept 1.54 (E118); `IdentServiceTokensTest::test_ungueltige_tokens_ergeben_401` | Erledigt 🟢 |
| #460 Sitzungen nach dem Wiederherstellen | `BackupRestoreTest::test_sessions_are_never_restored_and_end`, `…test_sessions_in_files_end_and_others_are_reported` | Erledigt 🟢 |
| #462 Zeitpunkte in der Zeitzone des Moduls | `LinkManagementTest::test_zeitpunkte_in_der_zeitzone_des_moduls` (UTC und `Europe/Zurich`, mit Zeitumstellung) | Erledigt 🟢 |
| #463 `production` und `prod` | `ModuleTest::test_production_is_recognised_in_both_spellings` | Erledigt 🟢 |
| #464 Organisation der Sitzung | `IdentClaimsTest::test_organisation_der_sitzung_fuer_die_anzeige`. Mit zwei echten Organisationen nicht probiert; die Anzeige baut das Modul | Erledigt 🟢 |
| #468 Neue Rechte erst nach der Freigabe | `ManifestReleasesTest`: `test_new_right_takes_effect_after_release`, `test_removed_right_is_gone_at_once`. Auf test: neues Manifest des Glossary genehmigt | Erledigt 🟢 |
| #470 Grundrolle ohne Rechte | Auf test: Person mit Rolle erhält ein Konto mit Grundrechten, Person ohne Rolle keines. `AccountOfferTest::test_rolle_ohne_rechte_allein_begruendet_kein_konto` | Erledigt 🟢 |
| #472 Organisation in Einträgen zu Verknüpfungen | `LinkManagementTest::test_eintraege_tragen_nur_die_fest_hinterlegte_organisation`; Halt der Schule: `IdentHoldsTest::test_hold_covers_logins_through_ident` | Erledigt 🟢 |
| #473 «Neu vergeben» | `LocalSessionPagesTest`: `test_reinstate_through_the_pages`, `test_every_labelled_step_has_an_address` | Erledigt 🟢 |
| #474 Falsch eingetragener Anbieter | `InvalidIdentProviderTest`: `test_lock_unlink_and_delete_still_work`, `test_unlink_through_the_account_pages` | Erledigt 🟢 |
| #475 Datenklasse `pending_reason` | `CoreColumnsTest::test_every_migrated_column_is_classified_and_described` | Erledigt 🟢 |
| #476 Meldungen ohne Adresse von Ident | `LocalBesideIdentTest`: `test_events_without_ident_address_are_not_applied`, `test_reconnecting_waits_for_the_full_state` | Erledigt 🟢 |
| #477 Lösen nach einer Änderung am Konto | `LinkManagementTest`: `test_aenderung_am_konto_loest_alle_verknuepfungen`, `test_aenderung_am_konto_auf_dem_server`. Noch ruft kein Modul die Funktion auf (Glossary: EduKSX-Glossary #828) | Erledigt 🟢 |
| #478 Halt in lokaler Sitzung | `LocalSessionPagesTest`: `test_hold_in_a_local_session`, `test_hold_in_a_session_through_ident` | Erledigt 🟢 |
| #479 Grund für fehlenden zweiten Faktor | `PasskeyEnforcementTest::test_module_rejects_a_sign_in_without_second_factor` | Erledigt 🟢 |
| #485 Wartefrist der zweiten Person | `RoleClaimTest::test_valid_from_answers_the_waiting_period`, `PlatformClaimTest::test_waiting_period_follows_the_deciding_assignment` | Erledigt 🟢 |
| #487 Gewechselte Organisation | `IdentClaimsTest`: `test_erneuerung_mit_anderer_organisation_beendet_die_sitzung`, `test_abgelaufenes_token_wird_ohne_neue_anmeldung_erneuert` | Erledigt 🟢 |
| #488 Abgleich je Konto | Auf test: Austritt führt zum Ruhen. `IdentReconciliationPerAccountTest`: `test_vorbestehendes_konto_ruht_nicht_und_verliert_nur_die_verknuepfung`, `test_antwort_mit_organisation_wird_verworfen` | Erledigt 🟢 |
| #489 Angaben erst in der zweiten Anfrage | Auf test: erste Anfrage ohne Angaben, zweite nach dem Hinweis. `AccountOfferTest`: `test_abbruch_legt_kein_konto_an_und_widerruft_das_token`, `test_aufbewahrt_wird_nur_das_minimale_token_der_ersten_anfrage` | Erledigt 🟢 |
| #493 Zugangsrolle im Manifest | Auf test: Manifest des Glossary mit Kennzeichen genehmigt. `AccessRoleTest::test_only_the_marked_role_counts`; Registry: `AccessManifestTest` | Erledigt 🟢 |
| #495 Ruhende Konten wecken | Auf test: Konto nach neuer Zuweisung wieder aktiv. `IdentReconciliationPerAccountTest::test_active_weckt_ein_nach_einem_ereignis_ruhendes_konto`; eigener Schritt im Glossary entfernt | Erledigt 🟢 |
| #497 Sperre je Identität | `AccountOfferTest::test_geloeste_identitaet_erhaelt_bis_zur_freigabe_kein_neues_konto`, `LinkManagementTest`: `test_sperre_gilt_auch_fuer_die_identitaet`, `test_anlaesse_eines_moduls_und_behalten` | Erledigt 🟢 |
| #504 Text, wenn Ident kein Token ausgibt | Auf test: eigener Text erschienen. `IdentClaimsTest::test_von_ident_abgelehnt_hat_eine_eigene_meldung` (auch die beiden anderen Fälle) | Erledigt 🟢 |

## B: kurzer Versuch auf test

#455 (vor dem Verknüpfen steht das Ident-Konto auf der Seite). Automatisch geprüft in `LinkLabelTest`; dass die gewöhnliche Anmeldung
keine Adresse anfordert, ist auf test belegt. Derselbe Ablauf zeigt auch #497 mit echtem Ident. Rund zehn Minuten im Glossary auf test, nur
mit erfundenen Konten: Fenster 1 ist die Verwaltung («Erprobung Admin», über Ident), Fenster 2 ein privates Fenster für die Testperson
`erprobung-mitfaktor`.

| Schritt | Erwartet | Status |
| --- | --- | --- |
| 1. Fenster 2: mit E-Mail-Adresse und Passwort des Glossary-Kontos der Testperson anmelden, danach abmelden | Gelingt. Sonst hier aufhören: Ohne das Passwort lässt sich das Konto nachher nicht wieder verknüpfen | Offen |
| 2. Fenster 1: Administration, Benutzer, dieses Konto öffnen, «Verknüpfung lösen» (nie das eigene Konto) | Meldung «Verknüpfung mit EduKSX-Ident gelöst» | Offen |
| 3. Fenster 2: «Mit EduKSX-Ident anmelden» als Testperson | Abgewiesen, in der Benutzerverwaltung steht kein neues Konto (#497) | Offen |
| 4. Fenster 1: beim selben Konto «Neue Verknüpfung freigeben» | «7 Tage gültig» | Offen |
| 5. Fenster 2: nochmals «Mit EduKSX-Ident anmelden» | Vor dem Verknüpfen steht die Adresse der Testperson aus Ident auf der Seite (#455) | Offen |
| 6. Fenster 2: verknüpfen, mit dem Passwort bestätigen | Angemeldet im bisherigen Konto | Offen |

## C: vor 0.12.0 nicht belegbar

| Issue | Warum nicht | Empfehlung | Status |
| --- | --- | --- | --- |
| #396 Passkey-Pflicht | Gebaut ist der Teil für Konten aus Ident, ab Werk aus (`PasskeyEnforcementTest`). Die Punkte zu Einrichtung, Zurücksetzen, Ausnahme und Lernenden gehören nicht dazu; ein Versuch braucht Passkeys in Ident (EduKSX-Ident #118) | Nach 0.13.0 verschieben, 0.12.0 trotzdem veröffentlichen | Verschoben, Erledigt 🟢 |
| #454 Sperrstand für Dienste | Kein Modul nimmt auf test Dienste mit Token von Ident an (EduKSX-Glossary #188 folgt mit 0.25.0). Automatisch geprüft: `IdentServiceTokensTest::test_gesperrter_dienst_hat_sofort_keinen_zugang`, `…test_ohne_aktuellen_sperrstand_kein_zugang` | Trotzdem veröffentlichen, ab Werk aus. Versuch beim Einschalten im ersten Modul | Offen |
| #481 Rolle der Notfallkonten | Braucht eingerichtete Notfallkonten in der Registry auf test (`DEPLOY.md` dort). Automatisch geprüft: `LocalBesideIdentTest::test_emergency_role_grants_its_right` | Trotzdem veröffentlichen, Versuch bei der Einrichtung in der Registry | Offen |
| #500 Entscheid nach der Freigabe | Die Seiten im Modul fehlen noch (EduKSX-Glossary #836 mit 0.25.0). Automatisch geprüft: `LinkRequestTest` (24 Tests) | Trotzdem veröffentlichen, ab Werk aus | Offen |
| #502 Gesperrte Konten wecken | Betrifft die Registry; sie bezieht auf test noch keine Rollen aus Ident. Automatisch geprüft: `IdentReconciliationLockedTest` (11 Tests) | Trotzdem veröffentlichen, Versuch beim Umstieg der Registry | Offen |
| #465 Prüfpunkte aus 0.11.0 (`triage`) | 17 Einzelpunkte zur schon veröffentlichten 0.11.0; einzelne sind inzwischen auf test belegt, etwa #402 und #414 | Nach 0.13.0 verschieben | Verschoben, Erledigt 🟢 |

## Vor der Veröffentlichung

| Punkt | Status |
| --- | --- |
| Der Lauf `module (EduKSX-Registry)` zu 39bef98 war zuerst rot: Ein Test der Registry erwartete noch das frühere Verhalten. Mit dem Stand der Registry auf beta.12 (2f1be15) ist er grün, 1711 Tests ([Lauf 51412411391](https://github.com/MarkusKeller8200/EduKSX-Core/actions/runs/51412411391), zweiter Versuch); `module (EduKSX-Glossary)` ebenso | Erledigt 🟢 |
| Der Lauf `module (EduKSX-Ident)` ist rot, auf `main` und auf dem Entwurf für 0.13.0 mit denselben 75 Tests zum Schulportal. Vermutlich schaltet die aus `.env.example` erzeugte Umgebung das Portal aus; die CI von Ident selbst läuft ohne diese Datei. Zu beheben in der Testvorbereitung von EduKSX-Ident, kein Fehler des Core. Zum Stand 0.12.0-beta.13 (aeb87d1) ist der Lauf grün | Erledigt 🟢 |
| Testlisten der Gruppe A abhaken, #396 und #465 nach 0.13.0 verschieben (Entscheid vom 24.12.2026) | Erledigt 🟢 |
| Datenschutzprüfung zu #460 und #464 (24.12.2026): beide «unbedenklich mit Auflagen», keine blockierend; umgesetzt mit #524 | Erledigt 🟢 |
| #524 in 0.12.0 (Entscheid vom 24.12.2026): Sitzungen enden beim Zurückspielen vor allen weiteren Schritten, 0.12.0-beta.13 (PR #526) | Im Test |
| Akzeptanzkriterien von #435, #441, #445, #446, #449, #460 und #462 bis #464 abgehakt | Erledigt 🟢 |
| Issues schliessen: 34 (Entscheid vom 25.12.2026); fehlende Belege auf test stehen in #532 | Erledigt 🟢 |
| Release-Freigabe für 0.12.0 (Entscheid vom 25.12.2026) | Erledigt 🟢 |
