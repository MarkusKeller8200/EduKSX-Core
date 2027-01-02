<?php

namespace EduKSX\Core\Http\Controllers;

use Carbon\CarbonImmutable;
use EduKSX\Core\Access\IdentClaims;
use EduKSX\Core\Federation\AccountOffer;
use EduKSX\Core\Federation\AuthorizationRequest;
use EduKSX\Core\Federation\Discovery;
use EduKSX\Core\Federation\FederatedLogin;
use EduKSX\Core\Federation\Federation;
use EduKSX\Core\Federation\FederationAudit;
use EduKSX\Core\Federation\FederationFailed;
use EduKSX\Core\Federation\OffersAccount;
use EduKSX\Core\Federation\ProfileClaims;
use EduKSX\Core\Federation\ProfileRefresh;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Hinweisseite vor dem Anlegen eines Kontos aus Ident und die Seite danach (KONZEPT-ANMELDUNG FA8, KONZEPT-ROLLEN GR6, #489).
 * Routen unter `eduksx.federation.prefix`: `konto` (GET Hinweis, POST bestätigen), `konto/abbrechen`, `konto/verknuepfen` (POST)
 * und `konto/angelegt` (GET). Ansichten `eduksx::federation-account` und `eduksx::federation-account-created`
 * (veröffentlichbar mit --tag=eduksx-views).
 *
 * Erst die Bestätigung löst die zweite Anfrage aus. Abbrechen und Fehler lassen kein Konto und kein Token zurück; läuft nur die Frist
 * ab, ist das Token im Modul weg, bei Ident bleibt es bis zu seinem Ablauf gültig. Der Rücksprung liegt in {@see FederationController::callback()}.
 *
 * @experimental
 */
final class FederationAccountController
{
    public function show(Request $request): Response
    {
        $offer = AccountOffer::current($request);
        if ($offer === null && Federation::currentAccount() !== null) {
            $this->discard($request);   // z. B. «Zurück» nach dem Anlegen

            return self::noStore(redirect((string) config('eduksx.step_up.home', '/')));
        }
        if ($offer === null) {
            return $this->failed($request, FederationFailed::because('account_offer_expired'), record: false);
        }

        return self::noStore(response()->view((string) config('eduksx.federation.account_view', 'eduksx::federation-account'), [
            'notice' => $offer->notice,
            'claims' => ProfileClaims::accountClaims(),
            'updates' => ProfileRefresh::enabled(),
            'action' => route('eduksx.federation.account.confirm'),
            'cancel' => route('eduksx.federation.account.cancel'),
            'link' => route('eduksx.federation.account.link'),
        ]));
    }

    public function confirm(Request $request): Response
    {
        try {
            $offer = AccountOffer::current($request);
            $provider = $offer !== null ? Federation::provider($offer->identity->provider) : null;
            if ($offer === null || ! IdentClaims::held($request)) {
                throw FederationFailed::because('account_offer_expired');
            }
            if ($provider === null || ! ProfileClaims::onDemand($provider) || ! Federation::accounts() instanceof OffersAccount) {
                throw FederationFailed::because('not_configured');
            }
            $url = AuthorizationRequest::startAccount($request, $provider, Discovery::metadata($provider), route('eduksx.federation.callback', ['provider' => $provider->key]), $offer);
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);
        }

        return self::noStore(redirect()->away($url));
    }

    /** Kein Konto: Angaben der ersten Anfrage weg, ihr Refresh-Token widerrufen. */
    public function cancel(Request $request): Response
    {
        $offer = AccountOffer::current($request);
        $this->discard($request);
        if ($offer !== null) {
            $request->session()->put(Federation::SESSION_REAUTHENTICATE, $offer->identity->provider);   // danach kann sich jemand anderes anmelden
        }
        $target = Federation::currentAccount() !== null ? config('eduksx.step_up.home', '/') : config('eduksx.auth.login_path', '/anmelden');

        return self::noStore(redirect((string) $target)->with('status', __('eduksx::auth.federation_account_cancelled')));
    }

    /** Die Person hat hier schon ein Konto: verknüpfen statt anlegen, ohne zweite Anfrage. */
    public function link(Request $request): Response
    {
        $offer = AccountOffer::current($request);
        if ($offer === null || ! IdentClaims::held($request)) {   // auch nach einer Sperre oder Löschung in Ident
            return $this->failed($request, FederationFailed::because('account_offer_expired'), record: false);
        }
        IdentClaims::releaseHeld($request);

        try {
            return self::noStore(FederatedLogin::linkInstead($request, $offer));
        } catch (FederationFailed $e) {
            return $this->failed($request, $e);   // Anbieter für die neue Anmeldung nicht erreichbar (#426)
        }
    }

    /** Übernommene Angaben, aus dem Konto gelesen; nur für das eben angelegte Konto und kurze Zeit. */
    public function created(Request $request): Response
    {
        $created = $request->session()->get(AccountOffer::SESSION_CREATED);
        $accounts = Federation::accounts();
        $accountId = Federation::currentAccount();
        if (! is_array($created) || ! $accounts instanceof OffersAccount || $accountId === null || $accountId !== ($created['account'] ?? null)
            || CarbonImmutable::now()->getTimestamp() - (int) ($created['at'] ?? 0) > AccountOffer::TTL || ($account = $accounts->find($accountId)) === null) {
            $request->session()->forget(AccountOffer::SESSION_CREATED);

            return self::noStore(redirect((string) config('eduksx.step_up.home', '/')));
        }
        $profile = $accounts->accountProfile($account);

        return self::noStore(response()->view((string) config('eduksx.federation.account_created_view', 'eduksx::federation-account-created'), [
            'profile' => array_replace(array_fill_keys(ProfileClaims::accountClaims(), null), array_intersect_key($profile, array_flip(ProfileClaims::accountClaims()))),
            'correction' => (string) ($created['correction'] ?? ''),
            'continue' => (string) $created['to'],
        ]));
    }

    private function failed(Request $request, FederationFailed $e, bool $record = true): Response
    {
        $this->discard($request);
        $request->attributes->set(Federation::FAILURE, $e->reason);
        if ($record) {
            FederationAudit::record('login.failed', null, null, $e->reason);
        }

        return self::noStore(redirect((string) config('eduksx.auth.login_path', '/anmelden'))->with(Federation::FAILURE, $e->message()));
    }

    private function discard(Request $request): void
    {
        AccountOffer::close($request);
        IdentClaims::releaseHeld($request);
    }

    private static function noStore(Response $response): Response
    {
        $response->headers->set('Referrer-Policy', 'no-referrer');
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
