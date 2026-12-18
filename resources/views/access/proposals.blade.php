@extends('eduksx::access.layout')
@section('title', __('eduksx::access.proposals'))
@section('content')
    <p>{{ __('eduksx::access.proposal_intro', ['days' => $days]) }}</p>
    @if ($proposals === [])
        <p>{{ __('eduksx::access.proposal_none') }}</p>
    @else
        @foreach ($proposals as $item)
            <section aria-labelledby="v-{{ $item['id'] }}">
                <h2 id="v-{{ $item['id'] }}">{{ $item['subject'] }}: {{ $item['role'] }}</h2>
                <p>{{ __('eduksx::access.proposal_previous') }}: {{ $item['previous_role'] }} · {{ __('eduksx::access.proposal_expires') }}: {{ $item['expires_at']->format('Y-m-d') }}</p>
                <form method="post" action="{{ route('eduksx.access.proposal.decide', ['id' => $item['id'], 'step' => 'bestaetigen']) }}">
                    @csrf
                    <p>
                        <label for="t-{{ $item['id'] }}">{{ __('eduksx::access.assignment_scope_type') }}</label>
                        <select id="t-{{ $item['id'] }}" name="bereich_typ" required>
                            @foreach ($scopeTypes as $type)
                                <option value="{{ $type }}">{{ $type }}</option>
                            @endforeach
                        </select>
                    </p>
                    <p>
                        <label for="w-{{ $item['id'] }}">{{ __('eduksx::access.assignment_scope_value') }}</label>
                        <input type="text" id="w-{{ $item['id'] }}" name="bereich_wert" maxlength="255" autocomplete="off">
                    </p>
                    <p>
                        <label for="b-{{ $item['id'] }}">{{ __('eduksx::access.assignment_until') }}</label>
                        <input type="date" id="b-{{ $item['id'] }}" name="gueltig_bis">
                    </p>
                    <p>
                        <label for="g-{{ $item['id'] }}">{{ __('eduksx::access.assignment_basis') }}</label>
                        <input type="text" id="g-{{ $item['id'] }}" name="grundlage" maxlength="200" autocomplete="off">
                    </p>
                    <button type="submit" id="vs-{{ $item['id'] }}" aria-labelledby="vs-{{ $item['id'] }} v-{{ $item['id'] }}">{{ __('eduksx::access.proposal_confirm') }}</button>
                </form>
                <form method="post" action="{{ route('eduksx.access.proposal.decide', ['id' => $item['id'], 'step' => 'ablehnen']) }}">
                    @csrf
                    <button type="submit" id="va-{{ $item['id'] }}" aria-labelledby="va-{{ $item['id'] }} v-{{ $item['id'] }}">{{ __('eduksx::access.proposal_reject') }}</button>
                </form>
            </section>
        @endforeach
    @endif
@endsection
