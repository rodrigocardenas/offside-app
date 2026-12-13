@php
    $appleOn = (bool) config('services.apple.enabled');
    // Con Apple activo, Google tambien se muestra en la app iOS (Apple 4.8 se cumple ofreciendo Apple)
    $hideGoogleOnIosApp = $appleOn ? '' : 'data-hide-on-ios-app';
    // Detectar tema: para login, usar tema claro por defecto ya que el usuario no está autenticado
    $themeMode = 'light';
    $isDark = false;
    $layout = 'mobile-light-layout';

    // Colores dinámicos
    $bgCard = '#fff';
    $bgInput = '#fff';
    $textColor = '#333';
    $labelColor = '#333';
    $borderColor = '#e0e0e0';
    $accentColor = '#00deb0';
    $accentDark = '#17b796';
@endphp

<x-dynamic-layout :layout="$layout">
    <div class="main-container" style="padding: 20px 16px; display: flex; flex-direction: column; min-height: 100vh; justify-content: center;">
        <div style="max-width: 414px; width: 100%; margin: 0 auto;">
            <!-- Logo y Título -->
            <div style="text-align: center; margin-bottom: 32px;">
                <div style="margin-bottom: 16px;">
                    <img src="{{ asset('images/logo_alone.png') }}" alt="Offside Club" style="width: 60px; height: 60px; margin: 0 auto; display: block;">
                </div>
                <h1 style="font-size: 28px; font-weight: 700; color: {{ $textColor }}; margin: 0 0 8px 0;">Offside Club</h1>
                <p style="color: #999; font-size: 14px; margin: 0;">{{ __('auth.app_description') }}</p>
            </div>

            <!-- Formulario de Login -->
            <div style="background: {{ $bgCard }}; border-radius: 12px; padding: 20px; border: 1px solid {{ $borderColor }}; margin-bottom: 24px;">
                <h2 style="font-size: 20px; font-weight: 600; color: {{ $textColor }}; margin: 0 0 20px 0; text-align: center;">
                    {{ __('auth.login') }}
                </h2>

                <form method="POST" action="{{ route('login') }}" style="display: flex; flex-direction: column; gap: 16px;">
                    @csrf

                    <!-- Campo de Timezone Oculto -->
                    <input type="hidden" id="timezone" name="timezone" value="">

                    <!-- Campo Username/Nickname -->
                    <div>
                        <label for="name" style="display: block; font-weight: 600; color: {{ $labelColor }}; font-size: 14px; margin-bottom: 8px;">
                            <i class="fas fa-user" style="color: {{ $accentColor }}; margin-right: 6px;"></i>
                            {{ __('auth.nickname_label') }}
                        </label>
                        <input
                            id="name"
                            type="text"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            autofocus
                            autocomplete="username"
                            aria-describedby="name-hint{{ $errors->has('name') ? ' name-error' : '' }}"
                            @error('name') aria-invalid="true" @enderror
                            style="width: 100%; border: 1px solid {{ $errors->has('name') ? '#dc3545' : $borderColor }}; border-radius: 8px; padding: 12px; font-size: 14px; color: {{ $textColor }}; background: {{ $bgInput }}; box-sizing: border-box; font-family: inherit;"
                            placeholder="tu_nickname">
                        @error('name')
                            @php
                                // C12 / T78: nombre ligado a otro dispositivo o cuenta protegida -> explicar y ofrecer salida
                                $nameBlockedKind = match ($message) {
                                    __('auth.name_login_other_device') => 'other_device',
                                    __('auth.name_login_protected') => 'protected',
                                    default => null,
                                };
                            @endphp
                            @if ($nameBlockedKind)
                                <div id="name-error" class="login-name-blocked" role="alert" data-errors-inline>
                                    {{-- Con Google disponible (todo salvo iOS) --}}
                                    <p class="login-name-blocked__msg" {!! $hideGoogleOnIosApp !!}>
                                        <i class="fas fa-lock" aria-hidden="true"></i>
                                        <span>{{ $message }}</span>
                                    </p>
                                    {{-- iOS: sin Google (App Store 4.8), solo la sugerencia de otro nombre --}}
                                    @unless ($appleOn)
                                    <p class="login-name-blocked__msg" data-show-on-ios-app>
                                        <i class="fas fa-lock" aria-hidden="true"></i>
                                        <span>{{ $nameBlockedKind === 'protected' ? __('auth.name_login_protected_ios') : __('auth.name_login_other_device_ios') }}</span>
                                    </p>
                                    @endunless
                                    <div class="login-name-blocked__actions">
                                        <button type="button" class="login-name-blocked__btn login-name-blocked__btn--google" {!! $hideGoogleOnIosApp !!} onclick="handleGoogleLogin()">
                                            <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true">
                                                <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
                                                <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
                                                <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05"/>
                                                <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/>
                                            </svg>
                                            {{ __('auth.name_login_with_google') }}
                                        </button>
                                        @if ($appleOn)
                                        <button type="button" class="login-name-blocked__btn login-name-blocked__btn--apple" data-apple-signin onclick="handleAppleLogin()">
                                            <i class="fab fa-apple" aria-hidden="true"></i>
                                            {{ __('auth.continue_with_apple') }}
                                        </button>
                                        @endif
                                        <button type="button" class="login-name-blocked__btn" onclick="chooseAnotherName()">
                                            <i class="fas fa-pen" aria-hidden="true"></i>
                                            {{ __('auth.name_login_choose_other') }}
                                        </button>
                                    </div>
                                </div>
                            @else
                                <p id="name-error" style="color: #dc3545; font-size: 12px; margin: 6px 0 0 0;">{{ $message }}</p>
                            @endif
                        @enderror
                        <p id="name-hint" class="login-name-hint">
                            <i class="fas fa-mobile-screen" aria-hidden="true"></i>
                            <span {!! $hideGoogleOnIosApp !!}>{{ __('auth.name_device_hint') }}</span>
                            @unless ($appleOn)<span data-show-on-ios-app>{{ __('auth.name_device_hint_ios') }}</span>@endunless
                        </p>
                    </div>

                    <!-- Botón Iniciar Sesión -->
                    <button
                        type="button"
                        id="playNowBtn"
                        onclick="handlePlayNow()"
                        style="width: 100%; padding: 12px 16px; background: linear-gradient(135deg, {{ $accentDark }}, {{ $accentColor }}); color: white; border: none; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: pointer; transition: all 0.3s ease; display: flex; align-items: center; justify-content: center; gap: 8px; margin-top: 8px;">
                        <i class="fas fa-sign-in-alt"></i>
                        {{ __('auth.login_button') }}
                    </button>

                    <!-- Divisor O (oculto en iOS junto con Google: App Store 4.8; ver partials/platform-detect) -->
                    <div {!! $hideGoogleOnIosApp !!} style="display: flex; align-items: center; gap: 12px; margin: 16px 0;">
                        <div style="flex: 1; height: 1px; background: {{ $borderColor }};"></div>
                        <span style="color: #999; font-size: 12px; font-weight: 500;">O CONTINÚA CON</span>
                        <div style="flex: 1; height: 1px; background: {{ $borderColor }};"></div>
                    </div>

                    <!-- Botón Google OAuth -->
                    <button
                        id="googleLoginBtn"
                        {!! $hideGoogleOnIosApp !!}
                        type="button"
                        onclick="handleGoogleLogin()"
                        style="width: 100%; padding: 12px 16px; background: #fff; color: #333; border: 1px solid {{ $borderColor }}; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: pointer; transition: all 0.3s ease; display: flex; align-items: center; justify-content: center; gap: 8px; text-decoration: none;">
                        <svg style="width: 18px; height: 18px;" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                            <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4"/>
                            <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853"/>
                            <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05"/>
                            <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335"/>
                        </svg>
                        Google
                    </button>

                    @if ($appleOn)
                    <!-- Boton Apple (C16, guia de Apple: negro sobre fondo claro). En Android nativo no se muestra -->
                    <button
                        id="appleLoginBtn"
                        data-apple-signin
                        type="button"
                        onclick="handleAppleLogin()"
                        style="width: 100%; margin-top: 10px; padding: 12px 16px; background: #000; color: #fff; border: 1px solid #000; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 8px;">
                        <i class="fab fa-apple" style="font-size: 18px;" aria-hidden="true"></i>
                        {{ __('auth.continue_with_apple') }}
                    </button>
                    @endif

                    <!-- Enlaces alternativos -->
                    @if (Route::has('register'))
                        <div style="text-align: center; margin-top: 12px; font-size: 13px;">
                            <a href="{{ route('register') }}" style="color: {{ $accentColor }}; text-decoration: none; transition: color 0.3s ease;">
                                {{ __('auth.register_new_account') }}
                            </a>
                        </div>
                    @endif
                </form>
            </div>

            <!-- Información Adicional -->
            <div style="background: rgba(0, 222, 176, 0.08); border-left: 4px solid {{ $accentColor }}; border-radius: 8px; padding: 16px; margin-bottom: 24px;">
                <p style="color: {{ $labelColor }}; font-size: 13px; margin: 0; line-height: 1.5;">
                    <i class="fas fa-info-circle" style="color: {{ $accentColor }}; margin-right: 8px;"></i>
                    <strong>¿Nuevo en Offside Club?</strong> Crea tu cuenta para empezar a hacer predicciones y compite con otros usuarios.
                </p>
            </div>

            <!-- Modal de Política de Privacidad -->
            <div id="privacyModal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0,0,0,0.6); display: none; align-items: flex-end; justify-content: center; z-index: 10000;">
                <div style="background: #fff; width: 100%; max-width: 414px; border-radius: 20px 20px 0 0; padding: 24px 20px 32px; color: #333; display: flex; flex-direction: column; max-height: 85vh;">
                    <!-- Cabecera -->
                    <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 16px; flex-shrink: 0;">
                        <div style="display: flex; align-items: center; gap: 10px;">
                            <div style="width: 36px; height: 36px; background: rgba(0,222,176,0.15); border-radius: 50%; display: flex; align-items: center; justify-content: center;">
                                <i class="fas fa-shield-alt" style="color: #00deb0; font-size: 16px;"></i>
                            </div>
                            <div>
                                <h3 style="font-size: 16px; font-weight: 700; color: #222; margin: 0;">Política de Privacidad</h3>
                                <p style="font-size: 11px; color: #999; margin: 2px 0 0;">Última actualización: 17 enero 2026</p>
                            </div>
                        </div>
                        <button onclick="closePrivacyModal()" style="background: none; border: none; font-size: 20px; color: #aaa; cursor: pointer; padding: 4px;">
                            <i class="fas fa-times"></i>
                        </button>
                    </div>

                    <!-- Contenido scrollable -->
                    <div style="overflow-y: auto; flex: 1; padding-right: 4px; margin-bottom: 16px;">
                        <p style="font-size: 13px; color: #555; margin: 0 0 14px; line-height: 1.6;">
                            Antes de continuar, revisa cómo Offside Club gestiona tu información personal.
                        </p>

                        <!-- Puntos clave -->
                        <div style="display: flex; flex-direction: column; gap: 12px;">
                            <div style="display: flex; gap: 12px; align-items: flex-start;">
                                <i class="fas fa-database" style="color: #00deb0; font-size: 13px; margin-top: 2px; flex-shrink: 0;"></i>
                                <div>
                                    <p style="font-size: 13px; font-weight: 600; color: #333; margin: 0 0 2px;">Datos que recopilamos</p>
                                    <p style="font-size: 12px; color: #666; margin: 0; line-height: 1.5;">Nombre, correo electrónico, foto de perfil, respuestas a cuestionarios, identificadores de dispositivo y tokens de notificaciones Firebase.</p>
                                </div>
                            </div>
                            <div style="display: flex; gap: 12px; align-items: flex-start;">
                                <i class="fas fa-cogs" style="color: #00deb0; font-size: 13px; margin-top: 2px; flex-shrink: 0;"></i>
                                <div>
                                    <p style="font-size: 13px; font-weight: 600; color: #333; margin: 0 0 2px;">Cómo usamos la información</p>
                                    <p style="font-size: 12px; color: #666; margin: 0; line-height: 1.5;">Para prestarte el servicio, soporte técnico, personalizar tu experiencia y enviarte notificaciones relacionadas con la app.</p>
                                </div>
                            </div>
                            <div style="display: flex; gap: 12px; align-items: flex-start;">
                                <i class="fas fa-share-alt" style="color: #00deb0; font-size: 13px; margin-top: 2px; flex-shrink: 0;"></i>
                                <div>
                                    <p style="font-size: 13px; font-weight: 600; color: #333; margin: 0 0 2px;">Terceros</p>
                                    <p style="font-size: 12px; color: #666; margin: 0; line-height: 1.5;">Usamos Firebase (notificaciones), proveedores de hosting y analítica. <strong>No vendemos tus datos.</strong></p>
                                </div>
                            </div>
                            <div style="display: flex; gap: 12px; align-items: flex-start;">
                                <i class="fas fa-user-check" style="color: #00deb0; font-size: 13px; margin-top: 2px; flex-shrink: 0;"></i>
                                <div>
                                    <p style="font-size: 13px; font-weight: 600; color: #333; margin: 0 0 2px;">Tus derechos</p>
                                    <p style="font-size: 12px; color: #666; margin: 0; line-height: 1.5;">Puedes acceder, corregir, eliminar o portar tus datos escribiendo a <a href="mailto:soporte@offsideclub.com" style="color: #00deb0;">soporte@offsideclub.com</a>.</p>
                                </div>
                            </div>
                            <div style="display: flex; gap: 12px; align-items: flex-start;">
                                <i class="fas fa-child" style="color: #00deb0; font-size: 13px; margin-top: 2px; flex-shrink: 0;"></i>
                                <div>
                                    <p style="font-size: 13px; font-weight: 600; color: #333; margin: 0 0 2px;">Menores de edad</p>
                                    <p style="font-size: 12px; color: #666; margin: 0; line-height: 1.5;">Offside Club no está dirigida a menores de 13 años.</p>
                                </div>
                            </div>
                        </div>

                        <div style="margin-top: 14px; padding: 10px 12px; background: rgba(0,222,176,0.07); border-radius: 8px; border-left: 3px solid #00deb0;">
                            <p style="font-size: 12px; color: #555; margin: 0; line-height: 1.5;">
                                Puedes consultar la política completa en <a href="/privacy-policy.html" target="_blank" style="color: #00deb0; font-weight: 600;">privacy-policy.html</a> o en la sección de Privacidad dentro de Ajustes.
                            </p>
                        </div>
                    </div>

                    <!-- Checkbox de aceptación -->
                    <div style="flex-shrink: 0;">
                        <label id="privacyCheckLabel" style="display: flex; align-items: flex-start; gap: 10px; cursor: pointer; padding: 12px; border: 1px solid #e0e0e0; border-radius: 10px; margin-bottom: 14px; transition: border-color 0.2s;">
                            <input type="checkbox" id="privacyAcceptCheck" onchange="togglePrivacyConfirm()" style="width: 18px; height: 18px; accent-color: #00deb0; flex-shrink: 0; margin-top: 1px; cursor: pointer;">
                            <span style="font-size: 13px; color: #333; line-height: 1.5;">
                                He leído y acepto la <strong>Política de Privacidad</strong> de Offside Club
                            </span>
                        </label>

                        <!-- Botones -->
                        <div style="display: flex; gap: 10px;">
                            <button onclick="closePrivacyModal()" style="flex: 1; padding: 12px; background: none; color: #666; border: 1px solid #e0e0e0; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: pointer;">
                                Cancelar
                            </button>
                            <button id="privacyConfirmBtn" onclick="confirmPrivacyAndSubmit()" disabled style="flex: 2; padding: 12px; background: linear-gradient(135deg, #17b796, #00deb0); color: white; border: none; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: not-allowed; opacity: 0.5; transition: all 0.2s;">
                                <i class="fas fa-check" style="margin-right: 6px;"></i>
                                Confirmar y jugar
                            </button>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Modal de instalación PWA -->
            <div id="pwaInstallModal" style="position: fixed; top: 0; left: 0; right: 0; bottom: 0; background: rgba(0, 0, 0, 0.5); display: none; align-items: flex-end; justify-content: center; z-index: 9999;">
                <div style="background: {{ $bgCard }}; width: 100%; max-width: 414px; border-radius: 20px 20px 0 0; padding: 24px; color: {{ $textColor }};">
                    <button onclick="closePwaModal()" style="position: absolute; top: 16px; right: 16px; background: none; border: none; font-size: 24px; color: #999; cursor: pointer;">
                        <i class="fas fa-times"></i>
                    </button>

                    <div style="text-align: center;">
                        <img src="{{ asset('images/logo_alone.png') }}" alt="Offside Club" style="width: 50px; height: 50px; margin: 0 auto 16px; display: block;">
                        <h3 style="font-size: 18px; font-weight: 600; color: {{ $textColor }}; margin: 0 0 12px 0;">¡Instala Offside Club!</h3>
                        <p style="color: #999; font-size: 13px; margin: 0 0 16px 0;">Accede desde cualquier lugar sin conexión a internet</p>

                        <!-- Instrucciones para Android -->
                        <div id="androidInstructions" style="display: none;">
                            <button id="installPwaButton" style="width: 100%; background: linear-gradient(135deg, {{ $accentDark }}, {{ $accentColor }}); color: white; padding: 12px 16px; border: none; border-radius: 10px; font-weight: 600; font-size: 14px; cursor: pointer; margin-bottom: 12px;">
                                Instalar App
                            </button>
                        </div>

                        <!-- Instrucciones para iOS -->
                        <div id="iosInstructions" style="display: none; text-align: left;">
                            <p style="color: #999; font-size: 13px; margin-bottom: 12px;">Para instalar en tu iPhone o iPad:</p>
                            <ol style="color: #999; font-size: 13px; margin: 0; padding-left: 20px; text-align: left;">
                                <li style="margin-bottom: 6px;">Toca el botón <strong>Compartir</strong> en Safari</li>
                                <li style="margin-bottom: 6px;">Desplázate y selecciona <strong>Añadir a la pantalla de inicio</strong></li>
                                <li>Toca <strong>Añadir</strong> para confirmar</li>
                            </ol>
                        </div>

                        <button onclick="closePwaModal()" style="width: 100%; background: none; color: {{ $accentColor }}; padding: 12px; border: 1px solid {{ $borderColor }}; border-radius: 8px; font-weight: 600; cursor: pointer; margin-top: 12px;">
                            Más tarde
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <style>
        /* T78 (C12): ayuda y error del login por nombre */
        [data-show-on-ios-app] { display: none !important; }
        html.platform-ios-app [data-show-on-ios-app] { display: revert !important; }
        html.platform-android-app [data-apple-signin] { display: none !important; }
        .login-name-blocked__btn--apple { color: #fff !important; background: #000 !important; border-color: #000 !important; }

        .login-name-hint {
            display: flex;
            gap: 6px;
            margin: 6px 0 0;
            color: #6b7c76;
            font-size: 12px;
            line-height: 1.4;
        }

        .login-name-hint i {
            margin-top: 2px;
            color: {{ $accentColor }};
        }

        .login-name-blocked {
            margin-top: 8px;
            padding: 10px 12px;
            background: #fdecea;
            border: 1px solid #f5c2c0;
            border-radius: 10px;
        }

        .login-name-blocked__msg {
            display: flex;
            gap: 8px;
            margin: 0;
            color: #a12a20;
            font-size: 13px;
            font-weight: 600;
            line-height: 1.4;
        }

        .login-name-blocked__msg i {
            margin-top: 2px;
        }

        .login-name-blocked__actions {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-top: 10px;
        }

        .login-name-blocked__btn {
            display: inline-flex;
            flex: 1 1 auto;
            align-items: center;
            justify-content: center;
            gap: 8px;
            min-height: 38px;
            padding: 8px 12px;
            color: #173a30;
            background: #fff;
            border: 1px solid #e0e0e0;
            border-radius: 10px;
            font: inherit;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }

        .login-name-blocked__btn i {
            color: #0b7a63;
        }

        .login-name-blocked__btn:focus-visible {
            outline: 3px solid {{ $accentColor }};
            outline-offset: 2px;
        }

        .main-container input[type="text"]:focus,
        .main-container input[type="password"]:focus {
            outline: none;
            border-color: {{ $accentColor }} !important;
            box-shadow: 0 0 0 3px rgba(0, 222, 176, 0.1);
        }

        #playNowBtn:hover {
            transform: translateY(-2px);
            box-shadow: 0 4px 12px rgba(0, 222, 176, 0.3);
        }

        #playNowBtn:active {
            transform: translateY(0);
        }

        #privacyModal {
            animation: fadeInModal 0.25s ease;
        }

        #privacyModal > div {
            animation: slideUpModal 0.3s ease;
        }

        @keyframes fadeInModal {
            from { opacity: 0; }
            to   { opacity: 1; }
        }

        @keyframes slideUpModal {
            from { transform: translateY(60px); opacity: 0; }
            to   { transform: translateY(0);    opacity: 1; }
        }

        #privacyCheckLabel:has(#privacyAcceptCheck:checked) {
            border-color: #00deb0 !important;
            background: rgba(0,222,176,0.05);
        }

        .main-container a[href*="/auth/google"] {
            transition: all 0.3s ease;
        }

        .main-container a[href*="/auth/google"]:hover {
            background: #f8f8f8 !important;
            box-shadow: 0 2px 8px rgba(0, 0, 0, 0.1);
            border-color: {{ $accentColor }} !important;
        }

        .main-container a[href*="/auth/google"]:active {
            transform: scale(0.98);
        }

        #pwaInstallModal {
            animation: slideUp 0.3s ease;
        }

        @keyframes slideUp {
            from {
                opacity: 0;
            }
            to {
                opacity: 1;
            }
        }

        @media (max-width: 480px) {
            .main-container {
                padding: 16px;
            }
        }
    </style>

    <script>
        // ---- PRIVACY MODAL ----
        const PRIVACY_ACCEPTED_KEY = 'offsideclub_privacy_accepted_v1';

        // T78: "Elegir otro nombre" -> foco en el campo con el texto seleccionado
        function chooseAnotherName() {
            const nameInput = document.getElementById('name');
            if (!nameInput) {
                return;
            }
            nameInput.focus();
            nameInput.select();
        }

        function handlePlayNow() {
            const nameInput = document.getElementById('name');
            if (!nameInput || !nameInput.value.trim()) {
                nameInput && nameInput.focus();
                return;
            }
            if (localStorage.getItem(PRIVACY_ACCEPTED_KEY) === '1') {
                document.querySelector('form[action="{{ route('login') }}"]').submit();
                return;
            }
            openPrivacyModal();
        }

        function openPrivacyModal() {
            const modal = document.getElementById('privacyModal');
            modal.style.display = 'flex';
            document.getElementById('privacyAcceptCheck').checked = false;
            togglePrivacyConfirm();
        }

        function closePrivacyModal() {
            document.getElementById('privacyModal').style.display = 'none';
        }

        function togglePrivacyConfirm() {
            const checked = document.getElementById('privacyAcceptCheck').checked;
            const btn = document.getElementById('privacyConfirmBtn');
            btn.disabled = !checked;
            btn.style.opacity = checked ? '1' : '0.5';
            btn.style.cursor = checked ? 'pointer' : 'not-allowed';
        }

        function confirmPrivacyAndSubmit() {
            if (!document.getElementById('privacyAcceptCheck').checked) return;
            localStorage.setItem(PRIVACY_ACCEPTED_KEY, '1');
            closePrivacyModal();
            document.querySelector('form[action="{{ route('login') }}"]').submit();
        }

        // Cerrar modal al pulsar fuera del panel
        document.getElementById('privacyModal').addEventListener('click', function(e) {
            if (e.target === this) closePrivacyModal();
        });
        // ---- FIN PRIVACY MODAL ----

        // Variables globales
        let deferredPrompt;
        const pwaInstallModal = document.getElementById('pwaInstallModal');
        const installPwaButton = document.getElementById('installPwaButton');
        const androidInstructions = document.getElementById('androidInstructions');
        const iosInstructions = document.getElementById('iosInstructions');

        // Función global para cerrar el modal
        function closePwaModal() {
            if (pwaInstallModal) {
                pwaInstallModal.style.display = 'none';
            }
            localStorage.setItem('pwaInstallShown', 'true');
        }

        // Función para verificar si la PWA ya está instalada
        function isPWAInstalled() {
            return window.matchMedia('(display-mode: standalone)').matches ||
                   window.navigator.standalone === true;
        }

        // Función para mostrar el modal de instalación
        function showInstallModal() {
            // if (pwaInstallModal) {
            //     pwaInstallModal.style.display = 'flex';
            //     showDeviceInstructions();
            // }
        }

        // Detectar el dispositivo y mostrar las instrucciones correspondientes
        function showDeviceInstructions() {
            const isIOS = /iPad|iPhone|iPod/.test(navigator.userAgent) && !window.MSStream;
            const isAndroid = /Android/.test(navigator.userAgent);

            if (isIOS) {
                iosInstructions.style.display = 'block';
                androidInstructions.style.display = 'none';
            } else if (isAndroid) {
                androidInstructions.style.display = 'block';
                iosInstructions.style.display = 'none';
            }
        }

        // Escuchar el evento beforeinstallprompt
        window.addEventListener('beforeinstallprompt', (e) => {
            e.preventDefault();
            deferredPrompt = e;

            // Actualizar las instrucciones si el modal está visible
            if (pwaInstallModal.style.display === 'flex') {
                showDeviceInstructions();
            }
        });

        window.addEventListener('load', function() {
            // Verificar si es la primera visita y no está instalada
            if (!localStorage.getItem('pwaInstallShown') && !isPWAInstalled()) {
                showInstallModal();
            }

            // Manejar la instalación
            if (installPwaButton) {
                installPwaButton.addEventListener('click', async () => {
                    if (deferredPrompt) {
                        try {
                            deferredPrompt.prompt();
                            const { outcome } = await deferredPrompt.userChoice;
                            if (outcome === 'accepted') {
                                console.log('Usuario aceptó la instalación');
                            }
                        } catch (error) {
                            console.error('Error durante la instalación:', error);
                        }
                        deferredPrompt = null;
                    }
                    closePwaModal();
                });
            }

            // Cerrar modal al hacer clic fuera
            if (pwaInstallModal) {
                pwaInstallModal.addEventListener('click', (e) => {
                    if (e.target === pwaInstallModal) {
                        closePwaModal();
                    }
                });
            }

            // 🌍 Capturar y setear el timezone del dispositivo
            document.addEventListener('DOMContentLoaded', function() {
                try {
                    const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
                    const timezoneInput = document.getElementById('timezone');
                    if (timezoneInput) {
                        timezoneInput.value = timezone;
                        console.log('Timezone del dispositivo capturado:', timezone);
                    }
                } catch (e) {
                    console.warn('No se pudo detectar el timezone:', e);
                }
            });

            // Registrar el Service Worker
            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.register('/sw.js')
                    .then(function(registration) {
                        console.log('ServiceWorker registrado con éxito');
                    })
                    .catch(function(error) {
                        console.error('Error al registrar el ServiceWorker:', error);
                    });
            }
        });

        /**
         * Login con Apple (C16). Web: navegacion normal a auth.apple. App iOS nativa: plugin
         * @capacitor-community/apple-sign-in + POST /api/auth/mobile/apple-login.
         */
        const appleMessages = @json(['error' => __('auth.apple_error'), 'unavailable' => __('auth.apple_unavailable_device')]);

        async function handleAppleLogin() {
            const platform = window.OffsidePlatform;
            const plugin = window.Capacitor && window.Capacitor.Plugins && window.Capacitor.Plugins.SignInWithApple;
            if (!(platform && platform.isNative() && platform.platform === 'ios')) {
                window.location.href = '{{ route("auth.apple") }}';
                return;
            }
            if (!plugin) {
                alert(appleMessages.unavailable);
                return;
            }

            const btns = document.querySelectorAll('[data-apple-signin]');
            btns.forEach((b) => (b.disabled = true));
            try {
                const bytes = crypto.getRandomValues(new Uint8Array(16));
                const nonce = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
                const result = await plugin.authorize({
                    clientId: @json(config('services.apple.bundle_id')),
                    redirectURI: @json(config('services.apple.redirect')),
                    scopes: 'email name',
                    nonce: nonce,
                });
                const r = (result && result.response) || {};
                const response = await fetch('{{ route("api.mobile.apple.login") }}', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
                    body: JSON.stringify({
                        identity_token: r.identityToken,
                        nonce: nonce,
                        given_name: r.givenName || undefined,
                        family_name: r.familyName || undefined,
                        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
                    }),
                });
                const data = await response.json().catch(() => null);
                if (response.ok && data && data.success && data.redirect) {
                    window.location.href = data.redirect;
                    return;
                }
                alert((data && data.message) || appleMessages.error);
            } catch (error) {
                // El usuario cancela (code 1001 / "canceled"): sin alertas
                const text = String((error && (error.message || error.code)) || '');
                if (!/cancel|1001|1000/i.test(text)) {
                    console.error('Apple login error:', error);
                    alert(appleMessages.error);
                }
            } finally {
                btns.forEach((b) => (b.disabled = false));
            }
        }

        /**
         * Manejador de Google Login para Capacitor
         * Obtiene la URL de OAuth de Google y la abre en el navegador
         */
        async function handleGoogleLogin() {
            // T97: fuera de la app nativa, flujo web normal (misma pestaña, con sesion)
            if (!(window.OffsidePlatform && window.OffsidePlatform.isNative())) {
                window.location.href = '{{ route("auth.google") }}';
                return;
            }

            const btn = document.getElementById('googleLoginBtn');
            const originalText = btn.innerHTML;
            
            try {
                // Deshabilitar botón
                btn.disabled = true;
                btn.innerHTML = '<span style="display: flex; align-items: center; gap: 8px;"><i class="fas fa-spinner fa-spin"></i> Cargando...</span>';

                // Usar el servicio de Google OAuth (será importado por Vite)
                if (window.googleOAuthService) {
                    await window.googleOAuthService.startGoogleLogin();
                } else {
                    // Fallback: abrir URL directamente
                    const response = await fetch('{{ route("api.mobile.google.url") }}', {
                        method: 'GET',
                        headers: {
                            'Accept': 'application/json',
                            'Content-Type': 'application/json',
                        },
                    });

                    if (!response.ok) {
                        throw new Error(`HTTP Error: ${response.status}`);
                    }

                    const data = await response.json();

                    if (!data.success || !data.url) {
                        throw new Error(data.message || 'Failed to get Google auth URL');
                    }

                    console.log('Abriendo URL de Google OAuth:', data.url);
                    window.open(data.url, '_blank');
                }

            } catch (error) {
                console.error('Google login error:', error);
                alert('Error al intentar login con Google: ' + error.message);
            } finally {
                // Restaurar botón
                btn.disabled = false;
                btn.innerHTML = originalText;
            }
        }
    </script>
</x-dynamic-layout>
