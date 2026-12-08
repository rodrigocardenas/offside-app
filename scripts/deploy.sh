#!/bin/bash
set -e

# --- CONFIGURACIÓN ---
SERVER_ALIAS="${DEPLOY_SERVER:-ubuntu@ec2-100-30-41-157.compute-1.amazonaws.com}"
REMOTE_PATH="/var/www/html"
# SSH_KEY_PATH debe estar en variable de entorno para no exponer ruta en Git
SSH_KEY_PATH="${SSH_KEY_PATH:-}"
REQUIRED_BRANCH="main"
DEPLOY_INITIATOR=$(whoami)
COMMIT_SHA=$(git rev-parse --short HEAD)
COMMIT_MESSAGE=$(git log -1 --pretty=%s | sed 's/"/\"/g')
DEPLOY_TIMESTAMP=$(date '+%Y-%m-%d %H:%M:%S')
CLEAN_DUPLICATES="${CLEAN_DUPLICATES:-false}"
# La importación de partidos del Mundial solo se ejecuta si se pide explícitamente
IMPORT_WORLDCUP="${IMPORT_WORLDCUP:-false}"


echo "🔍 Validando entorno de despliegue..."

# 0. Validar que existe SSH_KEY_PATH
if [ -z "$SSH_KEY_PATH" ] || [ ! -f "$SSH_KEY_PATH" ]; then
    echo "❌ ERROR: No se encontró SSH_KEY_PATH"
    echo "   Configura: export SSH_KEY_PATH=/ruta/a/offside-new.pem"
    echo "   O establece en archivo: ~/.offside-deploy.env"
    exit 1
fi

# 1. Validar que estamos en la rama correcta
CURRENT_BRANCH=$(git rev-parse --abbrev-ref HEAD)

if [ "$CURRENT_BRANCH" != "$REQUIRED_BRANCH" ]; then
    echo "❌ ERROR: Estás en la rama '$CURRENT_BRANCH'. Solo se permite desplegar desde '$REQUIRED_BRANCH'."
    exit 1
fi

# 2. Validar que no hay cambios sin commitear
if [ -n "$(git status --porcelain | grep -v 'build.tar.gz')" ]; then
    echo "⚠️ ADVERTENCIA: Tienes cambios locales sin guardar en Git. Haz commit antes de desplegar."
    exit 1
fi

echo "🚀 Rama validada. Iniciando despliegue de '$REQUIRED_BRANCH'..."

# 3. Compilar localmente
echo "📦 Compilando assets..."
npm run build

# 4. Comprimir - incluye build assets Y storage publicos (avatares, logos)
tar -czf build.tar.gz public/build storage/app/public

# 5. Subir el archivo directamente al servidor
echo "Subiendo assets al servidor..."
scp -i "$SSH_KEY_PATH" build.tar.gz $SERVER_ALIAS:$REMOTE_PATH/ || { echo "Error al subir build.tar.gz"; exit 1; }

# 6. Operaciones en servidor
ssh -T -i "$SSH_KEY_PATH" $SERVER_ALIAS << EOF
    echo "🔄 Desplegando en servidor remoto..."
    set -e

    cd $REMOTE_PATH

    # Ejecutar artisan como www-data para evitar errores de permisos en storage/framework


    echo "🔧 Asegurando directorio de bootstrap/cache..."
    mkdir -p bootstrap/cache

    # Configurar git para ignorar cambios de permisos
    git config core.fileMode false

    echo "🔄 Limpiando estado de git y actualizando..."
    git reset --hard HEAD || true
    git clean -fd || true
    git pull origin $REQUIRED_BRANCH || { echo "❌ Error en git pull"; exit 1; }

    echo "🔄 Reseteando directorios con cambios..."
    git checkout -- public/ storage/ 2>/dev/null || true
    git reset --hard HEAD || true

    echo "📦 Verificando dependencias de Composer..."
    # Verificar si hay cambios en composer.json o composer.lock
    if git diff HEAD~1 HEAD --name-only | grep -qE 'composer\.(json|lock)'; then
        echo "🔄 Cambios detectados en composer.json/lock. Instalando dependencias..."
        composer install --no-interaction --optimize-autoloader --no-dev || { echo "❌ Error en composer install"; exit 1; }
    else
        echo "✓ Sin cambios en dependencias. Skipping composer install."
    fi

    echo "Entrando en modo mantenimiento..."
    sudo -u www-data php artisan down --retry=60
    # Si algo falla a partir de aqui, no dejar la web en mantenimiento
    trap 'echo "❌ Error en el despliegue: saliendo del modo mantenimiento"; sudo -u www-data php artisan up' ERR

    echo "🧹 Limpiando y extrayendo..."
    rm -rf public/build
    # storage pertenece a www-data: no intentar cambiar fechas ni permisos de lo que ya existe
    tar --no-overwrite-dir --no-same-permissions -m -xzf build.tar.gz
    rm build.tar.gz

    echo "🔧 Preparando directorios..."
    mkdir -p bootstrap/cache storage/app/public/avatars

    # Permisos de storage y bootstrap/cache sin 777: pertenecen a www-data, con ubuntu en
    # el grupo www-data (lo prepara root una vez). Si aun no esta preparado, se mantiene
    # el modo antiguo para no dejar a la app sin poder escribir.
    if [ "\$(stat -c %G storage)" = "www-data" ] && id -nG | grep -qw www-data; then
        sudo -u www-data find storage bootstrap/cache -user www-data -type d -exec chmod 2775 {} + 2>/dev/null || true
        sudo -u www-data find storage bootstrap/cache -user www-data -type f -exec chmod 664 {} + 2>/dev/null || true
        find storage bootstrap/cache -user "\$(whoami)" -type d -exec chmod 2775 {} + 2>/dev/null || true
        find storage bootstrap/cache -user "\$(whoami)" -type f -exec chmod 664 {} + 2>/dev/null || true
        echo "🔒 Permisos de storage: 2775/664 (sin escritura para otros)"
    else
        echo "⚠️  storage aun no pertenece a www-data: se mantienen permisos 777 (ver docs del deploy)"
        chmod -R 777 storage/app/public storage/framework storage/logs 2>/dev/null || true
    fi

    echo "📦 Ejecutando comandos de optimización..."
    sudo -u www-data php artisan config:clear || true
    sudo -u www-data php artisan cache:clear || true
    sudo -u www-data php artisan optimize
    sudo -u www-data php artisan view:cache

    echo "🗄️ Aplicando migraciones..."
    sudo -u www-data php artisan migrate --force || true

    if [ "$IMPORT_WORLDCUP" = "true" ]; then
        echo "⚽ Sincronizando partidos del Mundial 2026..."
        sudo -u www-data php artisan worldcup:import-matches --force || echo "⚠️  worldcup:import-matches falló (no crítico)"
    else
        echo "⏭️  Importación de partidos del Mundial omitida (IMPORT_WORLDCUP=true para ejecutarla)"
    fi

    echo "🏆 Verificando grupo quiz del Mundial 2026..."
    sudo -u www-data php artisan worldcup:create-quiz-group || echo "⚠️  worldcup:create-quiz-group falló (no crítico)"

    echo "� Ejecutando comandos de seguridad..."
    # Limpiar logs de seguridad antiguos (>30 días)
    sudo -u www-data php artisan tinker --execute "
      \$logPath = storage_path('logs/security.log');
      if (file_exists(\$logPath) && time() - filemtime(\$logPath) > 2592000) {
        file_put_contents(\$logPath, '');
        echo 'Logs de seguridad limpiados.' . PHP_EOL;
      }
    " || true

    # Limpiar usuarios duplicados (si CLEAN_DUPLICATES=true)
    if [ "$CLEAN_DUPLICATES" = "true" ]; then
        echo "🧹 Eliminando usuarios duplicados..."
        sudo -u www-data php artisan users:clean-duplicates --delete || {
            echo "⚠️  Aviso: No se lograron limpiar todos los duplicados"
        }
    fi

    echo "�🔗 Verificando symlink de storage..."
    sudo -u www-data php artisan storage:link --force || {
        echo "⚠️  Creando symlink manualmente..."
        rm -f $REMOTE_PATH/public/storage
        ln -s ../storage/app/public $REMOTE_PATH/public/storage
    }

    echo "✨ Saliendo del modo mantenimiento..."
    sudo -u www-data php artisan up

    echo "🔄 Reiniciando Horizon (supervisor lo vuelve a arrancar)..."
    sudo -u www-data php artisan horizon:terminate || true

    echo "📣 Notificando despliegue exitoso..."
    sudo -u www-data php artisan deployment:notify success --branch=$REQUIRED_BRANCH --env=production --channel=deployments --initiator="$DEPLOY_INITIATOR" --commit="$COMMIT_SHA" --summary="$COMMIT_MESSAGE"

    echo "✅ Servidor actualizado exitosamente."
EOF

# 7. Limpieza local
rm build.tar.gz

# 8. Información de despliegue
echo ""
echo "╔════════════════════════════════════════════════════════════╗"
echo "║                  ✅ DESPLIEGUE COMPLETADO                 ║"
echo "╚════════════════════════════════════════════════════════════╝"
echo ""
echo "📊 INFORMACIÓN DE DESPLIEGUE:"
echo "   Servidor:     $SERVER_ALIAS"
echo "   Rama:         $REQUIRED_BRANCH"
echo "   Commit:       $COMMIT_SHA - $COMMIT_MESSAGE"
echo "   Usuario:      $DEPLOY_INITIATOR"
echo "   Timestamp:    $DEPLOY_TIMESTAMP"
echo ""
echo "🔗 Logs disponibles:"
echo "   SSH:          ssh -i \$SSH_KEY_PATH $SERVER_ALIAS 'tail -f /var/log/nginx/error.log'"
echo "   App:          ssh -i \$SSH_KEY_PATH $SERVER_ALIAS 'tail -f /var/www/html/storage/logs/laravel.log'"
echo "   Seguridad:    ssh -i \$SSH_KEY_PATH $SERVER_ALIAS 'tail -f /var/www/html/storage/logs/security.log'"
echo ""
echo "🎉 ¡Todo listo!"
