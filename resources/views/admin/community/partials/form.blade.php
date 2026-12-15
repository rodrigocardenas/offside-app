{{-- C14 / T84: formulario de publicacion (alta y edicion). Variables: $post, $types, $statuses, $imageUrl, $embed, $action, $method.
     Los campos aparecen segun el tipo (community-admin.js); sin JS se ven todos. --}}
@php
    // No existe resources/lang/es/validation.php: traducir las claves crudas que devuelva Laravel
    $fallback = [
        'validation.required' => 'Este campo es obligatorio.',
        'validation.required_if' => 'Este campo es obligatorio para este tipo.',
        'validation.required_with' => 'Completa también el campo relacionado (nombre y enlace van juntos).',
        'validation.max.string' => 'Es demasiado largo.',
        'validation.max.file' => 'La imagen pesa demasiado (máximo 10 MB).',
        'validation.image' => 'Tiene que ser una imagen.',
        'validation.mimes' => 'Formato no admitido (jpg, png, gif o webp).',
        'validation.url' => 'Tiene que ser un enlace https válido.',
        'validation.date' => 'Fecha no válida.',
        'validation.in' => 'Valor no válido.',
    ];
    $msg = fn (string $field) => ($m = $errors->first($field)) ? ($fallback[$m] ?? (str_starts_with($m, 'validation.') ? 'Valor no válido.' : $m)) : null;
    $typeInfo = [
        'announcement' => ['Anuncio', 'Texto e imagen'],
        'live' => ['Próximo directo', 'Cuenta atrás y recordatorio'],
        'clip' => ['Clip', 'Vídeo de YouTube, TikTok o IG'],
        'repost' => ['Repost', 'Contenido de otra cuenta'],
    ];
    $currentType = old('type', $post->type ?? 'announcement');
    // La hora se envia en ISO (hidden) y se edita en hora local del navegador (community-admin.js)
    $displayTz = auth()->user()?->timezone ?: 'Europe/Madrid';
    $liveIso = old('live_starts_at', $post->live_starts_at?->toIso8601String());
    try {
        $liveValue = $liveIso ? \Illuminate\Support\Carbon::parse($liveIso)->timezone($displayTz)->format('Y-m-d\TH:i') : '';
    } catch (\Throwable $e) {
        $liveValue = '';
    }
@endphp

@if ($errors->any())
    <ul class="ca-errors" role="alert">
        <li>Revisa los campos marcados.</li>
    </ul>
@endif

<form class="lc-form" method="POST" action="{{ $action }}" enctype="multipart/form-data" data-community-form data-image-url="{{ $imageUrl }}" novalidate>
    @csrf
    @if ($method !== 'POST') @method($method) @endif

    <section class="lc-card">
        <fieldset class="ca-types">
            <legend>Tipo de publicación</legend>
            @foreach ($types as $type)
                <label class="ca-type">
                    <input type="radio" name="type" value="{{ $type }}" @checked($currentType === $type)>
                    <span>{{ $typeInfo[$type][0] ?? $type }}<small>{{ $typeInfo[$type][1] ?? '' }}</small></span>
                </label>
            @endforeach
        </fieldset>
        @if ($msg('type'))<small class="lc-err">{{ $msg('type') }}</small>@endif

        <label class="lc-field">
            <span>Título <small>máx. 120</small></span>
            <input name="title" value="{{ old('title', $post->title) }}" maxlength="120" required @if ($msg('title')) aria-invalid="true" @endif>
            @if ($msg('title'))<small class="lc-err">{{ $msg('title') }}</small>@endif
        </label>

        <label class="lc-field">
            <span>Texto <small>opcional, texto plano</small></span>
            <textarea name="body" rows="4" maxlength="5000" @if ($msg('body')) aria-invalid="true" @endif>{{ old('body', $post->body) }}</textarea>
            @if ($msg('body'))<small class="lc-err">{{ $msg('body') }}</small>@endif
        </label>

        <label class="lc-field" data-show-for="live">
            <span>Fecha y hora del directo (hora local)</span>
            <input type="datetime-local" value="{{ $liveValue }}" data-local-datetime="live_starts_at" data-required-for="live" @if ($msg('live_starts_at')) aria-invalid="true" @endif>
            <input type="hidden" name="live_starts_at" value="{{ $liveIso }}">
            <small>La app muestra la cuenta atrás y avisa 5 minutos antes a quien presione «Recordarme».</small>
            @if ($msg('live_starts_at'))<small class="lc-err">{{ $msg('live_starts_at') }}</small>@endif
        </label>
    </section>

    <section class="lc-card" data-show-for="clip repost live">
        <label class="lc-field">
            <span>Enlace del vídeo <small data-show-for="clip">obligatorio en clips</small><small data-show-for="repost live">opcional</small></span>
            <input type="url" name="embed_url" value="{{ old('embed_url', $post->embed_url) }}" maxlength="500" inputmode="url" placeholder="https://www.youtube.com/watch?v=… · tiktok.com/@cuenta/video/… · instagram.com/reel/…" data-required-for="clip" @if ($msg('embed_url')) aria-invalid="true" @endif>
            @if ($msg('embed_url'))<small class="lc-err">{{ $msg('embed_url') }}</small>@endif
        </label>
        <div data-embed-preview aria-live="polite" @if (! old('embed_url', $post->embed_url)) hidden @endif>
            @if ($embed)
                <p class="ca-embed__ok">Vídeo de {{ ucfirst($embed['provider']) }} reconocido.</p>
            @endif
        </div>
    </section>

    <section class="lc-card" data-show-for="repost live clip">
        <p class="lc-note" data-show-for="repost clip">Crédito: cuenta original del contenido («vía @cuenta» en la app).</p>
        <p class="lc-note" data-show-for="live">Cuenta y enlace del directo (el botón «Ver en TikTok» usa este enlace).</p>
        <div class="lc-grid2" style="grid-template-columns: 1fr;">
            <label class="lc-field">
                <span>Nombre de la cuenta</span>
                <input name="source_name" value="{{ old('source_name', $post->source_name) }}" maxlength="120" placeholder="@offside_game" @if ($msg('source_name')) aria-invalid="true" @endif>
                @if ($msg('source_name'))<small class="lc-err">{{ $msg('source_name') }}</small>@endif
            </label>
            <label class="lc-field">
                <span>Enlace (https)</span>
                <input type="url" name="source_url" value="{{ old('source_url', $post->source_url) }}" maxlength="500" inputmode="url" placeholder="https://www.tiktok.com/@offside_game/live" @if ($msg('source_url')) aria-invalid="true" @endif>
                @if ($msg('source_url'))<small class="lc-err">{{ $msg('source_url') }}</small>@endif
            </label>
        </div>
    </section>

    <section class="lc-card">
        <label class="lc-field">
            <span>Imagen <small>opcional · jpg, png, gif o webp · máx. 10 MB</small></span>
            <input type="file" name="image" accept="image/jpeg,image/png,image/gif,image/webp" @if ($msg('image')) aria-invalid="true" @endif>
            @if ($msg('image'))<small class="lc-err">{{ $msg('image') }}</small>@endif
        </label>
        {{-- T91: sin imagen, el bloque no se pinta con src vacio (nada de "Imagen actual" roto); el JS lo rellena al elegir archivo --}}
        <div class="ca-image-preview" data-image-preview @if (! $imageUrl) hidden @endif>
            <img @if ($imageUrl) src="{{ $imageUrl }}" alt="Imagen actual" @else alt="" @endif>
            @if ($imageUrl)
                <label class="ca-check"><input type="checkbox" name="remove_image" value="1" @checked(old('remove_image'))> Quitar la imagen</label>
            @endif
        </div>
    </section>

    <section class="lc-card">
        <fieldset class="ca-types">
            <legend>Estado</legend>
            @foreach ($statuses as $status)
                <label class="ca-type">
                    <input type="radio" name="status" value="{{ $status }}" @checked(old('status', $post->status ?? 'draft') === $status)>
                    <span>{{ $status === 'published' ? 'Publicada' : 'Borrador' }}<small>{{ $status === 'published' ? 'Se ve en la app' : 'Solo la ves tú' }}</small></span>
                </label>
            @endforeach
        </fieldset>
        <input type="hidden" name="is_pinned" value="0">
        <label class="ca-check">
            <input type="checkbox" name="is_pinned" value="1" @checked(old('is_pinned', $post->is_pinned))>
            Fijar arriba en la app (desfija la que esté fijada)
        </label>
    </section>

    <section class="lc-card">
        <h2 class="lc-h">Vista previa en la app</h2>
        <div class="ca-preview" data-cm-preview aria-live="off">
            <p class="lc-note" style="color: #5b726b;">La vista previa necesita JavaScript.</p>
        </div>
    </section>

    <div class="ca-save-bar">
        <button type="submit" class="lv-btn">{{ $method === 'POST' ? 'Crear publicación' : 'Guardar cambios' }}</button>
    </div>
</form>
