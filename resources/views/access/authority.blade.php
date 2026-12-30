@extends('eduksx::access.layout')
@section('title', __('eduksx::access.authority'))
@section('content')
    <p>{{ __('eduksx::access.authority_intro') }}</p>
    <p>{{ __('eduksx::access.authority_factor') }}</p>

    <h2>{{ __('eduksx::access.holds') }}</h2>
    <p>{{ __('eduksx::access.authority_holds_intro') }}</p>
    @if ($ownHold)
        <p>{{ __('eduksx::access.authority_holds_own') }} <a href="{{ route('eduksx.access.holds') }}">{{ __('eduksx::access.authority_holds_link') }}</a></p>
    @elseif (($holds ?? []) === [])
        <p>{{ __('eduksx::access.hold_requests_none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.hold_requests_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.hold_step') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_kind') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_selection') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_review') }}</th>
                <th scope="col">{{ __('eduksx::access.hold_requested_at') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($holds as $item)
                <tr>
                    <th scope="row" id="h-{{ $item['id'] }}">{{ __('eduksx::access.hold_step_'.$item['step']) }}</th>
                    <td>{{ $item['kind'] !== null ? __('eduksx::access.hold_kind_'.$item['kind']) : '–' }}</td>
                    <td>{{ $item['selection'] !== null ? __('eduksx::access.authority_selection_'.$item['selection']) : '–' }}</td>
                    <td>{{ $item['review_on'] ?? '–' }}</td>
                    <td id="hd-{{ $item['id'] }}">{{ $item['requested_at'] }}</td>
                    <td>
                        <form method="post" action="{{ route('eduksx.access.authority.confirm', ['step' => 'halt', 'id' => $item['id']]) }}">
                            @csrf
                            <button type="submit" id="hb-{{ $item['id'] }}" aria-labelledby="hb-{{ $item['id'] }} h-{{ $item['id'] }} hd-{{ $item['id'] }}">{{ __('eduksx::access.hold_confirm') }}</button>
                        </form>
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif

    @if ($restrictions !== null)
        <h2>{{ __('eduksx::access.authority_restrictions') }}</h2>
        <p>{{ __('eduksx::access.authority_restrictions_intro') }}</p>
        @if ($restrictions === [])
            <p>{{ __('eduksx::access.authority_restrictions_none') }}</p>
        @else
            <table>
                <caption>{{ __('eduksx::access.authority_restrictions_caption') }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.hold_case') }}</th>
                    <th scope="col">{{ __('eduksx::access.hold_requested_at') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($restrictions as $item)
                    <tr>
                        <th scope="row" id="e-{{ $item['id'] }}">{{ $item['case_ref'] }}</th>
                        <td>{{ $item['requested_at'] }}</td>
                        <td>
                            <form method="post" action="{{ route('eduksx.access.authority.confirm', ['step' => 'einschraenkung', 'id' => $item['id']]) }}">
                                @csrf
                                <button type="submit" id="eb-{{ $item['id'] }}" aria-labelledby="eb-{{ $item['id'] }} e-{{ $item['id'] }}">{{ __('eduksx::access.authority_restriction_confirm') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endif

    @if ($unlock)
        <h2>{{ __('eduksx::access.authority_unlock') }}</h2>
        <p>{{ __('eduksx::access.authority_unlock_intro') }}</p>
        <form method="post" action="{{ route('eduksx.access.authority.unlock') }}">
            @csrf
            <p>
                <label for="konto">{{ __('eduksx::access.authority_unlock_account') }}</label><br>
                <input type="text" id="konto" name="konto" required maxlength="255" autocomplete="off" autocapitalize="none" spellcheck="false" aria-describedby="konto-hilfe{{ $errors->has('konto') ? ' konto-fehler' : '' }}" @if ($errors->has('konto')) aria-invalid="true" @endif>
            </p>
            @error('konto')
                <p id="konto-fehler">{{ $message }}</p>
            @enderror
            <p id="konto-hilfe">{{ __('eduksx::access.authority_unlock_hint') }}</p>
            <button type="submit">{{ __('eduksx::access.authority_unlock_submit') }}</button>
        </form>
    @endif
@endsection
