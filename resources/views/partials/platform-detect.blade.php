{{--
    T52: deteccion de plataforma, unica y temprana (va en el <head> de todos los layouts, antes de pintar).
    - Marca <html class="platform-ios"> en la app iOS (Capacitor) y en iOS/iPadOS por UA
      (iPadOS 13+ se presenta como "Macintosh": se distingue por navigator.maxTouchPoints > 1).
    - Expone window.OffsidePlatform = { isIOS, platform } (ver resources/js/platform.js).
    - Con platform-ios: todo lo marcado con [data-hide-on-ios] se oculta por CSS (sin parpadeo)
      y /market redirige a /groups (Tienda no disponible en iOS: App Store 2.1 / 5.2).
--}}
<script>
    (function () {
        var platform = 'web';
        try {
            if (window.Capacitor && typeof window.Capacitor.getPlatform === 'function') {
                platform = window.Capacitor.getPlatform() || 'web';
            }
        } catch (e) {}

        var ua = navigator.userAgent || '';
        var isIOSDevice = /iPad|iPhone|iPod/.test(ua) || (/Macintosh/.test(ua) && (navigator.maxTouchPoints || 0) > 1);
        var isIOS = platform === 'ios' || (platform !== 'android' && isIOSDevice);

        window.OffsidePlatform = {
            platform: platform === 'web' && isIOS ? 'ios-web' : platform,
            isIOS: function () { return isIOS; },
            isNative: function () { return platform === 'ios' || platform === 'android'; }
        };

        if (platform === 'android') document.documentElement.classList.add('platform-android-app');

        if (!isIOS) return;
        document.documentElement.classList.add('platform-ios');
        // T97: solo la app iOS nativa (Capacitor) oculta Google (App Store 4.8); Safari en iOS lo muestra
        if (platform === 'ios') document.documentElement.classList.add('platform-ios-app');

        // Tienda oculta en iOS: si se entra directamente a /market, volver a los grupos
        if (/^\/market(\/|$)/.test(window.location.pathname)) {
            window.location.replace(@json(route('groups.index')));
        }
    })();
</script>
<style>
    html.platform-ios [data-hide-on-ios] { display: none !important; }
    html.platform-ios-app [data-hide-on-ios-app] { display: none !important; }
</style>
