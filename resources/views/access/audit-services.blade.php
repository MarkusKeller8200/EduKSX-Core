@extends('eduksx::access.layout')
@section('title', __('eduksx::access.audit_services'))
@section('content')
    <p>{{ __('eduksx::access.audit_services_intro') }}</p>
    <p><a href="{{ route('eduksx.access.audit') }}">{{ __('eduksx::access.audit') }}</a></p>
    @include('eduksx::access.audit-purpose', ['back' => 'dienste'])

    @if ($result !== null)
        <form method="get" action="{{ route('eduksx.access.audit.services') }}">
            <fieldset>
                <legend>{{ __('eduksx::access.audit_filter') }}</legend>
                <p>
                    <label for="von">{{ __('eduksx::access.audit_from') }}</label>
                    <input type="date" id="von" name="von" aria-describedby="tage-hinweis" value="{{ $query['von'] ?? '' }}">
                    <label for="bis">{{ __('eduksx::access.audit_to') }}</label>
                    <input type="date" id="bis" name="bis" aria-describedby="tage-hinweis" value="{{ $query['bis'] ?? '' }}">
                    <span id="tage-hinweis">{{ __('eduksx::access.audit_days') }}</span>
                </p>
                <p>
                    <input type="checkbox" id="nur" name="nur" value="schuetzenswert" @checked(isset($query['nur']))>
                    <label for="nur">{{ __('eduksx::access.audit_services_sensitive') }}</label>
                </p>
                <button type="submit">{{ __('eduksx::access.audit_show') }}</button>
            </fieldset>
        </form>
        @if ($result['entries'] === [])
            <p>{{ __('eduksx::access.audit_none') }}</p>
        @else
            <table>
                <caption>{{ __('eduksx::access.audit_services_caption', ['page' => $result['page']]) }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.audit_time') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_services_name') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_action') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_services_scopes') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_services_count') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_result') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($result['entries'] as $entry)
                    <tr>
                        <td>{{ $entry['occurred_at'] }}</td>
                        <td>{{ $entry['service'] !== '' ? $entry['service'] : '–' }}</td>
                        <td>{{ $entry['action'] }}</td>
                        <td>{{ $entry['scopes'] === [] ? '–' : implode(', ', $entry['scopes']) }}</td>
                        <td>{{ $entry['count'] ?? '–' }}@if ($entry['bulk']) ({{ __('eduksx::access.audit_services_bulk') }})@endif</td>
                        <td>{{ __('eduksx::access.audit_result_'.$entry['result']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        <nav aria-label="{{ __('eduksx::access.audit_pages') }}">
            <ul>
                @if ($result['page'] > 1)
                    <li><a href="{{ route('eduksx.access.audit.services', $query + ['seite' => $result['page'] - 1]) }}" rel="prev">{{ __('eduksx::access.audit_newer') }}</a></li>
                @endif
                @if ($result['more'])
                    <li><a href="{{ route('eduksx.access.audit.services', $query + ['seite' => $result['page'] + 1]) }}" rel="next">{{ __('eduksx::access.audit_older') }}</a></li>
                @endif
            </ul>
        </nav>
    @endif

    @if ($exportable)
        <h2>{{ __('eduksx::access.audit_export') }}</h2>
        <p>{{ __('eduksx::access.audit_export_intro') }}</p>
        <form method="post" action="{{ route('eduksx.access.audit.export') }}">
            @csrf
            <input type="hidden" name="quelle" value="dienste">
            @foreach ($query as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            <p>
                <label for="begruendung">{{ __('eduksx::access.audit_reason') }}</label>
                <input type="text" id="begruendung" name="begruendung" required maxlength="200" autocomplete="off" aria-describedby="begruendung-hinweis">
                <span id="begruendung-hinweis">{{ __('eduksx::access.audit_reason_hint') }}</span>
            </p>
            <p>
                <label for="format">{{ __('eduksx::access.audit_format') }}</label>
                <select id="format" name="format">
                    <option value="csv">CSV</option>
                    <option value="xlsx">XLSX</option>
                </select>
            </p>
            <button type="submit">{{ __('eduksx::access.audit_export_do') }}</button>
        </form>
    @endif
@endsection
