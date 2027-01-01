@extends('eduksx::access.layout')
@section('title', __('eduksx::access.audit'))
@section('content')
    <p>{{ __('eduksx::access.audit_intro') }}</p>
    @if ($services)
        <p><a href="{{ route('eduksx.access.audit.services') }}">{{ __('eduksx::access.audit_services') }}</a></p>
    @endif
    @include('eduksx::access.audit-purpose', ['back' => 'protokoll'])

    @if ($purpose !== null)
    <form method="get" action="{{ route('eduksx.access.audit') }}">
        <fieldset>
            <legend>{{ __('eduksx::access.audit_filter') }}</legend>
            <p>
                <label for="aktion">{{ __('eduksx::access.audit_action') }}</label>
                <input type="text" id="aktion" name="aktion" value="{{ $query['aktion'] ?? '' }}" maxlength="60" pattern="[a-z][a-z0-9_.]*" aria-describedby="aktion-hinweis" autocomplete="off">
                <span id="aktion-hinweis">{{ __('eduksx::access.audit_action_hint') }}</span>
            </p>
            <p>
                <label for="ergebnis">{{ __('eduksx::access.audit_result') }}</label>
                <select id="ergebnis" name="ergebnis">
                    <option value="">{{ __('eduksx::access.audit_result_all') }}</option>
                    @foreach ($results as $value)
                        <option value="{{ $value }}" @selected(($query['ergebnis'] ?? '') === $value)>{{ __('eduksx::access.audit_result_'.$value) }}</option>
                    @endforeach
                </select>
            </p>
            <p>
                <label for="von">{{ __('eduksx::access.audit_from') }}</label>
                <input type="date" id="von" name="von" aria-describedby="tage-hinweis" value="{{ $query['von'] ?? '' }}">
                <label for="bis">{{ __('eduksx::access.audit_to') }}</label>
                <input type="date" id="bis" name="bis" aria-describedby="tage-hinweis" value="{{ $query['bis'] ?? '' }}">
                <span id="tage-hinweis">{{ __('eduksx::access.audit_days') }}</span>
            </p>
            <button type="submit">{{ __('eduksx::access.audit_show') }}</button>
        </fieldset>
    </form>

    @if ($result !== null)
        @if ($result['entries'] === [])
            <p>{{ __('eduksx::access.audit_none') }}</p>
        @else
            <table>
                <caption>{{ __('eduksx::access.audit_caption', ['page' => $result['page']]) }}</caption>
                <thead>
                <tr>
                    <th scope="col">{{ __('eduksx::access.audit_time') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_action') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_actor') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_target') }}</th>
                    <th scope="col">{{ __('eduksx::access.audit_result') }}</th>
                </tr>
                </thead>
                <tbody>
                @foreach ($result['entries'] as $entry)
                    <tr>
                        <td>{{ $entry['occurred_at'] }}</td>
                        <td>{{ $entry['action'] }}</td>
                        <td>{{ $entry['actor_type'] }}@if ($entry['actor_id'] !== null): {{ $entry['actor_id'] }}@endif</td>
                        <td>@if ($entry['target_type'] !== null){{ $entry['target_type'] }}: {{ $entry['target_id'] }}@else–@endif</td>
                        <td>{{ $entry['result'] !== null ? __('eduksx::access.audit_result_'.$entry['result']) : '–' }}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        @endif
        <nav aria-label="{{ __('eduksx::access.audit_pages') }}">
            <ul>
                @if ($result['page'] > 1)
                    <li><a href="{{ route('eduksx.access.audit', $query + ['seite' => $result['page'] - 1]) }}" rel="prev">{{ __('eduksx::access.audit_newer') }}</a></li>
                @endif
                @if ($result['more'])
                    <li><a href="{{ route('eduksx.access.audit', $query + ['seite' => $result['page'] + 1]) }}" rel="next">{{ __('eduksx::access.audit_older') }}</a></li>
                @endif
            </ul>
        </nav>
    @endif

    <h2>{{ __('eduksx::access.audit_disclosure') }}</h2>
    <p>{{ __('eduksx::access.audit_disclosure_intro') }}</p>
    <form method="post" action="{{ route('eduksx.access.audit.disclose') }}">
        @csrf
        <p>
            <label for="konto">{{ __('eduksx::access.assignment_account') }}</label>
            <input type="text" id="konto" name="konto" required maxlength="255" autocomplete="off" aria-describedby="konto-hinweis">
            <span id="konto-hinweis">{{ __('eduksx::access.assignment_lookup_hint') }}</span>
        </p>
        <button type="submit">{{ __('eduksx::access.audit_disclose') }}</button>
    </form>
    @if ($disclosure !== null)
        <section aria-labelledby="auskunft-titel">
            <h3 id="auskunft-titel">{{ __('eduksx::access.audit_disclosure_for', ['account' => $disclosure['account']]) }}</h3>
            <p>{{ __('eduksx::access.'.($platformAudit ? 'audit_scope' : 'audit_scope_platform_off')) }}</p>
            @if ($disclosure['ambiguous'])
                <p role="alert">{{ __('eduksx::access.audit_ambiguous') }}</p>
            @endif
            @if ($disclosure['unlinked'])
                <p role="alert">{{ __('eduksx::access.audit_unlinked') }}</p>
            @endif
            @if (! $disclosure['complete'])
                <p role="alert">{{ __('eduksx::access.audit_disclosure_incomplete') }}</p>
            @endif
            @if ($disclosure['entries'] === [])
                <p>{{ __('eduksx::access.audit_none') }}</p>
            @else
                <table>
                    <caption>{{ __('eduksx::access.audit_disclosure_caption') }}</caption>
                    <thead>
                    <tr>
                        <th scope="col">{{ __('eduksx::access.audit_time') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_action') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_role') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_result') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($disclosure['entries'] as $entry)
                        <tr>
                            <td>
                                {{ $entry['occurred_at'] }}
                                @isset($entry['repeated'])
                                    <br>{{ __('eduksx::access.audit_repeated', ['count' => $entry['repeated'], 'from' => $entry['window_from'] ?? '–']) }}
                                    @isset($entry['last_at'])
                                        {{ __('eduksx::access.audit_repeated_last', ['last' => $entry['last_at']]) }}
                                    @endisset
                                @endisset
                            </td>
                            <td>{{ $entry['action'] }}</td>
                            <td>{{ __('eduksx::access.audit_role_'.$entry['role']) }}</td>
                            <td>{{ $entry['result'] !== null ? __('eduksx::access.audit_result_'.$entry['result']) : '–' }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
            @if ($disclosure['proposals'] !== [])
                <table>
                    <caption>{{ __('eduksx::access.audit_proposals_caption') }}</caption>
                    <thead>
                    <tr>
                        <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                        <th scope="col">{{ __('eduksx::access.proposal_previous') }}</th>
                        <th scope="col">{{ __('eduksx::access.state') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_proposal_created') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_proposal_decided') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_proposal_reference') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($disclosure['proposals'] as $proposal)
                        <tr>
                            <td>{{ $proposal['role'] }}</td>
                            <td>{{ $proposal['previous_role'] ?? '–' }}</td>
                            <td>{{ __('eduksx::access.audit_proposal_state_'.$proposal['state']) }}</td>
                            <td>{{ $proposal['created_at'] }}</td>
                            <td>{{ $proposal['decided_at'] ?? '–' }}</td>
                            <td>{{ $proposal['reference'] }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    @endif

    <h2>{{ __('eduksx::access.audit_record') }}</h2>
    <p>{{ __('eduksx::access.audit_record_intro') }}</p>
    <form method="post" action="{{ route('eduksx.access.audit.record') }}">
        @csrf
        <p>
            <label for="datensatz">{{ __('eduksx::access.audit_record_reference') }}</label>
            <input type="text" id="datensatz" name="datensatz" required maxlength="36" autocomplete="off" aria-describedby="datensatz-hinweis">
            <span id="datensatz-hinweis">{{ __('eduksx::access.audit_record_hint') }}</span>
        </p>
        <button type="submit">{{ __('eduksx::access.audit_disclose') }}</button>
    </form>
    @if ($record !== null)
        <section aria-labelledby="datensatz-titel">
            <h3 id="datensatz-titel">{{ __('eduksx::access.audit_record_for', ['reference' => $record['reference']]) }}</h3>
            <p>{{ __('eduksx::access.audit_record_scope') }}</p>
            @if (! $record['complete'])
                <p role="alert">{{ __('eduksx::access.audit_disclosure_incomplete') }}</p>
            @endif
            @if ($record['bulk'] > 0)
                <p>{{ __('eduksx::access.audit_record_bulk', ['count' => $record['bulk']]) }}</p>
            @endif
            @if ($record['entries'] === [] && $record['services'] === [])
                <p>{{ __('eduksx::access.audit_none') }}</p>
            @else
                <table>
                    <caption>{{ __('eduksx::access.audit_record_caption') }}</caption>
                    <thead>
                    <tr>
                        <th scope="col">{{ __('eduksx::access.audit_time') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_action') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_record_by') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_record_what') }}</th>
                        <th scope="col">{{ __('eduksx::access.audit_result') }}</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($record['entries'] as $entry)
                        <tr>
                            <td>
                                {{ $entry['occurred_at'] }}
                                @isset($entry['repeated'])
                                    <br>{{ __('eduksx::access.audit_repeated', ['count' => $entry['repeated'], 'from' => $entry['window_from'] ?? '–']) }}
                                @endisset
                            </td>
                            <td>{{ $entry['action'] }}</td>
                            <td>{{ __('eduksx::access.audit_record_by_'.(in_array($entry['by'], ['service', 'module', 'system', 'console'], true) ? 'service' : 'person')) }}</td>
                            <td>{{ implode(', ', array_filter([$entry['ability'], $entry['field'], $entry['purpose'] ?? $entry['category'], $entry['recipient']])) ?: '–' }}</td>
                            <td>{{ $entry['result'] !== null ? __('eduksx::access.audit_result_'.$entry['result']) : '–' }}</td>
                        </tr>
                    @endforeach
                    @foreach ($record['services'] as $entry)
                        <tr>
                            <td>{{ $entry['occurred_at'] }}</td>
                            <td>{{ $entry['action'] }}</td>
                            <td>{{ __('eduksx::access.audit_record_by_service') }}: {{ $entry['service'] }}</td>
                            <td>{{ implode(', ', $entry['scopes']) }}</td>
                            <td>{{ __('eduksx::access.audit_result_'.$entry['result']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </section>
    @endif
    @endif

    @if ($exportable)
        <h2>{{ __('eduksx::access.audit_export') }}</h2>
        <p>{{ __('eduksx::access.audit_export_intro') }}</p>
        <form method="post" action="{{ route('eduksx.access.audit.export') }}">
            @csrf
            @foreach ($query as $field => $value)
                <input type="hidden" name="{{ $field }}" value="{{ $value }}">
            @endforeach
            <p>
                <label for="begruendung">{{ __('eduksx::access.audit_reason') }}</label>
                <input type="text" id="begruendung" name="begruendung" required maxlength="200" autocomplete="off" aria-describedby="begruendung-hinweis">
                <span id="begruendung-hinweis">{{ __('eduksx::access.audit_reason_hint') }}</span>
            </p>
            <p>
                <input type="checkbox" id="anmeldungen" name="anmeldungen" value="1" aria-describedby="anmeldungen-hinweis">
                <label for="anmeldungen">{{ __('eduksx::access.audit_sign_ins') }}</label>
                <span id="anmeldungen-hinweis">{{ __('eduksx::access.audit_sign_ins_hint') }}</span>
            </p>
            <p>
                <label for="format">{{ __('eduksx::access.audit_format') }}</label>
                <select id="format" name="format">
                    <option value="csv">CSV</option>
                    <option value="xlsx">XLSX</option>
                </select>
            </p>
            <button type="submit">{{ __('eduksx::access.audit_export_do') }}</button>
        </form>
    @endif
@endsection
