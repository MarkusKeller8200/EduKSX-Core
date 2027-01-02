<?php

namespace EduKSX\Core\Http\Controllers;

use Closure;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Mail\MicrosoftSignIn;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Endpunkte (JSON) für die Verbindungen des E-Mail-Versands (#85, #88, #89). Routen, Middleware und Recht legt das
 * Modul fest (`eduksx.mail.routes`, `path`, `middleware`); Antworten nie mit Zugangsdaten. Fehler als problem+json,
 * auch ausserhalb der API-Pfade (Administration).
 *
 * @experimental
 */
final class MailConnectionController
{
    public function index(): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::overview()));
    }

    public function store(Request $request): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::create($request->all())->toPublicArray(), 201));
    }

    public function update(Request $request, string $connection): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::update($connection, $request->all())->toPublicArray()));
    }

    public function destroy(string $connection): JsonResponse
    {
        return $this->run(function () use ($connection): JsonResponse {
            MailConnections::delete($connection);

            return response()->json(null, 204);
        });
    }

    public function makeDefault(string $connection): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::makeDefault($connection)->toPublicArray()));
    }

    public function activate(Request $request, string $connection): JsonResponse
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);

        return $this->run(fn () => response()->json(MailConnections::setActive($connection, (bool) $data['active'])->toPublicArray()));
    }

    public function test(Request $request, string $connection): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::test($connection, (string) $request->input('to', ''))->toPublicArray()));
    }

    /** «Mit Microsoft anmelden» (#695): Adresse, zu der die Seite wechselt; mit `admin_consent` zuerst die Zustimmung eines Microsoft-Admins. */
    public function microsoft(Request $request, string $connection): JsonResponse
    {
        $data = $request->validate(['admin_consent' => ['nullable', 'boolean']]);

        return $this->run(fn () => response()->json(['url' => MicrosoftSignIn::start($request, $connection, (bool) ($data['admin_consent'] ?? false))], headers: ['Cache-Control' => 'no-store']));
    }

    public function microsoftDisconnect(string $connection): JsonResponse
    {
        return $this->run(fn () => response()->json(MailConnections::disconnectAccount($connection)->toPublicArray()));
    }

    /** Rücksprung von Microsoft: weiter zur Anmeldung oder zurück zur Seite des Moduls, nur mit festem Ergebnis. */
    public function microsoftCallback(Request $request): RedirectResponse
    {
        $outcome = MicrosoftSignIn::finish($request);
        $path = (string) config('eduksx.mail.microsoft_return_path', '/');
        $response = $outcome->nextUrl !== null ? redirect()->away($outcome->nextUrl)
            : redirect()->to($path.(str_contains($path, '?') ? '&' : '?').http_build_query(array_filter(['mail_sign_in' => $outcome->result->value, 'connection' => $outcome->connectionId])));
        // `code` und `state` stehen in der Adresse: nie als Referrer weitergeben
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }

    /** @param  Closure(): JsonResponse  $action */
    private function run(Closure $action): JsonResponse
    {
        try {
            return $action();
        } catch (ProblemException|StaleModel $e) {
            return Problem::fromThrowable($e, request());
        }
    }
}
