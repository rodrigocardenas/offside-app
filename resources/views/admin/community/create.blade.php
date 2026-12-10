{{-- C14 / T84: nueva publicacion de Comunidad. Variables (T82): $post, $types, $statuses, $imageUrl (null), $embed (null) --}}
<!DOCTYPE html>
<html lang="es">
<head>
    @include('admin.community.partials.head')
    @vite('resources/js/community-admin.js')
    <title>Nueva publicación · Comunidad</title>
</head>
<body class="lv">
    <div class="lv-wrap" style="padding-bottom: 0;">
        <header class="lv-head">
            <a class="lc-back" href="{{ route('admin.community.index') }}" aria-label="Volver a Comunidad">‹</a>
            <div class="lv-head__brand">
                <strong>Nueva publicación</strong>
                <span>Comunidad</span>
            </div>
        </header>
        @include('admin.community.partials.form', ['action' => route('admin.community.store'), 'method' => 'POST'])
    </div>
</body>
</html>
