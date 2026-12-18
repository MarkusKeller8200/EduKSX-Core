@extends('eduksx::access.layout')
@section('title', $role['name'])
@section('content')
    <dl>
        <dt>{{ __('eduksx::access.role_key') }}</dt>
        <dd>{{ $role['key'] }}</dd>
        <dt>{{ __('eduksx::access.role_parent') }}</dt>
        <dd>{{ $role['parent'] }}</dd>
        <dt>{{ __('eduksx::access.state') }}</dt>
        <dd>{{ __('eduksx::access.role_state_'.$role['state']) }}@if ($locked), {{ __('eduksx::access.role_locked') }}@endif</dd>
        @if ($role['successor'] !== null)
            <dt>{{ __('eduksx::access.role_successor') }}</dt>
            <dd>{{ $role['successor'] }}</dd>
        @endif
    </dl>
    @if ($impact !== null)
        <h2>{{ __('eduksx::access.role_impact') }}</h2>
        <ul>
            <li>{{ __('eduksx::access.role_impact_roles') }}: {{ implode(', ', $impact['roles']) ?: '–' }}</li>
            <li>{{ __('eduksx::access.role_impact_assignments') }}: {{ $impact['assignments'] }}</li>
            <li>{{ __('eduksx::access.role_impact_mapped') }}: {{ $impact['mapped'] ? __('eduksx::access.yes') : __('eduksx::access.no') }}</li>
        </ul>
    @endif
    @if ($resume !== null)
        <h2>{{ __('eduksx::access.role_resume') }}</h2>
        <ul>
            <li>{{ __('eduksx::access.role_resume_roles') }}: {{ implode(', ', $resume['roles']) ?: '–' }}</li>
            <li>{{ __('eduksx::access.role_resume_locked') }}: {{ implode(', ', $resume['still_locked']) ?: '–' }}</li>
            <li>{{ __('eduksx::access.role_impact_assignments') }}: {{ $resume['assignments'] }}</li>
        </ul>
    @endif
    @foreach ($steps as $step)
        <form method="post" action="{{ route('eduksx.access.role.step', ['key' => $role['key'], 'step' => $step]) }}">
            @csrf
            @if ($step === 'abloesen')
                <label for="nachfolge">{{ __('eduksx::access.role_successor') }}</label>
                <select id="nachfolge" name="successor">
                    <option value="">{{ __('eduksx::access.role_no_successor') }}</option>
                    @foreach ($successors as $other)
                        <option value="{{ $other }}">{{ $other }}</option>
                    @endforeach
                </select>
            @endif
            @if ($step === 'archivieren')
                <label><input type="checkbox" name="bestaetigt" value="1" required> {{ __('eduksx::access.confirm_final') }}</label>
            @endif
            <button type="submit">{{ __('eduksx::access.role_step_'.$step) }}</button>
        </form>
    @endforeach
    <p><a href="{{ route('eduksx.access.roles') }}">{{ __('eduksx::access.role_back') }}</a></p>
@endsection
