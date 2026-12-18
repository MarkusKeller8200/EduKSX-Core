@extends('eduksx::access.layout')
@section('title', __('eduksx::access.version_n', ['version' => $version['version']]))
@section('content')
    <p>{{ __('eduksx::access.state') }}: {{ __('eduksx::access.mapping_'.$version['state']) }}</p>
    @if ($version['outdated'])
        <p role="alert">{{ __('eduksx::access.outdated') }}</p>
    @endif
    @if ($version['content'] !== [])
        <h2>{{ __('eduksx::access.content') }}</h2>
        <ul>
            @foreach ($version['content'] as $role => $moduleRoles)
                <li>{{ $role }}: {{ implode(', ', $moduleRoles) ?: __('eduksx::access.state_none') }}</li>
            @endforeach
        </ul>
    @endif
    @if (! in_array($version['state'], ['draft', 'validated', 'submitted', 'approved'], true))
        <p>{{ __('eduksx::access.closed') }}</p>
    @elseif ($version['roles'] === [])
        <p>{{ __('eduksx::access.no_effect') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.impact_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                <th scope="col">{{ __('eduksx::access.gained') }}</th>
                <th scope="col">{{ __('eduksx::access.lost') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($version['roles'] as $role => $change)
                <tr>
                    <th scope="row">{{ $role }}</th>
                    @foreach (['gained', 'lost'] as $side)
                        <td>
                            @forelse ($change[$side] as $key)
                                {{ $abilities[$key]['label'] ?? $key }} ({{ $key }}{{ ($abilities[$key]['sensitive'] ?? false) ? ', '.__('eduksx::access.sensitive') : '' }}{{ ($abilities[$key]['elevated'] ?? false) ? ', '.__('eduksx::access.elevated') : '' }})@if (! $loop->last); @endif
                            @empty
                                –
                            @endforelse
                        </td>
                    @endforeach
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if ($version['needs_approval'] && in_array($version['state'], ['validated', 'submitted'], true))
        <p>{{ __('eduksx::access.second_person') }}</p>
    @endif
    @foreach ($steps as $step)
        <form method="post" action="{{ route('eduksx.access.version.step', ['id' => $version['id'], 'step' => $step]) }}">
            @csrf
            <button type="submit">{{ __('eduksx::access.step_'.$step) }}</button>
        </form>
    @endforeach
    <p><a href="{{ route('eduksx.access.mapping') }}">{{ __('eduksx::access.back') }}</a></p>
@endsection
