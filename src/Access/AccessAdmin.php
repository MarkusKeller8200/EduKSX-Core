<?php

namespace EduKSX\Core\Access;

use Closure;
use DateTimeImmutable;
use EduKSX\Core\Module;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Gemeinsame Rechteverwaltung für alle Module (docs/KONZEPT-ROLLEN.md «Anpassung durch die Schule», E55; Etappe 10,
 * #154): Der Core bringt die Oberfläche für Matrix und Zuordnung mit, das Modul schaltet sie ein und sagt, wer
 * handelt.
 *
 *     // config/eduksx.php: 'access_admin' => ['enabled' => true]
 *     AccessAdmin::using(fn (Request $request): ?array => $request->user() === null ? null : [
 *         'organization' => $request->user()->organization_id,
 *         'account' => (string) $request->user()->getAuthIdentifier(),
 *     ]);
 *
 * Regeln:
 *
 * - Ohne angemeldeten Kontext (`using()`), ohne lokalen Betrieb oder ohne Sicherheitsprotokoll gibt es die Seiten
 *   nicht (404).
 * - Jede Seite und jeder Schritt verlangt das passende `access.*`-Recht für die ganze Organisation; geprüft wird
 *   im Baustein ({@see RoleMappings}, {@see GrantAuthority}), nicht in der Oberfläche.
 * - Die Oberfläche zeigt Rollen, Rechte und Zuordnungen, keine Konten und keine Fachdaten. Ausnahme ist «Rollen vergeben» mit
 *   Ident ({@see ModuleRoles}): Sie zeigt die Namen, die das Modul liefert, und braucht den lokalen Betrieb nicht.
 * - Anmeldung und zweiter Faktor sind Sache der Middleware des Moduls (`eduksx.access_admin.middleware`); sie muss
 *   eine Sitzung bringen (`web`), sonst gibt es die Seiten nicht. Der Core verbietet das Zwischenspeichern der Seiten;
 *   das Einbetten in fremde Seiten verhindern die Sicherheits-Kopfzeilen der Gruppe `web`.
 * - Freigeben und ablehnen kann nur, wer die Version auch lesen darf (`access.mappings.read`).
 *
 * @experimental
 */
final class AccessAdmin
{
    /** @var (Closure(Request): (array{organization: string|null, account: string}|null))|null */
    private static ?Closure $context = null;

    /**
     * Wer handelt in welcher Organisation? Das Modul liefert beides aus seiner Anmeldung.
     *
     * @param  (Closure(Request): (array{organization: string|null, account: string}|null))|null  $context
     */
    public static function using(?Closure $context): void
    {
        self::$context = $context;
    }

    /** Sind die Seiten eingeschaltet und ist der Baustein dahinter bereit? */
    public static function available(): bool
    {
        return config('eduksx.access_admin.enabled', false) === true && self::$context !== null
            && AccessState::enabled() && AccessState::local() && RoleMappings::enabled() && SecurityLog::installed();
    }

    /**
     * Organisation und handelndes Konto dieser Anfrage; null, wenn niemand angemeldet ist oder die Angaben nicht
     * taugen.
     *
     * @return array{organization: string, account: string}|null
     */
    public static function context(Request $request): ?array
    {
        $context = self::$context !== null ? (self::$context)($request) : null;
        $organization = $context['organization'] ?? null;
        $account = self::valid($context['account'] ?? null);
        if (! is_string($organization) || ! Str::isUuid($organization) || $account === null) {
            return null;
        }

        return ['organization' => strtolower($organization), 'account' => $account];
    }

    /**
     * Handelndes Konto dieser Anfrage, auch ohne Organisation: für die Seite «Plattformbetrieb», deren Rollen für
     * keine Organisation gelten (R45, E91). Null, wenn niemand angemeldet ist oder die Angabe nicht taugt.
     */
    public static function account(Request $request): ?string
    {
        $context = self::$context !== null ? (self::$context)($request) : null;

        return self::valid($context['account'] ?? null);
    }

    /** Stabile Referenz des Kontos: kein Name, keine Adresse, nicht das System. */
    private static function valid(mixed $account): ?string
    {
        if (! is_string($account) || $account === '' || $account === 'system' || strlen($account) > 255 || preg_match('/[@\s]/', $account) === 1
            || (Str::isUuid($account) && $account !== strtolower($account))) {
            return null;
        }

        return $account;
    }

    /** Hat das Konto dieses Recht der Rechteverwaltung für die ganze Organisation (R26)? */
    public static function allows(string $organizationId, string $account, string $right): bool
    {
        $whole = new Assignment(Assignment::PERSON, $account, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));

        return GrantAuthority::problems($right, Assignments::own($organizationId, $account), $whole, Module::key()) === [];
    }

    /**
     * Wie {@see allows()}, für Schritte an Zuweisungen und ihre Überprüfung: In einer Sitzung über Ident zählen die Rechte
     * aus dem Token dieser Anfrage (MX11, {@see Assignments::authority()}).
     *
     * @internal
     */
    public static function allowsAssignments(string $organizationId, string $account, string $right): bool
    {
        $whole = new Assignment(Assignment::PERSON, $account, $organizationId, null, [], ['organization' => $organizationId], new DateTimeImmutable('@0'));

        return GrantAuthority::problems($right, Assignments::authority($organizationId, $account), $whole, Module::key()) === [];
    }

    /**
     * Angemeldeter Kontext mit mindestens einem dieser Rechte, für die Seiten der Rechteverwaltung: sonst 404 (nicht
     * eingeschaltet oder ohne Sitzung, also ohne CSRF-Schutz) oder 403.
     *
     * @param  list<string>  $rights
     * @param  bool  $assignments  Seite oder Schritt an Zuweisungen: {@see allowsAssignments()}
     * @return array{organization: string, account: string}
     */
    public static function require(Request $request, array $rights, bool $assignments = false): array
    {
        if (! self::available() || ! $request->hasSession()) {
            abort(404);
        }
        $who = self::context($request) ?? abort(403);
        foreach ($rights as $right) {
            if ($assignments ? self::allowsAssignments($who['organization'], $who['account'], $right) : self::allows($who['organization'], $who['account'], $right)) {
                return $who;
            }
        }
        abort(403);
    }

    /**
     * Seiten der Rechteverwaltung mit den Rechten, von denen eines genügt; null, wo die Seite anders prüft (z. B. Betriebsrolle).
     *
     * @internal für das Menü «Administration» (#601); ob eine Person die Seite sieht, sagt {@see navigation()}
     */
    public const PAGE_RIGHTS = [
        'index' => [AccessAdministration::ROLES_READ, AccessAdministration::MAPPINGS_READ],
        'assignments' => [AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::ASSIGNMENTS_CREATE, AccessAdministration::APPROVALS_REVIEW, AccessAdministration::APPROVALS_APPROVE],
        'roles' => [AccessAdministration::ROLES_READ],
        'mapping' => [AccessAdministration::MAPPINGS_READ],
        'reviews' => [AccessAdministration::REVIEWS_MANAGE],
        'inspector' => [AccessAdministration::INSPECTOR_USE],
        'audit' => [AccessAdministration::AUDIT_READ],
        'holds' => [AccessAdministration::AUDIT_HOLD],
        'authority' => null,
        'proposals' => [AccessAdministration::ASSIGNMENTS_CREATE],
        'handover' => null,
        'module_roles' => null,
        'platform' => null,
    ];

    /**
     * Welche Seiten die Navigation dieser Person zeigt: nur, was sie mit ihren Rechten auch öffnen kann.
     *
     * @return array{index: bool, assignments: bool, roles: bool, mapping: bool, reviews: bool, inspector: bool, audit: bool, holds: bool, platform: bool, proposals: bool, handover: bool, module_roles: bool, authority: bool}
     */
    public static function navigation(Request $request): array
    {
        $who = self::available() ? self::context($request) : null;
        $any = function (string ...$rights) use ($who): bool {
            foreach ($rights as $right) {
                if ($who !== null && self::allows($who['organization'], $who['account'], $right)) {
                    return true;
                }
            }

            return false;
        };

        $steps = function (string ...$rights) use ($who): bool {
            foreach ($rights as $right) {
                if ($who !== null && self::allowsAssignments($who['organization'], $who['account'], $right)) {
                    return true;
                }
            }

            return false;
        };

        $desk = app(AssignmentDesk::class);   // über Zuweisungen entscheidet die Umsetzung des Vertrags (#516)
        $actor = $who !== null ? new AccessActor($who['organization'], $who['account']) : null;

        return [
            'index' => $any(AccessAdministration::ROLES_READ, AccessAdministration::MAPPINGS_READ),
            'assignments' => $desk instanceof LocalAssignmentDesk
                ? $steps(AccessAdministration::ASSIGNMENTS_READ, AccessAdministration::ASSIGNMENTS_CREATE, AccessAdministration::APPROVALS_REVIEW, AccessAdministration::APPROVALS_APPROVE)
                : $actor !== null && ($desk->mayRead($actor) || $desk->mayRequest($actor) || $desk->mayReview($actor)),
            'roles' => $any(AccessAdministration::ROLES_READ),
            'mapping' => $any(AccessAdministration::MAPPINGS_READ),
            'reviews' => $actor !== null && app(ReviewDesk::class)->mayConfirm($actor),
            'inspector' => $any(AccessAdministration::INSPECTOR_USE),
            'audit' => $any(AccessAdministration::AUDIT_READ),
            'holds' => $any(AccessAdministration::AUDIT_HOLD),
            'platform' => self::available() && ($account = self::account($request)) !== null && PlatformAssignments::enabled()
                && (PlatformAssignments::isOperator($account) || PlatformAssignments::isGranter($account)),
            'proposals' => RoleProposals::installed() && $any(AccessAdministration::ASSIGNMENTS_CREATE),
            'authority' => $who !== null && ApprovingAuthority::is($who['organization'], $who['account']),
            'handover' => RoleHandover::offered($request),
            'module_roles' => ModuleRoles::offered($request),   // ob die Person vergeben darf, sagt erst Ident (VM22 b)
        ];
    }
}
