@extends('eduksx::access.layout')
@section('title', __('eduksx::access.roles'))
@section('content')
    @if ($roles === [])
        <p>{{ __('eduksx::access.roles_none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.roles_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.role_name') }}</th>
                <th scope="col">{{ __('eduksx::access.role_key') }}</th>
                <th scope="col">{{ __('eduksx::access.role_parent') }}</th>
                <th scope="col">{{ __('eduksx::access.state') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($roles as $role)
                <tr>
                    <th scope="row"><a href="{{ route('eduksx.access.role', ['key' => $role['key']]) }}">{{ $role['name'] }}</a></th>
                    <td>{{ $role['key'] }}</td>
                    <td>{{ $role['parent'] }}</td>
                    <td>{{ __('eduksx::access.role_state_'.$role['state']) }}@if ($role['locked']), {{ __('eduksx::access.role_locked') }}@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if ($creatable)
        <h2>{{ __('eduksx::access.role_new') }}</h2>
        <form method="post" action="{{ route('eduksx.access.roles.store') }}">
            @csrf
            <p>
                <label for="rolle-name">{{ __('eduksx::access.role_name') }}</label>
                <input id="rolle-name" name="name" type="text" maxlength="100" required value="{{ old('name') }}" aria-describedby="rolle-name-hinweis">
                <span id="rolle-name-hinweis">{{ __('eduksx::access.role_name_hint') }}</span>
            </p>
            <p>
                <label for="rolle-key">{{ __('eduksx::access.role_key') }}</label>
                <input id="rolle-key" name="key" type="text" maxlength="120" required value="{{ old('key', 'org.') }}" aria-describedby="rolle-key-hinweis">
                <span id="rolle-key-hinweis">{{ __('eduksx::access.role_key_hint') }}</span>
            </p>
            <p>
                <label for="rolle-parent">{{ __('eduksx::access.role_parent') }}</label>
                <select id="rolle-parent" name="parent" required>
                    @foreach ($parents as $parent)
                        <option value="{{ $parent }}" @selected(old('parent') === $parent)>{{ $parent }}</option>
                    @endforeach
                </select>
            </p>
            <p>
                <input type="hidden" name="draft" value="0">
                <label><input type="checkbox" name="draft" value="1" @checked(old('draft', '1') === '1')> {{ __('eduksx::access.role_as_draft') }}</label>
            </p>
            <button type="submit">{{ __('eduksx::access.role_save') }}</button>
        </form>
    @endif
@endsection
