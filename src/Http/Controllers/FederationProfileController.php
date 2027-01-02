<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Accounts\ProfileRefresh;
use EduKSX\Core\Federation\FederationFailed;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Geänderte Angaben aus Ident bestätigen (KONZEPT-ANMELDUNG FA9, #686). Routen unter `eduksx.federation.prefix`: `konto/angaben` (GET
 * Seite, POST übernehmen), `konto/angaben/spaeter` und `konto/angaben/neu` (POST; «Angaben aus Ident neu holen» auf der Kontoseite).
 * Ansicht `eduksx::federation-profile`. Der Rücksprung liegt in {@see FederationController::callback()}.
 *
 * @experimental seit #686
 */
final class FederationProfileController
{
    public function show(Request $request): Response
    {
        $pending = ProfileRefresh::pending($request);
        if ($pending === null) {
            return self::noStore(redirect((string) config('eduksx.step_up.home', '/')));
        }
        $acceptable = array_diff(array_keys($pending['changes']), $pending['address'] === 'management' ? ['email'] : []) !== [];

        return self::noStore(response()->view((string) config('eduksx.federation.profile_view', 'eduksx::federation-profile'), $pending + [
            'acceptable' => $acceptable,
            'action' => route('eduksx.federation.profile.accept'),
            'later' => route('eduksx.federation.profile.later'),
        ]));
    }

    public function accept(Request $request): Response
    {
        try {
            return self::noStore(ProfileRefresh::accept($request));
        } catch (FederationFailed $e) {
            $to = ProfileRefresh::later($request);

            return self::noStore(redirect($to)->with('status', __('eduksx::auth.federation_profile_failed')));
        }
    }

    public function later(Request $request): Response
    {
        return self::noStore(redirect(ProfileRefresh::later($request)));
    }

    public function start(Request $request): Response
    {
        $back = url()->previous((string) config('eduksx.step_up.home', '/'));
        $to = str_starts_with($back.'/', rtrim(url('/'), '/').'/') ? $back : (string) config('eduksx.step_up.home', '/');
        try {
            return self::noStore(ProfileRefresh::start($request, $to));
        } catch (FederationFailed) {
            return self::noStore(redirect($to)->with('status', __('eduksx::auth.federation_profile_failed')));
        }
    }

    private static function noStore(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
