<?php

namespace EduKSX\Core\Http\Controllers;

use EduKSX\Core\Auth\StepUp;
use EduKSX\Core\Federation\PasskeyEnforcement;
use EduKSX\Core\Security\PseudonymousKey;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bestätigungsseite für den Step-up (#50): Code aus der Authenticator-App, höchstens 5 Fehlversuche in 5 Minuten.
 * Ansicht `eduksx::step-up` (veröffentlichbar mit --tag=eduksx-views) oder eigene über `step_up.view`.
 *
 * @experimental
 */
final class StepUpController
{
    private const ATTEMPTS = 5;

    public function show(Request $request): Response
    {
        $provider = PasskeyEnforcement::stepUpProvider($request);
        if ($provider !== null) {
            return redirect()->route('eduksx.federation.step-up', ['provider' => $provider]);   // lokaler Code genügt nicht (#396)
        }

        return response()->view((string) config('eduksx.step_up.view', 'eduksx::step-up'), [
            'action' => route('eduksx.step-up.verify'),
            'minutes' => StepUp::minutes(),
        ]);
    }

    public function verify(Request $request): RedirectResponse
    {
        $provider = PasskeyEnforcement::stepUpProvider($request);
        if ($provider !== null) {
            return redirect()->route('eduksx.federation.step-up', ['provider' => $provider]);
        }
        $data = $request->validate(['code' => ['required', 'string', 'max:20']]);
        /** @var Authenticatable $user */
        $user = $request->user();
        $key = 'eduksx-step-up:'.PseudonymousKey::of('eduksx-step-up', (string) $user->getAuthIdentifier());
        if (RateLimiter::tooManyAttempts($key, self::ATTEMPTS)) {
            StepUp::log('login.locked', $user);

            throw ValidationException::withMessages(['code' => __('eduksx::auth.step_up_locked', ['seconds' => RateLimiter::availableIn($key)])]);
        }
        if (! StepUp::verify($user, (string) $data['code'])) {
            RateLimiter::hit($key, 300);
            StepUp::log('login.failed', $user);

            throw ValidationException::withMessages(['code' => __('eduksx::auth.step_up_wrong_code')]);
        }
        RateLimiter::clear($key);
        StepUp::confirmedByCode($request);
        StepUp::log('mfa.step_up', $user);

        return redirect()->intended((string) config('eduksx.step_up.home', '/'))->with('status', __('eduksx::auth.step_up_confirmed'));
    }
}
