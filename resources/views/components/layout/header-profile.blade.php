@props(['logoUrl' => null, 'altText' => 'Offside Club'])

@php
    $themeMode = auth()->user()->theme_mode ?? 'light';
    $isDarkHeader = $themeMode === 'dark';
    $headerTitleColor = $isDarkHeader ? '#f1fff8' : '#333333';
@endphp

<div class="header">
    <!-- Logo Left -->
    <div class="logo-container">
        @if($logoUrl)
            <a href="{{ route('groups.index') }}">
                <img src="{{ $logoUrl }}" alt="{{ $altText }}" class="header-logo">
            </a>
        @else
            <a href="{{ route('groups.index') }}" style="color: #00deb0; font-size: 20px; text-decoration: none;">
                <i class="fas fa-arrow-left"></i>
            </a>
        @endif
    </div>

    <!-- Center Title - Show if we're in a group page -->
    @if(View::hasSection('navigation-logo'))
        <div style="position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%);">
            <img src="@yield('navigation-logo')" style="width: 32px; height: 32px; border-radius: 50%; background-color: white; object-fit: cover;"/>
        </div>
    @elseif(View::hasSection('navigation-title'))
        {{-- Una sola linea con ellipsis: ocupa el hueco entre logo y avatar sin solaparse (T35) --}}
        {{-- T60: con navigation-title-reveal (selector CSS) el titulo solo se muestra cuando ese elemento sale del viewport --}}
        @php $revealTarget = View::hasSection('navigation-title-reveal') ? trim(View::yieldContent('navigation-title-reveal')) : null; @endphp
        <div class="header-title {{ $revealTarget ? 'header-title--reveal' : '' }}" style="color: {{ $headerTitleColor }};" @if($revealTarget) data-reveal-target="{{ $revealTarget }}" @endif>
            <span class="header-title__text" title="@yield('navigation-title', 'Offside Club')" @if($revealTarget) aria-hidden="true" @endif>@yield('navigation-title', 'Offside Club')</span>
            @if(View::hasSection('navigation-actions'))
                @yield('navigation-actions')
            @endif
        </div>
    @endif

    <!-- Profile Button Right -->
    <div class="header-profile-btn">
        <button
            class="profile-btn {{ $isDarkHeader ? 'profile-btn--dark' : '' }}"
            title="{{ __('views.profile.title') }}"
            id="user-menu"
            onclick="document.querySelector('.profile-dropdown').classList.toggle('hidden')"
        >
            @auth
                <x-user-avatar 
                    :user="Auth::user()" 
                    size="small"
                    imgClass="profile-avatar"
                />
            @else
                <i class="fas fa-user-circle"></i>
            @endauth
        </button>

        <!-- Dropdown Menu -->
        <div class="profile-dropdown hidden">
            <a href="{{ route('profile.edit') }}" class="dropdown-item">
                <i class="fas fa-user"></i>
                <span>{{ __('views.profile.view_profile') }}</span>
            </a>
            <a href="{{ route('settings.index') }}" class="dropdown-item">
                <i class="fas fa-cog"></i>
                <span>{{ __('messages.settings') }}</span>
            </a>
            {{-- T93: accesos de admin (mismo criterio que AdminMiddleware: is_admin) --}}
            @if (auth()->user()?->is_admin)
                <div class="dropdown-divider" role="separator" aria-hidden="true"></div>
                <a href="{{ route('admin.dashboard') }}" class="dropdown-item">
                    <i class="fas fa-gauge-high" aria-hidden="true"></i>
                    <span>{{ __('views.admin_menu.dashboard') }}</span>
                </a>
                <a href="{{ route('admin.live.index') }}" class="dropdown-item">
                    <i class="fas fa-tower-broadcast" aria-hidden="true"></i>
                    <span>{{ __('views.admin_menu.live') }}</span>
                </a>
                <a href="{{ route('admin.community.index') }}" class="dropdown-item">
                    <i class="fas fa-people-group" aria-hidden="true"></i>
                    <span>{{ __('views.admin_menu.community') }}</span>
                </a>
            @endif
            {{-- <form method="POST" action="{{ route('logout') }}" class="block w-full">
                @csrf
                <button type="submit" class="dropdown-item w-full text-left" style="border: none;">
                    <i class="fas fa-sign-out-alt"></i>
                    <span>Cerrar sesión</span>
                </button>
            </form> --}}
        </div>
    </div>

    <script>
        // T60: titulo del header que aparece cuando el elemento observado (p. ej. el hero del grupo) sale de pantalla
        document.addEventListener('DOMContentLoaded', function() {
            const title = document.querySelector('.header-title--reveal');
            if (!title) return;
            const target = document.querySelector(title.dataset.revealTarget);
            const text = title.querySelector('.header-title__text');
            const setVisible = function(visible) {
                title.classList.toggle('is-visible', visible);
                if (text) text.setAttribute('aria-hidden', visible ? 'false' : 'true');
            };
            if (!target || !('IntersectionObserver' in window)) {
                setVisible(true);
                return;
            }
            const headerHeight = document.querySelector('.header')?.offsetHeight || 0;
            new IntersectionObserver(function(entries) {
                const entry = entries[entries.length - 1];
                // Solo cuando ha salido por arriba (scroll hacia abajo), no si aun esta por debajo
                setVisible(!entry.isIntersecting && entry.boundingClientRect.top < headerHeight);
            }, { rootMargin: '-' + headerHeight + 'px 0px 0px 0px', threshold: 0 }).observe(target);
        });

        // Cerrar dropdown al hacer click fuera / Close dropdown when clicking outside
        document.addEventListener('click', function(e) {
            const header = document.querySelector('.header');
            const dropdown = document.querySelector('.profile-dropdown');
            const btn = document.getElementById('user-menu');

            if (header && dropdown && !header.contains(e.target)) {
                dropdown.classList.add('hidden');
            }
        });
    </script>
</div>
