@extends('eduksx::access.layout')
@section('title', __('eduksx::access.handover_title'))
@section('content')
    <p>{{ __('eduksx::access.handover_intro') }}</p>
    <h2 id="bereit">{{ __('eduksx::access.handover_ready') }}</h2>
    @if ($ready === [])
        <p>{{ __('eduksx::access.handover_none') }}</p>
    @else
        <p id="hinweis">{{ __('eduksx::access.handover_hint', ['max' => $max]) }}</p>
        <form method="post" action="{{ route('eduksx.access.handover.store') }}">
            @csrf
            <fieldset aria-describedby="hinweis">
                <legend>{{ __('eduksx::access.handover_choose') }}</legend>
                <ul>
                    @foreach ($ready as $n => $item)
                        <li>
                            <input type="checkbox" id="u{{ $n }}" name="rollen[]" value="{{ $item['key'] }}" @checked($n < $max)>
                            <label for="u{{ $n }}">{{ $item['name'] }}: {{ $item['role'] }}@if ($item['until'] !== null), {{ __('eduksx::access.handover_until', ['date' => $item['until']]) }}@endif @if ($item['dormant'])({{ __('eduksx::access.handover_dormant') }})@endif</label>
                        </li>
                    @endforeach
                </ul>
            </fieldset>
            <button type="submit">{{ __('eduksx::access.handover_go') }}</button>
        </form>
    @endif
    @if ($held !== [])
        <h2>{{ __('eduksx::access.handover_held') }}</h2>
        <ul>
            @foreach ($held as $item)
                <li>{{ $item['name'] }}: {{ $item['role'] }}. {{ __('eduksx::access.handover_reason_'.$item['reason'], ['days' => $days]) }}</li>
            @endforeach
        </ul>
    @endif
@endsection
