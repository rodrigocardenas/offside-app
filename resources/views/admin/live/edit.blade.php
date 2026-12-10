{{-- C15 / T87: mando del directo (admin), isla LiveControl. Variables (T85/T88): $session, $questions, $communityPosts,
     $overlayUrl (lleva la clave: en pantalla se muestra enmascarada), $playerUrl, $controlStateUrl, $winnersUrl. --}}
@php
    $q = 999999999;
    $tpl = fn (string $name) => str_replace((string) $q, '{question}', route($name, [$session, $q]));
    $config = [
        'urls' => [
            'index' => route('admin.live.index'),
            'controlState' => $controlStateUrl,
            'winners' => $winnersUrl,
            'start' => route('admin.live.start', $session),
            'end' => route('admin.live.end', $session),
            'next' => route('admin.live.next', $session),
            'sessionUpdate' => route('admin.live.update', $session),
            'sessionDestroy' => route('admin.live.destroy', $session),
            'questionStore' => route('admin.live.questions.store', $session),
            'questionUpdate' => $tpl('admin.live.questions.update'),
            'questionDestroy' => $tpl('admin.live.questions.destroy'),
            'questionOpen' => $tpl('admin.live.questions.open'),
            'questionClose' => $tpl('admin.live.questions.close'),
            'questionReveal' => $tpl('admin.live.questions.reveal'),
        ],
        'session' => [
            'title' => $session->title,
            'starts_at' => $session->starts_at?->toIso8601String(),
            'community_post_id' => $session->community_post_id,
        ],
        'communityPosts' => $communityPosts->map(fn ($p) => ['id' => $p->id, 'title' => $p->title])->values(),
        'playerUrl' => $playerUrl,
        'overlayUrl' => $overlayUrl,
    ];
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    @include('admin.live.partials.head')
    <meta name="referrer" content="no-referrer">
    <title>{{ $session->title }} · Mando</title>
</head>
<body class="lv">
    <div class="lv-wrap">
        @if (session('status') === 'live-session-created')
            <p class="la-flash" role="status" style="margin-top: 12px;">Directo creado. Prepara las preguntas.</p>
        @endif
        <div class="lv-island" data-live-control data-config='@json($config)'>
            <div data-lv-fallback class="lv-card">
                <p class="lv-text">No se pudo cargar el mando. Recarga la página.</p>
                <ol>
                    @foreach ($questions as $question)
                        <li>{{ $question->text }} ({{ $question->status }}, {{ $question->answers_count }})</li>
                    @endforeach
                </ol>
            </div>
        </div>
        <script>
            setTimeout(function () {
                var el = document.querySelector('[data-live-control]');
                if (el && !el.classList.contains('is-mounted')) { el.classList.add('is-failed'); }
            }, 10000);
        </script>
    </div>
</body>
</html>
