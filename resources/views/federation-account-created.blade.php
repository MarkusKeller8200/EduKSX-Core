{{-- Übernommene Angaben nach dem Anlegen eines Kontos aus Ident (#489), aus dem Konto gelesen. Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('eduksx::auth.federation_account_created_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.federation_account_created_title') }}</h1>
    <p>{{ __('eduksx::auth.federation_account_created_hint') }}</p>
    <dl>
        @foreach ($profile as $claim => $value)
            <dt>{{ __('eduksx::auth.federation_account_claim_'.$claim) }}</dt>
            <dd>{{ $value ?? __('eduksx::auth.federation_account_none') }}</dd>
        @endforeach
    </dl>
    <h2>{{ __('eduksx::auth.federation_account_correction') }}</h2>
    <p>{{ $correction }}</p>
    <p><a href="{{ $continue }}">{{ __('eduksx::auth.federation_account_continue') }}</a></p>
</main>
</body>
</html>
