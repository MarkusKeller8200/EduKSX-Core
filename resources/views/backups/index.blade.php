{{-- Seite «Sicherungen» (#277): nur Liste, ohne Dateinamen und Pfade. Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ __('eduksx::backups.title') }}</title>
</head>
<body>
<main id="inhalt">
    <h1>{{ __('eduksx::backups.title') }}</h1>
    <p>{{ __('eduksx::backups.intro') }}</p>
    @if ($items === [])
        <p>{{ __('eduksx::backups.none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::backups.caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::backups.date') }}</th>
                <th scope="col">{{ __('eduksx::backups.size') }}</th>
                <th scope="col">{{ __('eduksx::backups.origin') }}</th>
                <th scope="col">{{ __('eduksx::backups.state') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($items as $item)
                <tr>
                    <td><time datetime="{{ $item['created_at'] }}">{{ \Carbon\CarbonImmutable::parse($item['created_at'])->setTimezone(config('app.timezone', 'UTC'))->format('d.m.Y H:i') }}</time></td>
                    <td>{{ \Illuminate\Support\Number::fileSize($item['size'], 1) }}</td>
                    <td>{{ __('eduksx::backups.origin_'.$item['origin']) }}</td>
                    <td>{{ __('eduksx::backups.state_'.$item['state']) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
</main>
</body>
</html>
