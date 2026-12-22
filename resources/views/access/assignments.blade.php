@extends('eduksx::access.layout')
@section('title', __('eduksx::access.assignments'))
@section('content')
    @foreach ($problems as $problem)
        <p role="alert">{{ $problem }}</p>
    @endforeach
    @if ($sessionRoles !== null)
        <h2>{{ __('eduksx::access.session_roles') }}</h2>
        <ul>
            @foreach ($sessionRoles as $role)
                <li>{{ $role }}</li>
            @endforeach
        </ul>
        <p>{{ __('eduksx::access.session_roles_hint') }}</p>
    @endif
    @if ($led)
        <p>{{ __('eduksx::access.organization_led') }}</p>
    @endif
    @if ($pending !== [])
        <h2>{{ __('eduksx::access.assignment_pending') }}</h2>
        <table>
            <caption>{{ __('eduksx::access.assignment_pending_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.assignment_account') }}</th>
                <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_scope') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_until') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($pending as $item)
                <tr>
                    <th scope="row" id="a-{{ $item['id'] }}">{{ $item['subject'] }}</th>
                    <td>{{ $item['function_role'] ?? '–' }}@if ($item['sensitive']) ({{ __('eduksx::access.sensitive') }})@endif</td>
                    <td>@foreach ($item['scopes'] as $type => $value){{ $type }}: {{ $value }}@if (! $loop->last), @endif @endforeach</td>
                    <td>{{ $item['valid_until'] !== null ? substr($item['valid_until'], 0, 10) : '–' }}</td>
                    <td>
                        @if ($approving && ! $item['own'])
                            @foreach ($led ? ['ablehnen'] : ['genehmigen', 'ablehnen'] as $step)
                                <form method="post" action="{{ route('eduksx.access.assignment.step', ['id' => $item['id'], 'step' => $step]) }}">
                                    @csrf
                                    @if ($step === 'ablehnen')
                                        <label><input type="checkbox" name="bestaetigt" value="1" required> {{ __('eduksx::access.confirm_final') }}</label>
                                    @endif
                                    <button type="submit" id="ab-{{ $item['id'] }}-{{ $step }}" aria-labelledby="ab-{{ $item['id'] }}-{{ $step }} a-{{ $item['id'] }}">{{ __('eduksx::access.assignment_step_'.$step) }}</button>
                                </form>
                            @endforeach
                        @else
                            {{ __('eduksx::access.assignment_second_person') }}
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    @if ($readable)
        <h2>{{ __('eduksx::access.assignment_lookup') }}</h2>
        <form method="post" action="{{ route('eduksx.access.assignments.account') }}">
            @csrf
            <label for="suche-konto">{{ __('eduksx::access.assignment_account') }}</label>
            <input id="suche-konto" name="konto" type="text" maxlength="255" required value="{{ $account ?? '' }}" aria-describedby="suche-konto-hinweis">
            <span id="suche-konto-hinweis">{{ __('eduksx::access.assignment_lookup_hint') }}</span>
            <button type="submit">{{ __('eduksx::access.assignment_show') }}</button>
        </form>
    @endif
    @if ($account !== null)
        @if ($accountLocked)
            <p>{{ __('eduksx::access.account_locked') }}</p>
        @endif
        @if ($accountSteps)
            @php $lock = $accountLocked ? 'entsperren' : 'sperren'; @endphp
            <form method="post" action="{{ route('eduksx.access.assignments.lock', ['step' => $lock]) }}">
                @csrf
                <input type="hidden" name="konto" value="{{ $account }}">
                <button type="submit">{{ __('eduksx::access.account_step_'.$lock) }}</button>
            </form>
        @endif
        @if ($list === [])
            <p>{{ __('eduksx::access.assignment_none') }}</p>
        @else
            <table>
                <caption>{{ __('eduksx::access.assignment_caption', ['account' => $account]) }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_scope') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_until') }}</th>
                    <th scope="col">{{ __('eduksx::access.state') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($list as $item)
                    <tr>
                        <th scope="row" id="z-{{ $item['id'] }}">{{ $item['function_role'] ?? '–' }}</th>
                        <td>@foreach ($item['scopes'] as $type => $value){{ $type }}: {{ $value }}@if (! $loop->last), @endif @endforeach</td>
                        <td>{{ $item['valid_until'] !== null ? substr($item['valid_until'], 0, 10) : '–' }}</td>
                        <td>{{ __('eduksx::access.assignment_status_'.$item['status']) }}@if (isset($item['dormant'])): {{ __('eduksx::access.dormant_reason_'.$item['dormant']['reason']) }}, {{ __('eduksx::access.dormant_since', ['date' => substr($item['dormant']['since'], 0, 10)]) }}@endif</td>
                        <td>
                            @php
                                $steps = match (true) {
                                    $item['status'] === 'assignment_locked' => [...($suspending && ! $led ? ['entsperren'] : []), ...($revoking ? ['entziehen'] : [])],
                                    in_array($item['status'], ['effective', 'account_locked', 'role_locked', 'source_not_effective', 'not_yet_valid'], true) => [...($suspending ? ['sperren'] : []), ...($revoking ? ['entziehen'] : [])],
                                    isset($item['dormant']) => [...($creatable && ! $led && $item['dormant']['reason'] !== 'organization' ? ['neu-vergeben'] : []), ...($revoking ? ['entziehen'] : [])],
                                    default => [],
                                };
                            @endphp
                            @forelse ($steps as $step)
                                <form method="post" action="{{ route('eduksx.access.assignment.step', ['id' => $item['id'], 'step' => $step]) }}">
                                    @csrf
                                    @if ($step === 'entziehen')
                                        <label><input type="checkbox" name="bestaetigt" value="1" required> {{ __('eduksx::access.confirm_final') }}</label>
                                    @endif
                                    <button type="submit" id="zb-{{ $item['id'] }}-{{ $step }}" aria-labelledby="zb-{{ $item['id'] }}-{{ $step }} z-{{ $item['id'] }}">{{ __('eduksx::access.assignment_step_'.$step) }}</button>
                                </form>
                            @empty
                                –
                            @endforelse
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
    @endif
    @if ($creatable && ! $led)
        <h2>{{ __('eduksx::access.assignment_new') }}</h2>
        <form method="post" action="{{ route('eduksx.access.assignments.store') }}">
            @csrf
            <p>
                <label for="neu-konto">{{ __('eduksx::access.assignment_account') }}</label>
                <input id="neu-konto" name="konto" type="text" maxlength="255" required value="{{ old('konto', $account ?? '') }}">
            </p>
            <p>
                <label for="neu-rolle">{{ __('eduksx::access.function_role') }}</label>
                <select id="neu-rolle" name="rolle" required>
                    @foreach ($roles as $role)
                        <option value="{{ $role }}" @selected(old('rolle') === $role)>{{ $role }}</option>
                    @endforeach
                </select>
            </p>
            <p>
                <label for="neu-typ">{{ __('eduksx::access.assignment_scope_type') }}</label>
                <select id="neu-typ" name="bereich_typ" required>
                    @foreach ($scopeTypes as $type)
                        <option value="{{ $type }}" @selected(old('bereich_typ', 'organization') === $type)>{{ $type }}</option>
                    @endforeach
                </select>
            </p>
            <p>
                <label for="neu-wert">{{ __('eduksx::access.assignment_scope_value') }}</label>
                <input id="neu-wert" name="bereich_wert" type="text" maxlength="255" value="{{ old('bereich_wert') }}" aria-describedby="neu-wert-hinweis">
                <span id="neu-wert-hinweis">{{ __('eduksx::access.assignment_scope_hint') }}</span>
            </p>
            <p>
                <label for="neu-ab">{{ __('eduksx::access.assignment_from') }}</label>
                <input id="neu-ab" name="gueltig_ab" type="date" required value="{{ old('gueltig_ab', now('UTC')->format('Y-m-d')) }}">
            </p>
            <p>
                <label for="neu-bis">{{ __('eduksx::access.assignment_until') }}</label>
                <input id="neu-bis" name="gueltig_bis" type="date" value="{{ old('gueltig_bis') }}">
            </p>
            <p>
                <label for="neu-grundlage">{{ __('eduksx::access.assignment_basis') }}</label>
                <input id="neu-grundlage" name="grundlage" type="text" maxlength="200" value="{{ old('grundlage') }}" aria-describedby="neu-grundlage-hinweis">
                <span id="neu-grundlage-hinweis">{{ __('eduksx::access.assignment_basis_hint') }}</span>
            </p>
            <button type="submit">{{ __('eduksx::access.assignment_save') }}</button>
        </form>
    @endif
@endsection
