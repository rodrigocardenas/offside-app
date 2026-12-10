{{-- C15 / T86: Desafio en vivo, jugador. Invitado: formulario de nombre (POST $joinUrl). Con sesion: isla LiveGame.
     Variables (T85): $session, $user (User|null), $stateUrl, $joinUrl. Sin textos de premios (C15 Enmienda 1). --}}
@php
    $t = __('views.live');
    $isLive = $session->status === 'live';
    $nameError = $errors->first('name');
    $nameBlocked = $nameError !== '' && in_array($nameError, [__('auth.name_login_other_device'), __('auth.name_login_protected')], true);
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('live.partials.head')
    <title>{{ $session->title }} · {{ $t['page_title'] }}</title>
    <meta name="description" content="{{ $t['guest_text'] }}">
    <meta property="og:title" content="{{ $t['guest_title'] }}">
    <meta property="og:description" content="{{ $t['guest_text'] }}">
    <meta property="og:image" content="{{ asset('images/logo-offside-512x512.png') }}">
</head>
<body class="lv">
    <div class="lv-wrap">
        <header class="lv-head">
            <img class="lv-head__logo" src="{{ asset('images/logo-offside-192x192.png') }}" alt="" width="34" height="34">
            <div class="lv-head__brand">
                <strong>{{ $t['brand'] }}</strong>
                <span>{{ $session->title }}</span>
            </div>
            <span class="lv-badge {{ $isLive ? '' : 'lv-badge--off' }}">
                <span class="lv-badge__dot" aria-hidden="true"></span>{{ $isLive ? $t['live_badge'] : $t['handle'] }}
            </span>
        </header>

        <main>
            @if ($user)
                <div
                    class="lv-island"
                    data-live-game
                    data-state-url="{{ $stateUrl }}"
                    data-answer-url-template="{{ str_replace('999999999', '{question}', route('live.answer', [$session->code, 999999999])) }}"
                    data-starts-at="{{ $session->starts_at?->toIso8601String() }}"
                    data-locale="{{ app()->getLocale() }}"
                    data-i18n='@json($t)'
                >
                    <p class="lv-card lv-text" data-lv-fallback role="alert">{{ $t['fallback'] }}</p>
                </div>
                <script>
                    // Si la isla no monta en 10 s (red muy lenta o JS bloqueado), aviso en lugar del esqueleto
                    setTimeout(function () {
                        var el = document.querySelector('[data-live-game]');
                        if (el && !el.classList.contains('is-mounted')) { el.classList.add('is-failed'); }
                    }, 10000);
                </script>
            @else
                <form class="lv-card" method="POST" action="{{ $joinUrl }}" data-live-join novalidate>
                    @csrf
                    <h1 class="lv-title">{{ $t['guest_title'] }}</h1>
                    <p class="lv-text">{{ $t['guest_text'] }}</p>

                    <label class="lv-label" for="live-name">{{ $t['name_label'] }}</label>
                    <input
                        id="live-name"
                        class="lv-input"
                        type="text"
                        name="name"
                        value="{{ old('name') }}"
                        maxlength="30"
                        required
                        autocomplete="nickname"
                        autocapitalize="words"
                        enterkeyhint="go"
                        placeholder="{{ $t['name_placeholder'] }}"
                        aria-describedby="live-name-hint{{ $nameError ? ' live-name-error' : '' }}"
                        @if ($nameError) aria-invalid="true" @endif
                    >
                    <input type="hidden" name="timezone" value="">
                    <p id="live-name-hint" class="lv-hint">{{ $t['name_hint'] }}</p>

                    @if ($nameError)
                        <div id="live-name-error" class="lv-error" role="alert">
                            <p>{{ $nameError }}</p>
                            @if ($nameBlocked)
                                <div class="lv-error__actions">
                                    <button type="button" class="lv-btn lv-btn--outline" data-live-choose-name>{{ $t['choose_other'] }}</button>
                                    <a class="lv-btn lv-btn--outline lv-btn--google" href="{{ route('auth.google') }}">{{ $t['with_google'] }}</a>
                                </div>
                            @endif
                        </div>
                    @endif

                    <button type="submit" class="lv-btn" data-loading-text="{{ $t['entering'] }}">{{ $t['enter'] }}</button>
                    <p class="lv-legal">{!! str_replace(':link', '<a href="/privacy-policy.html" target="_blank" rel="noopener">'.e($t['privacy_link']).'</a>', e($t['privacy'])) !!}</p>
                </form>
            @endif
        </main>
    </div>
</body>
</html>
