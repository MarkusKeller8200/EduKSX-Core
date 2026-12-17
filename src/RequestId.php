<?php

namespace EduKSX\Core;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * request_id der laufenden Anfrage (API-Standard C7; #123). Die Middleware Http\Middleware\AssignRequestId legt sie zu
 * Beginn jeder Anfrage an; Historie, Fehlerantworten, Protokolle und Sicherheitsprotokoll lesen sie hier.
 *
 * - current(): nur bei echten HTTP-Anfragen, sonst null (Befehle, Aufträge).
 * - fromContext(): aus dem Laravel-Context, geht auch in Aufträge der Warteschlange mit.
 *
 * @api
 */
final class RequestId
{
    public const HEADER = 'X-Request-Id';

    /** Schlüssel im Laravel-Context (und Feld in Protokollen). */
    public const CONTEXT_KEY = 'request_id';

    private const ATTRIBUTE = 'eduksx.request_id';

    /**
     * request_id der Anfrage; legt sie bei Bedarf an (auch für Fehler, die vor der Middleware entstehen): eingehendes
     * X-Request-Id, wenn es ein sicheres Format hat, sonst eine ULID.
     */
    public static function forRequest(Request $request): string
    {
        $id = $request->attributes->get(self::ATTRIBUTE);
        if (is_string($id)) {
            return $id;
        }
        $incoming = (string) $request->headers->get(self::HEADER, '');
        $id = preg_match('/^[A-Za-z0-9._-]{8,128}$/', $incoming) === 1 ? $incoming : (string) Str::ulid();
        $request->attributes->set(self::ATTRIBUTE, $id);

        return $id;
    }

    /** request_id der laufenden HTTP-Anfrage, sofern die Middleware sie gesetzt hat; sonst null. */
    public static function current(): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }
        $id = request()->attributes->get(self::ATTRIBUTE);

        return is_string($id) ? $id : null;
    }

    /** request_id aus dem Laravel-Context (HTTP-Anfrage oder Auftrag, der in ihr entstand); sonst null. */
    public static function fromContext(): ?string
    {
        $id = Context::get(self::CONTEXT_KEY);

        return is_string($id) && $id !== '' ? $id : null;
    }
}
