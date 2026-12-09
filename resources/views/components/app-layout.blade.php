<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ auth()->user()->theme_mode === 'light' ? 'light-theme' : 'dark-theme' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    @include('partials.platform-detect')
    {{-- Fondo del header: lo usa el navegador y MainActivity (Android) para pintar la barra de estado --}}
    <meta name="theme-color" content="{{ auth()->user()->theme_mode === 'light' ? '#ffffff' : '#0f3d3a' }}">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>{{ config('app.name', 'Offside Club') }}</title>
    <link rel="manifest" href="/manifest.json">

    <!-- Fonts -->
    <link rel="preconnect" href="https://fonts.bunny.net">
    <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />
    <link rel="icon" type="image/png" sizes="192x192" href="/favicons/android-chrome-192x192.png">
    <link rel="apple-touch-icon" sizes="180x180" href="/favicons/apple-touch-icon.png">

    <!-- Scripts and Styles -->
    {{-- T76: islas Vue sin parpadeo. Con JS, el fallback Blade de cada isla ([data-island]) va oculto por CSS desde
         el primer render y se ve un skeleton; solo se muestra si la isla falla (data-island-failed) o si a los
         10 s no se ha montado (chunk que no carga). Sin JS no se añade la clase: se ve el Blade de siempre. --}}
    <script>
        document.documentElement.classList.add('js-islands');
        setTimeout(function () {
            document.querySelectorAll('[data-island]:not([data-island-mounted])').forEach(function (el) {
                el.setAttribute('data-island-failed', '');
            });
        }, 10000);
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @stack('styles')

    <style>
        /* Estilos para el tema claro */
        .light-theme {
            --bg-primary: #ffffff;
            --bg-secondary: #dbfef8;
            --text-primary: #1a1a1a;
            --text-secondary: #003b2f;
            --border-color: #dce2e1;
            --hover-bg: #f3f4f6;
            --accent: #e0850c;
            --green-main: #69bfb6;
            --green-dark: #003b2f;
            --gray-secondary: #dce2e1;
            --card-bg: rgba(255,255,255,0.85);
            --modal-bg: rgba(255,255,255,0.95);
        }

        /* Estilos para el tema oscuro (default) */
        .dark-theme {
            --bg-primary: rgb(0 46 44 / var(--tw-bg-opacity, 1));
            --bg-secondary: rgb(0 46 44 / var(--tw-bg-opacity, 2));
            --text-primary: #ffffff;
            --text-secondary: #e2e2e2;
            --border-color: #404040;
            --hover-bg: #333333;
            --bg-offside-dark: rgb(0 46 44 / var(--tw-bg-opacity, 1));
        }

        /* Aplicar variables CSS */
        body {
            background-color: var(--bg-primary);
            color: var(--text-primary);
        }

        .bg-offside-dark {
            background-color: var(--bg-primary);
        }

        .text-offside-light {
            color: var(--text-secondary);
        }

        .border-offside-primary {
            border-color: var(--border-color);
        }

        .hover\:bg-white\/10:hover {
            background-color: var(--hover-bg);
        }

        .bg-white\/10 {
            background-color: var(--bg-secondary);
        }

        /* Ajustes específicos para el tema claro */
        .light-theme .bg-offside-primary {
            background-color: var(--green-main) !important;
        }

        .light-theme .text-offside-primary {
            color: var(--green-main) !important;
        }

        .light-theme .border-offside-primary {
            border-color: var(--green-main) !important;
        }

        .light-theme .hover\:bg-offside-primary\/90:hover {
            background-color: #FF6B35;
            opacity: 0.9;
        }

        .light-theme .bg-offside-dark {
            background-color: var(--card-bg) !important;
        }

        .light-theme .text-accent, .light-theme .bg-accent {
            color: var(--accent) !important;
            background-color: var(--accent) !important;
        }

        .light-theme .bg-gray-100, .light-theme .bg-gray-200 {
            background-color: var(--gray-secondary) !important;
        }

        .light-theme .text-white {
            color: var(--text-primary);
        }

        .light-theme .text-gray-400 {
            color: var(--text-secondary);
        }

        .light-theme .bg-black {
            background-color: var(--bg-primary);
        }

        .light-theme .bg-gray-900 {
            background-color: var(--bg-secondary);
        }

        .light-theme .border-gray-700 {
            border-color: var(--border-color);
        }

        .light-theme .hover\:bg-gray-700:hover {
            background-color: var(--hover-bg);
        }

        .light-theme .hover\:text-gray-300:hover {
            color: var(--text-primary);
        }

        /* Tarjetas, formularios y modales claros */
        .light-theme .bg-offside-dark,
        .light-theme .card,
        .light-theme .form {
            background-color: #fff !important;
            border: 1px solid var(--border-color) !important;
            box-shadow: 0 2px 8px 0 rgba(0,0,0,0.04);
        }
        .light-theme .modal {
            background-color: var(--modal-bg) !important;
        }

        /* Inputs y selects en tema claro */
        .light-theme input,
        .light-theme select,
        .light-theme textarea {
            background-color: #fff !important;
            color: var(--text-primary) !important;
            border: 1px solid var(--border-color) !important;
        }
        .light-theme input:focus,
        .light-theme select:focus,
        .light-theme textarea:focus {
            border-color: var(--green-main) !important;
            box-shadow: 0 0 0 2px rgba(4,178,160,0.15);
        }
        /* Header navegación sólido */
        .light-theme .navigation-header, .light-theme nav, .light-theme .navbar {
            background-color: #fff !important;
            box-shadow: 0 2px 8px 0 rgba(0,0,0,0.04);
        }

        /* ==================== Header - Always Light ==================== */
        .header {
            background: #fff !important;
            border-bottom: 1px solid #e0e0e0 !important;
            color: #333 !important;
            z-index: 900 !important;
            display: flex !important;
            justify-content: space-between !important;
            align-items: center !important;
            /* Safe area (notch / barra de estado en edge-to-edge): env() vale 0 sin notch */
            padding: calc(10px + env(safe-area-inset-top, 0px)) calc(16px + env(safe-area-inset-right, 0px)) 10px calc(16px + env(safe-area-inset-left, 0px)) !important;
            height: calc(60px + env(safe-area-inset-top, 0px)) !important;
            width: 100% !important;
            position: fixed !important;
            top: 0 !important;
            left: 0 !important;
            right: 0 !important;
        }

        /* Dark theme header */
        .dark-theme .header {
            background: #0f3d3a !important;
            border-bottom-color: #2a4a47 !important;
            color: #fff !important;
        }

        .header-logo {
            height: 32px !important;
            width: auto !important;
            max-width: 90px !important;
            object-fit: contain !important;
            flex-shrink: 0 !important;
        }

        .logo-container {
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            flex-shrink: 0 !important;
        }

        .header-profile-btn {
            position: relative !important;
            flex-shrink: 0 !important;
            /* margin-left: auto !important; */
        }

        .profile-btn {
            width: 44px !important;
            height: 44px !important;
            border-radius: 50% !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            overflow: hidden !important;
            padding: 2px !important;
            border: 2px solid rgb(0 222 176 / 45%) !important;
            background: #fff !important;
            box-shadow: 0 2px 8px rgb(0 59 47 / 15%);
            cursor: pointer;
            transition: all 0.3s ease;
        }

        .dark-theme .profile-btn {
            border-color: rgb(0 222 176 / 45%) !important;
            background: #0d2f2a !important;
            box-shadow: 0 2px 8px rgb(0 0 0 / 35%);
        }

        .profile-avatar {
            width: 100% !important;
            height: 100% !important;
            object-fit: cover !important;
            border-radius: 50% !important;
        }

        /* Fallback de iniciales igual que en el home (ver .avatar-initials en resources/css/components.css) */
        .profile-btn .avatar-initials {
            width: 36px !important;
            height: 36px !important;
            border-radius: 50% !important;
            background: linear-gradient(135deg, #0b5c4a 0%, #17b796 70%, #00deb0 100%) !important;
            color: #fff !important;
            font-size: 15px !important;
            font-weight: 700 !important;
            text-shadow: 0 1px 2px rgb(0 0 0 / 25%);
            box-shadow: inset 0 0 0 1px rgb(255 255 255 / 25%);
        }

        .profile-avatar-placeholder {
            width: 100% !important;
            height: 100% !important;
            display: flex !important;
            align-items: center !important;
            justify-content: center !important;
            background: linear-gradient(135deg, #00857B, #00B5A5) !important;
            color: white !important;
            font-weight: bold;
            font-size: 18px;
        }

        .profile-dropdown {
            position: absolute;
            top: 100%;
            right: 0;
            margin-top: 8px;
            background: white !important;
            border: 1px solid #e0e0e0 !important;
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
            z-index: 1000 !important;
            min-width: 180px;
        }

        .dark-theme .profile-dropdown {
            background: #0f3d3a !important;
            border-color: #2a4a47 !important;
        }

        .dropdown-item {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 12px 16px;
            color: #333 !important;
            text-decoration: none;
            transition: all 0.2s ease;
            border-bottom: 1px solid #f0f0f0;
        }

        .dark-theme .dropdown-item {
            color: #b0b0b0 !important;
            border-bottom-color: #1a524e !important;
        }

        .dropdown-item:last-child {
            border-bottom: none;
        }

        .dropdown-item:hover {
            background: #f5f5f5;
            color: #00857B;
        }

        .dark-theme .dropdown-item:hover {
            background: #1a524e;
            color: #00deb0;
        }

        .dropdown-item i {
            font-size: 16px;
            width: 20px;
            text-align: center;
        }

        .hidden {
            display: none !important;
        }
    </style>
</head>
<body class="h-full font-sans antialiased">
    <div class="min-h-screen">
        <x-layout.header-profile
            :logo-url="$logoUrl ?? asset('images/logo_alone.png')"
            :alt-text="$altText ?? 'Offside Club'"
        />

        <!-- Page Content -->
        <main>
            {{-- Mensajes de sesión ahora se manejan con Toast messages component --}}
            {{ $slot }}
        </main>
    </div>

    <!-- Scripts -->
    <script>
        // Función para cerrar modales al hacer clic fuera de ellos
        window.addEventListener('click', function(e) {
            if (e.target.classList.contains('modal-backdrop')) {
                e.target.classList.add('hidden');
            }
        });

        // Banner de nueva versión disponible
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', function(event) {
                if (event.data && event.data.type === 'NEW_VERSION_AVAILABLE') {
                    mostrarBannerNuevaVersion();
                }
            });
        }

        function mostrarBannerNuevaVersion() {
            if (document.getElementById('update-banner')) return;
            const banner = document.createElement('div');
            banner.id = 'update-banner';
            banner.style.position = 'fixed';
            banner.style.bottom = '0';
            banner.style.left = '0';
            banner.style.right = '0';
            banner.style.background = '#e0850c';
            banner.style.color = '#fff';
            banner.style.padding = '16px';
            banner.style.textAlign = 'center';
            banner.style.zIndex = '9999';
            banner.innerHTML = `
                {{ __('views.groups.new_version_available') }}
                <button id="reload-btn" style="margin-left:16px;padding:8px 16px;background:#fff;color:#e0850c;border:none;border-radius:4px;cursor:pointer;font-weight:bold;">
                    {{ __('views.groups.update_now') }}
                </button>
            `;
            document.body.appendChild(banner);

            document.getElementById('reload-btn').onclick = function() {
                if (navigator.serviceWorker.controller) {
                    navigator.serviceWorker.controller.postMessage({ type: 'SKIP_WAITING' });
                }
                window.location.reload();
            };
        }
    </script>

    <!-- Navigation Module (UX Redesign) -->
    <script src="{{ asset('js/common/navigation.js') }}" defer></script>
    <script src="{{ asset('js/common/modal-handler.js') }}" defer></script>

    <!-- Toast Initialization Script (inline para garantizar ejecución) -->
    <script>
        console.log('🔔 Script de toast iniciando en app-layout...');
        console.log('window.showSuccessToast:', typeof window.showSuccessToast);

        const initToasts = () => {
            // Bandera para evitar ejecución múltiple
            if (window.__toastsInitialized) {
                console.log('⏭️ Toasts ya inicializados, saltando...');
                return;
            }
            window.__toastsInitialized = true;

            console.log('🔔 initToasts ejecutándose en app-layout');
            console.log('showSuccessToast disponible:', typeof window.showSuccessToast);

            @if(session('success'))
                console.log('✅ Session success detectada: "{{ addslashes(session('success')) }}"');
                if (typeof window.showSuccessToast === 'function') {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    window.showSuccessToast('{{ addslashes(session('success')) }}');
                    console.log('✅ Toast mostrado');
                } else {
                    console.error('❌ showSuccessToast no es función');
                }
            @endif

            @if(session('error'))
                console.log('❌ Session error detectada: "{{ addslashes(session('error')) }}"');
                if (typeof window.showErrorToast === 'function') {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    window.showErrorToast('{{ addslashes(session('error')) }}');
                } else {
                    console.error('❌ showErrorToast no es función');
                }
            @endif

            @if(session('warning'))
                console.log('⚠️ Session warning detectada: "{{ addslashes(session('warning')) }}"');
                if (typeof window.showWarningToast === 'function') {
                    window.scrollTo({ top: 0, behavior: 'smooth' });
                    window.showWarningToast('{{ addslashes(session('warning')) }}');
                }
            @endif

            @if($errors->any())
                console.log('❌ Errores detectados');
                @foreach($errors->all() as $error)
                    if (typeof window.showErrorToast === 'function') {
                        window.showErrorToast('{{ addslashes($error) }}');
                    }
                @endforeach
            @endif
        };

        // Una sola forma de disparo - usar DOMContentLoaded
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', () => {
                console.log('DOMContentLoaded ejecutado en app-layout');
                setTimeout(initToasts, 100);
            });
        } else {
            console.log('DOM ya cargado en app-layout, ejecutando initToasts');
            setTimeout(initToasts, 100);
        }
    </script>
</body>
</html>
