{{-- C14 / T84: editar publicacion de Comunidad. Variables (T82): $post, $types, $statuses, $imageUrl, $embed --}}
@php
    $flash = [
        'community-post-created' => 'Publicación creada.',
        'community-post-updated' => 'Cambios guardados.',
        'community-post-pinned' => 'Publicación fijada.',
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
    <title>{{ $post->title }} · Comunidad</title>
</head>
<body class="lv">
    <div class="lv-wrap" style="padding-bottom: 0;">
        <header class="lv-head">
            <a class="lc-back" href="{{ route('admin.community.index') }}" aria-label="Volver a Comunidad">‹</a>
            <div class="lv-head__brand">
                <strong>Editar publicación</strong>
                <span>{{ $post->status === 'published' ? 'Publicada' : 'Borrador' }}{{ $post->is_pinned ? ' · Fijada' : '' }}</span>
            </div>
        </header>
        @if ($flash)
            <p class="la-flash" role="status">{{ $flash }}</p>
        @endif
        @include('admin.community.partials.form', ['action' => route('admin.community.update', $post), 'method' => 'PUT'])
        <form method="POST" action="{{ route('admin.community.destroy', $post) }}" onsubmit="return confirm('¿Borrar esta publicación? Dejará de verse en la app.');" style="margin: -60px 0 calc(100px + env(safe-area-inset-bottom));">
            @csrf
            @method('DELETE')
            <button type="submit" class="lc-btn lc-btn--danger" style="width: 100%;">Borrar publicación</button>
        </form>
    </div>
</body>
</html>
