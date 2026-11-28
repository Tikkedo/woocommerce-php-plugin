#!/usr/bin/env sh
# Arma dist/tikkedo.zip: el plugin con el SDK de PHP dentro de vendor/ y sin dependencias de desarrollo.
# SDK_PATH apunta al SDK (por defecto, el repositorio vecino ../sdk-php-library).
set -eu
cd "$(dirname "$0")/.."
SDK_PATH="${SDK_PATH:-$(cd ../sdk-php-library && pwd)}"

rm -rf dist
mkdir -p dist/tikkedo
cp -R tikkedo.php uninstall.php includes LICENSE README.md dist/tikkedo/
sed "s|\"../sdk-php-library\"|\"$SDK_PATH\"|" composer.json > dist/tikkedo/composer.json
composer install --no-dev --no-interaction --no-progress --working-dir=dist/tikkedo
# El repositorio path copia también el vendor/ de desarrollo del SDK: no va en el zip.
rm -rf dist/tikkedo/vendor/tikkedo/tikkedo-php/vendor dist/tikkedo/vendor/tikkedo/tikkedo-php/composer.lock dist/tikkedo/composer.json dist/tikkedo/composer.lock
find dist/tikkedo/vendor/tikkedo/tikkedo-php -maxdepth 1 -type f -name ".*" -delete
(cd dist && zip -qr tikkedo.zip tikkedo)
echo "dist/tikkedo.zip"
