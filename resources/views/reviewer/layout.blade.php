<!doctype html>
@php($settings = \App\Models\ApplicationSetting::current())
@php($portalGuard = $portalGuard ?? 'reviewer')
@php($portalRoute = $portalGuard === 'employee_portal' ? 'employee-portal' : 'reviewer')
<html lang="{{ $settings->locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex,nofollow">
    <title>@yield('title') · {{ $settings->application_name }}</title>
    @if($settings->favicon_path)
        <link rel="icon" href="{{ route('branding.asset', 'favicon') }}">
    @endif
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="reviewer" style="--brand: {{ preg_match('/^#[0-9a-f]{6}$/iD', $settings->primary_color) ? $settings->primary_color : '#087e75' }}">
    <a class="skip-link" href="#portal-content">Langsung ke konten</a>
    <header class="portal-header">
        <div class="portal-wrap portal-header-inner">
            <a class="portal-brand" href="{{ route($portalRoute.'.home') }}">
                @if($settings->logo_path)
                    <img src="{{ route('branding.asset', 'logo') }}" alt="">
                @else
                    <span class="brand-mark" aria-hidden="true">@svg('heroicon-o-clipboard-document-check', 'portal-icon')</span>
                @endif
                <span>{{ $settings->application_name }}@if(filled($settings->organization_name))<small>{{ $settings->organization_name }}</small>@endif</span>
            </a>
            @auth($portalGuard)
                <form method="post" action="{{ route($portalRoute.'.logout') }}">
                    @csrf
                    <button class="button button-quiet" type="submit">@svg('heroicon-o-arrow-right-on-rectangle', 'portal-icon') Keluar</button>
                </form>
            @endauth
        </div>
    </header>
    <main id="portal-content" class="portal-wrap" tabindex="-1">
        @if($errors->any() && ! $__env->hasSection('form-errors'))
            <div id="portal-errors" class="portal-error" role="alert">
                @svg('heroicon-o-exclamation-circle', 'portal-icon')
                <ul>
                    @foreach(array_unique($errors->all()) as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif
        @yield('content')
    </main>
    <footer class="portal-wrap portal-footer">
        <span>{{ $settings->organization_name ?: $settings->application_name }}</span>
        <span>@svg('heroicon-o-lock-closed', 'portal-icon') Portal penilaian internal</span>
    </footer>
</body>
</html>
