{{-- Einmalige Bestätigung nach der ersten Anmeldung über OIDC (#219). Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('eduksx::auth.federation_link_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.federation_link_title') }}</h1>
    <p>{{ __('eduksx::auth.federation_link_hint') }}</p>
    @if (($label ?? null) !== null)
        <p id="link-label">{{ __('eduksx::auth.federation_link_label') }} <strong>{{ $label }}</strong></p>
        <p>{{ __('eduksx::auth.federation_link_label_hint') }}</p>
    @endif
    @if (\EduKSX\Core\Access\AccessState::enabled() && \EduKSX\Core\Access\AccessState::connected())
        <p id="dormant-hint">{{ __('eduksx::auth.federation_link_dormant') }}</p>
    @endif
    <form method="post" action="{{ $action }}">
        @csrf
        @error('login')
            <p id="login-error" role="alert">{{ $message }}</p>
        @enderror
        <label for="login">{{ __('eduksx::auth.federation_link_login') }}</label>
        <input id="login" name="login" type="text" autocomplete="username" maxlength="255" required autofocus value="{{ old('login') }}"
               @error('login') aria-invalid="true" @enderror
               aria-describedby="{{ trim((($label ?? null) !== null ? 'link-label ' : '').($errors->has('login') ? 'login-error' : '')) }}">
        <label for="password">{{ __('eduksx::auth.federation_link_password') }}</label>
        <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1000" required>
        <label for="code">{{ __('eduksx::auth.federation_link_code') }}</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20" aria-describedby="code-hint">
        <p id="code-hint">{{ __('eduksx::auth.federation_link_code_hint') }}</p>
        <button type="submit">{{ __('eduksx::auth.federation_link_submit') }}</button>
    </form>
    @if (($passkey ?? null) !== null)
        {{-- erst sichtbar, wenn der Browser Passkeys kennt (#424, PP8) --}}
        <form id="passkey-form" method="post" action="{{ $passkey['action'] }}" data-options="{{ $passkey['options'] }}" hidden>
            @csrf
            <p id="passkey-hint">{{ __('eduksx::auth.federation_link_passkey_hint') }}</p>
            <p id="passkey-error" role="alert"></p>
            <input type="hidden" name="credential">
            <button type="submit" aria-describedby="passkey-hint">{{ __('eduksx::auth.federation_link_passkey') }}</button>
        </form>
        <script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
            (() => {
                const form = document.getElementById('passkey-form');
                if (!window.PublicKeyCredential?.parseRequestOptionsFromJSON) return;
                form.hidden = false;
                const error = document.getElementById('passkey-error');
                form.addEventListener('submit', async (event) => {
                    event.preventDefault();
                    error.textContent = '';
                    try {
                        const answer = await fetch(form.dataset.options, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': form.elements._token.value } });
                        if (!answer.ok) throw new Error(String(answer.status));
                        const credential = await navigator.credentials.get({ publicKey: PublicKeyCredential.parseRequestOptionsFromJSON(await answer.json()) });
                        form.elements.credential.value = JSON.stringify(credential.toJSON());
                        form.submit();
                    } catch {
                        error.textContent = @json(__('eduksx::auth.federation_link_passkey_failed'));
                    }
                });
            })();
        </script>
    @endif
    @if (($requestCode ?? null) !== null)
        <section role="status" aria-labelledby="request-title">
            <h2 id="request-title">{{ __('eduksx::auth.federation_link_request_title') }}</h2>
            <p><strong>{{ $requestCode }}</strong></p>
            <p>{{ __('eduksx::auth.federation_link_request_done') }}</p>
        </section>
    @elseif (($request ?? null) !== null)
        <form method="post" action="{{ $request }}">
            @csrf
            <p id="request-hint">{{ __('eduksx::auth.federation_link_request_hint') }}</p>
            <button type="submit" aria-describedby="request-hint">{{ __('eduksx::auth.federation_link_request_submit') }}</button>
        </form>
    @endif
    <form method="post" action="{{ $cancel }}">
        @csrf
        <button type="submit">{{ __('eduksx::auth.federation_link_cancel') }}</button>
    </form>
</main>
</body>
</html>
