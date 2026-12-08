@props([
    'show' => false,
    'message' => '',
    'type' => 'warning', // warning, info, success, error
    'icon' => null,
    // Banner descartable: boton de cerrar que lo oculta hasta el dia siguiente (fecha local),
    // recordado en localStorage con la clave "offside:banner:<dismissKey>".
    'dismissible' => false,
    'dismissKey' => null,
])

@php
    $isDismissible = $dismissible && filled($dismissKey);
    $bannerId = $isDismissible ? 'notification-banner-' . \Illuminate\Support\Str::slug($dismissKey) : null;
@endphp

@if($show)
    <div
        @if($bannerId) id="{{ $bannerId }}" data-dismiss-key="{{ $dismissKey }}" @endif
        class="notification-banner {{ $type }} {{ $isDismissible ? 'notification-banner--dismissible' : '' }}"
        role="alert"
    >
        <span class="notification-banner__body">
            @if($icon)
                <i class="fas fa-{{ $icon }} mr-2" aria-hidden="true"></i>
            @else
                @switch($type)
                    @case('warning')
                        <i class="fas fa-exclamation-triangle mr-2" aria-hidden="true"></i>
                        @break
                    @case('info')
                        <i class="fas fa-info-circle mr-2" aria-hidden="true"></i>
                        @break
                    @case('success')
                        <i class="fas fa-check-circle mr-2" aria-hidden="true"></i>
                        @break
                    @case('error')
                        <i class="fas fa-times-circle mr-2" aria-hidden="true"></i>
                        @break
                @endswitch
            @endif

            @if($slot->isEmpty())
                {{ $message }}
            @else
                {{ $slot }}
            @endif
        </span>

        @if($isDismissible)
            <button type="button" class="notification-banner__close" aria-label="{{ __('views.groups.dismiss_notice') }}" title="{{ __('views.groups.dismiss_notice') }}">
                <i class="fas fa-xmark" aria-hidden="true"></i>
            </button>
        @endif
    </div>

    @if($isDismissible)
        {{-- Se ejecuta justo despues del banner: si ya se cerro hoy, se oculta antes de pintarse (sin parpadeo) --}}
        <script>
            (function () {
                var banner = document.getElementById(@json($bannerId));
                if (!banner) return;

                var storageKey = 'offside:banner:' + banner.getAttribute('data-dismiss-key');
                var now = new Date();
                var today = now.getFullYear() + '-' + String(now.getMonth() + 1).padStart(2, '0') + '-' + String(now.getDate()).padStart(2, '0');

                var read = function () { try { return window.localStorage.getItem(storageKey); } catch (e) { return null; } };
                var write = function (value) { try { window.localStorage.setItem(storageKey, value); } catch (e) {} };

                if (read() === today) {
                    banner.hidden = true;
                    return;
                }

                var closeButton = banner.querySelector('.notification-banner__close');
                if (!closeButton) return;

                closeButton.addEventListener('click', function () {
                    write(today);
                    var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
                    if (reduceMotion) {
                        banner.hidden = true;
                        return;
                    }
                    // Colapso suave: fija la altura actual y anima a 0
                    banner.style.maxHeight = banner.scrollHeight + 'px';
                    banner.offsetHeight; // forzar reflow
                    banner.classList.add('notification-banner--dismissing');
                    var done = false;
                    var finish = function () { if (done) return; done = true; banner.hidden = true; };
                    banner.addEventListener('transitionend', finish, { once: true });
                    setTimeout(finish, 400);
                });
            })();
        </script>
    @endif
@endif
