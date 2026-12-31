{{-- Rahmen der gemeinsamen Rechteverwaltung (#154). Eigene Gestaltung: php artisan vendor:publish --tag=eduksx-views --}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') – {{ __('eduksx::access.title') }}</title>
</head>
<body>
<a href="#inhalt">{{ __('eduksx::access.skip') }}</a>
<header>
    <nav aria-label="{{ __('eduksx::access.title') }}">
        <ul>
            @if ($nav['index'] ?? true)
                <li><a href="{{ route('eduksx.access.index') }}" @if (request()->routeIs('eduksx.access.index')) aria-current="page" @endif>{{ __('eduksx::access.matrix') }}</a></li>
            @endif
            @if ($nav['assignments'] ?? true)
                <li><a href="{{ route('eduksx.access.assignments') }}" @if (request()->routeIs('eduksx.access.assignments')) aria-current="page" @endif>{{ __('eduksx::access.assignments') }}</a></li>
            @endif
            @if ($nav['roles'] ?? true)
                <li><a href="{{ route('eduksx.access.roles') }}" @if (request()->routeIs('eduksx.access.roles')) aria-current="page" @endif>{{ __('eduksx::access.roles') }}</a></li>
            @endif
            @if ($nav['mapping'] ?? true)
                <li><a href="{{ route('eduksx.access.mapping') }}" @if (request()->routeIs('eduksx.access.mapping')) aria-current="page" @endif>{{ __('eduksx::access.mapping') }}</a></li>
            @endif
            @if ($nav['reviews'] ?? true)
                <li><a href="{{ route('eduksx.access.reviews') }}" @if (request()->routeIs('eduksx.access.reviews')) aria-current="page" @endif>{{ __('eduksx::access.reviews') }}</a></li>
            @endif
            @if ($nav['inspector'] ?? true)
                <li><a href="{{ route('eduksx.access.inspector') }}" @if (request()->routeIs('eduksx.access.inspector')) aria-current="page" @endif>{{ __('eduksx::access.inspector') }}</a></li>
            @endif
            @if ($nav['audit'] ?? true)
                <li><a href="{{ route('eduksx.access.audit') }}" @if (request()->routeIs('eduksx.access.audit')) aria-current="page" @endif>{{ __('eduksx::access.audit') }}</a></li>
            @endif
            @if ($nav['holds'] ?? true)
                <li><a href="{{ route('eduksx.access.holds') }}" @if (request()->routeIs('eduksx.access.holds')) aria-current="page" @endif>{{ __('eduksx::access.holds') }}</a></li>
            @endif
            @if ($nav['authority'] ?? false)
                <li><a href="{{ route('eduksx.access.authority') }}" @if (request()->routeIs('eduksx.access.authority')) aria-current="page" @endif>{{ __('eduksx::access.authority') }}</a></li>
            @endif
            @if ($nav['proposals'] ?? false)
                <li><a href="{{ route('eduksx.access.proposals') }}" @if (request()->routeIs('eduksx.access.proposals')) aria-current="page" @endif>{{ __('eduksx::access.proposals') }}</a></li>
            @endif
            @if ($nav['handover'] ?? false)
                <li><a href="{{ route('eduksx.access.handover') }}" @if (request()->routeIs('eduksx.access.handover')) aria-current="page" @endif>{{ __('eduksx::access.handover_title') }}</a></li>
            @endif
            @if ($nav['module_roles'] ?? false)
                <li><a href="{{ route('eduksx.access.module-roles') }}" @if (request()->routeIs('eduksx.access.module-roles*')) aria-current="page" @endif>{{ __('eduksx::access.module_roles_title') }}</a></li>
            @endif
            @if ($nav['platform'] ?? false)
                <li><a href="{{ route('eduksx.access.platform') }}" @if (request()->routeIs('eduksx.access.platform')) aria-current="page" @endif>{{ __('eduksx::access.platform') }}</a></li>
            @endif
        </ul>
    </nav>
</header>
<main id="inhalt">
    <h1>@yield('title')</h1>
    @if (session('status'))
        <p role="status">{{ session('status') }}</p>
    @endif
    @if ($errors->any())
        <div role="alert">
            <ul>
                @foreach ($errors->all() as $message)
                    <li>{{ $message }}</li>
                @endforeach
            </ul>
        </div>
    @endif
    @yield('content')
</main>
</body>
</html>
