{{-- Nach dem Abmelden, wenn die Sitzung bei Ident offen bleibt (#456). Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('eduksx::auth.federation_logout_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.federation_logout_title') }}</h1>
    <p role="alert">{{ __('eduksx::auth.federation_logout_hint') }}</p>
    <p><a href="{{ $continue }}">{{ __('eduksx::auth.federation_logout_continue') }}</a></p>
    <p><a href="{{ $home }}">{{ __('eduksx::auth.federation_logout_home') }}</a></p>
</main>
</body>
</html>
