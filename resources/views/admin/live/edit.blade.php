{{-- PLACEHOLDER T85 (backend). Vista real: T87 (frontend). Variables: $session, $questions (con answers_count), $communityPosts, $overlayUrl, $playerUrl, $controlStateUrl, $winnersUrl --}}
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="csrf-token" content="{{ csrf_token() }}"><title>Admin - {{ $session->title }}</title></head>
<body><h1>{{ $session->title }} ({{ $session->code }}, {{ $session->status }})</h1>
<p>Jugadores: {{ $playerUrl }} · Overlay: {{ $overlayUrl }}</p>
<ol>@foreach ($questions as $q)<li>{{ $q->text }} [{{ $q->status }}] ({{ $q->answers_count }})</li>@endforeach</ol>
<div id="live-control" data-control-state-url="{{ $controlStateUrl }}" data-winners-url="{{ $winnersUrl }}"></div></body></html>
