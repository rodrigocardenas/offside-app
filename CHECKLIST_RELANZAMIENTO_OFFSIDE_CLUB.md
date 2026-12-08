# Checklist de Relanzamiento — Offside Club

Este checklist desglosa el plan de [modernización](prompt_especificaci_n_de_tareas_para_agente_ia.md) en entregables pequeños. Se trabaja primero en local. No incluye reactivar servidores ni desplegar a producción; eso se revisará cuando el usuario confirme que los cambios locales están listos.

## Reglas de trabajo
- [ ] Antes de cada entrega, identificar su alcance, dependencias, pruebas y criterio de aceptación.
- [ ] Preservar datos existentes. No ejecutar `migrate:fresh`, `migrate:refresh`, `db:wipe`, `DROP`, `TRUNCATE` ni seeders que vacíen o reemplacen tablas/datos.
- [ ] Antes de ejecutar tests, inspeccionar sus traits: `RefreshDatabase` puede invocar `migrate:fresh` indirectamente. No correr esas pruebas mientras ese comando siga siendo un efecto secundario, aunque `phpunit.xml` apunte a `offside2_test`.
- [ ] Si una entrega necesita esquema, usar únicamente migraciones incrementales y revisadas; comprobar el efecto antes de ejecutarlas.
- [ ] No introducir cambios de producción, secretos ni URLs de producción en builds locales.
- [ ] Completar y validar una entrega antes de empezar otra que dependa de ella.

## Avance inicial — 7 dic 2026
- [x] Confirmado en código que ya existen la competición `champions`, grupos públicos activos, expiración y grupo público destacado.
- [x] Confirmado que `routes/api.php` no tiene endpoints de grupos; el ingreso existente por código es una ruta web autenticada `POST /groups/join`.
- [x] Detectado que `/invite/{code}` y `/groups/invite/{code}` unen al grupo mediante `GET`; la nueva tarjeta usa `POST /groups/join`. Revisar el flujo GET al diseñar el onboarding/deep links.
- [x] Integrado Vue 3 con Vite como componente progresivo dentro de Blade; la SPA completa y su router siguen pendientes de decisión por slices.
- [x] Alineados CLI y Browser con Capacitor 6/Core 6; retirado `@capacitor-community/http`, que no tenía usos en código fuente y traía dependencias de Capacitor 3.
- [x] Elegido mantener la web Laravel por URL remota durante la migración; `CAPACITOR_SERVER_URL` será override local. Para Android Emulator: `http://10.0.2.2:8000` con Laravel escuchando en `127.0.0.1:8000`; dispositivo físico requiere IP LAN y exposición temporal controlada.
- [x] La consulta del grupo destacado prioriza grupos públicos activos asociados a Champions y conserva un grupo público genérico como fallback.
- [x] La tarjeta Vue usa el POST autenticado existente para unirse; el formulario admin permite asociar opcionalmente una competición al crear un grupo público.
- [x] Tarjeta Champions con margen superior, paleta teal original y fondo `public/images/championsleague_portada.avif` bajo overlay teal para mantener contraste.
- [x] Creado `ChampionsLeaguePublicGroupSeeder`, opt-in e idempotente; requiere un admin preexistente y no se añadió al `DatabaseSeeder` global.
- [x] Ejecutado solo `CompetitionSeeder` en la BD local verificada (`APP_ENV=local`, MySQL `127.0.0.1`, base `offside_25_02_2026`): Champions quedó creada; no se ejecutaron migraciones.
- [x] Ejecutado el `RoleSeeder` existente en local, tras autorización, para crear el admin de desarrollo requerido.
- [x] Creado el grupo público local `Champions League 2026/27 | Offside Club` (ID 29, competición 30, vence 2027-06-30); el admin está unido como miembro.
- [x] Reejecutado `ChampionsLeaguePublicGroupSeeder`: detecta el grupo activo existente y no duplica.
- [x] Laravel local disponible en `http://127.0.0.1:8000`; `/login` responde 200.
- [x] Smoke test HTTP autenticado: login por nickname, portada 200, tarjeta del grupo renderizada, modo Champions activo y estado de miembro correcto.
- [x] Wizard de tres pasos basado en acciones, con Champions dinámica, contador de grupos explícito y estado de paso por usuario.
- [x] POST de unión conserva la continuación y reabre el wizard en creación; el grupo amateur se preselecciona y la vista del grupo abre el modal de invitación al crearlo desde onboarding.
- [x] Smoke tests HTTP: primer usuario sin grupos, reanudación tras join, formulario amateur y auto-open del modal de invitación por el flujo de grupo existente.
- [x] Wizard rediseñado como experiencia fullscreen con transiciones laterales, textura de cancha y soporte de `prefers-reduced-motion`.
- [x] Protegida la vista del grupo cuando no hay plantillas sociales disponibles; HTTP de grupo existente vuelve a 200 y conserva auto-open de invitación/completado.
- [x] `.env.local` ignorado por Git configura `CAPACITOR_SERVER_URL=http://10.0.2.2:8000`; se verificó en la configuración Capacitor generada sin modificar `.env`.
- [x] `npx cap sync android` y `cd android && ./gradlew assembleDebug` pasan; Android ya no referencia el plugin HTTP retirado.
- [x] Inspección visual web con Playwright MCP a 360-390px, claro y oscuro (home, grupo, invitación, onboarding). Android en emulador sigue pendiente.
- [ ] iOS sync/build pendiente para la fase final; los archivos iOS todavía pueden conservar referencias generadas antiguas hasta sincronizar en macOS/Xcode.
- [x] `npm run build`, `php artisan view:cache` y `php -l app/Http/Controllers/GroupController.php` pasan.
- [x] Estrategia no destructiva: `tests/TestCase.php` aborta si la config está cacheada o la BD no es `offside2_test`; los tests con `RefreshDatabase` solo corren contra la BD de test.
- [x] Marcada la guía OAuth anterior como histórica; el runtime activo usa Browser/fetch. Android ya fue sincronizado; revisar/sincronizar iOS al llegar a esa fase.
- [x] Revisar el tamaño del bundle global: Font Awesome pasa del kit SVG+JS a CSS + webfonts y vendor va en chunk aparte. JS inicial de 1.68 MB (598 kB gzip) a 149 kB (53 kB gzip); Vue sigue cargándose solo con la tarjeta.
- [x] Auditoría de las 25 vulnerabilidades npm revisada (T36 en `.claude-team/reportes.md`): `package-lock.json` está desincronizado y `npm audit fix` degradaría ~100 paquetes, así que no se aplicó. Pendiente de decisión: regenerar el lock, subir @capacitor/android/ios dentro de 6.x (runtime app) y plan para @capacitor/cli 7.

## Avance — 8 dic 2026 (publicado en producción, PRs #11, #12 y #13)
- [x] Safe-area: header y barra inferior fuera del notch (CSS `env()` + respaldo nativo en `MainActivity`; el nativo requiere nueva build Android).
- [x] Grupos públicos de La Liga y Premier (`PublicCompetitionGroupsSeeder`, ejecutado en prod: #163 y #164) y carrusel del home con una tarjeta por competición.
- [x] Portada única por grupo (`group-background.php`), card de predicciones sobre la imagen del grupo y barra inferior compacta (~70px).
- [x] Home: aviso de pendientes descartable y "Mis Grupos" contando solo grupos privados.
- [x] Importación api-sports: equipos por `teams.api_sports_id` (sin fuzzy), ids de equipo en partidos, amistosos en liga 10, destacados automáticos tras el import nocturno (preguntas a 600). `teams:audit-api-mapping` aplicado: 114 equipos vinculados, 36 escudos rellenados desde la API, AC Milan ("Sweden") y Dortmund ("Mexico") corregidos, Athletic duplicado fusionado en #5.
- [x] Preguntas: rotación por plantilla menos usada, `template_questions.is_active`, 12 plantillas duplicadas/no verificables desactivadas, verificador corregido y 10 plantillas nuevas verificables.
- [x] Push: tokens caducados se borran al fallar; `push:prune-subscriptions` aplicado (22 borrados). Chat de grupos públicos sin push por decisión del usuario.
- [ ] Revisar el resultado del primer import nocturno con el código nuevo (partidos, equipos creados, destacados).
- [ ] Partidos pasados con nombres corruptos ("Sweden", "Mexico") se dejaron sin tocar para no alterar verificaciones ya hechas.
- [ ] Publicar una nueva build Android para el respaldo nativo de safe-area.
- [x] iOS (App Store): login de Google y Tienda ocultos en iOS/iPadOS (detección temprana con Capacitor o UA); `/market` redirige a grupos en iOS.
- [x] Seguridad de dependencias: npm de producción sin vulnerabilidades (Capacitor 6.2.4, parche crítico GHSA-rvm3); Composer de 148 avisos/21 paquetes a 28/2.
- [x] Laravel 12.76 en producción (PR #18): `composer audit` sin avisos; kreait 7.24.1 + php-jwt 7.
- [x] Seguridad del servidor: Telescope/Horizon solo admins y sin guardar cookies, `APP_ENV=production`, `debug-og.php` eliminado, storage sin 777, sistema actualizado, phpMyAdmin 5.2.3 con certificado de Cloudflare y contraseña extra.
- [ ] Reiniciar el servidor (kernel nuevo) y acotar las reglas NOPASSWD de `/etc/sudoers.d/deploy`.
- [ ] Nuevas builds Android e iOS (`npx cap sync`) para que el parche de Capacitor llegue a las apps.
- [x] Fase 2.2 (primer slice): ranking del grupo como isla Vue con endpoint JSON (C7); ranking restringido a miembros.

## Fase 0 — Baseline local y decisiones

### Entrega 0.1: Inventario de flujos y pruebas
- [x] Revisar rutas, controladores, modelos, vistas Blade/Alpine y APIs existentes para autenticación, grupos, invitaciones, predicciones, puntos y rankings.
- [x] Revisar el comportamiento actual de los grupos públicos, su expiración, permisos y flujo para unirse.
- [x] Confirmar cómo se representa Champions en `competitions` y qué proveedor/datos alimentan sus partidos.
- [x] Identificar pruebas automatizadas existentes y anotar baseline de fallos antes de cambiar código.

**Aceptación:** inventario corto con reutilización, brechas y riesgos; no se ha alterado ni reiniciado ninguna base de datos.
- Hecho (8 dic 2026) a lo largo de las tareas T1-T53 (`.claude-team/reportes.md`). Baseline de fallos conocido: 6 tests en `tests/Feature/Groups/GroupTest.php` y 4 en `tests/Feature/Ranking` (rutas `/api/...` que no existen).

### Entrega 0.2: Decisiones Vue y Capacitor
- [x] Integración decidida: islas Vue montadas con `import()` dentro de las vistas Blade (sin router por ahora), con fallback Blade si el chunk o la API fallan. Contratos en `.claude-team/contratos.md` (C5).
- [x] Autenticación: sesión web de Laravel + CSRF (mismo origen, también en Capacitor por URL remota). 401/419 muestran "sesión caducada" con recargar/iniciar sesión; autorización solo en Laravel.
- [x] Elegir carga por URL remota durante la migración para conservar el mismo origen/sesión Laravel. `mobile-shell` queda como fallback informativo, no como SPA empaquetada; la interfaz requiere red y servidor.
- [x] Para Android Emulator local, usar `CAPACITOR_SERVER_URL=http://10.0.2.2:8000` con Laravel escuchando en `127.0.0.1:8000`; el override vive en `.env.local` ignorado. Un dispositivo físico requiere IP LAN y exposición temporal controlada.
- [x] Alinear CLI, Browser, Core y plataformas a Capacitor 6; sync Android completado con la URL local. Sincronizar iOS al llegar a su fase final.
- [ ] Definir estrategia de rutas, historial, back button y deep links de invitación antes de migrar una pantalla.

**Aceptación:** decisión breve documentada y un build web local reproducible. Queda explícito que `cap sync` copia assets/plugins, pero no compila ni firma una app de tienda.

## Fase 1 — Primer slice Vue y experiencia Champions

### Entrega 1.1: Shell Vue mínimo
- [x] Añadir Vue al Vite/Laravel existente siguiendo la decisión de integración; evitar una segunda configuración de build innecesaria.
- [ ] Crear solo el shell, navegación y manejo de sesión/errores requeridos por el primer slice.
- [x] Mantener Vue servido desde Laravel durante la migración; `mobile-shell` queda como fallback informativo y no contiene la SPA empaquetada.
- [ ] Verificar que las rutas Blade no migradas siguen cargando y que el build no afecta los assets existentes.

**Aceptación:** una pantalla Vue mínima funciona en web local y, si Android está disponible, en el wrapper; la navegación de vuelta no deja al usuario atrapado.

### Entrega 1.2: Piloto visual de Champions
- [x] Mantener la paleta teal ya usada por la app y usar el asset local de Champions con overlay para integrarlo sin perder contraste.
- [x] Aplicar ajustes visuales sutiles en tarjeta y wizard: jerarquía, espaciado, feedback, estados de acción y tratamiento fullscreen.
- [x] Añadir animaciones breves de entrada/transición y brillo, respetando `prefers-reduced-motion`.
- [x] Comprobar contraste, tamaños móviles, dark mode si aplica y que las animaciones no desplacen contenido. (Tarjeta Champions en oscuro a 390px: texto blanco ~15:1.)

**Aceptación:** identidad Champions reconocible sin rediseñar toda la app; la vista es usable con movimiento reducido y en viewport móvil.

### Entrega 1.3: Descubrir y unirse al grupo público Champions
- [x] Reutilizar la competición Champions y la funcionalidad de grupos públicos existente donde corresponda; comprobar IDs/datos desde la base local, no codificarlos como supuesto nuevo. (Destacado por `competition.type = champions`, sin IDs fijos.)
- [x] Confirmar que el grupo oficial es creado/administrado por el sistema o admin; los usuarios se unen, no adquieren permisos de administración por ser miembros. (Corregidos: premio/penitencia y pre-match sin autorización; DELETE de grupos daba 500.)
- [x] Mostrar el grupo, competencia, estado y acción de unirse; contemplar usuario ya miembro, grupo expirado/no disponible y fallo de red. (La unión es un POST de formulario: un fallo de red lo gestiona el navegador.)
- [x] Mantener autorización y validaciones en Laravel; revisar rutas/endpoints antes de crear contratos JSON nuevos. (Tests en `tests/Feature/Groups/ChampionsPublicGroupTest.php`.)

**Aceptación:** un usuario de prueba puede encontrar y unirse una sola vez; permisos, errores y estados vacíos están cubiertos por pruebas.

## Fase 2 — Migración SPA progresiva

### Entrega 2.1: Grupos y predicciones
- [x] Migrado el carrusel de predicciones del grupo (`GroupQuestions.vue`), manteniendo el resto de la vista en Blade.
- [x] Reutilizar servicios y puntuación de Laravel; no duplicar evaluación ni reglas de negocio en Vue. (`GroupQuestionsService` reutiliza `getMatchQuestions`; la puntuación no cambia, cubierto por tests.)
- [x] Endpoints JSON documentados en C5: `GET /groups/{group}/questions` y `POST /questions/{question}/answer` con `Accept: application/json` (403/422/409/423).
- [x] Probado en navegador: guardar y cambiar predicción sin recargar, % tras responder, cierre por cuenta atrás, pregunta cerrada (423) y sin conexión con rollback y reintento. Sesión expirada cubierta por código (401/419).

**Aceptación:** el flujo migrado completa una predicción de extremo a extremo y no cambia la puntuación calculada por el backend.

### Entrega 2.2: Perfil, rankings y chat
- [ ] Elegir cada módulo como slice independiente según valor y dependencias.
- [ ] Revisar privacidad, permisos y acceso a datos antes de servirlos por API.
- [ ] Probar navegación Vue ↔ Blade, deep links, historial y comportamiento de sesión en cada slice.

**Aceptación:** cada módulo tiene pruebas propias y las pantallas no migradas continúan operativas.

## Fase 3 — Onboarding orientado a activar grupos

### Entrega 3.1: Flujo y persistencia del wizard
- [x] Definir tres pasos accionables sin depender de imágenes: bienvenida, grupo público y creación/invitación.
- [x] Guardar paso por usuario en `localStorage` y reanudar en creación al volver del POST de unión.
- [x] Permitir omitir la unión, navegar entre pasos y volver desde el formulario de creación sin descartar el progreso.

**Aceptación:** usuarios nuevos e invitados pueden continuar desde el punto correcto sin crear membresías duplicadas.

### Entrega 3.2: Unirse, crear e invitar
- [x] Guiar al usuario a unirse al grupo público destacado de Champions; si ya llegó con una invitación y tiene grupo, no vuelve a mostrar el onboarding inicial.
- [x] Guiar la creación de un grupo `amateur` propio, separado del grupo público oficial.
- [x] Abrir el modal existente para compartir enlace/código después de crear el grupo desde el wizard.
- [x] Revisar expiración de invitaciones, login intermedio y reuso del enlace: el enlace muestra una confirmación (GET) y une solo con POST; expirados no unen; sin sesión vuelve a la invitación tras login; sin membresías duplicadas (tests en `GroupInviteTest`).
- [x] Guiar a la primera predicción dentro de un grupo con partidos/preguntas disponibles; dar una alternativa clara si no hay contenido disponible. Invitados: onboarding corto (bienvenida, equipo favorito, primera predicción en su grupo).

**Aceptación:** recorrido probado desde registro hasta grupo público, grupo propio con invitación y primera predicción, incluyendo abandono y retorno.

## Fase 4 — iOS (última)
- [ ] Confirmar que los slices y el onboarding funcionan y están estables en web/Android antes de iniciar el trabajo específico de iOS.
- [ ] Validar compatibilidad de plugins, OAuth, universal links/URL schemes, notificaciones, teclado, scroll, safe areas y almacenamiento en dispositivos reales.
- [ ] Preparar iconos, splash, privacidad, firma, provisioning, TestFlight y checklist de App Store.
- [ ] Ejecutar build y firma en macOS con Xcode; Windows por sí solo no puede producir el build firmado de iOS.

**Aceptación:** build instalado desde TestFlight y flujos críticos verificados en dispositivos iOS reales. No publicar hasta revisión explícita.

## Límites de build y verificación Capacitor
- `npm run build` hoy genera assets Laravel/Vite en `public/build`; no debe asumirse que genera la SPA Vue en el `webDir` nativo.
- `npm run build:mobile` actualmente encadena ese build y `npx cap sync`; sync no sustituye la compilación nativa.
- `capacitor.config.ts` usa `mobile-shell` como fallback y `server.url` remoto. `.env.local` ignorado sobreescribe `CAPACITOR_SERVER_URL` para Android Emulator; en producción/staging se usa la URL de despliegue. Verificar la configuración efectiva antes de cada sync/build.
- El grupo Champions se puede preparar más tarde con `php artisan db:seed --class=ChampionsLeaguePublicGroupSeeder`; el seeder exige un admin preexistente, conserva grupos públicos activos y no borra tablas. No añadirlo al `DatabaseSeeder` global sin revisar el impacto.
- Para desarrollo local remoto en Android Emulator, iniciar `php artisan serve --host=127.0.0.1 --port=8000`; `.env.local` ya proporciona `CAPACITOR_SERVER_URL=http://10.0.2.2:8000`. Para dispositivos físicos, cambiar temporalmente el host por una IP LAN y abrir acceso solo con firewall adecuado.
- Con URL remota, el contenido del WebView depende de que el host esté disponible; con assets empaquetados, la interfaz puede abrir localmente, pero los datos y acciones que dependan de Laravel siguen necesitando conectividad/API.
- Android requiere SDK, JDK y Gradle compatibles. iOS requiere macOS/Xcode para compilar y firmar. Cambios nativos/plugins deben sincronizarse, compilarse y probarse en dispositivos o emuladores.
- Registrar por entrega el comando ejecutado, plataforma, entorno/URL de API y resultado de pruebas; nunca incluir secretos en el repositorio.
