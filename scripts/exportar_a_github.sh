#!/usr/bin/env bash
# Exporta el proyecto Drupal del servidor y lo sube a GitHub con la estructura:
#   composer.json, composer.lock, config/sync, base-de-datos/, web/modules/custom, web/themes/custom
# Uso: sudo bash exportar_a_github.sh
set -euo pipefail
[ "$(id -u)" = 0 ] || { echo "Ejecuta con sudo."; exit 1; }
RAIZ=/var/www/drupal
REPO=NovaIRonal2/nexotech
[ -f "$RAIZ/composer.json" ] || { echo "No se encontró $RAIZ/composer.json"; exit 1; }

read -rp "Usuario de GitHub [NovaIRonal2]: " U; U=${U:-NovaIRonal2}
read -rsp "Token de GitHub (permiso repo; no se muestra): " T; echo
AUTH="Authorization: Basic $(printf '%s:%s' "$U" "$T" | base64 -w0)"
unset T
TMP=$(mktemp -d); trap 'rm -rf "$TMP"' EXIT
git() { command git -c http.extraheader="$AUTH" -c user.name="NexoTech" -c user.email="noreply@anthropic.com" "$@"; }

echo "== 1. Clonando el repositorio"
git clone "https://github.com/$REPO.git" "$TMP/r"
R=$TMP/r
cd "$RAIZ"

echo "== 2. Composer"
cp composer.json composer.lock "$R/"

echo "== 3. Configuración de Drupal (config/sync)"
rm -rf "$R/config/sync"; mkdir -p "$R/config/sync"
vendor/bin/drush config:export --destination="$R/config/sync" -y

echo "== 4. Código propio (web/modules/custom y web/themes/custom)"
rm -rf "$R/web/modules" "$R/web/themes"
mkdir -p "$R/web/modules/custom" "$R/web/themes/custom"
cp -r web/modules/custom/nexotech "$R/web/modules/custom/"
cp -r web/themes/custom/nexotech_theme "$R/web/themes/custom/"

echo "== 5. Base de datos (sin caché, sesiones, registros ni datos de clientes)"
mkdir -p "$R/base-de-datos"; rm -f "$R/base-de-datos/"*
vendor/bin/drush sql:dump \
  --structure-tables-list="cache*,sessions,watchdog,flood,search_*,nexotech_sale,nexotech_sale_item" \
  | gzip > "$R/base-de-datos/nexotech.sql.gz"

echo "== 6. .gitignore"
cat > "$R/.gitignore" <<'GI'
/vendor/
/web/core/
/web/modules/contrib/
/web/themes/contrib/
/web/sites/*/settings*.php
/web/sites/*/files/
*.pem
*.key
*.env
*credenciales*
GI

echo "== 7. Subiendo a GitHub"
cd "$R"
git add -A
git diff --cached --quiet && { echo "No hay cambios para subir."; exit 0; }
git commit -q -m "Proyecto Drupal completo de NexoTech: composer, config, base de datos y código propio"
git push origin HEAD:main
echo
echo "Listo: https://github.com/$REPO"
