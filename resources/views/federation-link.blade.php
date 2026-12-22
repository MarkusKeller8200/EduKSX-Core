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
               @error('login') aria-invalid="true" aria-describedby="login-error" @enderror>
        <label for="password">{{ __('eduksx::auth.federation_link_password') }}</label>
        <input id="password" name="password" type="password" autocomplete="current-password" maxlength="1000" required>
        <label for="code">{{ __('eduksx::auth.federation_link_code') }}</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20" aria-describedby="code-hint">
        <p id="code-hint">{{ __('eduksx::auth.federation_link_code_hint') }}</p>
        <button type="submit">{{ __('eduksx::auth.federation_link_submit') }}</button>
    </form>
</main>
</body>
</html>
