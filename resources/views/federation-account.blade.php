{{-- Hinweis vor dem Anlegen eines Kontos aus Ident (#489). Nennt die Arten der Angaben, nie Werte. Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('eduksx::auth.federation_account_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.federation_account_title') }}</h1>
    <p>{{ __('eduksx::auth.federation_account_hint') }}</p>
    <ul>
        @foreach ($claims as $claim)
            <li>{{ __('eduksx::auth.federation_account_claim_'.$claim) }}</li>
        @endforeach
        <li>{{ __('eduksx::auth.federation_account_technical') }}</li>
    </ul>
    <dl>
        <dt>{{ __('eduksx::auth.federation_account_purpose') }}</dt>
        <dd>{{ $notice->purpose }}</dd>
        <dt>{{ __('eduksx::auth.federation_account_visible') }}</dt>
        <dd>{{ $notice->visibleTo }}</dd>
        <dt>{{ __('eduksx::auth.federation_account_retention') }}</dt>
        <dd>{{ $notice->retention }}</dd>
        <dt>{{ __('eduksx::auth.federation_account_rights') }}</dt>
        <dd>{{ $notice->rights }}</dd>
    </dl>
    <p><a href="{{ $notice->privacyUrl }}" target="_blank" rel="noopener noreferrer">{{ __('eduksx::auth.federation_account_privacy') }}</a></p>
    @if ($updates ?? false)
        <p>{{ __('eduksx::auth.federation_account_updates') }}</p>
    @endif
    <p>{{ __('eduksx::auth.federation_account_time') }}</p>
    <form method="post" action="{{ $action }}">
        @csrf
        <button type="submit">{{ __('eduksx::auth.federation_account_submit') }}</button>
    </form>
    <form method="post" action="{{ $cancel }}">
        @csrf
        <button type="submit">{{ __('eduksx::auth.federation_account_cancel') }}</button>
    </form>
    <p id="existing-account">{{ __('eduksx::auth.federation_account_existing') }}</p>
    <form method="post" action="{{ $link }}">
        @csrf
        <button type="submit" aria-describedby="existing-account">{{ __('eduksx::auth.federation_account_link') }}</button>
    </form>
</main>
</body>
</html>
