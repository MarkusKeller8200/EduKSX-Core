@extends('eduksx::access.layout')
@section('title', __('eduksx::access.reviews'))
@section('content')
    <p>{{ __('eduksx::access.review_intro', ['deadline' => $deadline]) }}</p>
    @foreach ($problems as $problem)
        <p role="alert">{{ $problem }}</p>
    @endforeach
    @if ($due === [] && $problems !== [])
        {{-- Der Stand ist unbekannt: nie sagen, es sei nichts zu tun --}}
    @elseif ($due === [])
        <p>{{ __('eduksx::access.review_none') }}</p>
    @else
        <table>
            <caption>{{ __('eduksx::access.review_caption') }}</caption>
            <thead>
            <tr>
                <th scope="col">{{ __('eduksx::access.assignment_account') }}</th>
                <th scope="col">{{ __('eduksx::access.function_role') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_scope') }}</th>
                <th scope="col">{{ __('eduksx::access.state') }}</th>
                <th scope="col">{{ __('eduksx::access.assignment_steps') }}</th>
            </tr>
            </thead>
            <tbody>
            @foreach ($due as $item)
                <tr>
                    <th scope="row" id="u-{{ $item->id }}">{{ $item->name !== null ? $item->name.' ('.$item->account.')' : $item->account }}</th>
                    <td>{{ $item->role ?? '–' }}</td>
                    <td>@foreach ($item->scopes as $type => $value){{ $type }}: {{ $value }}@if (! $loop->last), @endif @endforeach</td>
                    <td>{{ $item->locked ? __('eduksx::access.assignment_status_assignment_locked') : __('eduksx::access.assignment_status_effective') }}</td>
                    <td>
                        @if (! $item->confirmable)
                            {{ __('eduksx::access.assignment_second_person') }}
                        @else
                            <form method="post" action="{{ route('eduksx.access.review.confirm', ['id' => $item->id]) }}">
                                @csrf
                                <input type="hidden" name="stand" value="{{ $item->version }}">
                                <button type="submit" id="ub-{{ $item->id }}" aria-labelledby="ub-{{ $item->id }} u-{{ $item->id }}">{{ __('eduksx::access.review_confirm') }}</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
@endsection
