{{-- C15 / T86: no hay directo. Variables (T85): $communityUrl; opcional $nextLive (CommunityPost type=live con live_starts_at) si backend la pasa. --}}
@php
    $t = __('views.live');
    $nextLive = $nextLive ?? null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    @include('live.partials.head')
    <title>{{ $t['none_title'] }} · {{ $t['brand'] }}</title>
</head>
<body class="lv">
    <div class="lv-wrap">
        <header class="lv-head">
            <img class="lv-head__logo" src="{{ asset('images/logo-offside-192x192.png') }}" alt="" width="34" height="34">
            <div class="lv-head__brand">
                <strong>{{ $t['brand'] }}</strong>
                <span>{{ $t['page_title'] }}</span>
            </div>
            <span class="lv-badge lv-badge--off"><span class="lv-badge__dot" aria-hidden="true"></span>{{ $t['handle'] }}</span>
        </header>
        <main class="lv-card" style="text-align: center; justify-items: center; padding: 32px 18px;">
            <h1 class="lv-title">{{ $t['none_title'] }}</h1>
            <p class="lv-text">{{ $t['none_text'] }}</p>
            @if ($nextLive && $nextLive->live_starts_at)
                <p class="lv-text" style="color: #f1fff8; font-weight: 600;">
                    {{ str_replace(':time', $nextLive->live_starts_at->locale(app()->getLocale())->isoFormat('dddd D MMMM, HH:mm'), $t['none_next']) }}
                </p>
            @endif
            <a class="lv-btn" href="{{ $communityUrl }}">{{ $t['none_community'] }}</a>
        </main>
    </div>
</body>
</html>
