# Build de iOS (Mac) - Offside Club

Guia para generar la build de iOS en un Mac y subirla a App Store Connect.
La app es un contenedor Capacitor 6 que carga la web remota `https://app.offsideclub.es`.

| Dato | Valor |
|------|-------|
| Bundle ID | `com.offsideclub.app` |
| Version (MARKETING_VERSION) | `1.2` |
| Build (CURRENT_PROJECT_VERSION) | `2` |
| iOS minimo | 13.0 |
| Equipo de firma (iphoneos) | `M9B8865QA5` (firma manual) |
| Capacitor | 6.2.4 |

## 1. Requisitos en el Mac

- Xcode 15 o superior, con la cuenta de Apple Developer del equipo añadida (Xcode > Settings > Accounts).
- Node 20 y CocoaPods (`sudo gem install cocoapods` o `brew install cocoapods`).
- Acceso al repositorio (rama indicada por el equipo).

## 2. Preparar el proyecto

```bash
npm ci
# El config de Capacitor sale de las variables de entorno. Para la build de tienda debe apuntar a produccion:
CAPACITOR_SERVER_URL=https://app.offsideclub.es npx cap sync ios
cd ios/App && pod install && cd ../..
```

Importante:
- La variable `CAPACITOR_SERVER_URL` de la linea de comandos tiene prioridad sobre cualquier `.env`/`.env.local` del Mac (`capacitor.config.ts` restaura las variables del proceso tras cargar los ficheros). Comprueba despues del sync:
  ```bash
  grep -A2 '"server"' ios/App/App/capacitor.config.json   # debe decir https://app.offsideclub.es y cleartext false
  ```
- Abre siempre `ios/App/App.xcworkspace` (no el `.xcodeproj`): `npx cap open ios`.

## 3. Firma

1. Target **App** > Signing & Capabilities.
2. La firma es manual: selecciona el perfil de distribucion App Store de `com.offsideclub.app` del equipo `M9B8865QA5` (o activa "Automatically manage signing" con ese equipo).
3. Revisa las capabilities (ver punto 4). Hoy el `App.entitlements` solo tiene **Game Center**: si la app no lo usa, quitala (Apple puede preguntar por ella).

## 4. Notificaciones push (APNs + Firebase)

Estado actual del proyecto iOS: **falta configurar push**. Pasos:

1. En Apple Developer > Keys: crear (o reutilizar) una clave APNs (`.p8`) y subirla en Firebase Console > Project settings > Cloud Messaging > Apple app configuration, para la app iOS `com.offsideclub.app`.
2. En Xcode, Signing & Capabilities > `+ Capability`:
   - **Push Notifications** (añade `aps-environment` al entitlements).
   - **Background Modes** > marcar **Remote notifications**.
3. Comprobar que `ios/App/App/GoogleService-Info.plist` corresponde al proyecto de Firebase de produccion (ya existe en el repo).
4. `AppDelegate.swift` necesita reenviar el token APNs a Capacitor (plugin `@capacitor-firebase/messaging`). Si no esta, añadir:
   ```swift
   func application(_ application: UIApplication, didRegisterForRemoteNotificationsWithDeviceToken deviceToken: Data) {
       NotificationCenter.default.post(name: .capacitorDidRegisterForRemoteNotifications, object: deviceToken)
   }

   func application(_ application: UIApplication, didFailToRegisterForRemoteNotificationsWithError error: Error) {
       NotificationCenter.default.post(name: .capacitorDidFailToRegisterForRemoteNotifications, object: error)
   }
   ```
   y seguir la guia del plugin para iOS (inicializar Firebase con `FirebaseApp.configure()` en `didFinishLaunchingWithOptions`).
5. Probar en un iPhone fisico (el simulador no recibe push de APNs).

## 5. Archivar y subir

1. Esquema **App**, destino **Any iOS Device (arm64)**.
2. Product > Archive.
3. Organizer > Distribute App > App Store Connect > Upload.
4. En App Store Connect, asignar la build 1.2 (2) a la version y enviarla a revision.

## 6. Datos para la revision de Apple

- **Cuenta demo**: crear en produccion un usuario de prueba con email y contraseña (no Google), unido a algun grupo con partidos y predicciones, y ponerlo en App Review Information > Sign-in required. No guardar estas credenciales en el repo.
- **Notas para el revisor**: explicar que el login es con email/contraseña, que en iOS no se ofrece Google ni la Tienda, y como llegar a las funciones principales (grupos, predicciones, ranking, Pre Match).
- **Privacidad (App Privacy)**: declarar los datos que recoge la app: email, nombre/usuario, foto de perfil, identificadores de dispositivo / token de push (FCM), contenido generado por el usuario (predicciones, mensajes en grupos), datos de uso si hay analitica. Ninguno se usa para tracking entre apps de terceros (si es asi, no hace falta ATT).
- URL de la politica de privacidad y de soporte en la ficha de la app.
- **Borrado de cuenta**: la app debe permitir borrar la cuenta desde dentro (guideline 5.1.1(v)); indicar al revisor donde esta.

## 7. Aviso: guideline 4.2 (Minimum Functionality)

Apple rechaza apps que son solo una web empaquetada. La app carga la web remota, asi que hay riesgo. Para reducirlo:
- Destacar en las notas de revision las funciones nativas: notificaciones push, deep links (`offsideclub://`), apertura de enlaces en navegador del sistema.
- Que la experiencia sea de app (sin barras de navegador, navegacion inferior, sin enlaces que saquen a la web).
- Si la rechazan por 4.2, responder en Resolution Center describiendo esas funciones antes de cambiar nada.

Relacionado: guideline 4.8 (si hay login de terceros hay que ofrecer Sign in with Apple): por eso en iOS se oculta el login con Google (T52).
