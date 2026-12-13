{{--
    T99: layout unico del admin. Se usa con @extends('layouts.admin') + @section('content').
    - Cabecera y menu de perfil: los mismos de la app (x-layout.header-profile), sin barra propia.
    - Navegacion admin en pildoras (scroll horizontal en movil).
    - Claro/oscuro segun user->theme_mode. Opcional: @section('admin-title') para el <title>.
    - Las paginas pueden usar @push('styles') / @push('scripts').
--}}
@php
    $isLight = (auth()->user()->theme_mode ?? 'dark') === 'light';
    $adminNav = collect([
        ['route' => 'admin.dashboard', 'match' => 'admin.dashboard', 'icon' => 'fa-gauge-high', 'label' => __('views.admin_menu.dashboard')],
        ['route' => 'admin.live.index', 'match' => 'admin.live.*', 'icon' => 'fa-tower-broadcast', 'label' => __('views.admin_menu.live')],
        ['route' => 'admin.community.index', 'match' => 'admin.community.*', 'icon' => 'fa-people-group', 'label' => __('views.admin_menu.community')],
        ['route' => 'admin.questions.index', 'match' => 'admin.questions.*', 'icon' => 'fa-circle-question', 'label' => __('views.admin_menu.questions')],
        ['route' => 'admin.template-questions.index', 'match' => 'admin.template-questions.*', 'icon' => 'fa-clone', 'label' => __('views.admin_menu.templates')],
        ['route' => 'admin.teams.index', 'match' => 'admin.teams.*', 'icon' => 'fa-shield-halved', 'label' => __('views.admin_menu.teams')],
        ['route' => 'admin.app-health-dashboard', 'match' => 'admin.app-health-dashboard*', 'icon' => 'fa-heart-pulse', 'label' => __('views.admin_menu.health')],
        ['route' => 'admin.verification-dashboard', 'match' => 'admin.verification-dashboard*', 'icon' => 'fa-clipboard-check', 'label' => __('views.admin_menu.verification')],
        ['route' => 'admin.cloudflare-dashboard', 'match' => 'admin.cloudflare-dashboard', 'icon' => 'fa-cloud', 'label' => __('views.admin_menu.cloudflare')],
    ])->filter(fn ($item) => \Illuminate\Support\Facades\Route::has($item['route']));
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $isLight ? 'admin-light light-theme' : 'admin-dark dark-theme' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    @include('partials.platform-detect')
    <meta name="theme-color" content="{{ $isLight ? '#ffffff' : '#0f3d3a' }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="robots" content="noindex, nofollow">
    <title>@yield('admin-title', __('views.admin_menu.dashboard')) · {{ config('app.name', 'Offside Club') }}</title>
    <link rel="icon" type="image/png" sizes="192x192" href="/favicons/android-chrome-192x192.png">
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600,700&display=swap" rel="stylesheet" />
    @include('partials.island-boot')
    @vite(['resources/css/app.css', 'resources/css/admin.css', 'resources/js/app.js'])
    @stack('styles')
    @stack('scripts')
</head>
<body class="admin-body font-sans antialiased">
    <x-layout.header-profile :logo-url="asset('images/logo_alone.png')" alt-text="Offside Club" />

    <nav class="ad-nav" aria-label="{{ __('views.admin_menu.nav') }}">
        <ul class="ad-nav__list">
            @foreach ($adminNav as $item)
                <li>
                    <a class="ad-nav__link" href="{{ route($item['route']) }}" @if (request()->routeIs($item['match'])) aria-current="page" @endif>
                        <i class="fas {{ $item['icon'] }}" aria-hidden="true"></i>{{ $item['label'] }}
                    </a>
                </li>
            @endforeach
        </ul>
    </nav>

    <main>
        @yield('content')
    </main>
</body>
</html>
