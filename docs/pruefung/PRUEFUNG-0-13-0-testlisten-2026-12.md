# Testlisten für 0.13.0: was belegt ist und was fehlt (Dezember 2026)

Stand 26.12.2026. Auftrag von Projektverantwortliche:r vom 26.12.2026: alle Issues im Test abhaken und schliessen. Die Liste hält fest, womit
jedes Issue belegt ist. «Test» meint einen automatischen Test in `tests/`, bei Ident gegen einen nachgebauten Dienst. Was mit echtem Ident oder
in einem Modul noch zu versuchen ist, steht in #546 (Meilenstein 0.14.0); ein abgehaktes Kästchen dazu heisst nicht, dass der Versuch gemacht ist.

| Issue | Beleg | Fehlt noch (#546) | Status |
| --- | --- | --- | --- |
| #95 Benutzerverwaltung | `AccountManagementTest` (25 Tests), etwa `test_zuruecksetzen_mit_link_und_passwort`, `test_privilegiertes_konto_braucht_zweite_person`. Entscheid und Datenschutzprüfung liegen vor | Umstellung von Glossary und Registry, Versuch auf test | Erledigt 🟢 |
| #352 Zwei Notfallkonten | `EmergencyAccountsTest`: `test_umschalten_verlangt_zwei_bereite_konten`, `test_ausfall_des_anbieters`, `test_versandfehler_ist_sichtbar` | Versuch in einem Modul | Erledigt 🟢 |
| #396 Passkey-Pflicht | `PasskeyEnforcementTest`: `test_on_rejects_an_account_under_the_obligation_without_passkey`, `test_step_up_requires_the_passkey_only_under_the_obligation`, `test_next_sign_in_after_rejection_starts_anew_at_the_provider`. Ab Werk aus | Drei Versuche mit echtem Ident. Die Punkte 1 bis 7 (lokale Konten, Lernende) sind **nicht umgesetzt**, sie stehen in #424 | Erledigt 🟢 |
| #506 Rechteübersicht | `RightsOverviewTest` (25 Tests), etwa `test_inactive_roles`, `test_available_only_for_staff`, `test_only_from_the_session_of_a_person` | Seite in einem Modul | Erledigt 🟢 |
| #507 Einstieg und leichte Stufe | `PlatformLightTierPagesTest`: `test_entry_leads_to_the_first_open_page`, `test_rights_administration_sees_only_the_light_tier`, `test_operator_sights`; `LocalSessionPagesTest` | Kurzer Versuch auf test | Erledigt 🟢 |
| #508 Anderes Konto wählen | `IdentClaimsTest::test_anderes_konto_nach_der_abweisung` | Ob Zitadel und die Brücke `select_account` umsetzen, ist **nicht belegt** | Erledigt 🟢 |
| #509 Rollen im Modul vergeben | `ModuleRolesTest` (27 Tests), etwa `test_only_in_a_session_through_ident`, `test_step_leads_to_ident_and_back`; `RightsOverviewTest::test_suspended_roles` | Versuch mit echtem Ident | Erledigt 🟢 |
| #512 Schalter `off` und `no` | `ConfigSwitchesTest::test_switches`, auch für `EDUKSX_IDENT_SERVICE_TOKENS` | – | Erledigt 🟢 |
| #517 Bestätigung im Protokoll | `IdentReconciliationPerAccountTest` (`confirmation`: `automatic`, `person`, `unknown`) | – | Erledigt 🟢 |
| #518 Neue Anmeldung nach unvollständiger Abmeldung | `IdentClaimsTest`: `test_nach_unvollstaendiger_abmeldung_neue_anmeldung`, `test_vermerk_ueberdauert_eine_andere_sitzung` | Versuch mit echtem Ident | Erledigt 🟢 |
| #519 Protokoll zum Lösen | `LinkManagementTest::test_eintrag_des_abgleichs_bleibt_solange_das_konto_gesperrt_ist` | – | Erledigt 🟢 |
| #520 Links aus `APP_URL` | `AccountRequestsTest::test_link_nennt_die_eingerichtete_adresse`; mehrere Adressen: README, «Benutzerverwaltung» | Einladung auf test | Erledigt 🟢 |
| #521 Suchmaschinen bei Störung | `SearchIndexTest::test_ohne_lesbare_einstellungen_gesperrt` | – | Erledigt 🟢 |
| #527 Übertritt Fall A | Rollenkonzept 1.59 (E123, F123); `ScopeTypesTest`, `AssignmentRulesTest` | – | Erledigt 🟢 |
| #535 Doku zu #442 | UEBERGABE, Folgenabschätzung (Risiko 44, O35) | – | Erledigt 🟢 |
| #541 Zweitmeinung | PR 542 | – | Erledigt 🟢 |
| #544 Notfallkonten ohne Ident | `LocalBesideIdentTest`: `test_emergency_account_without_ident`, `test_assignments_of_an_emergency_account_block_nothing` | Kurzer Versuch in einem Modul | Erledigt 🟢 |
| #545 Zugang aus dem Modul | `ServiceResponsiblesTest`: `test_access_reported_by_the_module`, `test_lock_and_emergency_account_outrank_the_module` | Umsetzung in einem Modul | Erledigt 🟢 |
