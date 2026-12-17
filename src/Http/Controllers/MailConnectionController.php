<?php

namespace EduKSX\Core\Http\Controllers;

use Closure;
use EduKSX\Core\Eloquent\StaleModel;
use EduKSX\Core\Http\Problem;
use EduKSX\Core\Mail\MailConnections;
use EduKSX\Core\Problem\ProblemException;
use Illuminate\Http\JsonResponse;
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
