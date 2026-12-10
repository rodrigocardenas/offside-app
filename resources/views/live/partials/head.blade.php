{{-- T86: cabecera comun de las paginas del Desafio en vivo (sin layout de la app ni app.js) --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="csrf-token" content="{{ csrf_token() }}">
<meta name="theme-color" content="#0a2e2c">
<link rel="icon" href="{{ asset('images/logo-offside-192x192.png') }}">
@vite(['resources/css/live.css', 'resources/js/live.js'])
