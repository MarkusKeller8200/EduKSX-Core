@extends('eduksx::access.layout')
@section('title', __('eduksx::access.inspector'))
@section('content')
    <p>{{ __('eduksx::access.inspector_intro') }}</p>
    <form method="post" action="{{ route('eduksx.access.inspector.explain') }}">
        @csrf
        <p>
            <label for="pruef-konto">{{ __('eduksx::access.assignment_account') }}</label>
            <input id="pruef-konto" name="konto" type="text" maxlength="255" required value="{{ $query['konto'] ?? '' }}" aria-describedby="pruef-konto-hinweis">
            <span id="pruef-konto-hinweis">{{ __('eduksx::access.assignment_lookup_hint') }}</span>
        </p>
        <p>
            <label for="pruef-recht">{{ __('eduksx::access.ability') }}</label>
            <select id="pruef-recht" name="recht" required>
                @foreach ($abilities as $ability)
                    <option value="{{ $ability }}" @selected(($query['recht'] ?? null) === $ability)>{{ $ability }}</option>
                @endforeach
            </select>
        </p>
        <p>
            <label for="pruef-typ">{{ __('eduksx::access.assignment_scope_type') }}</label>
            <select id="pruef-typ" name="bereich_typ" required>
                @foreach ($scopeTypes as $type)
                    <option value="{{ $type }}" @selected(($query['bereich_typ'] ?? 'organization') === $type)>{{ $type }}</option>
                @endforeach
            </select>
        </p>
        <p>
            <label for="pruef-wert">{{ __('eduksx::access.assignment_scope_value') }}</label>
            <input id="pruef-wert" name="bereich_wert" type="text" maxlength="255" value="{{ $query['bereich_wert'] ?? '' }}" aria-describedby="pruef-wert-hinweis">
            <span id="pruef-wert-hinweis">{{ __('eduksx::access.assignment_scope_hint') }}</span>
        </p>
        <button type="submit">{{ __('eduksx::access.inspector_check') }}</button>
    </form>
    @if ($result !== null)
        <h2>{{ __('eduksx::access.inspector_result') }}</h2>
        <p role="status">
            <strong>{{ $result['allowed'] ? __('eduksx::access.inspector_allowed') : __('eduksx::access.inspector_denied') }}</strong>
            @php $reason = 'eduksx::access.inspector_reason_'.$result['reason']; @endphp
            {{ \Illuminate\Support\Facades\Lang::has($reason) ? __($reason) : __('eduksx::access.inspector_reason_other', ['code' => $result['reason']]) }}
        </p>
        @if ($result['conditions'] !== [])
            <ul>
                @foreach ($result['conditions'] as $condition)
                    <li>{{ __('eduksx::access.inspector_condition_'.$condition) }}</li>
                @endforeach
            </ul>
        @endif
        @if ($result['paths'] !== [])
            <table>
                <caption>{{ __('eduksx::access.inspector_paths') }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.module_roles') }}</th>
                    <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                    <th scope="col">{{ __('eduksx::access.inspector_inherited') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($result['paths'] as $path)
                    <tr>
                        <th scope="row">{{ $path['role'] ?? '–' }}</th>
                        <td>{{ ($path['source_role'] ?? '') !== '' ? $path['source_role'] : '–' }}</td>
                        <td>{{ ($path['inherited'] ?? false) ? __('eduksx::access.yes') : __('eduksx::access.no') }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        @if ($result['assignments'] === null)
        @elseif ($result['assignments'] !== [])
            <table>
                <caption>{{ __('eduksx::access.assignment_caption', ['account' => $query['konto']]) }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_scope') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_until') }}</th>
                    <th scope="col">{{ __('eduksx::access.state') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($result['assignments'] as $item)
                    <tr>
                        <th scope="row">{{ $item['function_role'] ?? '–' }}</th>
                        <td>@foreach ($item['scopes'] as $type => $value){{ $type }}: {{ $value }}@if (! $loop->last), @endif @endforeach</td>
                        <td>{{ $item['valid_until'] !== null ? \EduKSX\Core\Data\Days::lastDay(\Carbon\CarbonImmutable::parse($item['valid_until'], 'UTC')) : '–' }}</td>
                        <td>{{ __('eduksx::access.assignment_status_'.$item['status']) }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @else
            <p>{{ __('eduksx::access.assignment_none') }}</p>
        @endif
    @endif
@endsection
