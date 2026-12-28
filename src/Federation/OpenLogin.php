<?php

namespace EduKSX\Core\Federation;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Merkt sich im Browser, dass die letzte Anmeldung über Ident nicht bestätigt beendet wurde (#538, Plan OIDC AM35). Endet die
 * Sitzung im Modul auf irgendeinem anderen Weg, etwa durch Ablauf über Nacht, verlangt die nächste Anmeldung die Angaben bei
 * Ident neu. Die Sitzung selbst taugt dafür nicht: Nach einer langen Pause gibt es sie nicht mehr.
 *
 * Das Cookie enthält nur den Schlüssel des Anbieters, keine Kennung der Person oder der Sitzung. Laravel verschlüsselt es in
 * der Gruppe `web`; `Secure`, Pfad und Domain folgen den Einstellungen der Sitzung, `HttpOnly` und `SameSite=Lax` sind fest.
 *
 * @internal
 */
final class OpenLogin
{
    public const COOKIE = 'eduksx_open_login';

    /** Länger als jede Sitzung bei Ident; danach fragt Ident ohnehin neu. */
    public const MINUTES = 30 * 24 * 60;

    public static function remember(string $provider): void
    {
        if (Federation::provider($provider)?->isIdent() === true) {   // nur Ident belegt eine neue Anmeldung sicher
            Cookie::queue(Cookie::make(self::COOKIE, $provider, self::MINUTES, httpOnly: true, sameSite: 'lax'));
        }
    }

    /** Ident hat die Abmeldung bestätigt. */
    public static function close(): void
    {
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    /** Offen aus einer früheren Sitzung? Läuft die Sitzung über diesen Anbieter noch, gilt der Vermerk nicht. */
    public static function left(Request $request, string $provider): bool
    {
        $running = Federation::currentAccount() !== null && $request->hasSession() && $request->session()->get(Federation::SESSION_PROVIDER) === $provider;

        return ! $running && $request->cookie(self::COOKIE) === $provider && Federation::provider($provider)?->isIdent() === true;
    }
}
