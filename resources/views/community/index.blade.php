<x-app-layout
    :logo-url="asset('images/logo_alone.png')"
    alt-text="Offside Club"
>
    @section('navigation-title', __('views.community.title'))

    @php
        $themeMode = auth()->user()->theme_mode ?? 'light';
        $isDark = $themeMode === 'dark';
    @endphp

    {{-- C14 / T83: Comunidad (isla Vue CommunityFeed). Sin JS o si la isla falla, solo un aviso. --}}
    <div class="community-page" style="background: {{ $isDark ? '#0a2e2c' : '#f5f5f5' }}; min-height: 100vh; margin-top: 3.75rem;">
        <div
            data-island
            data-community-feed
            data-data-url="{{ route('community.data') }}"
            data-like-url-template="{{ str_replace('999999999', '{id}', route('community.like', ['post' => 999999999])) }}"
            data-remind-url-template="{{ str_replace('999999999', '{id}', route('community.remind', ['post' => 999999999])) }}"
            data-login-url="{{ route('login') }}"
            data-is-dark="{{ $isDark ? 'true' : 'false' }}"
            data-cover-url="{{ asset('images/group_background_3.webp') }}"
            data-locale="{{ app()->getLocale() }}"
            data-i18n='@json(__('views.community'))'
        >
            <div data-cm-fallback style="padding: 24px 16px; text-align: center; color: {{ $isDark ? '#a9cfc4' : '#5b726b' }}; font-size: 14px;">
                <p style="margin: 0;">{{ __('views.community.fallback') }}</p>
            </div>
        </div>
    </div>

    <x-layout.bottom-navigation active-item="comunidad" />

    <x-feedback-modal />
</x-app-layout>
