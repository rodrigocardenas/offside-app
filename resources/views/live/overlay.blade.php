{{-- C15 / T86: overlay del stream (1080x1920, fuente de navegador). Publico con clave: noindex y sin la clave en pantalla.
     Variables (T85): $session, $overlayStateUrl (incluye la clave), $joinUrl. Fondo: ?bg=transparent (defecto) | green (croma). --}}
@php
    $background = request('bg') === 'green' ? 'green' : 'transparent';
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>{{ $session->title }} · Overlay</title>
    @vite(['resources/css/live.css', 'resources/js/live.js'])
</head>
<body class="lv-overlay-body lv-overlay-body--{{ $background }}">
    <div
        data-live-overlay
        data-state-url="{{ $overlayStateUrl }}"
        data-join-url="{{ $joinUrl }}"
        data-background="{{ $background }}"
        data-locale="{{ app()->getLocale() }}"
        data-i18n='@json(__('views.live'))'
    ></div>
</body>
</html>
