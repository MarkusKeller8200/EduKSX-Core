<?php

namespace EduKSX\Core\Admin\Pages;

use EduKSX\Core\Admin\AdminPages;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MailLog;
use EduKSX\Core\Security\SecurityLog;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Seite «Mail» (S3, E3-3, E3-4; #680): Verbindungen, Testmail und Protokoll ohne Inhalt und Betreff. Die maskierte Adresse steht nur mit
 * {@see MailLog::RECIPIENTS} in den Daten. Testmails gehen an jede Adresse, aber nur mit dem Schreibrecht (`manage_ability`) und begrenzt je
 * Person; im Sicherheitsprotokoll steht die Adresse nie.
 *
 * @internal
 */
final class MailPage extends PageContent
{
    public const MANAGED = true;

    /** Testmails je Person und Stunde. */
    public const TESTS_PER_HOUR = 10;

    public static function steps(): array
    {
        return ['create', 'update', 'default', 'activate', 'deactivate', 'delete', 'test'];
    }

    public function data(Request $request): array
    {
        $connections = MailConnections::overview();
        $connections['redirect'] = ['active' => $connections['redirect']['active']];   // Ziel und erlaubte Domains sind Werte der Umgebung

        return ['mail' => [
            'connections' => $connections,
            'log' => MailLog::installed() ? MailLog::overview(50, $request->user()) : null,
            'test_hint' => (string) __('eduksx::admin.mail_test_hint'),
            'can' => ['manage' => AdminPages::allows((string) AdminPages::manageAbility('mail'))],
        ]];
    }

    public function step(Request $request, string $step): ?array
    {
        if ($step === 'create') {
            return ['connection' => ['id' => MailConnections::create(Arr::except($request->all(), ['_token']))->id]];
        }
        $id = self::text($request, 'id', 64);
        switch ($step) {
            case 'update':
                MailConnections::update($id, Arr::except($request->all(), ['id', '_token']));
                break;
            case 'default':
                MailConnections::makeDefault($id);
                break;
            case 'activate':
            case 'deactivate':
                MailConnections::setActive($id, $step === 'activate');
                break;
            case 'delete':
                MailConnections::delete($id);
                break;
            default:
                $this->test($request, $id);
        }

        return null;
    }

    private function test(Request $request, string $id): void
    {
        abort_unless(SecurityLog::installed(), 503);
        $to = self::text($request, 'to', 190);
        $key = 'eduksx.admin.mail-test.'.hash('sha256', strtolower(self::account($request)));
        if (RateLimiter::hit($key, 3600) > self::TESTS_PER_HOUR) {
            self::deny('to', (string) __('eduksx::admin.mail_test_limit'));
        }
        MailConnections::test($id, $to);
    }
}
