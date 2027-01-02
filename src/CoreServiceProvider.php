<?php

namespace EduKSX\Core;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\AccessAdmin;
use EduKSX\Core\Access\AccessAudit;
use EduKSX\Core\Access\AccessOrigin;
use EduKSX\Core\Access\AccessState;
use EduKSX\Core\Access\AccountReferences;
use EduKSX\Core\Access\AssignmentDesk;
use EduKSX\Core\Access\AuditHolds;
use EduKSX\Core\Access\AuditSuccession;
use EduKSX\Core\Access\DormantAssignments;
use EduKSX\Core\Access\EmergencyAccess;
use EduKSX\Core\Access\EmergencyGrants;
use EduKSX\Core\Access\GuestAccess;
use EduKSX\Core\Access\IdentAccessClient;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Access\IdentTransitions;
use EduKSX\Core\Access\LocalAssignmentDesk;
use EduKSX\Core\Access\LocalReviewDesk;
use EduKSX\Core\Access\LocalStanding;
use EduKSX\Core\Access\PlatformAssignments;
use EduKSX\Core\Access\PlatformAudit;
use EduKSX\Core\Access\PlatformRelease;
use EduKSX\Core\Access\ProcessingRestrictions;
use EduKSX\Core\Access\RestRegister;
use EduKSX\Core\Access\RestRegisterReleased;
use EduKSX\Core\Access\ReviewDesk;
use EduKSX\Core\Access\RoleRequests;
use EduKSX\Core\Accounts\AccountManagement;
use EduKSX\Core\Accounts\AccountRequests;
use EduKSX\Core\Accounts\IdentReturn;
use EduKSX\Core\Accounts\PasskeyAccounts;
use EduKSX\Core\Accounts\PasskeyRequirement;
use EduKSX\Core\Accounts\ProfileRefresh;
use EduKSX\Core\Accounts\StudentPasskeyAccounts;
use EduKSX\Core\Accounts\StudentPasskeys;
use EduKSX\Core\Accounts\StudentPasswords;
use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Auth\AllowedDomains;
use EduKSX\Core\Auth\LocalLogin;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Auth\SignInEnvironment;
use EduKSX\Core\Auth\SignInNotices;
use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Backup\BackupRestore;
use EduKSX\Core\Console\AccessStateCommand;
use EduKSX\Core\Console\AccountRequestsCommand;
use EduKSX\Core\Console\ArchiveOffersCommand;
use EduKSX\Core\Console\AssignmentReviewCommand;
use EduKSX\Core\Console\AuthModeCommand;
use EduKSX\Core\Console\BackupCommand;
use EduKSX\Core\Console\BackupListCommand;
use EduKSX\Core\Console\BackupRestoreCommand;
use EduKSX\Core\Console\DatabaseRolesCommand;
use EduKSX\Core\Console\DebugCommand;
use EduKSX\Core\Console\EmergencyAccountCommand;
use EduKSX\Core\Console\EmergencyRoleCommand;
use EduKSX\Core\Console\EndSessionsCommand;
use EduKSX\Core\Console\ErasureRegisterCommand;
use EduKSX\Core\Console\FederationCheckCommand;
use EduKSX\Core\Console\FirstAdminCommand;
use EduKSX\Core\Console\IdentityLinksCommand;
use EduKSX\Core\Console\IdentReconciliationCommand;
use EduKSX\Core\Console\IdentReturnCommand;
use EduKSX\Core\Console\IdentSwitchCommand;
use EduKSX\Core\Console\LiftLockCommand;
use EduKSX\Core\Console\LockAccountCommand;
use EduKSX\Core\Console\LogPackageCommand;
use EduKSX\Core\Console\MailLogCommand;
use EduKSX\Core\Console\ManifestBaselineCommand;
use EduKSX\Core\Console\ModuleInitCommand;
use EduKSX\Core\Console\MoveDatabaseCommand;
use EduKSX\Core\Console\PasskeyEnforcementCommand;
use EduKSX\Core\Console\PasskeyRequirementCommand;
use EduKSX\Core\Console\PlatformOperatorCommand;
use EduKSX\Core\Console\ReferenceDataCommand;
use EduKSX\Core\Console\RestRegisterCommand;
use EduKSX\Core\Console\ResumeAdminCommand;
use EduKSX\Core\Console\RetentionCommand;
use EduKSX\Core\Console\RoleRequestsCommand;
use EduKSX\Core\Console\RolesMatrixCommand;
use EduKSX\Core\Console\RoleTakeoverCommand;
use EduKSX\Core\Console\RowSecurityCommand;
use EduKSX\Core\Console\SchoolAuditCommand;
use EduKSX\Core\Console\SecondFactorCommand;
use EduKSX\Core\Console\SecurityLogCommand;
use EduKSX\Core\Console\SendEventsCommand;
use EduKSX\Core\Console\VersionJsonCommand;
use EduKSX\Core\Database\CacheTable;
use EduKSX\Core\Database\JobOrganization;
use EduKSX\Core\Database\RowSecurity;
use EduKSX\Core\Disclosure\DisclosureRequests;
use EduKSX\Core\Erasure\ErasureGuard;
use EduKSX\Core\Erasure\ErasureRegister;
use EduKSX\Core\Events\EventOutbox;
use EduKSX\Core\Events\IdentAccountEvents;
use EduKSX\Core\Events\IdentReconciliation;
use EduKSX\Core\Events\PlatformEventReceived;
use EduKSX\Core\Events\ReceivedEvent;
use EduKSX\Core\Federation\AuthMode;
use EduKSX\Core\Federation\EmergencyAccess as FederationEmergencyAccess;
use EduKSX\Core\Federation\Events\AuthModeChanged;
use EduKSX\Core\Federation\Events\IdentityLinkChanged;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\FederatedSessions;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\IdentAccounts;
use EduKSX\Core\Federation\IdentityLinks;
use EduKSX\Core\Federation\LinkPolicy;
use EduKSX\Core\Federation\LinkRequests;
use EduKSX\Core\Federation\LocalExit;
use EduKSX\Core\Federation\LoginReturn;
use EduKSX\Core\Http\Controllers\AccessAdminController;
use EduKSX\Core\Http\Controllers\AccessAssignmentsController;
use EduKSX\Core\Http\Controllers\AccessAuditController;
use EduKSX\Core\Http\Controllers\AccessAuthorityController;
use EduKSX\Core\Http\Controllers\AccessHandoverController;
use EduKSX\Core\Http\Controllers\AccessHoldsController;
use EduKSX\Core\Http\Controllers\AccessInspectorController;
use EduKSX\Core\Http\Controllers\AccessModuleRolesController;
use EduKSX\Core\Http\Controllers\AccessPlatformController;
use EduKSX\Core\Http\Controllers\AccessProposalsController;
use EduKSX\Core\Http\Controllers\AccessReviewsController;
use EduKSX\Core\Http\Controllers\AccessRolesController;
use EduKSX\Core\Http\Controllers\AdminPagesController;
use EduKSX\Core\Http\Controllers\AdminPageStepsController;
use EduKSX\Core\Http\Controllers\BackChannelLogoutController;
use EduKSX\Core\Http\Controllers\BackupController;
use EduKSX\Core\Http\Controllers\FederationAccountController;
use EduKSX\Core\Http\Controllers\FederationController;
use EduKSX\Core\Http\Controllers\FederationLinkController;
use EduKSX\Core\Http\Controllers\FederationProfileController;
use EduKSX\Core\Http\Controllers\MailConnectionController;
use EduKSX\Core\Http\Controllers\ReceivePlatformEvent;
use EduKSX\Core\Http\Controllers\StepUpController;
use EduKSX\Core\Http\IdempotencyKeys;
use EduKSX\Core\Http\Middleware\AssignRequestId;
use EduKSX\Core\Http\Middleware\AuthenticateServiceToken;
use EduKSX\Core\Http\Middleware\CountRequests;
use EduKSX\Core\Http\Middleware\EndFederatedSession;
use EduKSX\Core\Http\Middleware\EnsureAdminPage;
use EduKSX\Core\Http\Middleware\EnsureRecentTwoFactor;
use EduKSX\Core\Http\Middleware\HandleIdempotency;
use EduKSX\Core\Http\Middleware\NoStoreWhenAuthenticated;
use EduKSX\Core\Http\Middleware\RequireAppliedErasureRegister;
use EduKSX\Core\Http\Middleware\ResolveIdentClaims;
use EduKSX\Core\Http\Middleware\ScopeToOrganization;
use EduKSX\Core\Http\Middleware\SearchIndexHeaders;
use EduKSX\Core\Http\Middleware\SecureApiConsole;
use EduKSX\Core\Http\Middleware\SecurityHeaders;
use EduKSX\Core\Http\Middleware\SessionTimeout;
use EduKSX\Core\Http\Middleware\ThrottleFunction;
use EduKSX\Core\Http\SearchIndex;
use EduKSX\Core\Logging\OrganizationDebug;
use EduKSX\Core\Mail\MailConnection;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Mail\MailRedirect;
use EduKSX\Core\Mail\Transport\ConnectionTransport;
use EduKSX\Core\Mcp\GuardMcpServer;
use EduKSX\Core\Mcp\McpServer;
use EduKSX\Core\Platform\Health;
use EduKSX\Core\Platform\Manifest;
use EduKSX\Core\Platform\Metrics;
use EduKSX\Core\Retention\RetentionRun;
use EduKSX\Core\Security\ClosedAudits;
use EduKSX\Core\Security\PseudonymousKey;
use EduKSX\Core\Security\SecurityHolds;
use EduKSX\Core\Security\SecurityLog;
use EduKSX\Core\Security\SecurityRetention;
use EduKSX\Core\Service\ServiceAccessLog;
use EduKSX\Core\Service\ServiceAccounts;
use EduKSX\Core\Service\ServicePlatformRoles;
use EduKSX\Core\Service\ServiceResponsibles;
use EduKSX\Core\Settings\SchoolAppearance;
use EduKSX\Core\Settings\Settings;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\Looping;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Psr\Log\LoggerInterface;

/**
 * Bindet eduksx/core in ein Modul ein (Package Discovery): Konfiguration, Request-ID und Sicherheitskopfzeilen für
 * alle Anfragen, Abruflimit «api» (API-Standard C5); ab 0.2 Steckbrief und /health (S5) sowie Empfang von
 * S4-Ereignissen. Fehler als problem+json bindet das Modul in bootstrap/app.php ein:
 * ->withExceptions(fn ($e) => \EduKSX\Core\Http\Problem::register($e)).
 *
 * @internal
 */
final class CoreServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/eduksx.php', 'eduksx');
        $this->app->singleton(ServiceAccounts::class);
        $this->app->bindIf(AssignmentDesk::class, LocalAssignmentDesk::class);   // das Modul kann eine eigene Umsetzung binden (#516)
        $this->app->bindIf(ReviewDesk::class, LocalReviewDesk::class);
        JobOrganization::listen($this->app->make('events'));   // schon hier: vor dem Kontext von Laravel (#592)
        $this->app->make('events')->listen(MessageSending::class, MailRedirect::handle(...));   // schon hier: vor Empfängern des Moduls, die den Versand freigeben (#648)
        // je Anfrage frisch (Octane, Warteschlange): gespeicherte Werte werden pro Instanz zwischengespeichert
        $this->app->scoped(Settings::class, function (): Settings {
            $settings = new Settings((string) config('eduksx.settings.table', 'settings'));
            $settings->define(OrganizationDebug::SETTING, OrganizationDebug::definition());
            $settings->define(EmergencyAccess::SETTING, EmergencyAccess::definition());
            AllowedDomains::register($settings);
            if (config('eduksx.auth.local', false)) {
                LocalLogin::register($settings);
                AccountRequests::registerSettings($settings);
            }
            if (Federation::enabled()) {
                Federation::register($settings);
            }
            if (McpServer::available()) {
                McpServer::register($settings);
            }
            if (SchoolAppearance::enabled()) {
                SchoolAppearance::register($settings);
            }

            return $settings;
        });
    }

    /**
     * CORS-Voreinstellung (API-Standard C6), solange das Modul die offene Laravel-Vorgabe (alle Methoden) nicht
     * durch eine eigene config/cors.php ersetzt hat.
     */
    private function applyCorsDefaults(): void
    {
        $framework = dirname((string) (new \ReflectionClass(Application::class))->getFileName(), 4).'/config/cors.php';
        $laravelDefault = is_file($framework) ? require $framework : null;
        if ($laravelDefault === null || config('cors') === $laravelDefault) {
            config(['cors' => config('eduksx.cors')]);
        }
    }

    public function boot(): void
    {
        $this->publishes([__DIR__.'/../config/eduksx.php' => config_path('eduksx.php')], 'eduksx-config');
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'eduksx');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'eduksx');
        // Navigation der gemeinsamen Rechteverwaltung: nur Seiten, die die Person öffnen kann (#154)
        // wird ein Konto vergessen, verfallen seine offenen Zähler zusammengefasster Ablehnungen in jedem Prozess (F81 d, #334)
        SecurityLog::forgetting(AccessAudit::dropCounters(...), 'denied');
        // wird ein Konto vergessen, verfallen offene Anträge auf einen Halt, die es als Auswahl nennen
        SecurityLog::forgetting(AuditHolds::forget(...), 'holds');
        // ebenso entfällt der Bezug auf das Konto bei eingeschränkter Bearbeitung (E84)
        SecurityLog::forgetting(ProcessingRestrictions::forget(...), 'processing');
        // und der Verweis auf einladende bzw. freigebende Konten in offenen Anfragen (#354, R7)
        SecurityLog::forgetting(AccountRequests::forgetAccount(...), 'account-requests');
        // wer an einer Sperre beteiligt war, muss bis zu deren Ende prüfbar bleiben, höchstens 5 Jahre ab dem Lösen (VK4 h, #519, #557)
        foreach (['identity.unlinked', 'identity.unlink_confirmed'] as $action) {
            SecurityRetention::keepWhile($action, IdentityLinks::keepsEntry(...), IdentityLinks::KEEP_ENTRY_DAYS);
        }
        // ein Halt erfasst auch Zugriffe von Diensten auf besonders schützenswerte Daten (DT7, #558)
        SecurityHolds::alsoHold(ServiceAccessLog::HOLDS, ServiceAccessLog::hold(...));
        // Vorgänge zum Zurücksetzen des zweiten Faktors (#95)
        SecurityLog::forgetting(AccountManagement::forgetAccount(...), 'account-factor-resets');
        // Gesuche um Auskunft (#681)
        SecurityLog::forgetting(DisclosureRequests::forgetAccount(...), 'disclosure-requests');
        // Ausnahme, Deaktivierung und offene Links der Passkey-Pflicht (#424)
        SecurityLog::forgetting(PasskeyRequirement::forgetAccount(...), 'passkey-requirement');
        ClosedAudits::servicesUsing(ServiceAccessLog::forgetOrganization(...));
        SecurityLog::forgetting(StudentPasskeys::forgetAccount(...), 'student-passkeys');
        SecurityLog::forgetting(StudentPasswords::forgetAccount(...), 'student-passwords');
        SecurityLog::forgetting(ProfileRefresh::forgetAccount(...), 'profile-refresh');
        SignInNotices::usableUsing(ProfileRefresh::addressUsable(...));
        FederatedLogin::profileTakenUsing(ProfileRefresh::provisioned(...));
        Event::listen(IdentityLinkChanged::class, function (IdentityLinkChanged $event): void {
            if (! $event->linked && IdentAccounts::isIdentIssuer($event->issuer)) {
                ProfileRefresh::unlinked($event->accountId);   // FA9, #686
            }
        });
        Event::listen('eduksx:ident.organization.deleted', function (PlatformEventReceived $event): void {
            if (is_string($event->data['organization_id'] ?? null) && ! IdentTransitions::returned($event->data['organization_id'])) {
                StudentPasskeys::forgetOrganization($event->data['organization_id']);
                StudentPasswords::forgetOrganization($event->data['organization_id']);
                ClosedAudits::close($event->data['organization_id']);   // ab jetzt liest niemand ihr Protokoll (AI8, #437)
            }
        });
        Passkeys::deviceBoundUsing(function (string $accountId): bool {   // PL5
            $accounts = $this->app->bound(PasskeyAccounts::class) ? $this->app->make(PasskeyAccounts::class) : null;
            $account = $accounts instanceof StudentPasskeyAccounts ? $accounts->passkeyAccount($accountId) : null;

            return $account !== null && StudentPasskeys::since($accounts, $account) !== null;
        });
        Passkeys::confirmedOnlyUsing(fn (string $accountId): bool => $this->app->bound(PasskeyAccounts::class) && $this->app->make(StudentPasskeys::class)->needsConfirmation($accountId));   // PL10
        LinkPolicy::passwordLinksUsing(fn (string $accountId, ?string $code): ?bool => $this->app->bound(PasskeyAccounts::class) ? $this->app->make(PasskeyRequirement::class)->passwordLinks($accountId, $code) : null);   // PP8 (#424)
        // Passkeys gehen mit dem Konto (PK7, Auflage R3), auch wenn das Modul den eigenen Aufruf vergisst
        SecurityLog::forgetting(fn (string $accountId) => Passkeys::forgetAccount($accountId), 'passkeys');
        // bekannte Umgebungen eines Kontos (#385)
        SecurityLog::forgetting(SignInEnvironment::forgetAccount(...), 'sign-in-environment');
        // in der Rechteverwaltung bleibt nur eine nicht rückführbare Ersatzreferenz (E104, F104; RO22 a)
        SecurityLog::forgetting(fn (string $accountId) => AccountReferences::forget($accountId), 'access-references');
        // Servicekonten verlieren ihre verantwortliche Person: Ersatzreferenz und Meldung (F104 c, #398)
        SecurityLog::forgetting(ServiceResponsibles::forget(...), 'service-responsibles');
        View::composer('eduksx::access.layout', fn (\Illuminate\View\View $view) => $view->with('nav', AccessAdmin::navigation(request())));
        $this->publishes([__DIR__.'/../resources/views' => resource_path('views/vendor/eduksx')], 'eduksx-views');
        $this->publishesMigrations([__DIR__.'/../database/migrations/events' => database_path('migrations')], 'eduksx-events-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/outbox' => database_path('migrations')], 'eduksx-outbox-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/history' => database_path('migrations')], 'eduksx-history-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/settings' => database_path('migrations')], 'eduksx-settings-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/security' => database_path('migrations')], 'eduksx-security-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/mail' => database_path('migrations')], 'eduksx-mail-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/mail-connections' => database_path('migrations')], 'eduksx-mail-connection-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/service-accounts' => database_path('migrations')], 'eduksx-service-account-migrations');

        $this->publishesMigrations([__DIR__.'/../database/migrations/archive' => database_path('migrations')], 'eduksx-archive-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/disclosure' => database_path('migrations')], 'eduksx-disclosure-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/role-requests' => database_path('migrations')], 'eduksx-role-request-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/account-requests' => database_path('migrations')], 'eduksx-account-request-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/account-management' => database_path('migrations')], 'eduksx-account-management-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/account-passkeys' => database_path('migrations')], 'eduksx-account-passkey-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/student-passkeys' => database_path('migrations')], 'eduksx-student-passkey-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/student-passwords' => database_path('migrations')], 'eduksx-student-password-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/access-state' => database_path('migrations')], 'eduksx-access-state-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/guest-access' => database_path('migrations')], 'eduksx-guest-access-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/access-assignments' => database_path('migrations')], 'eduksx-access-assignment-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/idempotency' => database_path('migrations')], 'eduksx-idempotency-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/erasure' => database_path('migrations')], 'eduksx-erasure-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/federation' => database_path('migrations')], 'eduksx-federation-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/passkeys' => database_path('migrations')], 'eduksx-passkey-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/sign-in-environment' => database_path('migrations')], 'eduksx-sign-in-environment-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/processing-restrictions' => database_path('migrations')], 'eduksx-processing-restriction-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/ident-reconciliation' => database_path('migrations')], 'eduksx-ident-reconciliation-migrations');
        $this->publishesMigrations([__DIR__.'/../database/migrations/reference' => database_path('migrations')], 'eduksx-reference-migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([AccessStateCommand::class, AccountRequestsCommand::class, ArchiveOffersCommand::class, AssignmentReviewCommand::class, AuthModeCommand::class, BackupCommand::class, BackupListCommand::class, BackupRestoreCommand::class, DatabaseRolesCommand::class, DebugCommand::class, EmergencyAccountCommand::class, EmergencyRoleCommand::class, EndSessionsCommand::class, ErasureRegisterCommand::class, FederationCheckCommand::class, FirstAdminCommand::class, IdentReconciliationCommand::class, IdentReturnCommand::class, IdentSwitchCommand::class, IdentityLinksCommand::class, LiftLockCommand::class, LockAccountCommand::class, LogPackageCommand::class, MailLogCommand::class, ManifestBaselineCommand::class, ModuleInitCommand::class, MoveDatabaseCommand::class, PasskeyEnforcementCommand::class, PasskeyRequirementCommand::class, PlatformOperatorCommand::class, ReferenceDataCommand::class, ResumeAdminCommand::class, RoleTakeoverCommand::class, RoleRequestsCommand::class, RestRegisterCommand::class, RetentionCommand::class, RolesMatrixCommand::class, RowSecurityCommand::class, SchoolAuditCommand::class, SecondFactorCommand::class, SecurityLogCommand::class, SendEventsCommand::class, VersionJsonCommand::class]);
        }
        if (config('eduksx.schedule', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                // Schalter gehören in den Befehl: ['--prune' => true] wird im Zeitplan zu --prune='1' und bricht ab (#401)
                $schedule->command('eduksx:debug --expire')->everyMinute()->name('eduksx-debug-expire')->withoutOverlapping();
                $schedule->call(fn () => EmergencyAccess::expire())->everyMinute()->name('eduksx-emergency-expire')->withoutOverlapping();
                // Notfallzugriff im neuen Rollenmodell (#316): nur mit Tabelle
                if (rescue(fn (): bool => EmergencyGrants::installed(), false, false)) {
                    $schedule->call(fn () => EmergencyGrants::expire())->everyMinute()->name('eduksx-emergency-grants-expire')->withoutOverlapping();
                    $schedule->call(fn () => EmergencyGrants::escalate())->dailyAt('07:45')->name('eduksx-emergency-grants-escalate');
                    $schedule->call(fn () => EmergencyGrants::prune())->dailyAt('02:45')->name('eduksx-emergency-grants-prune');
                }
                $schedule->call(fn () => Schema::hasTable(FederatedSessions::TABLE) ? FederatedSessions::prune() : 0)->hourlyAt(35)->name('eduksx-federation-logout-prune');
                $schedule->call(fn () => IdentityLinks::pruneIdentities() + LinkRequests::prune())->dailyAt('02:55')->name('eduksx-federation-identity-blocks-prune');
                $schedule->command('eduksx:sicherheitsprotokoll --prune')->dailyAt('02:10')->name('eduksx-security-checkpoint');
                $schedule->call(fn () => SignInEnvironment::prune())->dailyAt('02:58')->name('eduksx-sign-in-environment-prune');
                $schedule->command('eduksx:protokollpaket --prune')->dailyAt('02:20')->name('eduksx-log-package-prune');
                if (ServiceResponsibles::enabled()) {
                    $schedule->call(fn () => ServiceResponsibles::run())->dailyAt('04:20')->name('eduksx-service-responsibles')->withoutOverlapping();
                }
                $schedule->call(fn () => ServiceResponsibles::prune())->dailyAt('02:50')->name('eduksx-service-proposals-prune');
                $schedule->call(fn () => RestRegister::shorten())->dailyAt('02:57')->name('eduksx-rest-register-shorten')->withoutOverlapping();
                $schedule->call(fn () => ServiceAccessLog::prune())->dailyAt('02:52')->name('eduksx-service-access-prune');
                $schedule->call(fn () => CacheTable::prune())->dailyAt('02:35')->name('eduksx-cache-prune');   // nur mit Zwischenspeicher in der Datenbank (#525)
                $schedule->command('eduksx:mailprotokoll --prune')->dailyAt('02:30')->name('eduksx-mail-log-prune');
                $schedule->command('eduksx:sicherungen --prune')->hourlyAt(50)->name('eduksx-backups-prune')->withoutOverlapping();
                if (RetentionRun::enabled()) {
                    $schedule->command('eduksx:loeschlauf')->dailyAt('03:10')->name('eduksx-retention')->withoutOverlapping();
                }
                if (EventOutbox::enabled()) {
                    $schedule->command('eduksx:ereignisse-senden')->everyMinute()->name('eduksx-outbox')->withoutOverlapping(5);
                }
                $schedule->call(fn () => EventOutbox::installed() ? EventOutbox::prune() : 0)->dailyAt('02:48')->name('eduksx-outbox-prune');   // auch ausgeschaltet
                if (config('eduksx.archive_offers.enabled', false)) {
                    $schedule->command('eduksx:archivangebote')->dailyAt('07:30')->name('eduksx-archive-offers');
                }
                if (AccessState::enabled() && AccessState::ident() && IdentAccessClient::configured()) {
                    $schedule->command('eduksx:zugriffsstand')->everyMinute()->name('eduksx-access-state')->withoutOverlapping(2);
                    $schedule->command('eduksx:zugriffsstand --voll')->dailyAt('03:40')->name('eduksx-access-state-full');
                    $schedule->call(fn () => AccessOrigin::prune())->hourlyAt(6)->name('eduksx-access-origin-prune');
                }
                if (IdentReconciliation::enabled()) {
                    // Bestandsabgleich (#310): prüft alle 15 Minuten, ob er fällig ist (Startzeit je Instanz, BA4/BA13)
                    $schedule->command('eduksx:bestandsabgleich --falls-faellig')->everyFifteenMinutes()->name('eduksx-ident-reconciliation')->withoutOverlapping(120);
                }
                if (Federation::enabled() || rescue(fn (): bool => AuthMode::installed(), false, false)) {   // auch ohne Anbieter: nach dem Notausgang (#645)
                    $schedule->command('eduksx:anmeldemodus --prune')->dailyAt('02:40')->name('eduksx-auth-mode-prune');
                }
                if (Federation::enabled()) {
                    $schedule->call(fn () => IdentClaims::prune())->hourlyAt(5)->name('eduksx-ident-claims-prune');
                    $schedule->command('eduksx:anmeldemodus --erinnern')->dailyAt('07:40')->name('eduksx-auth-mode-reminder');
                    $schedule->command('eduksx:passkey-durchsetzung --nachfuehren')->hourlyAt(35)->name('eduksx-passkey-enforcement');
                }
                if (AccessState::enabled()) {   // auch ohne lokalen Betrieb: Verfall, Löschen und ruhende Zuweisungen (E108)
                    $schedule->call(fn () => PlatformRelease::prune())->hourlyAt(20)->name('eduksx-platform-cutover-prune');
                    $schedule->command('eduksx:zuweisungen-pruefen')->dailyAt('04:10')->name('eduksx-assignment-review')->withoutOverlapping();
                }
                if (rescue(fn (): bool => IdempotencyKeys::installed(), false, false)) {
                    $schedule->call(fn () => IdempotencyKeys::prune())->everyTenMinutes()->name('eduksx-idempotency-prune');
                }
                if (GuestAccess::enabled()) {
                    $schedule->call(fn () => GuestAccess::purge())->dailyAt('03:50')->name('eduksx-guest-access-prune');
                }
                // eingeschränkte Bearbeitung (E84): nur mit Tabelle; fällige Überprüfungen melden, offene Anträge verfallen lassen
                if (rescue(fn (): bool => ProcessingRestrictions::installed(), false, false)) {
                    $schedule->call(fn () => ProcessingRestrictions::reviewsDue())->dailyAt('07:35')->name('eduksx-processing-reviews');
                    $schedule->call(fn () => ProcessingRestrictions::expire())->dailyAt('03:55')->name('eduksx-processing-expire');
                }
                // Auskunft zu zweit (RO16 PP6, Auflage G3): Vorgänge nach 24 Stunden löschen
                if (rescue(fn (): bool => Schema::hasTable(PlatformAudit::REQUESTS), false, false)) {
                    $schedule->call(fn () => PlatformAudit::prune() + AuditSuccession::prune())->hourlyAt(25)->name('eduksx-platform-audit-requests');
                }
                // Einladung und Registrierung (#354): Verfall und Aufräumen, nur mit Tabelle (RG6)
                if (AccountRequests::installed()) {
                    $schedule->command('eduksx:kontoanfragen --prune')->hourlyAt(15)->name('eduksx-account-requests')->withoutOverlapping();
                }
                // Zweiten Faktor zurücksetzen (#95): Verfall und Aufräumen, nur mit Tabelle
                if (rescue(fn (): bool => AccountManagement::installed(), false, false)) {
                    $schedule->call(function (): void {
                        AccountManagement::expireOverdue();
                        AccountManagement::prune();
                    })->everyTenMinutes()->name('eduksx-account-factor-resets');
                }
                // Passkey-Pflicht für lokale Konten (#424): Fristen, Ausnahmen, Aufräumen; nur mit Tabellen und Anschluss des Moduls
                if ($this->app->bound(PasskeyAccounts::class) && rescue(fn (): bool => PasskeyRequirement::installed(), false, false)) {
                    $schedule->command('eduksx:passkey-pflicht --nachfuehren')->dailyAt('03:30')->name('eduksx-passkey-requirement')->withoutOverlapping();
                }
                // Gesuche um Auskunft (#681): Verfall und Aufräumen, nur mit Tabelle
                if (rescue(fn (): bool => DisclosureRequests::installed(), false, false)) {
                    $schedule->call(fn () => DisclosureRequests::prune())->hourlyAt(45)->name('eduksx-disclosure-requests')->withoutOverlapping();
                }
                // Wartefrist einer neuen Adresse aus Ident (#686)
                if (rescue(fn (): bool => ProfileRefresh::installed(), false, false)) {
                    $schedule->call(fn () => ProfileRefresh::prune())->dailyAt('03:50')->name('eduksx-profile-refresh')->withoutOverlapping();
                }
                // Vergessene Passwörter von Lernenden (#677): Zusammenfassung und Aufräumen
                if ($this->app->bound(PasskeyAccounts::class) && rescue(fn (): bool => StudentPasswords::installed(), false, false)) {
                    $schedule->call(fn () => $this->app->make(StudentPasswords::class)->maintain())->dailyAt('03:40')->name('eduksx-student-passwords')->withoutOverlapping();
                }
                if (RoleRequests::roles() !== []) {
                    $schedule->command('eduksx:rollenantraege --prune')->hourly()->name('eduksx-role-requests');
                }
            });
        }

        // Sperr- und Sicherheitsversionsstand (#148, E52): Meldungen von Ident übernehmen, wenn der Baustein ein ist
        if (AccessState::enabled()) {
            Event::listen('eduksx:'.AccessState::EVENT, function (PlatformEventReceived $event): void {
                $result = AccessState::applyEvent($event->data);
                $organizationId = ($event->data['context'] ?? null) === 'platform' ? AccessState::PLATFORM : ($event->data['organization_id'] ?? null);
                // Lücke, nicht lesbar oder neue Freigabe: nach der Antwort sofort abgleichen, nicht erst mit dem nächsten Lauf
                $configured = $result === AccessState::APPLIED && in_array(AccessState::CONFIGURATION, array_column((array) ($event->data['changes'] ?? []), 'kind'), true);
                if (($configured || in_array($result, [AccessState::GAP, AccessState::INVALID], true)) && is_string($organizationId) && IdentAccessClient::configured()) {
                    $this->app->terminating(fn () => AccessState::sync($organizationId));
                }
            });
        }

        // Sperrstand bereinigen (E57): Einträge gelöschter Konten und Organisationen zur Löschung vormerken
        if (AccessState::enabled()) {
            Event::listen('eduksx:ident.user.deleted', function (PlatformEventReceived $event): void {
                if (is_string($event->data['subject'] ?? null)) {
                    AccessState::forgetAccount($event->data['subject']);
                }
            });
            Event::listen('eduksx:ident.organization.deleted', function (PlatformEventReceived $event): void {
                if (is_string($event->data['organization_id'] ?? null) && ! IdentTransitions::returned($event->data['organization_id'])) {   // zurückgekehrt: Die Schule entscheidet (AU4)
                    AccessState::forgetOrganization($event->data['organization_id']);
                }
            });
        }

        // Lokale Zuweisungen neben Ident (E108, #442): Verknüpfen lässt sie ruhen, Lösen weckt sie nicht und behält Sperren
        Event::listen(IdentityLinkChanged::class, function (IdentityLinkChanged $event): void {
            $issuer = IdentAccounts::issuer();   // null: Anbieter schon entfernt; Sperren behalten wir auch dann
            if (! AccessState::enabled() || ! IdentAccounts::isIdentIssuer($event->issuer)
                || (! $event->linked && Federation::accounts()?->find($event->accountId) === null)) {   // Konto gelöscht: nichts aufbewahren
                return;
            }
            if (($issuer !== null || IdentAccounts::misconfigured()) && AccessState::connected()) {
                DormantAssignments::restAccount($event->accountId);
                if ($event->linked) {
                    RestRegister::record(RestRegister::LINKED, $event->accountId);
                }
            }
            if (! $event->linked) {
                // bleibt eine andere Verknüpfung zum selben Aussteller (#453, Bestand), ist das Konto weiter verknüpft
                RestRegister::recordAfterCommit(RestRegister::UNLINKED, $event->accountId, fn (): bool => ! IdentityLinks::linkedTo($event->issuer, $event->accountId));
            }
            if (! $event->linked && Schema::hasTable('access_state_entries')) {
                AccessState::keepLocks($event->subject, $event->accountId);
            }
        });
        Event::listen(AuthModeChanged::class, function (): void {
            if (AccessState::enabled() && AccessState::connected()) {
                DormantAssignments::run();
                ServicePlatformRoles::run();
            }
            PlatformRelease::clear();   // nach dem Wechsel gilt keine Bestätigung und keine Freigabe mehr (PE3 b)
        });
        // Weg zu Ident (Architektur KONZEPT-ROLLEN §8p PE2, PE3; #563)
        Passkeys::heldUsing(LocalExit::blocksLocal(...));   // Notausgang (AU4, #645)
        AuthMode::returnedUsing(IdentReturn::standing(...));
        AuthMode::switchCheckUsing(function (string $mode): ?string {
            // Ausfall von Ident (KONZEPT-ANMELDUNG AU4; #632)
            if ($mode === 'local') {
                return IdentReturn::available() ? (IdentTransitions::led() !== [] ? 'organization_led' : null) : (LocalExit::concerns() ? 'exit_on_server' : null);
            }
            if ($mode === 'federated' && IdentTransitions::returns() !== []) {
                return 'organization_returned';
            }
            if (! PlatformRelease::applies()) {
                return null;
            }
            AccessState::hold(AccessState::PLATFORM, AccessState::IDENT);   // ein Entzug zur selben Zeit kommt vorher oder nachher
            $refusal = PlatformRelease::refusal($mode) ?? (ServicePlatformRoles::unannounced() > 0 ? PlatformRelease::SERVICES_UNANNOUNCED : null);
            if ($refusal === null) {
                PlatformRelease::clear();   // verbraucht, zusammen mit dem Wechsel (PE3 b)
            }

            return $refusal;
        });
        LoginReturn::operatorClaimUsing(IdentClaims::namesOperator(...));
        IdentityLinks::operatorCheckUsing(fn (string $accountId): bool => AccessState::enabled() && AccessState::beside() && PlatformAssignments::operatesLocally($accountId));
        Event::listen(IdentityLinkChanged::class, fn (IdentityLinkChanged $event) => PlatformRelease::forget($event->accountId));
        AuthMode::linkedPausedUsing(fn (): bool => AccessState::enabled() && Schema::hasTable('access_states') && AccessState::awaitingCount() > 0);
        AuthMode::functionalRolesUsing(fn (string $accountId): bool => LocalStanding::onlyFunctionalRoles($accountId),
            fn (string $accountId): bool => LocalStanding::externalWithRole($accountId));

        // Löschregister (B3, #276): Konten, die Ident endgültig gelöscht hat, dürfen mit keiner Sicherung zurückkommen
        // immer angemeldet: ohne Schlüssel warnt record() im Protokoll, statt die Löschung still zu übergehen
        Event::listen('eduksx:ident.user.deleted', function (PlatformEventReceived $event): void {
            if (is_string($event->data['subject'] ?? null) && $event->data['subject'] !== '' && ! IdentAccountEvents::keeps($event->data['subject'])) {
                ErasureRegister::record('account', $event->data['subject'], 'source');
            }
        });

        // Wächter über das Löschregister (#653): Zeitplan und Warteschlange warten, bis es angewendet ist. Erst beim Start von
        // schedule:run, dann stehen auch die Läufe des Moduls fest
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            // im Dauerlauf fragt die Warteschlange selbst (Looping), mit --once nicht
            if ($event->command === 'queue:work' && $event->input->hasParameterOption('--once') && config('eduksx.erasure_guard.queue', false) !== true && ! ErasureGuard::applied()) {
                throw new \RuntimeException(ErasureGuard::MESSAGES[ErasureGuard::status()]);
            }
            if ($event->command === 'schedule:run') {
                foreach ($this->app->make(Schedule::class)->events() as $task) {
                    $task->when(fn (): bool => ErasureGuard::allows($task));
                }
            }
        });
        Event::listen(Looping::class, fn (): ?false => config('eduksx.erasure_guard.queue', false) === true || ErasureGuard::applied() ? null : false);

        // Konten aus Ident (#184): Sperre, Löschung und gelöschte Organisation an das Kontomodell des Moduls
        if (IdentAccountEvents::enabled()) {
            IdentAccountEvents::listen();
        }

        // Ruheregister (Rollenkonzept F108 n, #442): prüfen vor dem Zurückspielen, danach anwenden, vor dem Pflichtlauf
        // auch ohne Ident: Das Ruhen überdauert das Ausschalten (MX6)
        if (AccessState::enabled()) {
            BackupRestore::before('rest_register', fn (CarbonImmutable $createdAt): ?string => RestRegister::refusal($createdAt));
            BackupRestore::after('eduksx-rest-register', function (): void {
                RestRegister::restored();
            });
        }

        // Verantwortliche Personen der Servicekonten nach dem Zurückspielen prüfen, nach dem Ruheregister (MX15)
        if (ServiceResponsibles::enabled()) {
            BackupRestore::after('eduksx-service-responsibles', function (): void {
                ServiceResponsibles::run(true);
            });
            Event::listen(RestRegisterReleased::class, function (RestRegisterReleased $event): void {
                ServiceResponsibles::run($event->restored);   // solange lokale Zuweisungen gesperrt sind, ist der Zugang unbekannt
            });
        }

        // Bestandsabgleich (#310): Vermerke eines gelöschten Kontos entfernen (C1), Pflichtlauf nach dem Zurückspielen
        // (§4.2, nach dem Löschregister), Kennzahlen ohne Personendaten für /metrics
        SecurityLog::forgetting(function (string $accountId): int {
            IdentReconciliation::forgetConfirmation($accountId);

            return IdentReconciliation::forgetAccount($accountId);
        }, 'ident-reconciliation');
        if (IdentReconciliation::enabled()) {
            BackupRestore::after('eduksx-ident-reconciliation', fn () => IdentReconciliation::markRestored());
            Metrics::gauge('ident_reconciliation_last_success', 'Bestandsabgleich: letzter erfolgreicher Lauf (Unix-Zeit, 0 = keiner)', fn () => IdentReconciliation::lastSuccess()?->getTimestamp() ?? 0);
            Metrics::gauge('ident_reconciliation_held_since', 'Bestandsabgleich: Notbremse hält seit (Unix-Zeit, 0 = nicht)', fn () => IdentReconciliation::heldSince()?->getTimestamp() ?? 0);
            foreach (['unknown', 'removed', 'unassigned', 'unconfirmed'] as $kind) {
                Metrics::gauge('ident_reconciliation_marks_'.$kind, 'Bestandsabgleich: offene Vermerke '.$kind, fn () => IdentReconciliation::counts()[$kind]);
            }
        }

        Metrics::gauge('emergency_unnoticed', 'Notfallkonten: Zeitpunkte der letzten 30 Tage, an denen Sicherheitsprotokoll und Meldung zugleich ausfielen', fn () => count(FederationEmergencyAccess::unnoticed()));

        // gespeicherte Antworten einer gelöschten Organisation sofort löschen (#655)
        Event::listen('eduksx:ident.organization.deleted', function (PlatformEventReceived $event): void {
            $id = $event->data['organization_id'] ?? null;
            if (is_string($id) && ! IdentTransitions::returned($id) && IdempotencyKeys::installed()) {
                IdempotencyKeys::forgetOrganization($id);
            }
        });

        // Zugänge ohne Konto einer gelöschten Organisation sofort löschen (#149)
        if (GuestAccess::enabled()) {
            Event::listen('eduksx:ident.organization.deleted', function (PlatformEventReceived $event): void {
                if (is_string($event->data['organization_id'] ?? null) && ! IdentTransitions::returned($event->data['organization_id'])) {   // zurückgekehrt: Die Schule entscheidet (AU4)
                    GuestAccess::forgetOrganization($event->data['organization_id']);
                }
            });
        }

        // Mail-Protokoll ohne Inhalt (#53): schreibt nur, wenn die Tabelle angelegt ist
        if (config('eduksx.mail_log.enabled', true)) {
            Event::listen(fn (MessageSent $event) => MailLog::sent($event));
            Event::listen(fn (JobFailed $event) => MailLog::failed($event));
        }

        // E-Mail-Versand (#85): Verbindungen erst übernehmen, wenn Mail gebraucht wird (nie beim Start, config:cache)
        $this->callAfterResolving('mail.manager', function (MailManager $manager): void {
            $manager->extend('eduksx', function (array $config): ConnectionTransport {
                $connection = MailConnection::query()->find((string) ($config['connection'] ?? ''));
                if (! $connection instanceof MailConnection) {
                    throw new \InvalidArgumentException('Verbindung für den E-Mail-Versand nicht gefunden.');
                }

                return ConnectionTransport::for($connection, $this->app->make(LoggerInterface::class));
            });
            MailConnections::apply();
        });

        $this->applyCorsDefaults();

        $module = config('eduksx.module');
        if (is_string($module) && $module !== '') {
            Module::assertValid($module);
        }

        $this->app->make('router')->aliasMiddleware('eduksx.service-token', AuthenticateServiceToken::class);
        $this->app->make('router')->aliasMiddleware('eduksx.idempotency', HandleIdempotency::class);
        $this->app->make('router')->aliasMiddleware('eduksx.mcp', GuardMcpServer::class);
        $this->app->make('router')->aliasMiddleware('eduksx.organization', ScopeToOrganization::class);
        // nach Anmeldung, Claim von Ident und Token eines Dienstes, vor den Modellen aus der Adresse (#566); nur wenn das Modul den
        // Datenbankkontext eingerichtet hat, sonst bleibt die Reihenfolge, wie sie ist
        $this->app->booted(function (): void {
            if (! RowSecurity::configured()) {
                return;
            }
            $this->callAfterResolving(Kernel::class, function (Kernel $kernel): void {
                if (! $kernel instanceof HttpKernel) {
                    return;
                }
                $kernel->addToMiddlewarePriorityBefore(SubstituteBindings::class, ScopeToOrganization::class);
                foreach ([EndFederatedSession::class, SessionTimeout::class, ResolveIdentClaims::class, AuthenticateServiceToken::class] as $before) {
                    $kernel->addToMiddlewarePriorityBefore(ScopeToOrganization::class, $before);
                }
            });
        });
        $this->app->make('router')->aliasMiddleware('eduksx.step-up', EnsureRecentTwoFactor::class);
        $this->app->make('router')->aliasMiddleware('eduksx.throttle', ThrottleFunction::class);
        $this->app->make('router')->aliasMiddleware('eduksx.admin-page', EnsureAdminPage::class);
        $this->app->make('router')->aliasMiddleware('eduksx.api-console', SecureApiConsole::class);
        $this->app->make('router')->aliasMiddleware('eduksx.ident-claims', ResolveIdentClaims::class);
        $this->app->make('router')->aliasMiddleware('eduksx.federation.session', EndFederatedSession::class);
        if (FederatedSessions::enabled()) {
            // Abmeldung vom Anbieter (#415): erst nach dem Start aller Anbieter, weil der Kernel seine Gruppen sonst überschreibt
            $this->app->booted(function (): void {
                $this->app->make('router')->pushMiddlewareToGroup('web', EndFederatedSession::class);
            });
        }

        // angemeldete Seiten nicht im Browser aufbewahren (#656): zuäusserst in der Gruppe, damit auch Fehlerseiten sie tragen
        $this->app->booted(function (): void {
            if (config('eduksx.security_headers.no_store_when_authenticated', true)) {
                $this->app->make('router')->prependMiddlewareToGroup('web', NoStoreWhenAuthenticated::class);
            }
        });

        $kernel = $this->app->make(Kernel::class);
        if (method_exists($kernel, 'prependMiddleware')) {   // @phpstan-ignore function.alreadyNarrowedType (Kernel-Vertrag kennt die Methode nicht)
            $kernel->prependMiddleware(AssignRequestId::class);
            $kernel->pushMiddleware(SecurityHeaders::class);
            $kernel->pushMiddleware(CountRequests::class);
            $kernel->pushMiddleware(RequireAppliedErasureRegister::class);   // #653, nach den Kopfzeilen: Auch die 503 trägt sie
            // S6: ausserhalb der Produktion immer noindex; in der Produktion nur mit eingeschaltetem Helfer (#209)
            if (SearchIndex::active() || ! Module::isProduction()) {
                $kernel->pushMiddleware(SearchIndexHeaders::class);
            }
        }

        RateLimiter::for('api', function (Request $request) {
            $limit = Limit::perMinute((int) config('eduksx.rate_limit.api', 120));
            $token = $request->bearerToken();

            // IP-Adresse nie im Klartext oder als einfacher Hash im Cache (#309)
            return $token !== null ? $limit->by('token:'.hash('sha256', $token)) : $limit->by('ip:'.PseudonymousKey::of('eduksx-api', (string) $request->ip()));
        });
        RateLimiter::for('eduksx-events', fn (Request $request) => Limit::perMinute((int) config('eduksx.events.rate_limit', 600))
            ->by('ip:'.PseudonymousKey::of('eduksx-events', (string) $request->ip())));
        // statt «throttle:N,1» (Laravel: einfacher SHA-1 über Domain und IP): Anmeldung über Ident und /metrics (#309)
        $person = fn (Request $request, string $purpose): string => ($user = $request->user()) instanceof Authenticatable
            ? 'user:'.PseudonymousKey::of($purpose, (string) $user->getAuthIdentifier())
            : 'ip:'.PseudonymousKey::of($purpose, (string) $request->ip());
        RateLimiter::for('eduksx-federation', fn (Request $request) => Limit::perMinute(20)->by($person($request, 'eduksx-federation')));
        RateLimiter::for('eduksx-federation-link', fn (Request $request) => Limit::perMinute(10)->by($person($request, 'eduksx-federation-link')));
        RateLimiter::for('eduksx-manifest', fn (Request $request) => Limit::perMinute(60)->by('ip:'.PseudonymousKey::of('eduksx-manifest', (string) $request->ip())));   // PD10
        RateLimiter::for('eduksx-metrics', fn (Request $request) => Limit::perMinute(60)->by('ip:'.PseudonymousKey::of('eduksx-metrics', (string) $request->ip())));

        // Anmeldungen zählen (nur mit EDUKSX_METRICS_TOKEN); gezählt wird das Ergebnis, nie die Person
        Event::listen(Login::class, fn () => Metrics::login('ok'));
        Event::listen(Failed::class, fn () => Metrics::login('failed'));

        // eine Bestätigung mit zweitem Faktor gilt nur für das Konto, das sie abgegeben hat (#435)
        Event::listen(Login::class, function (Login $event): void {
            StepUp::loggedIn(request(), (string) $event->user->getAuthIdentifier());
        });
        Event::listen([Logout::class, CurrentDeviceLogout::class], function (): void {
            if (request()->hasSession()) {
                StepUp::forget(request());
            }
        });

        $this->registerRoutes();
    }

    /** Steckbrief und /health (S5) mit Modulschlüssel; Empfang S4, sobald ein Schlüssel gesetzt ist. */
    private function registerRoutes(): void
    {
        AdminPages::assertConfigured();   // auch mit zwischengespeicherten Routen: kein Start ohne Recht (ADS2, #600)
        ServiceAccounts::assertConfigured();   // falsche Aliase fallen beim Start auf, nicht erst beim Speichern (#301)
        if ($this->app->routesAreCached()) {
            return;
        }
        $module = config('eduksx.module');
        if (is_string($module) && $module !== '') {
            if (config('eduksx.routes.manifest', true)) {
                Route::get('/.well-known/eduksx-module.json', fn (Request $request) => Manifest::response($request))->middleware('throttle:eduksx-manifest')->name('eduksx.manifest');
            }
            if (config('eduksx.routes.health', true)) {
                Route::get('/health', fn () => Health::response())->name('eduksx.health');
            }
            if (config('eduksx.routes.metrics', true)) {
                // ohne Sitzung und Cookies; 404, solange kein EDUKSX_METRICS_TOKEN gesetzt ist (#161)
                Route::get('/metrics', fn (Request $request) => Metrics::response($request))->middleware('throttle:eduksx-metrics')->name('eduksx.metrics');
            }
        }
        if (SearchIndex::active()) {
            SearchIndex::assertConfigured();   // falsche Pfade fallen beim Start auf, nicht erst in der Produktion
            // ohne Sitzung und Cookies; sitemap.xml nur in der Produktion und nur mit öffentlichen Seiten (#209)
            Route::get('/robots.txt', fn () => response(SearchIndex::robots(), 200, ['Content-Type' => 'text/plain; charset=UTF-8']))->name('eduksx.robots');
            Route::get('/sitemap.xml', function () {
                $xml = SearchIndex::sitemapXml();
                abort_if($xml === null, 404);

                return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
            })->name('eduksx.sitemap');
        }
        if (Federation::enabled()) {
            Route::middleware((array) config('eduksx.federation.middleware', ['web']))->prefix(Federation::prefix())->name('eduksx.federation.')
                ->where(['provider' => '[a-z][a-z0-9]{1,30}'])->group(function (): void {
                    // vor {provider}, damit «verknuepfen», «konto» und «abmelden» nicht als Anbieter gelten
                    Route::post('abmelden', [FederationController::class, 'logout'])->middleware('throttle:eduksx-federation')->name('logout');
                    Route::get('verknuepfen', [FederationLinkController::class, 'show'])->name('link');
                    Route::post('verknuepfen', [FederationLinkController::class, 'confirm'])->middleware('throttle:eduksx-federation-link')->name('link.confirm');
                    Route::post('verknuepfen/passkey', [FederationLinkController::class, 'passkey'])->middleware('throttle:eduksx-federation-link')->block()->name('link.passkey');
                    Route::post('verknuepfen/passkey/optionen', [FederationLinkController::class, 'passkeyOptions'])->middleware('throttle:eduksx-federation-link')->block()->name('link.passkey.options');
                    Route::post('verknuepfen/abbrechen', [FederationLinkController::class, 'cancel'])->middleware('throttle:eduksx-federation-link')->name('link.cancel');
                    Route::post('verknuepfen/anfrage', [FederationLinkController::class, 'request'])->middleware('throttle:eduksx-federation-link')->name('link.request');
                    Route::get('konto', [FederationAccountController::class, 'show'])->name('account');
                    Route::post('konto', [FederationAccountController::class, 'confirm'])->middleware('throttle:eduksx-federation-link')->name('account.confirm');
                    Route::post('konto/abbrechen', [FederationAccountController::class, 'cancel'])->middleware('throttle:eduksx-federation-link')->name('account.cancel');
                    Route::post('konto/verknuepfen', [FederationAccountController::class, 'link'])->middleware('throttle:eduksx-federation-link')->name('account.link');
                    Route::get('konto/angelegt', [FederationAccountController::class, 'created'])->name('account.created');
                    Route::get('konto/angaben', [FederationProfileController::class, 'show'])->name('profile');
                    Route::post('konto/angaben', [FederationProfileController::class, 'accept'])->middleware('throttle:eduksx-federation-link')->block()->name('profile.accept');
                    Route::post('konto/angaben/spaeter', [FederationProfileController::class, 'later'])->middleware('throttle:eduksx-federation-link')->name('profile.later');
                    Route::post('konto/angaben/neu', [FederationProfileController::class, 'start'])->middleware('throttle:eduksx-federation-link')->name('profile.start');
                    Route::get('{provider}', [FederationController::class, 'redirect'])->middleware('throttle:eduksx-federation')->name('redirect');
                    Route::get('{provider}/rueck', [FederationController::class, 'callback'])->middleware('throttle:eduksx-federation')->name('callback');
                    Route::get('{provider}/bestaetigen', [FederationController::class, 'stepUp'])->middleware('throttle:eduksx-federation-link')->name('step-up');
                });
        }
        if (FederatedSessions::enabled()) {
            // ohne Sitzung, Cookie und CSRF: Der Aufruf kommt vom Anbieter und weist sich mit der Signatur aus (#415)
            Route::post(Federation::prefix().'/{provider}/abmeldung', BackChannelLogoutController::class)
                ->where('provider', '[a-z][a-z0-9]{1,30}')->name('eduksx.federation.backchannel-logout');
        }
        if (config('eduksx.access_admin.enabled', false) === true) {
            // die Rechte prüft jede Seite selbst (AccessAdmin); die Middleware des Moduls sorgt für die Anmeldung
            Route::middleware((array) config('eduksx.access_admin.middleware', ['web', 'auth']))
                ->prefix(trim((string) config('eduksx.access_admin.path', 'rechte'), '/'))->name('eduksx.access.')
                ->where(['id' => '[0-9a-fA-F-]{36}', 'step' => '[a-z]+(-[a-z]+)*', 'key' => 'org\\.[a-z0-9_.]{1,116}'])->group(function (): void {
                    Route::get('/', [AccessAdminController::class, 'index'])->name('index');
                    Route::get('zuordnung', [AccessAdminController::class, 'mapping'])->name('mapping');
                    Route::post('zuordnung', [AccessAdminController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-mapping,30')->name('mapping.store');
                    Route::post('zuordnung/zuruecksetzen', [AccessAdminController::class, 'reset'])->middleware('eduksx.throttle:eduksx-access-mapping,30')->name('mapping.reset');
                    Route::get('zuordnung/{id}', [AccessAdminController::class, 'show'])->name('version');
                    Route::post('zuordnung/{id}/{step}', [AccessAdminController::class, 'step'])->middleware('eduksx.throttle:eduksx-access-mapping,30')->name('version.step');
                    Route::get('zuweisungen', [AccessAssignmentsController::class, 'index'])->name('assignments');
                    Route::post('zuweisungen', [AccessAssignmentsController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-assignments,30')->name('assignments.store');
                    Route::post('zuweisungen/konto', [AccessAssignmentsController::class, 'account'])->middleware('eduksx.throttle:eduksx-access-assignments,30')->name('assignments.account');
                    Route::post('zuweisungen/konto/{step}', [AccessAssignmentsController::class, 'lock'])->middleware('eduksx.throttle:eduksx-access-assignments,30')->name('assignments.lock');
                    Route::post('zuweisungen/{id}/{step}', [AccessAssignmentsController::class, 'step'])->middleware('eduksx.throttle:eduksx-access-assignments,30')->name('assignment.step');
                    Route::post('export', [AccessAdminController::class, 'export'])->middleware('eduksx.throttle:eduksx-access-export,30')->name('export');
                    Route::get('ueberpruefung', [AccessReviewsController::class, 'index'])->name('reviews');
                    Route::post('ueberpruefung/{id}', [AccessReviewsController::class, 'confirm'])->middleware('eduksx.throttle:eduksx-access-review,30')->name('review.confirm');
                    Route::get('inspektor', [AccessInspectorController::class, 'index'])->name('inspector');
                    Route::post('inspektor', [AccessInspectorController::class, 'explain'])->middleware('eduksx.throttle:eduksx-access-inspector,30')->name('inspector.explain');
                    Route::get('protokoll', [AccessAuditController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-audit,60')->name('audit');
                    Route::post('protokoll/zweck', [AccessAuditController::class, 'purpose'])->middleware('eduksx.throttle:eduksx-access-audit,60')->name('audit.purpose');
                    Route::get('protokoll/dienste', [AccessAuditController::class, 'services'])->middleware('eduksx.throttle:eduksx-access-audit,60')->name('audit.services');
                    Route::post('protokoll/datensatz', [AccessAuditController::class, 'record'])->middleware('eduksx.throttle:eduksx-access-audit-disclosure,30')->name('audit.record');
                    Route::post('protokoll/auskunft', [AccessAuditController::class, 'disclose'])->middleware('eduksx.throttle:eduksx-access-audit-disclosure,30')->name('audit.disclose');
                    Route::post('protokoll/export', [AccessAuditController::class, 'export'])->middleware('eduksx.throttle:eduksx-access-audit-export,30')->name('audit.export');
                    Route::get('protokoll/halt', [AccessHoldsController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-holds,60')->name('holds');
                    Route::post('protokoll/halt', [AccessHoldsController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-holds-change,30')->name('holds.store');
                    Route::post('protokoll/halt/{id}/{step}', [AccessHoldsController::class, 'decide'])->middleware('eduksx.throttle:eduksx-access-holds-change,30')->name('hold.decide');
                    Route::get('schulpraesidium', [AccessAuthorityController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-authority,60')->name('authority');
                    Route::post('schulpraesidium/entsperren', [AccessAuthorityController::class, 'unlock'])->middleware('eduksx.throttle:eduksx-access-authority-unlock,10')->name('authority.unlock');
                    Route::post('schulpraesidium/{step}/{id}', [AccessAuthorityController::class, 'confirm'])->middleware('eduksx.throttle:eduksx-access-authority-change,30')->name('authority.confirm');
                    Route::get('plattform', [AccessPlatformController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-platform,60')->name('platform');
                    Route::post('plattform', [AccessPlatformController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-platform-change,30')->name('platform.store');
                    Route::post('plattform/ident', [AccessPlatformController::class, 'confirmIdent'])->middleware('eduksx.throttle:eduksx-access-platform-change,30')->name('platform.ident');
                    Route::post('plattform/fachlich', [AccessPlatformController::class, 'grant'])->middleware('eduksx.throttle:eduksx-access-platform-change,30')->name('platform.grant');
                    Route::post('plattform/vorschlag/{id}/{step}', [AccessPlatformController::class, 'proposal'])->middleware('eduksx.throttle:eduksx-access-platform-proposal,30')->name('platform.proposal');
                    Route::post('plattform/{id}/{step}', [AccessPlatformController::class, 'step'])->middleware('eduksx.throttle:eduksx-access-platform-change,30')->name('platform.step');
                    Route::get('rollen-vergeben', [AccessModuleRolesController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-module-roles,60')->name('module-roles');
                    Route::post('rollen-vergeben', [AccessModuleRolesController::class, 'search'])->middleware('eduksx.throttle:eduksx-access-module-roles,60')->name('module-roles.search');
                    Route::post('rollen-vergeben/{step}', [AccessModuleRolesController::class, 'step'])->middleware('eduksx.throttle:eduksx-access-module-roles-change,30')->name('module-roles.step');
                    Route::get('vorschlaege', [AccessProposalsController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-proposals,60')->name('proposals');
                    Route::post('vorschlaege/{id}/{step}', [AccessProposalsController::class, 'decide'])->middleware('eduksx.throttle:eduksx-access-proposals-change,30')->name('proposal.decide');
                    Route::get('uebergabe', [AccessHandoverController::class, 'index'])->middleware('eduksx.throttle:eduksx-access-handover,60')->name('handover');
                    Route::post('uebergabe', [AccessHandoverController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-handover-change,10')->name('handover.store');
                    Route::get('rollen', [AccessRolesController::class, 'index'])->name('roles');
                    Route::post('rollen', [AccessRolesController::class, 'store'])->middleware('eduksx.throttle:eduksx-access-roles,30')->name('roles.store');
                    Route::get('rollen/{key}', [AccessRolesController::class, 'show'])->name('role');
                    Route::post('rollen/{key}/{step}', [AccessRolesController::class, 'step'])->middleware('eduksx.throttle:eduksx-access-roles,30')->name('role.step');
                });
        }
        if (AdminPages::enabled() !== []) {
            Route::middleware(AdminPages::middleware())->group(function (): void {
                foreach (AdminPages::enabled() as $page) {
                    foreach (AdminPages::steps($page) as $step) {
                        $reads = in_array($step, AdminPages::CONTENT[$page]::reading(), true);
                        Route::post(AdminPages::path($page).'/'.$step, [AdminPageStepsController::class, 'step'])->defaults('page', $page)->defaults('step', $step)
                            ->middleware(['eduksx.throttle:eduksx-admin-'.str_replace('_', '-', $page).'-step,30', 'eduksx.admin-page:'.$page, ...($reads ? [] : ['eduksx.step-up'])])
                            ->name(AdminPages::routeName($page).'.'.$step);
                    }
                    $content = isset(AdminPages::CONTENT[$page]);
                    Route::get(AdminPages::path($page), $content ? [AdminPageStepsController::class, 'show'] : [AdminPagesController::class, $page])->defaults('page', $page)
                        ->middleware(['eduksx.throttle:eduksx-admin-'.str_replace('_', '-', $page).',60', 'eduksx.admin-page:'.$page, ...($page === 'api' ? ['eduksx.api-console'] : [])])->name(AdminPages::routeName($page));
                }
                if (AdminPages::isEnabled('api')) {
                    Route::prefix(AdminPages::path('api'))->name('eduksx.admin.api.')->middleware(['eduksx.throttle:eduksx-admin-api,60', 'eduksx.admin-page:api'])->group(function (): void {
                        Route::get('swagger', [AdminPagesController::class, 'apiSwagger'])->middleware('eduksx.api-console')->name('swagger');
                        Route::get('openapi.json', [AdminPagesController::class, 'apiSpec'])->name('spec');
                        Route::get('postman.json', [AdminPagesController::class, 'apiPostman'])->name('postman');
                    });
                }
            });
        }
        if (AdminPages::publicApi()) {
            // ohne Anmeldung und nur mit öffentlichen Operationen (API D4, ADS13)
            Route::prefix('api')->name('eduksx.api.')->middleware('eduksx.throttle:eduksx-api-docs,60')->group(function (): void {
                Route::get('docs', [AdminPagesController::class, 'publicApi'])->middleware(['web', 'eduksx.api-console'])->name('docs');
                Route::get('swagger', [AdminPagesController::class, 'publicApiSwagger'])->middleware(['web', 'eduksx.api-console'])->name('swagger');
                Route::get('openapi.json', [AdminPagesController::class, 'publicApiSpec'])->name('spec');
                Route::get('postman.json', [AdminPagesController::class, 'publicApiPostman'])->name('postman');
            });
        }
        if (($public = AdminPages::publicSchemaPath()) !== null) {
            Route::get($public, [AdminPagesController::class, 'publicSchema'])->middleware(['web', 'eduksx.throttle:eduksx-admin-schema-public,30'])->name('eduksx.admin.schema.public');
        }
        if (config('eduksx.step_up.routes', false)) {
            $path = trim((string) config('eduksx.step_up.path', 'bestaetigen'), '/');
            Route::middleware((array) config('eduksx.step_up.middleware', ['web', 'auth']))->group(function () use ($path): void {
                Route::get($path, [StepUpController::class, 'show'])->name('eduksx.step-up');
                Route::post($path, [StepUpController::class, 'verify'])->middleware('eduksx.throttle:eduksx-step-up,10')->name('eduksx.step-up.verify');
            });
        }
        if (config('eduksx.mail.routes', false)) {
            $path = trim((string) config('eduksx.mail.path', 'admin/mail-connections'), '/');
            // keine stille Voreinstellung ohne Rechteprüfung (#117): Lesen und Ändern legt das Modul fest
            $read = config('eduksx.mail.middleware');
            if (! is_array($read)) {
                throw new \LogicException('eduksx.mail.routes ist eingeschaltet, aber eduksx.mail.middleware fehlt (mit Rechteprüfung, z. B. can:…).');
            }
            $write = config('eduksx.mail.middleware_write');
            $write = is_array($write) ? $write : $read;
            Route::prefix($path)->name('eduksx.mail.')->group(function () use ($read, $write): void {
                Route::get('/', [MailConnectionController::class, 'index'])->middleware($read)->name('index');
                Route::middleware($write)->group(function (): void {
                    Route::post('/', [MailConnectionController::class, 'store'])->name('store');
                    Route::put('/{connection}', [MailConnectionController::class, 'update'])->name('update');
                    Route::delete('/{connection}', [MailConnectionController::class, 'destroy'])->name('destroy');
                    Route::post('/{connection}/microsoft', [MailConnectionController::class, 'microsoft'])->middleware('eduksx.throttle:eduksx-mail-microsoft,10')->name('microsoft');
                    Route::delete('/{connection}/microsoft', [MailConnectionController::class, 'microsoftDisconnect'])->name('microsoft.disconnect');
                    Route::get('/microsoft/callback', [MailConnectionController::class, 'microsoftCallback'])->middleware('eduksx.throttle:eduksx-mail-microsoft,10')->name('microsoft.callback');
                    Route::post('/{connection}/default', [MailConnectionController::class, 'makeDefault'])->name('default');
                    Route::post('/{connection}/active', [MailConnectionController::class, 'activate'])->name('active');
                    Route::post('/{connection}/test', [MailConnectionController::class, 'test'])->middleware('eduksx.throttle:eduksx-mail-test,5')->name('test');
                });
            });
        }
        if (config('eduksx.backups.routes', false) === true) {
            $middleware = config('eduksx.backups.middleware');
            $names = is_array($middleware) ? array_map('strval', $middleware) : [];
            $checked = array_filter($names, fn (string $m): bool => str_starts_with($m, 'auth')) !== []
                && array_filter($names, fn (string $m): bool => str_starts_with($m, 'can:')) !== [];
            // [] = bewusst ohne Middleware, nur in den Tests des Core
            if (! is_array($middleware) || (! $checked && ! ($middleware === [] && $this->app->runningUnitTests()))) {
                throw new \LogicException('eduksx.backups.routes ist eingeschaltet, aber eduksx.backups.middleware fehlt oder prüft Anmeldung und Recht nicht (z. B. [\'web\', \'auth\', \'can:backups.read\']).');
            }
            Route::prefix(trim((string) config('eduksx.backups.route_path', 'admin/sicherungen'), '/'))->name('eduksx.backups.')->middleware($middleware)
                ->group(function (): void {
                    Route::get('/', [BackupController::class, 'index'])->middleware('eduksx.throttle:eduksx-backups,60')->name('index');
                });
            // Download (#280, E78): eigenes Recht und frischer zweiter Faktor; ist der Schalter aus, antworten beide 404
            $download = config('eduksx.backups.download_middleware');
            $downloadNames = is_array($download) ? array_map('strval', $download) : [];
            $downloadChecked = array_filter($downloadNames, fn (string $m): bool => str_starts_with($m, 'auth')) !== []
                && in_array('can:backups.download', $downloadNames, true)
                && in_array('eduksx.step-up', $downloadNames, true);
            // ohne Angabe gibt es keine Download-Routen (ab Werk); eine unvollständige Angabe hält den Start an
            if ($download !== null && (! is_array($download) || (! $downloadChecked && ! ($download === [] && $this->app->runningUnitTests())))) {
                throw new \LogicException('eduksx.backups.download_middleware fehlt oder prüft Anmeldung, Recht `can:backups.download` und zweiten Faktor nicht (z. B. [\'web\', \'auth\', \'can:backups.download\', \'eduksx.step-up\']).');
            }
            if (is_array($download)) {
                Route::prefix(trim((string) config('eduksx.backups.route_path', 'admin/sicherungen'), '/'))->name('eduksx.backups.')->middleware($download)
                    ->group(function (): void {
                        Route::post('{id}/download', [BackupController::class, 'requestDownload'])->whereUuid('id')->middleware('eduksx.throttle:eduksx-backups-request,5')->name('download.request');
                        Route::get('download/{token}', [BackupController::class, 'download'])->where('token', '[A-Za-z0-9_-]{43}')->middleware('eduksx.throttle:eduksx-backups-download,10')->name('download');
                    });
            }
        }
        if ((array) config('eduksx.events.keys', []) !== []) {
            Route::post((string) config('eduksx.events.path', 'api/v1/platform-events'), ReceivePlatformEvent::class)
                ->middleware('throttle:eduksx-events')->name('eduksx.events');
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $schedule->command('model:prune', ['--model' => [ReceivedEvent::class]])->daily()->name('eduksx-events-prune');
            });
        }
    }
}
