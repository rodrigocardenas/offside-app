# Build de Android (Google Play)

## Firma release

La firma release se lee de `android/keystore.properties`, que **no se versiona** (`android/.gitignore` ignora ese fichero, `*.jks` y `*.keystore`).

1. Copia `android/keystore.properties.example` a `android/keystore.properties`.
2. Rellena `storeFile` (ruta al `.jks`, con barras `/`), `storePassword`, `keyAlias` y `keyPassword`.
3. Nunca pongas estas claves en `build.gradle` ni en otro fichero versionado.

Sin `keystore.properties`, `bundleRelease`/`assembleRelease` fallan con un mensaje claro; `assembleDebug` sigue funcionando (firma debug).

## Generar el .aab

```bash
# 1. Web assets + config de Capacitor apuntando a produccion
#    (la variable de la linea de comandos gana a .env/.env.local)
CAPACITOR_SERVER_URL=https://app.offsideclub.es APP_ENV=production npx cap sync android

# 2. Comprobar que no apunta a local
grep -A2 '"server"' android/app/src/main/assets/capacitor.config.json   # https://app.offsideclub.es, cleartext false

# 3. Build firmado
cd android && ./gradlew bundleRelease      # Windows: gradlew.bat bundleRelease
```

Resultado: `android/app/build/outputs/bundle/release/app-release.aab`.

Antes de cada subida, incrementa `versionCode` (y `versionName`) en `android/app/build.gradle`.

Comprobar el certificado del .aab:

```bash
keytool -printcert -jarfile android/app/build/outputs/bundle/release/app-release.aab
```
