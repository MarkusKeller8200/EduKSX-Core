<?php

namespace EduKSX\Core\Http\Controllers;

use Closure;
use EduKSX\Core\Auth\Passkeys;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\Identity;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Einmalige Bestätigung eines bestehenden Kontos nach der ersten Anmeldung über OIDC (KONZEPT-ANMELDUNG §2,
 * docs/PLAN-OIDC-CLIENT-2026-12.md §3 Regeln 3 und 8, Auflage P7; #219). Routen `eduksx.federation.link` (GET) und
 * `eduksx.federation.link.confirm` (POST), `eduksx.federation.link.cancel` (POST `verknuepfen/abbrechen`) unter `eduksx.federation.prefix`, Pfad `verknuepfen`. Ansicht
 * `eduksx::federation-link` (veröffentlichbar mit --tag=eduksx-views).
 *
 * Höchstens 5 Versuche in 5 Minuten je Sitzung und Adresse; jede Ablehnung hat denselben Text, damit nichts über
 * bestehende Konten verraten wird.
 *
 * @experimental
 */
final class FederationLinkController
{
    private const ATTEMPTS = 5;

    /** Code der Anfrage, nur für die nächste Seite (Flash-Daten der Sitzung). */
    public const REQUEST_CODE = 'eduksx.federation.link_request_code';

    public function show(Request $request): Response
    {
        if (FederatedLogin::pending($request) === null || Federation::accounts() === null) {
            return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, __('eduksx::auth.federation_failed'));
        }

        return response()->view((string) config('eduksx.federation.link_view', 'eduksx::federation-link'), [
            'action' => route('eduksx.federation.link.confirm'),
            'cancel' => route('eduksx.federation.link.cancel'),
            'label' => FederatedLogin::pendingLabel($request),
            'request' => FederatedLogin::mayRequestConfirmation($request) ? route('eduksx.federation.link.request') : null,
            'passkey' => Passkeys::available() ? ['options' => route('eduksx.federation.link.passkey.options'), 'action' => route('eduksx.federation.link.passkey')] : null,
            'requestCode' => $request->session()->get(self::REQUEST_CODE),
        ])->header('Cache-Control', 'no-store');
    }

    public function confirm(Request $request): Response
    {
        $data = $request->validate([
            'login' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string', 'max:1000'],
            'code' => ['nullable', 'string', 'max:20'],
        ]);
        $accounts = Federation::accounts();
        $identity = FederatedLogin::pending($request);
        if ($accounts === null || $identity === null) {
            return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, __('eduksx::auth.federation_failed'));
        }

        return $this->attempt($request, $identity, mb_strtolower(trim((string) $data['login'])),
            fn (): Response => FederatedLogin::confirm($request, $accounts, (string) $data['login'], (string) $data['password'], isset($data['code']) ? (string) $data['code'] : null));
    }

    /** Aufgabe für den Passkey (#424, PP8); nennt kein Konto. */
    public function passkeyOptions(Request $request): Response
    {
        abort_if(FederatedLogin::pending($request) === null || Federation::accounts() === null || ! Passkeys::available(), 404);

        return response()->json(Passkeys::linkOptions($request))->header('Cache-Control', 'no-store');
    }

    /** Bestätigen mit dem Passkey des bisherigen Kontos, für Konten unter der Passkey-Pflicht der einzige Weg (#424, PP8). */
    public function passkey(Request $request): Response
    {
        $data = $request->validate(['credential' => ['required', 'string', 'max:20000']]);
        $accounts = Federation::accounts();
        $identity = FederatedLogin::pending($request);
        if ($accounts === null || $identity === null) {
            return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, __('eduksx::auth.federation_failed'));
        }

        return $this->attempt($request, $identity, null, fn (): Response => FederatedLogin::confirmWithPasskey($request, $accounts, (string) $data['credential']));
    }

    /** @param  Closure(): Response  $confirm */
    private function attempt(Request $request, Identity $identity, ?string $login, Closure $confirm): Response
    {
        // Zähler je Sitzung und Adresse, je Anmeldekennung und je Identität: auch mit neuen Sitzungen nicht zu umgehen;
        // Schlüssel pseudonym, damit sich Kennung und Identität aus dem Cache nicht durchprobieren lassen (#309)
        $keys = [
            'eduksx-federation-link:'.PseudonymousKey::of('eduksx-federation-link', $request->session()->getId().'|'.$request->ip()),
            'eduksx-federation-link-identity:'.PseudonymousKey::of('eduksx-federation-link-identity', $identity->issuer.'|'.$identity->subject),
        ];
        if ($login !== null) {
            $keys[] = 'eduksx-federation-link-login:'.PseudonymousKey::of('eduksx-federation-link-login', $login);
        }
        foreach ($keys as $key) {
            if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
                return $this->refused($request, __('eduksx::auth.step_up_locked', ['seconds' => RateLimiter::availableIn($key)]));
            }
        }
        try {
            $response = $confirm();
        } catch (FederationFailed $e) {
            $request->attributes->set(Federation::FAILURE, $e->reason);
            if ($e->reason === 'link_refused') {
                foreach ($keys as $key) {
                    RateLimiter::hit($key, 300);
                }

                return $this->refused($request, __('eduksx::auth.federation_link_failed'));
            }
            $request->session()->forget(FederatedLogin::SESSION);
            FederationAudit::record('login.failed', null, null, $e->reason);

            return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, $e->message());
        }
        foreach ($keys as $key) {
            RateLimiter::clear($key);
        }

        return $response;
    }

    /** Die Person kann ihr Konto nicht selbst bestätigen: Code für die Kontoverwaltung (VK4 b, #500). Die Antwort sagt nichts über bestehende Konten. */
    public function request(Request $request): Response
    {
        try {
            $code = FederatedLogin::requestConfirmation($request);
        } catch (FederationFailed $e) {
            return redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, $e->message());
        }

        return redirect()->route('eduksx.federation.link')->with(self::REQUEST_CODE, $code);
    }

    /** Abbrechen, z. B. weil die Seite ein anderes Konto nennt (#455): nichts verknüpfen, zurück zur Anmeldung oder ins Modul. */
    public function cancel(Request $request): Response
    {
        FederatedLogin::cancel($request);
        $target = Federation::currentAccount() !== null ? config('eduksx.step_up.home', '/') : config('eduksx.auth.login_path', '/anmelden');

        return redirect((string) $target)->with('status', __('eduksx::auth.federation_link_cancelled'));
    }

    /** Zurück zur Seite; nur die Anmeldekennung bleibt im Formular, nie Passwort oder Code. */
    private function refused(Request $request, string $message): Response
    {
        return redirect()->route('eduksx.federation.link')->withErrors(['login' => $message])->withInput($request->only('login'));
    }
}
