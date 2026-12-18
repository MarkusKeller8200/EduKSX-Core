@extends('eduksx::access.layout')
@section('title', __('eduksx::access.matrix'))
@section('content')
    <p>{{ $version > 0 ? __('eduksx::access.version_published', ['version' => $version]) : __('eduksx::access.version_template') }}</p>
    <table>
        <caption>{{ __('eduksx::access.matrix_caption') }}</caption>
        <thead>
        <tr>
            <th scope="col">{{ __('eduksx::access.function_role') }}</th>
            <th scope="col">{{ __('eduksx::access.state') }}</th>
            <th scope="col">{{ __('eduksx::access.module_roles') }}</th>
            <th scope="col">{{ __('eduksx::access.abilities') }}</th>
        </tr>
        </thead>
        <tbody>
        @foreach ($rows as $row)
            <tr>
                <th scope="row">{{ $row['function_role'] }}</th>
                <td>{{ __('eduksx::access.state_'.$row['state']) }}</td>
                <td>{{ implode(', ', $row['module_roles']) ?: '–' }}</td>
                <td>
                    @forelse ($row['abilities'] as $ability)
                        {{ $ability['label'] !== '' ? $ability['label'] : $ability['key'] }} ({{ $ability['key'] }}@if ($ability['sensitive']), {{ __('eduksx::access.sensitive') }}@endif)@if (! $loop->last), @endif
                    @empty
                        –
                    @endforelse
                </td>
            </tr>
        @endforeach
        </tbody>
    </table>
@endsection
