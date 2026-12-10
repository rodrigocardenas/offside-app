{{-- C15 / T87: nuevo directo (admin). Variables (T85): $session (nueva), $communityPosts (type=live: id, title, live_starts_at).
     Al crear, el backend redirige al mando (admin.live.edit), donde se preparan las preguntas. --}}
<!DOCTYPE html>
<html lang="es">
<head>
    @include('admin.live.partials.head')
    <title>Nuevo directo · Admin</title>
</head>
<body class="lv">
    <div class="lv-wrap lc">
        <header class="lv-head">
            <a class="lc-back" href="{{ route('admin.live.index') }}" aria-label="Volver a los directos">‹</a>
            <div class="lv-head__brand">
                <strong>Nuevo directo</strong>
                <span>Después podrás preparar las preguntas</span>
            </div>
        </header>

        <form class="lc-card lc-form" method="POST" action="{{ route('admin.live.store') }}">
            @csrf
            <label class="lc-field">
                <span>Título</span>
                <input name="title" value="{{ old('title') }}" maxlength="120" required placeholder="Ej: Desafío en vivo: previa del Clásico" @error('title') aria-invalid="true" @enderror>
                @error('title')<small class="lc-err">{{ $message }}</small>@enderror
            </label>
            <label class="lc-field">
                <span>Empieza (hora local, opcional)</span>
                <input type="datetime-local" data-local-datetime="starts_at" @error('starts_at') aria-invalid="true" @enderror>
                <input type="hidden" name="starts_at" value="{{ old('starts_at') }}">
                <small>Si la pones, /live llevará a los espectadores a este directo antes de que empiece.</small>
                @error('starts_at')<small class="lc-err">{{ $message }}</small>@enderror
            </label>
            <label class="lc-field">
                <span>Publicación de Comunidad (opcional)</span>
                <select name="community_post_id">
                    <option value="">Ninguna</option>
                    @foreach ($communityPosts as $post)
                        <option value="{{ $post->id }}" @selected((string) old('community_post_id') === (string) $post->id)>{{ $post->title }}</option>
                    @endforeach
                </select>
                @error('community_post_id')<small class="lc-err">{{ $message }}</small>@enderror
            </label>
            <button type="submit" class="lv-btn">Crear y preparar preguntas</button>
        </form>
    </div>
</body>
</html>
