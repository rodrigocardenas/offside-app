{{-- PLACEHOLDER T85 (backend). Vista real: T86 (frontend). Variables: $session (LiveSession), $overlayStateUrl (incluye la clave), $joinUrl --}}
<!DOCTYPE html><html lang="es"><head><meta charset="utf-8"><meta name="robots" content="noindex"><title>{{ $session->title }}</title></head>
<body><div id="live-overlay" data-state-url="{{ $overlayStateUrl }}" data-join-url="{{ $joinUrl }}">{{ $session->code }}</div></body></html>
