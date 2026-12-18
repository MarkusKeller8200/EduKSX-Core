@extends('eduksx::access.layout')
@section('title', __('eduksx::access.mapping'))
@section('content')
    <p>{{ $version > 0 ? __('eduksx::access.version_published', ['version' => $version]) : __('eduksx::access.version_template') }}</p>
    @if ($open !== [])
        <h2>{{ __('eduksx::access.open_versions') }}</h2>
        <ul>
            @foreach ($open as $item)
                <li><a href="{{ route('eduksx.access.version', ['id' => $item['id']]) }}">{{ __('eduksx::access.version_n', ['version' => $item['version']]) }}</a>: {{ __('eduksx::access.mapping_'.$item['state']) }}</li>
            @endforeach
        </ul>
    @endif
    <form method="post" action="{{ route('eduksx.access.mapping.store') }}">
        @csrf
        <p id="hinweis-auswahl">{{ __('eduksx::access.choice_hint') }}</p>
        @foreach ($lines as $index => $line)
            <fieldset @disabled(! $editable)>
                <legend>{{ $line['role'] }}</legend>
                <p>{{ __('eduksx::access.template') }}: {{ implode(', ', $line['template']) ?: '–' }}. {{ __('eduksx::access.effective') }}: {{ implode(', ', $line['effective']) ?: '–' }}.</p>
                <input type="hidden" name="lines[{{ $index }}][role]" value="{{ $line['role'] }}">
                @foreach (['standard', 'individual', 'none'] as $mode)
                    <label><input type="radio" name="lines[{{ $index }}][mode]" value="{{ $mode }}" @checked($line['state'] === $mode)> {{ __('eduksx::access.state_'.$mode) }}</label>
                @endforeach
                <div role="group" aria-label="{{ __('eduksx::access.module_roles') }}: {{ $line['role'] }}" aria-describedby="hinweis-auswahl">
                    @foreach ($moduleRoles as $moduleRole)
                        <label><input type="checkbox" name="lines[{{ $index }}][roles][]" value="{{ $moduleRole }}" @checked(in_array($moduleRole, $line['effective'], true))> {{ $moduleRole }}</label>
                    @endforeach
                </div>
            </fieldset>
        @endforeach
        @if ($editable)
            <p>{{ __('eduksx::access.preview_hint') }}</p>
            <button type="submit">{{ __('eduksx::access.preview') }}</button>
        @endif
    </form>
    @if ($editable && $version > 0)
        <form method="post" action="{{ route('eduksx.access.mapping.reset') }}">
            @csrf
            <button type="submit">{{ __('eduksx::access.reset') }}</button>
        </form>
    @endif
@endsection
