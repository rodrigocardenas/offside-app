@extends('layouts.admin')

{{-- T99 (C17): dashboard admin. Variables: $stats (int|null por clave), $nextLive ({id,title,starts_at ISO}|null) --}}
@section('admin-title', 'Dashboard')

@section('content')
@php
    $s = $stats ?? [];
    $fmt = fn ($key) => isset($s[$key]) && $s[$key] !== null ? number_format((int) $s[$key], 0, ',', '.') : '—';
    $tz = auth()->user()?->timezone ?: 'Europe/Madrid';
    $liveAt = !empty($nextLive['starts_at'])
        ? \Illuminate\Support\Carbon::parse($nextLive['starts_at'])->timezone($tz)->locale('es')->isoFormat('ddd D MMM, HH:mm')
        : null;
    $pending = $s['questions_pending_verification'] ?? null;

    $cards = [
        ['key' => 'users_total', 'label' => 'Usuarios', 'icon' => 'fa-users', 'hint' => isset($s['users_new_7d']) ? '+'.$fmt('users_new_7d').' en 7 días' : null, 'href' => null],
        ['key' => 'users_active_30d', 'label' => 'Activos (30 días)', 'icon' => 'fa-bolt', 'hint' => 'Han respondido alguna pregunta', 'href' => null],
        ['key' => 'groups_total', 'label' => 'Grupos', 'icon' => 'fa-user-group', 'hint' => null, 'href' => null],
        ['key' => 'matches_upcoming_7d', 'label' => 'Partidos (7 días)', 'icon' => 'fa-futbol', 'hint' => 'Próximos partidos', 'href' => null],
        ['key' => 'questions_pending_verification', 'label' => 'Por verificar', 'icon' => 'fa-clipboard-check', 'hint' => 'Preguntas cerradas sin resultado', 'href' => route('admin.verification-dashboard'), 'alert' => ($pending ?? 0) > 0],
        ['key' => 'teams_total', 'label' => 'Equipos', 'icon' => 'fa-shield-halved', 'hint' => 'Gestionar', 'href' => route('admin.teams.index')],
        ['key' => 'template_questions_total', 'label' => 'Plantillas', 'icon' => 'fa-clone', 'hint' => 'Gestionar', 'href' => route('admin.template-questions.index')],
        ['key' => 'community_published', 'label' => 'Comunidad', 'icon' => 'fa-people-group', 'hint' => 'Publicaciones', 'href' => route('admin.community.index')],
    ];

    $modules = [
        ['Directos', 'fa-tower-broadcast', route('admin.live.index')],
        ['Comunidad', 'fa-people-group', route('admin.community.index')],
        ['Preguntas', 'fa-circle-question', route('admin.questions.index')],
        ['Plantillas', 'fa-clone', route('admin.template-questions.index')],
        ['Equipos', 'fa-shield-halved', route('admin.teams.index')],
        ['Salud de la app', 'fa-heart-pulse', route('admin.app-health-dashboard')],
        ['Verificación', 'fa-clipboard-check', route('admin.verification-dashboard')],
    ];
    if (\Illuminate\Support\Facades\Route::has('admin.cloudflare-dashboard')) {
        $modules[] = ['Cloudflare', 'fa-cloud', route('admin.cloudflare-dashboard')];
    }
@endphp
<div class="ad-page">
    <header>
        <h1 class="ad-title">Panel de administración</h1>
        <p class="ad-sub">Resumen de la app y accesos a cada módulo.</p>
    </header>

    <section aria-label="Próximo directo">
        @if ($nextLive)
            <a class="ad-live" href="{{ route('admin.live.edit', $nextLive['id']) }}" style="color: inherit; text-decoration: none;">
                <span class="ad-live__icon"><i class="fas fa-tower-broadcast" aria-hidden="true"></i></span>
                <span class="ad-live__body">
                    <span>Próximo directo</span>
                    <strong>{{ $nextLive['title'] }}</strong>
                    <span>{{ $liveAt ?? '—' }}</span>
                </span>
                <i class="fas fa-chevron-right" aria-hidden="true"></i>
            </a>
        @else
            <div class="ad-live">
                <span class="ad-live__icon" style="background: var(--ad-surface-2); color: var(--ad-muted);"><i class="fas fa-tower-broadcast" aria-hidden="true"></i></span>
                <span class="ad-live__body">
                    <strong>No hay directos programados</strong>
                    <span><a href="{{ route('admin.live.create') }}" style="color: var(--ad-accent);">Crear un directo</a></span>
                </span>
            </div>
        @endif
    </section>

    <section aria-label="Estadísticas">
        <div class="ad-grid">
            @foreach ($cards as $card)
                @php $empty = !isset($s[$card['key']]) || $s[$card['key']] === null; @endphp
                @if ($card['href'])
                    <a class="ad-card {{ !empty($card['alert']) ? 'ad-card--alert' : '' }}" href="{{ $card['href'] }}">
                @else
                    <div class="ad-card">
                @endif
                    <span class="ad-card__label"><i class="fas {{ $card['icon'] }}" aria-hidden="true"></i>{{ $card['label'] }}</span>
                    <span class="ad-card__value {{ $empty ? 'ad-card__value--empty' : '' }}">{{ $fmt($card['key']) }}</span>
                    @if (!empty($card['hint']))<span class="ad-card__hint">{{ $card['hint'] }}</span>@endif
                @if ($card['href'])
                    </a>
                @else
                    </div>
                @endif
            @endforeach
        </div>
    </section>

    <section aria-label="Módulos" style="display: grid; gap: 12px;">
        <h2 class="ad-section-title">Módulos</h2>
        <div class="ad-grid">
            @foreach ($modules as [$label, $icon, $href])
                <a class="ad-card" href="{{ $href }}">
                    <span class="ad-card__label"><i class="fas {{ $icon }}" aria-hidden="true"></i>{{ $label }}</span>
                </a>
            @endforeach
        </div>
    </section>
</div>
@endsection
