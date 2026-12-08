/**
 * Helper de plataforma (T52). La deteccion real se hace en el <head>
 * (resources/views/partials/platform-detect.blade.php) para que la clase
 * `platform-ios` exista antes de pintar; aqui solo se reutiliza.
 */
function detect() {
    if (window.OffsidePlatform) {
        return window.OffsidePlatform;
    }
    const isIOS = document.documentElement.classList.contains('platform-ios');
    return { platform: isIOS ? 'ios' : 'web', isIOS: () => isIOS, isNative: () => false };
}

export const isIOS = () => detect().isIOS();
export const isNative = () => detect().isNative();
export const platform = () => detect().platform;

export default { isIOS, isNative, platform };
