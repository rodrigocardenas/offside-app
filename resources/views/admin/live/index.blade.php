{{-- C15 / T87: listado de directos (admin). Variables (T85): $sessions (paginator 20, con questions_count) --}}
@php
    $statusLabels = ['draft' => 'Borrador', 'live' => 'En directo', 'ended' => 'Terminado'];
    $flash = ['live-session-deleted' => 'Directo borrado.'][session('status')] ?? null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    @include('admin.live.partials.head')
    <title>Directos · Admin</title>
</head>
<body class="lv">
    <div class="lv-wrap">
        <header class="lv-head">
            <a class="lc-back" href="{{ route('admin.dashboard') }}" aria-label="Volver al panel">‹</a>
            <div class="lv-head__brand">
                <strong>Directos</strong>
                <span>Desafío en vivo · @offside_game</span>
            </div>
        </header>

        @if ($flash)
            <p class="la-flash" role="status">{{ $flash }}</p>
        @endif

        <a class="lv-btn" href="{{ route('admin.live.create') }}">+ Nuevo directo</a>

        @if ($sessions->isEmpty())
            <p class="lv-card lv-text" style="text-align: center;">Todavía no hay directos. Crea uno y prepara sus preguntas.</p>
        @else
            <ul class="la-list">
                @foreach ($sessions as $s)
                    <li>
                        <a class="la-item" href="{{ route('admin.live.edit', $s) }}">
                            <div class="la-item__body">
                                <strong>{{ $s->title }}</strong>
                                <span>
                                    {{ $s->code }} · {{ $s->questions_count }} {{ $s->questions_count === 1 ? 'pregunta' : 'preguntas' }}
                                    @if ($s->starts_at) · <time datetime="{{ $s->starts_at->toIso8601String() }}" data-local-time="long">{{ $s->starts_at->timezone(auth()->user()?->timezone ?: 'Europe/Madrid')->locale('es')->isoFormat('ddd D MMM, HH:mm') }}</time> @endif
                                </span>
                            </div>
                            <span class="lc-status lc-status--{{ $s->status }}">{{ $statusLabels[$s->status] ?? $s->status }}</span>
                        </a>
                    </li>
                @endforeach
            </ul>
            @if ($sessions->hasPages())
                <nav class="la-pager" aria-label="Páginas">
                    @if ($sessions->previousPageUrl())<a class="lc-btn lc-btn--ghost" href="{{ $sessions->previousPageUrl() }}">‹ Anteriores</a>@else<span></span>@endif
                    @if ($sessions->nextPageUrl())<a class="lc-btn lc-btn--ghost" href="{{ $sessions->nextPageUrl() }}">Siguientes ›</a>@endif
                </nav>
            @endif
        @endif
    </div>
</body>
</html>
