# Contexto y Hoja de Ruta Técnica — Offside Club

## 1. Contexto
Offside Club es una aplicación web y móvil de predicciones futboleras entre amigos y comunidades, sin apuestas con dinero real. El backend actual es Laravel; la interfaz existente usa Blade y Alpine.js, y Capacitor envuelve la experiencia móvil. El trabajo se hará primero en local. La reactivación de producción y cualquier despliegue quedan fuera del alcance hasta que los cambios locales estén listos y se revisen con el usuario.

El objetivo es mejorar estabilidad, activación y experiencia visual mediante entregas pequeñas. La migración del frontend será progresiva, con **Vue** (no React), preservando Laravel como dueño de autenticación, reglas de negocio, persistencia y puntuación.

## 2. Decisiones y límites
- **Migración gradual:** no reescribir todo el frontend. Migrar una experiencia vertical cada vez y mantener Blade/Alpine donde todavía no exista reemplazo.
- **Vue + Laravel + Vite:** antes de crear la SPA, definir cómo se integrará Vue con el Vite/Laravel actual, qué rutas seguirá resolviendo Laravel y qué rutas resolverá el router de Vue.
- **API incremental:** exponer o adaptar JSON solo cuando el módulo migrado lo necesite. Reutilizar servicios y reglas Laravel existentes; no duplicar lógica de negocio en Vue.
- **Capacitor no convierte por sí solo la web en una app autónoma:** `npm run build:mobile` hoy ejecuta el build de Vite/Laravel y `cap sync`; la configuración apunta a `mobile-shell`, que actualmente es una pantalla informativa. No debe asumirse que ese comando compila una futura SPA Vue en el `webDir` de Capacitor.
- **Estrategia Capacitor durante la migración:** conservar la carga de la web Laravel por URL remota, que es el modelo actual y mantiene Vue, Blade y sesión en el mismo origen. `mobile-shell` se conserva como fallback informativo, no como bundle de la SPA. En producción/staging se usa `APP_URL` si no se define `CAPACITOR_SERVER_URL`; para probar local en Android Emulator, iniciar Laravel en loopback (`php artisan serve --host=127.0.0.1 --port=8000`) y usar `CAPACITOR_SERVER_URL=http://10.0.2.2:8000`. Para un dispositivo físico se requiere una URL LAN y exposición temporal controlada por firewall; no usar `localhost` ni dejar el servidor abierto a toda la red. No guardar URLs de desarrollo en configuración versionada. Este modelo requiere red y servidor para toda la experiencia dinámica; no ofrece modo offline. Cuando la SPA y APIs estén listas, reevaluar empaquetar el frontend localmente.
- **Builds nativos:** `cap sync` copia assets y plugins; no equivale a compilar, firmar ni publicar. Android requiere toolchain Android/Gradle compatible. Compilar y firmar iOS requiere macOS y Xcode; no se puede generar un build iOS local desde Windows. Cambios de plugins requieren sync y, según el cambio, recompilar y probar la app nativa.
- **Compatibilidad de dependencias:** el baseline detectó CLI 7, core/plataformas 6 y Browser 8; CLI y Browser se alinearon a Capacitor 6. Se retiró `@capacitor-community/http` del manifiesto porque el código activo no lo importa y sus dependencias son de Capacitor 3; la guía OAuth antigua y archivos nativos generados aún lo mencionan. Revisar esas referencias y ejecutar `cap sync` con el `webDir` y URL de entorno decididos antes de compilar Android/iOS. No asumir que un build nativo ya quedó validado.
- **Datos protegidos:** no usar `migrate:fresh`, `migrate:refresh`, `db:wipe`, `DROP`, `TRUNCATE` ni seeders que borren/reemplacen datos. Las migraciones necesarias deben ser incrementales y revisadas. No operar producción como parte de estas fases.
- **Alcance acotado:** cada entregable debe tener criterios de aceptación y una prueba local antes de avanzar.

## 3. Prioridades y fases

### Fase 0: Inventario local y decisiones de arquitectura
Confirmar flujos y pruebas existentes para autenticación, grupos, predicciones, puntos y rankings; mapear Blade, Alpine, rutas/controladores y APIs actuales. Resolver el modelo de sesión/autenticación del cliente Vue, integración del router y deep links, destino de build (`webDir`) y estrategia de carga de Capacitor. Documentar las decisiones y una ruta de migración que no rompa pantallas aún servidas por Blade.

**Salida:** arquitectura acordada, baseline de pruebas y lista de riesgos/dependencias. Sin cambios en producción ni migraciones destructivas.

### Fase 1: Piloto Vue y modo Champions League
Construir la primera experiencia vertical pequeña con Vue sobre la arquitectura decidida, tomando como piloto el descubrimiento y acceso al grupo público de Champions League. Reutilizar la competición Champions y la lógica existente de grupos públicos cuando aplique. Confirmar que el grupo oficial lo administra el sistema/admin; el onboarding permitirá además que cada usuario cree su propio grupo privado e invite amistades.

Aplicar aquí los ajustes visuales prioritarios: identidad Champions reconocible mediante colores de acento, detalles gráficos y animaciones breves y discretas; respetar legibilidad, accesibilidad, rendimiento y estilos existentes. No rehacer toda la app ni convertir cada pantalla a Vue en este piloto.

**Salida:** un usuario puede encontrar y abrir el grupo público desde web y desde el flujo móvil elegido; navegación, carga, estados vacíos/error y regresión de las pantallas Blade cercanas están comprobados.

### Fase 2: Base SPA y migración por módulos
Consolidar estructura Vue, componentes compartidos, cliente HTTP, manejo de sesión/errores y navegación. Migrar en slices pequeños, priorizando grupos y predicciones; luego perfil, rankings y chat según dependencias y valor. Para cada slice, identificar endpoints existentes antes de crear otros. Definir contratos, autorización, validación y pruebas de API; conservar backend y puntuación en Laravel.

**Salida:** módulos migrados operan sin duplicar reglas, y rutas web, invitaciones/deep links, historial y sesión tienen pruebas de regresión.

### Fase 3: Onboarding y activación
Implementar un wizard breve, funcional y no basado únicamente en imágenes. Guiar al usuario nuevo para: completar lo mínimo del perfil, unirse al grupo público de Champions (o retomarlo si llegó por invitación), crear su propio grupo privado e invitar al menos a una amistad mediante enlace/código, y realizar su primera predicción. Permitir omitir pasos no esenciales y retomar el flujo sin perder invitaciones ni duplicar membresías.

**Salida:** recorrido nuevo e invitado probado de extremo a extremo, incluyendo login en medio del flujo, enlaces directos, errores y reingreso.

### Fase 4: Preparación y lanzamiento iOS
Dejar iOS para el final, después de estabilizar los flujos y la estrategia de Capacitor en Android/web. Revisar plugins, permisos, OAuth/deep links, notificaciones, safe areas, teclado, almacenamiento, iconos, privacidad, firma, TestFlight y requisitos de App Store. Probar en dispositivos iOS reales; la compilación/firma requerirá macOS con Xcode.

**Salida:** build firmado en TestFlight y checklist de lanzamiento aprobado antes de solicitar publicación.

## 4. API y estructura Vue
No fijar endpoints ni estructura de carpetas definitivos antes del inventario de la Fase 0. Como guía, separar la aplicación por funcionalidades (grupos, predicciones, perfil, rankings, chat), con componentes/shared y servicios API comunes. Para cada slice, documentar primero si ya existe ruta JSON equivalente; crear solo el contrato mínimo que permita a Vue consumir la funcionalidad con autorización y validación del servidor.

## 5. Checklist de ejecución
El desglose verificable, dependencias y criterios de aceptación viven en [CHECKLIST_RELANZAMIENTO_OFFSIDE_CLUB.md](CHECKLIST_RELANZAMIENTO_OFFSIDE_CLUB.md). Completar una fase y sus comprobaciones antes de ampliar el alcance.