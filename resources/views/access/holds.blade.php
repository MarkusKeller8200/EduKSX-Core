@extends('eduksx::access.layout')
@section('title', __('eduksx::access.holds'))
@section('content')
    <p>{{ __('eduksx::access.hold_intro', ['years' => $maxYears]) }}</p>

    <h2>{{ __('eduksx::access.hold_requests') }}</h2>
    @if ($requests === [])
        <p>{{ __('eduksx::access.hold_requests_none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.hold_requests_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.hold_step') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_case') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_selection') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_review') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_requested_at') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($requests as $item)
                <tr>
                    <th scope="row" id="a-{{ $item['id'] }}">{{ __('eduksx::access.hold_step_'.$item['step']) }}</th>
                    <td>{{ $item['case_ref'] ?? ($item['hold_id'] ?? '–') }}@if ($item['kind'] !== null) ({{ __('eduksx::access.hold_kind_'.$item['kind']) }})@endif</td>
                    <td>{{ $item['selection'] ?? '–' }}</td>
                    <td>{{ $item['review_on'] ?? '–' }}</td>
                    <td>{{ $item['requested_at'] }}</td>
                    <td>
                        @if ($item['own'])
                            {{ __('eduksx::access.assignment_second_person') }}
                        @else
                            <form method="post" action="{{ route('eduksx.access.hold.decide', ['id' => $item['id'], 'step' => 'bestaetigen']) }}">
                                @csrf
                                <button type="submit" id="ab-{{ $item['id'] }}" aria-labelledby="ab-{{ $item['id'] }} a-{{ $item['id'] }}">{{ __('eduksx::access.hold_confirm') }}</button>
                            </form>
                        @endif
                        <form method="post" action="{{ route('eduksx.access.hold.decide', ['id' => $item['id'], 'step' => 'ablehnen']) }}">
                            @csrf
                            <button type="submit" id="aa-{{ $item['id'] }}" aria-labelledby="aa-{{ $item['id'] }} a-{{ $item['id'] }}">{{ $item['own'] ? __('eduksx::access.hold_withdraw') : __('eduksx::access.hold_reject') }}</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>{{ __('eduksx::access.hold_running') }}</h2>
    @if ($holds === [])
        <p>{{ __('eduksx::access.hold_none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.hold_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.hold_case') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_kind') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_entries') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_review') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($holds as $hold)
                <tr>
                    <th scope="row" id="h-{{ $hold['id'] }}">{{ $hold['case_ref'] }}</th>
                    <td>{{ __('eduksx::access.hold_kind_'.$hold['kind']) }}</td>
                    <td>{{ $hold['entries'] }}</td>
                    <td>{{ $hold['review_on'] }}@if ($hold['overdue']) <strong>{{ __('eduksx::access.hold_overdue') }}</strong>@endif</td>
                    <td>
                        @if ($hold['pending'])
                            {{ __('eduksx::access.hold_pending') }}
                        @else
                            <form method="post" action="{{ route('eduksx.access.holds.store') }}">
                                @csrf
                                <input type="hidden" name="schritt" value="verlaengern">
                                <input type="hidden" name="halt" value="{{ $hold['id'] }}">
                                <label for="u-{{ $hold['id'] }}">{{ __('eduksx::access.hold_review_new') }}</label>
                                <input type="date" id="u-{{ $hold['id'] }}" name="ueberpruefung" required>
                                <button type="submit" id="hv-{{ $hold['id'] }}" aria-labelledby="hv-{{ $hold['id'] }} h-{{ $hold['id'] }}">{{ __('eduksx::access.hold_extend') }}</button>
                            </form>
                            <form method="post" action="{{ route('eduksx.access.holds.store') }}">
                                @csrf
                                <input type="hidden" name="schritt" value="aufheben">
                                <input type="hidden" name="halt" value="{{ $hold['id'] }}">
                                <button type="submit" id="ha-{{ $hold['id'] }}" aria-labelledby="ha-{{ $hold['id'] }} h-{{ $hold['id'] }}">{{ __('eduksx::access.hold_release') }}</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    <h2>{{ __('eduksx::access.hold_new') }}</h2>
    <p>{{ __('eduksx::access.hold_new_intro') }}</p>
    <form method="post" action="{{ route('eduksx.access.holds.store') }}">
        @csrf
        <input type="hidden" name="schritt" value="setzen">
        <p>
            <label for="geschaeftsnummer">{{ __('eduksx::access.hold_case') }}</label>
            <input type="text" id="geschaeftsnummer" name="geschaeftsnummer" required maxlength="100" autocomplete="off" aria-describedby="geschaeftsnummer-hinweis">
            <span id="geschaeftsnummer-hinweis">{{ __('eduksx::access.hold_case_hint') }}</span>
        </p>
        <p>
            <label for="anlass">{{ __('eduksx::access.hold_kind') }}</label>
            <select id="anlass" name="anlass" required>
                @foreach ($kinds as $kind)
                    <option value="{{ $kind }}">{{ __('eduksx::access.hold_kind_'.$kind) }}</option>
                @endforeach
            </select>
        </p>
        <fieldset>
            <legend>{{ __('eduksx::access.hold_selection') }}</legend>
            <p>
                <label for="ziel_art">{{ __('eduksx::access.hold_target_type') }}</label>
                <input type="text" id="ziel_art" name="ziel_art" maxlength="40" autocomplete="off" aria-describedby="ziel-hinweis">
                <span id="ziel-hinweis">{{ __('eduksx::access.hold_target_hint') }}</span>
            </p>
            <p>
                <label for="konto">{{ __('eduksx::access.hold_target_id') }}</label>
                <input type="text" id="konto" name="konto" required maxlength="255" autocomplete="off">
            </p>
            <p>
                <label for="von">{{ __('eduksx::access.audit_from') }}</label>
                <input type="date" id="von" name="von" aria-describedby="tage-hinweis">
                <label for="bis">{{ __('eduksx::access.audit_to') }}</label>
                <input type="date" id="bis" name="bis" aria-describedby="tage-hinweis">
                <span id="tage-hinweis">{{ __('eduksx::access.audit_days') }}</span>
            </p>
        </fieldset>
        <p>
            <label for="ueberpruefung">{{ __('eduksx::access.hold_review') }}</label>
            <input type="date" id="ueberpruefung" name="ueberpruefung" required aria-describedby="ueberpruefung-hinweis">
            <span id="ueberpruefung-hinweis">{{ __('eduksx::access.hold_review_hint') }}</span>
        </p>
        <button type="submit">{{ __('eduksx::access.hold_request') }}</button>
    </form>
@endsection
