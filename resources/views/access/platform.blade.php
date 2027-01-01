@extends('eduksx::access.layout')
@section('title', __('eduksx::access.platform'))
@section('content')
    @if ($operator)
        <p>{{ __('eduksx::access.platform_intro', ['months' => $maxMonths, 'review' => $reviewMonths]) }}</p>
    @endif
    @if ($granter)
        <p>{{ __('eduksx::access.platform_light_intro', ['months' => $maxMonths, 'review' => $lightReviewMonths]) }}</p>
    @endif
    @if (! $fresh)
        <p>{{ __('eduksx::access.platform_step_up') }}</p>
        @if ($stepUp !== null)
            <p><a href="{{ $stepUp }}">{{ __('eduksx::access.platform_step_up_link') }}</a></p>
        @endif
    @else
        @if ($cutover !== null)
            <h2 id="ident-wechsel">{{ __('eduksx::access.cutover') }}</h2>
            <p>{{ __('eduksx::access.cutover_intro', ['needed' => $cutover['needed']]) }}</p>
            <p>{{ __('eduksx::access.cutover_count', ['confirmed' => $cutover['confirmed'], 'needed' => $cutover['needed']]) }}</p>
            @if ($cutover['own_until'] !== null)
                <p>{{ __('eduksx::access.cutover_own', ['date' => $cutover['own_until']->setTimezone('Europe/Zurich')->format('Y-m-d H:i')]) }}</p>
            @endif
            @if ($cutover['may'])
                <form method="post" action="{{ route('eduksx.access.platform.ident') }}" aria-labelledby="ident-wechsel">
                    @csrf
                    <button type="submit">{{ __($cutover['own_until'] !== null ? 'eduksx::access.cutover_again' : 'eduksx::access.cutover_confirm') }}</button>
                </form>
            @elseif ($cutover['too_new'])
                <p>{{ __('eduksx::access.cutover_too_new', ['days' => \EduKSX\Core\Access\PlatformRelease::HELD_DAYS]) }}</p>
            @else
                <p>{{ __('eduksx::access.cutover_not_operator') }}</p>
            @endif
        @endif
        <h2>{{ __('eduksx::access.platform_list') }}</h2>
        @if ($items === [])
            <p>{{ __('eduksx::access.platform_none') }}</p>
        @else
            <table>
                <caption>{{ __('eduksx::access.platform_caption') }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.assignment_account') }}</th>
                    <th scope="col">{{ __('eduksx::access.platform_role') }}</th>
                    <th scope="col">{{ __('eduksx::access.platform_state') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_until') }}</th>
                    <th scope="col">{{ __('eduksx::access.platform_review_due') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($items as $item)
                    @php
                        $light = $item['tier'] === 'light';
                        $mine = $item['subject'] === $account;
                        $own = $mine || $item['requested_by'] === $account;
                        // eine Vergabe der leichten Stufe überprüft und entsperrt nie, wer sie vergeben hat (FP5)
                        $barred = $light ? $own : $mine;
                        $steps = match (true) {
                            $item['tier'] === 'emergency' => [],
                            $item['dormant'] !== null && $item['state'] === 'requested' => ['ablehnen'],
                            $item['dormant'] !== null => [...(! $mine && ($light ? $granter : $operator) ? ['neu-vergeben'] : []), 'entziehen'],
                            $item['state'] === 'requested' => $own ? ['ablehnen'] : ['bestaetigen', 'ablehnen'],
                            $item['state'] === 'active' => $barred ? ['entziehen'] : ['ueberpruefen', 'entziehen'],
                            $item['state'] === 'suspended' => $barred ? ['entziehen'] : ['fortsetzen', 'entziehen'],
                            default => [],
                        };
                        if ($operator && ! $item['sighted'] && ! $own) {
                            array_unshift($steps, 'sichten');
                        }
                    @endphp
                    <tr>
                        <th scope="row" id="p-{{ $item['id'] }}">{{ $item['subject'] }}</th>
                        <td>{{ $item['role'] }}</td>
                        <td>{{ $item['dormant'] !== null ? __('eduksx::access.assignment_status_dormant').': '.__('eduksx::access.dormant_reason_'.$item['dormant']).', '.__('eduksx::access.dormant_since', ['date' => $item['dormant_since']->format('Y-m-d')]) : __('eduksx::access.platform_state_'.$item['state']) }}</td>
                        <td>{{ $item['tier'] === 'emergency' ? '–' : \EduKSX\Core\Data\Days::lastDay($item['valid_until']) }}</td>
                        <td>{{ $item['review_due']?->format('Y-m-d') ?? '–' }}</td>
                        <td>
                            @if ($item['state'] === 'requested' && $own)
                                {{ __('eduksx::access.assignment_second_person') }}
                            @endif
                            @if ($item['tier'] === 'emergency')
                                {{ __('eduksx::access.platform_emergency') }}
                            @endif
                            @if (! $item['sighted'])
                                {{ __('eduksx::access.platform_unsighted') }}
                            @endif
                            @foreach ($steps as $step)
                                <form method="post" action="{{ route('eduksx.access.platform.step', ['id' => $item['id'], 'step' => $step]) }}">
                                    @csrf
                                    @if (in_array($step, ['ablehnen', 'entziehen'], true))
                                        <label><input type="checkbox" name="bestaetigt" value="1" required> {{ __('eduksx::access.confirm_final') }}</label>
                                    @endif
                                    <button type="submit" id="pb-{{ $item['id'] }}-{{ $step }}" aria-labelledby="pb-{{ $item['id'] }}-{{ $step }} p-{{ $item['id'] }}">{{ __('eduksx::access.platform_step_'.$step) }}</button>
                                </form>
                            @endforeach
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if ($proposals !== [])
            <h2>{{ __('eduksx::access.platform_proposals') }}</h2>
            <table>
                <caption>{{ __('eduksx::access.platform_proposals_caption') }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.assignment_account') }}</th>
                    <th scope="col">{{ __('eduksx::access.proposal_previous') }}</th>
                    <th scope="col">{{ __('eduksx::access.platform_role') }}</th>
                    <th scope="col">{{ __('eduksx::access.proposal_expires') }}</th>
                    <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($proposals as $item)
                    <tr>
                        <th scope="row" id="v-{{ $item['id'] }}">{{ $item['subject'] }}</th>
                        <td>{{ $item['previous_role'] }}</td>
                        <td>{{ $item['role'] }}</td>
                        <td>{{ $item['expires_at']->format('Y-m-d') }}</td>
                        <td>
                            <form method="post" action="{{ route('eduksx.access.platform.proposal', ['id' => $item['id'], 'step' => 'bestaetigen']) }}">
                                @csrf
                                <label for="vb-{{ $item['id'] }}">{{ __('eduksx::access.assignment_until') }}</label>
                                <input type="date" id="vb-{{ $item['id'] }}" name="gueltig_bis" required>
                                <button type="submit" id="vs-{{ $item['id'] }}" aria-labelledby="vs-{{ $item['id'] }} v-{{ $item['id'] }}">{{ __('eduksx::access.proposal_confirm') }}</button>
                            </form>
                            <form method="post" action="{{ route('eduksx.access.platform.proposal', ['id' => $item['id'], 'step' => 'ablehnen']) }}">
                                @csrf
                                <button type="submit" id="va-{{ $item['id'] }}" aria-labelledby="va-{{ $item['id'] }} v-{{ $item['id'] }}">{{ __('eduksx::access.proposal_reject') }}</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif

        @if ($granter)
            <h2>{{ __('eduksx::access.platform_light_new') }}</h2>
            <p>{{ __('eduksx::access.platform_light_new_intro') }}</p>
            <form method="post" action="{{ route('eduksx.access.platform.grant') }}">
                @csrf
                <p>
                    <label for="fachlich-konto">{{ __('eduksx::access.assignment_account') }}</label>
                    <input type="text" id="fachlich-konto" name="konto" required maxlength="255" autocomplete="off" aria-describedby="fachlich-konto-hinweis">
                    <span id="fachlich-konto-hinweis">{{ __('eduksx::access.assignment_lookup_hint') }}</span>
                </p>
                <p>
                    <label for="fachlich-rolle">{{ __('eduksx::access.platform_role') }}</label>
                    <select id="fachlich-rolle" name="rolle" required>
                        @foreach ($lightRoles as $role)
                            <option value="{{ $role }}">{{ $role }}</option>
                        @endforeach
                    </select>
                </p>
                <p>
                    <label for="fachlich-gueltig_bis">{{ __('eduksx::access.assignment_until') }}</label>
                    <input type="date" id="fachlich-gueltig_bis" name="gueltig_bis" required aria-describedby="fachlich-bis-hinweis">
                    <span id="fachlich-bis-hinweis">{{ __('eduksx::access.platform_until_hint', ['months' => $maxMonths]) }}</span>
                </p>
                <button type="submit">{{ __('eduksx::access.platform_light_grant') }}</button>
            </form>
        @endif

        @if ($operator)
            <h2>{{ __('eduksx::access.platform_new') }}</h2>
            <p>{{ __('eduksx::access.platform_new_intro') }}</p>
            <form method="post" action="{{ route('eduksx.access.platform.store') }}">
                @csrf
                <p>
                    <label for="konto">{{ __('eduksx::access.assignment_account') }}</label>
                    <input type="text" id="konto" name="konto" required maxlength="255" autocomplete="off" aria-describedby="konto-hinweis">
                    <span id="konto-hinweis">{{ __('eduksx::access.assignment_lookup_hint') }}</span>
                </p>
                <p>
                    <label for="rolle">{{ __('eduksx::access.platform_role') }}</label>
                    <select id="rolle" name="rolle" required>
                        @foreach ($roles as $role)
                            <option value="{{ $role }}">{{ $role === \EduKSX\Core\Access\PlatformAudit::ROLE ? \EduKSX\Core\Access\PlatformAudit::ROLE_LABEL : $role }}</option>
                        @endforeach
                    </select>
                </p>
                <p>
                    <label for="gueltig_bis">{{ __('eduksx::access.assignment_until') }}</label>
                    <input type="date" id="gueltig_bis" name="gueltig_bis" required aria-describedby="bis-hinweis">
                    <span id="bis-hinweis">{{ __('eduksx::access.platform_until_hint', ['months' => $maxMonths]) }}</span>
                </p>
                <button type="submit">{{ __('eduksx::access.platform_request') }}</button>
            </form>
        @endif
    @endif
@endsection
