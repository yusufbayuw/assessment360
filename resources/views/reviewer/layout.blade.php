<!doctype html>
@php($settings = \App\Models\ApplicationSetting::current())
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
    <header class="portal-header">
        <div class="portal-wrap portal-header-inner">
            <a class="portal-brand" href="{{ route('reviewer.home') }}">
                @if($settings->logo_path)
                    <img src="{{ route('branding.asset', 'logo') }}" alt="">
                @else
                    <span class="brand-mark" aria-hidden="true">
                        <span></span><span></span><span></span><span></span>
                    </span>
                @endif
                <span>{{ $settings->application_name }}<small>{{ $settings->organization_name }}</small></span>
            </a>
            @auth('reviewer')
                <form method="post" action="{{ route('reviewer.logout') }}">
                    @csrf
                    <button class="button button-quiet" type="submit">Keluar</button>
                </form>
            @endauth
        </div>
    </header>
    <main class="portal-wrap">
        @if($errors->any())
            <div class="portal-error" role="alert">
                <ul>
                    @foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach
                </ul>
            </div>
        @endif
        @yield('content')
    </main>
    <footer class="portal-wrap portal-footer">{{ $settings->organization_name }} <span>·</span> {{ $settings->application_name }}</footer>
</body>
</html>
