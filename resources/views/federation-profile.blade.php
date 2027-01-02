{{-- Geänderte Angaben aus Ident bestätigen (KONZEPT-ANMELDUNG FA9, #686). Zeigt Werte nur dieser Person. Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>{{ __('eduksx::auth.federation_profile_title') }}</title>
</head>
<body>
<main>
    <h1>{{ __('eduksx::auth.federation_profile_title') }}</h1>
    @if ($withdrawn)
        <p>{{ __('eduksx::auth.federation_profile_withdrawn') }}</p>
    @endif
    @if ($changes !== [])
        <p>{{ __('eduksx::auth.federation_profile_hint') }}</p>
        <table>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::auth.federation_profile_field') }}</th>
                <th scope="col">{{ __('eduksx::auth.federation_profile_old') }}</th>
                <th scope="col">{{ __('eduksx::auth.federation_profile_new') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($changes as $claim => $change)
                <tr>
                    <th scope="row">{{ __('eduksx::auth.federation_account_claim_'.$claim) }}</th>
                    <td>{{ $change['old'] ?? __('eduksx::auth.federation_account_none') }}</td>
                    <td>{{ $change['new'] }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        @if ($address === 'factor')
            <p>{{ __('eduksx::auth.federation_profile_factor') }}</p>
        @elseif ($address === 'management')
            <p>{{ __('eduksx::auth.federation_profile_management') }}</p>
        @endif
        @if ($address !== 'none')
            <p>{{ __('eduksx::auth.federation_profile_wait') }}</p>
        @endif
    @endif
    <h2>{{ __('eduksx::auth.federation_account_correction') }}</h2>
    <p>{{ $correction }}</p>
    @if ($acceptable)
        <p>{{ __('eduksx::auth.federation_profile_time') }}</p>
        <form method="post" action="{{ $action }}">
            @csrf
            <button type="submit">{{ __('eduksx::auth.federation_profile_accept') }}</button>
        </form>
    @endif
    <form method="post" action="{{ $later }}">
        @csrf
        <button type="submit">{{ __($acceptable ? 'eduksx::auth.federation_profile_later' : 'eduksx::auth.federation_account_continue') }}</button>
    </form>
</main>
</body>
</html>
