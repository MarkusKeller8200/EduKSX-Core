{{-- Bestätigungsseite Step-up (#50). Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('eduksx::auth.step_up_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.step_up_title') }}</h1>
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    <p>{{ __('eduksx::auth.step_up_hint', ['minutes' => $minutes]) }}</p>
    <form method="post" action="{{ $action }}">
        @csrf
        <label for="code">{{ __('eduksx::auth.step_up_code') }}</label>
        <input id="code" name="code" type="text" inputmode="numeric" autocomplete="one-time-code" maxlength="20" required autofocus
               @error('code') aria-invalid="true" aria-describedby="code-error" @enderror>
        @error('code')
            <p id="code-error" role="alert">{{ $message }}</p>
        @enderror
        <button type="submit">{{ __('eduksx::auth.step_up_submit') }}</button>
    </form>
</main>
</body>
</html>
