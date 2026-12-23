@extends('eduksx::access.layout')
@section('title', __('eduksx::access.module_roles_title'))
@section('content')
    @if ($outcome !== null)
        <p role="{{ $outcomeDone || $outcome === 'cancelled' ? 'status' : 'alert' }}">{{ __($outcomeDone || $outcome === 'cancelled' ? 'eduksx::access.module_roles_result_'.$outcome : 'eduksx::access.module_roles_problem_'.$outcome) }}</p>
    @endif
    <p>{{ __('eduksx::access.module_roles_intro') }}</p>
    @if ($data === null)
        <p>{{ __('eduksx::access.module_roles_load_'.($problem === 'unavailable' ? 'unavailable' : 'not_possible')) }}</p>
    @else
        <p>{{ __('eduksx::access.module_roles_for', ['school' => $data['organization']['name']]) }}</p>
        @if ($data['review_pending'])
            <p role="status">{{ __('eduksx::access.module_roles_problem_review_pending') }}</p>
        @endif
        @if ($data['contact'] !== null)
            <p>{{ __('eduksx::access.module_roles_office') }}: <a href="{{ $data['contact']['type'] === 'email' ? 'mailto:'.$data['contact']['value'] : $data['contact']['value'] }}">{{ $data['contact']['value'] }}</a></p>
        @endif

        <form method="post" action="{{ route('eduksx.access.module-roles.search') }}" role="search">
            @csrf
            <label for="suche">{{ __('eduksx::access.module_roles_search') }}</label>
            <input type="search" id="suche" name="suche" value="{{ $search }}" maxlength="100" autocomplete="off">
            <button type="submit">{{ __('eduksx::access.module_roles_search_go') }}</button>
        </form>

        <h2>{{ __('eduksx::access.module_roles_people') }}</h2>
        @if ($data['people'] === [])
            <p>{{ __('eduksx::access.module_roles_none') }}</p>
        @else
            <p>{{ __('eduksx::access.module_roles_ident_hint') }}</p>
        @endif
        @foreach ($data['people'] as $p => $person)
            <section aria-labelledby="p{{ $p }}">
                <h3 id="p{{ $p }}">{{ $person['name'] }}@if ($person['self']) ({{ __('eduksx::access.module_roles_self') }})@endif</h3>
                @if ($person['roles'] === [])
                    <p>{{ __('eduksx::access.module_roles_no_roles') }}</p>
                @else
                    <ul>
                        @foreach ($person['roles'] as $r => $role)
                            <li>
                                <strong id="r{{ $p }}-{{ $r }}">{{ $role['name'] }}</strong>: {{ __('eduksx::access.module_roles_state_'.$role['state']) }}
                                @if ($role['suspension'] !== null)
                                    ({{ __('eduksx::access.module_roles_suspended_days', $role['suspension']) }})
                                @endif
                                @if ($role['pending'] !== null)
                                    <br>{{ __('eduksx::access.module_roles_pending_'.$role['pending']) }}
                                @endif
                                @foreach ($role['sources'] as $source)
                                    <br>{{ __('eduksx::access.module_roles_origin_'.$source['origin']) }}@if ($source['valid_until'] !== null), {{ __('eduksx::access.module_roles_until', ['date' => $source['valid_until']]) }}@endif
                                @endforeach
                                @foreach (['revoke' => 'entziehen', 'resume' => 'aufheben'] as $action => $path)
                                    @if (in_array($action, $role['actions'], true))
                                        <form method="post" action="{{ route('eduksx.access.module-roles.step', ['step' => $path]) }}">
                                            @csrf
                                            <input type="hidden" name="person" value="{{ $person['id'] }}">
                                            <input type="hidden" name="rolle" value="{{ $role['role'] }}">
                                            <button type="submit" id="b{{ $p }}-{{ $r }}-{{ $action }}" aria-labelledby="b{{ $p }}-{{ $r }}-{{ $action }} r{{ $p }}-{{ $r }} p{{ $p }}">{{ __('eduksx::access.module_roles_step_'.$action) }}</button>
                                        </form>
                                    @endif
                                @endforeach
                                @if (in_array('suspend', $role['actions'], true) && ! $data['review_pending'])
                                    <details>
                                        <summary id="s{{ $p }}-{{ $r }}" aria-labelledby="s{{ $p }}-{{ $r }} r{{ $p }}-{{ $r }} p{{ $p }}">{{ __('eduksx::access.module_roles_step_suspend') }}</summary>
                                        <form method="post" action="{{ route('eduksx.access.module-roles.step', ['step' => 'aussetzen']) }}" aria-labelledby="s{{ $p }}-{{ $r }} r{{ $p }}-{{ $r }} p{{ $p }}">
                                            @csrf
                                            <input type="hidden" name="person" value="{{ $person['id'] }}">
                                            <input type="hidden" name="rolle" value="{{ $role['role'] }}">
                                            <p id="h{{ $p }}-{{ $r }}">{{ __('eduksx::access.module_roles_suspend_hint', ['date' => $data['limits']['suspend_alone_until']]) }}</p>
                                            <label for="ab{{ $p }}-{{ $r }}">{{ __('eduksx::access.module_roles_suspend_until') }}</label>
                                            <input type="date" id="ab{{ $p }}-{{ $r }}" name="bis" required min="{{ $data['limits']['earliest_end'] }}" max="{{ $data['limits']['suspend_until'] }}" aria-describedby="h{{ $p }}-{{ $r }}">
                                            <label for="ag{{ $p }}-{{ $r }}">{{ __('eduksx::access.module_roles_reason') }}</label>
                                            <select id="ag{{ $p }}-{{ $r }}" name="grund" required>
                                                <option value="">{{ __('eduksx::access.module_roles_choose') }}</option>
                                                @foreach ($reasons as $reason)
                                                    <option value="{{ $reason }}">{{ __('eduksx::access.module_roles_reason_'.$reason) }}</option>
                                                @endforeach
                                            </select>
                                            <button type="submit" id="b{{ $p }}-{{ $r }}-suspend" aria-describedby="s{{ $p }}-{{ $r }} r{{ $p }}-{{ $r }} p{{ $p }}">{{ __('eduksx::access.module_roles_to_ident') }}</button>
                                        </form>
                                    </details>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($person['assignable'] !== [] && ! $data['review_pending'])
                    <details>
                        <summary id="s{{ $p }}" aria-labelledby="s{{ $p }} p{{ $p }}">{{ __('eduksx::access.module_roles_step_assign') }}</summary>
                        <form method="post" action="{{ route('eduksx.access.module-roles.step', ['step' => 'vergeben']) }}" aria-labelledby="s{{ $p }} p{{ $p }}">
                            @csrf
                            <input type="hidden" name="person" value="{{ $person['id'] }}">
                            <label for="vr{{ $p }}">{{ __('eduksx::access.module_roles_role') }}</label>
                            <select id="vr{{ $p }}" name="rolle" required>
                                <option value="">{{ __('eduksx::access.module_roles_choose') }}</option>
                                @foreach ($data['assignable_roles'] as $role)
                                    @if (in_array($role['role'], $person['assignable'], true))
                                        <option value="{{ $role['role'] }}">{{ $role['name'] }}@if ($role['second_person']) ({{ __('eduksx::access.module_roles_second_person') }})@endif</option>
                                    @endif
                                @endforeach
                            </select>
                            <label for="vb{{ $p }}">{{ __('eduksx::access.module_roles_valid_until') }}</label>
                            <input type="date" id="vb{{ $p }}" name="bis" required min="{{ $data['limits']['earliest_end'] }}" max="{{ $data['limits']['assign_until'] }}">
                            <button type="submit" id="b{{ $p }}-assign" aria-describedby="s{{ $p }} p{{ $p }}">{{ __('eduksx::access.module_roles_to_ident') }}</button>
                        </form>
                    </details>
                @endif
            </section>
        @endforeach

        @if ($page > 1 || $more)
            <form method="post" action="{{ route('eduksx.access.module-roles.search') }}">
                @csrf
                <input type="hidden" name="suche" value="{{ $search }}">
                @if ($page > 1)
                    <button type="submit" name="seite" value="{{ $page - 1 }}">{{ __('eduksx::access.module_roles_previous') }}</button>
                @endif
                @if ($more)
                    <button type="submit" name="seite" value="{{ $page + 1 }}">{{ __('eduksx::access.module_roles_next') }}</button>
                @endif
            </form>
        @endif
    @endif
@endsection
