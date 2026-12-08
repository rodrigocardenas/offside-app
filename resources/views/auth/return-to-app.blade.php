<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Offside Club</title>
    <style>
        body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center;
               font-family: system-ui, -apple-system, sans-serif; background: #0a2e2c; color: #fff; text-align: center; }
        main { padding: 24px; max-width: 360px; }
        a.btn { display: inline-block; margin-top: 20px; padding: 14px 24px; border-radius: 12px;
                background: #00deb0; color: #0a2e2c; font-weight: 700; text-decoration: none; }
        p { color: #cfe9e5; line-height: 1.5; }
    </style>
</head>
<body>
<main>
    <h1 style="font-size: 20px;">{{ __('auth.google_return_title') }}</h1>
    <p>{{ __('auth.google_return_text') }}</p>
    <a class="btn" href="{{ $appUrl }}">{{ __('auth.google_return_button') }}</a>
</main>
<script>
    // Volver a la app automaticamente; el boton queda por si el navegador lo bloquea
    window.location.href = @json($appUrl);
</script>
</body>
</html>
