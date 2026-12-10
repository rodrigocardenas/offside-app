{{-- C14 / T84: gestor de Comunidad (admin), listado.
     Variables (T82): $posts (paginator 20, author, likes_count, reminders_count), $pinned, $filters, $types, $statuses, $images. --}}
@php
    $displayTz = auth()->user()?->timezone ?: 'Europe/Madrid';
    $typeLabels = ['announcement' => 'Anuncio', 'live' => 'Directo', 'clip' => 'Clip', 'repost' => 'Repost'];
    $statusLabels = ['draft' => 'Borrador', 'published' => 'Publicada'];
    $flash = [
        'community-post-deleted' => 'Publicación borrada.',
        'community-post-pinned' => 'Publicación fijada (la anterior se ha desfijado).',
        'community-post-unpinned' => 'Publicación desfijada.',
        'community-post-published' => 'Publicación publicada.',
        'community-post-drafted' => 'Publicación pasada a borrador.',
    ][session('status')] ?? null;
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    @include('admin.community.partials.head')
    @vite('resources/js/community-admin.js')
    <title>Comunidad · Admin</title>
</head>
<body class="lv">
    <div class="lv-wrap lc" style="padding-bottom: 32px;">
        <header class="lv-head">
            <a class="lc-back" href="{{ route('admin.dashboard') }}" aria-label="Volver al panel">‹</a>
            <div class="lv-head__brand">
                <strong>Comunidad</strong>
                <span>Muro de la app: directos, clips y reposts</span>
            </div>
        </header>

        @if ($flash)
            <p class="la-flash" role="status">{{ $flash }}</p>
        @endif

        <a class="lv-btn" href="{{ route('admin.community.create') }}">+ Nueva publicación</a>

        <form class="lc-card ca-filters" method="GET" action="{{ route('admin.community.index') }}" aria-label="Filtros">
            <label class="lc-field">
                <span>Estado</span>
                <select name="status">
                    <option value="">Todos</option>
                    @foreach ($statuses as $status)
                        <option value="{{ $status }}" @selected(($filters['status'] ?? null) === $status)>{{ $statusLabels[$status] ?? $status }}</option>
                    @endforeach
                </select>
            </label>
            <label class="lc-field">
                <span>Tipo</span>
                <select name="type">
                    <option value="">Todos</option>
                    @foreach ($types as $type)
                        <option value="{{ $type }}" @selected(($filters['type'] ?? null) === $type)>{{ $typeLabels[$type] ?? $type }}</option>
                    @endforeach
                </select>
            </label>
            <button type="submit" class="lc-btn lc-btn--small">Filtrar</button>
        </form>

        @if ($pinned)
            <p class="lc-note">Fijada ahora: <strong style="color: #00deb0;">{{ $pinned->title }}</strong></p>
        @else
            <p class="lc-note">No hay ninguna publicación fijada. Fija el «Próximo directo» para que salga arriba en la app.</p>
        @endif

        @if ($posts->isEmpty())
            <p class="lv-card lv-text" style="text-align: center;">No hay publicaciones{{ ($filters['status'] ?? null) || ($filters['type'] ?? null) ? ' con estos filtros' : '' }}.</p>
        @else
            <ul class="la-list">
                @foreach ($posts as $post)
                    @php $thumb = $images->url($post->image_path) ?? ($post->embed()['thumbnail_url'] ?? null); @endphp
                    <li class="ca-post {{ $post->is_pinned ? 'ca-post--pinned' : '' }}">
                        <div class="ca-post__top">
                            @if ($thumb)
                                <img class="ca-post__thumb" src="{{ $thumb }}" alt="" loading="lazy">
                            @else
                                <span class="ca-post__thumb ca-post__thumb--empty" aria-hidden="true">{{ $typeLabels[$post->type] ?? '' }}</span>
                            @endif
                            <div class="ca-post__body">
                                <p class="ca-post__title">{{ $post->title }}</p>
                                <p class="ca-post__meta">
                                    @if ($post->is_pinned)<span class="lc-chip lc-chip--pinned">Fijada</span>@endif
                                    <span class="lc-chip lc-chip--{{ $post->status }}">{{ $statusLabels[$post->status] ?? $post->status }}</span>
                                    <span class="lc-chip">{{ $typeLabels[$post->type] ?? $post->type }}</span>
                                </p>
                                <p class="ca-post__meta">
                                    @if ($post->type === 'live' && $post->live_starts_at)
                                        Directo: <time datetime="{{ $post->live_starts_at->toIso8601String() }}" data-local-time="long">{{ $post->live_starts_at->timezone($displayTz)->locale('es')->isoFormat('ddd D MMM, HH:mm') }}</time> ·
                                    @endif
                                    @if ($post->published_at)<time datetime="{{ $post->published_at->toIso8601String() }}" data-local-time="short">{{ $post->published_at->timezone($displayTz)->locale('es')->isoFormat('D MMM, HH:mm') }}</time>@else Sin publicar @endif
                                    · {{ $post->likes_count }} me gusta
                                    @if ($post->type === 'live') · {{ $post->reminders_count }} recordatorios @endif
                                    @if ($post->author) · {{ $post->author->name }} @endif
                                </p>
                            </div>
                        </div>
                        <div class="ca-post__actions">
                            <a class="lc-btn lc-btn--small lc-btn--ghost" href="{{ route('admin.community.edit', $post) }}">Editar</a>
                            <form method="POST" action="{{ route('admin.community.publish', $post) }}">
                                @csrf
                                <button type="submit" class="lc-btn lc-btn--small {{ $post->status === 'published' ? 'lc-btn--ghost' : '' }}">{{ $post->status === 'published' ? 'A borrador' : 'Publicar' }}</button>
                            </form>
                            <form method="POST" action="{{ route('admin.community.pin', $post) }}">
                                @csrf
                                <button type="submit" class="lc-btn lc-btn--small lc-btn--ghost">{{ $post->is_pinned ? 'Desfijar' : 'Fijar' }}</button>
                            </form>
                            <form method="POST" action="{{ route('admin.community.destroy', $post) }}" onsubmit="return confirm('¿Borrar esta publicación? Dejará de verse en la app.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="lc-btn lc-btn--small lc-btn--danger">Borrar</button>
                            </form>
                        </div>
                    </li>
                @endforeach
            </ul>
            @if ($posts->hasPages())
                <nav class="la-pager" aria-label="Páginas">
                    @if ($posts->previousPageUrl())<a class="lc-btn lc-btn--ghost" href="{{ $posts->previousPageUrl() }}">‹ Anteriores</a>@else<span></span>@endif
                    @if ($posts->nextPageUrl())<a class="lc-btn lc-btn--ghost" href="{{ $posts->nextPageUrl() }}">Siguientes ›</a>@endif
                </nav>
            @endif
        @endif
    </div>
</body>
</html>
