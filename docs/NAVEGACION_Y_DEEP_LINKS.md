# Navegación, botón atrás y deep links (T102)

## Estrategia general
- **Blade es el router.** Cada pantalla es una página del servidor; las islas Vue (`resources/js/components/*.vue`) viven dentro de ellas. No hay router de cliente: navegar = cargar una URL y "atrás" = `history.back()`.
- El WebView de Capacitor carga la web remota, así que los cambios web llegan con el deploy; solo los cambios nativos exigen nueva build.

## Botón atrás de Android (`resources/js/android-back-button.js`)
Orden de decisión en cada pulsación:
1. **Capa abierta** (modal, hoja o panel) → se cierra y no se navega. Lo resuelve `resources/js/layers.js`:
   - Las islas registran su capa al abrirse: `const off = registerLayer(() => cerrar())` y llaman a `off()` al cerrarse (hoy: `PmSheet.vue`, panel de `GroupChat.vue`). La pila es LIFO.
   - Los modales Blade (`.app-modal`, que se abren/cierran con `style.display`) se detectan solos: si hay uno visible, atrás lo oculta.
   - Un modal nuevo hecho con `.app-modal` funciona sin código; una isla nueva solo necesita `registerLayer`.
2. **Raíz** (`/` o `/groups`) → doble pulsación en 2 s para salir (la primera muestra el toast "Presiona atrás otra vez para salir", la segunda llama a `App.exitApp()`).
3. **Cualquier otra pantalla** → `history.back()`; si no hay historial, va a `/groups`.

## Deep links admitidos (`resources/js/deep-links.js`)
| Entrada | Destino |
|---|---|
| `offsideclub://invite/{code}` | `/invite/{code}` |
| `offsideclub://group/{id}` | `/groups/{id}` |
| `https://app.offsideclub.es/invite/{code}` y `/groups/invite/{code}` | `/invite/{code}` |
| `https://app.offsideclub.es/groups/{id}` (y subrutas `/groups/...`) | misma ruta |
| `offsideclub://auth/google?token=` | canje del login de Google (`/auth/mobile/consume`) |
| `offsideclub://match/{id}`, `profile/{id}`, `user/{id}` | `/matches/{id}`, `/profile/{id}` |

**Sin sesión:** `/invite/{code}` está tras `auth`; el backend redirige a `/login` guardando `url.intended` y `LoginController` devuelve a la invitación. Ojo: el service worker (`public/sw.js`) no debe cachear `/` en su instalación, porque esa petición sin sesión pisaba `url.intended` con `/` (corregido en T102, cache `v1.0.7`).

## Pendiente para App Links / Universal Links verificados
- **Android:** `public/.well-known/assetlinks.json` tiene una huella SHA-256. Hay que añadir la huella de la **clave de firma de Play** (Play Console → Integridad de la app → Firma de apps) y la de la clave de subida si procede. No inventar huellas.
- **iOS:** no existe `apple-app-site-association` ni la capability *Associated Domains* (`applinks:app.offsideclub.es`) en `ios/App/App/App.entitlements`. Hace falta el **Team ID** de Apple para el AASA (`<TEAMID>.com.offsideclub.app`), servido en `/.well-known/apple-app-site-association` sin extensión y como `application/json`.

## Cómo probar en dispositivo
- Android: `adb shell am start -a android.intent.action.VIEW -d "offsideclub://invite/CODIGO"` y lo mismo con `https://app.offsideclub.es/invite/CODIGO` (con App Links verificados abre sin selector).
- Atrás: abrir un modal (p. ej. Invitar en un grupo) y pulsar atrás → se cierra; en `/groups` pulsar dos veces seguidas → sale.
- Invitación sin sesión: cerrar sesión, abrir el enlace, entrar con un nombre y comprobar que termina en la invitación.
