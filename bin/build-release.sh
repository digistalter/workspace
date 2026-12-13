#!/usr/bin/env bash
# Baut die Upload-Pakete für Webspace oder vServer, beide aus demselben Stand:
#   var/release/workspace-<Version>-neuinstallation.zip  für einen neuen Server
#   var/release/workspace-<Version>-update.zip           für ein bestehendes System (ohne var/, damit nichts überschrieben wird)
# Enthalten ist nur, was auf dem Server gebraucht wird (ohne Tests, Quellen der Oberfläche und Entwicklungswerkzeuge).
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"
if [ -n "$(git status --porcelain)" ]; then
  echo "Es gibt nicht gespeicherte Änderungen. Bitte erst committen." >&2
  exit 1
fi
# Version aus dem Git-Tag (v1.0.0 → 1.0.0); Stände danach bekommen einen Zusatz wie 1.0.0-3-gabc1234
version="$(git describe --tags --always 2>/dev/null | sed 's/^v//' || date +%Y%m%d)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
dir="$work/workspace"

git archive --format=tar --prefix=workspace/ HEAD | tar -x -C "$work"
# Dateien früherer Versionen, die es nicht mehr gibt: werden nach einem Update vor dem Start gelöscht (config/obsolete.php)
comm -23 <(git log --pretty=format: --name-only --diff-filter=A HEAD | grep -E '^(src|config|templates|migrations|translations|public|bin)/' | sort -u) \
         <(git ls-files | sort -u) > "$dir/OBSOLETE"
cd "$dir"

# Oberfläche bauen
npm ci --no-audit --no-fund --loglevel=error
npm run build

# PHP-Pakete ohne Entwicklungswerkzeuge
APP_ENV=prod composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction --no-progress --no-scripts --quiet

# Version: eigener Zwischenspeicher je Version, Datenbank wird beim ersten Aufruf angeglichen
echo "$version" > VERSION

# Betrieb statt Entwicklung (die Installation ergänzt .env.local mit Schlüssel und Datenbank)
sed -i 's/^APP_ENV=.*/APP_ENV=prod/' .env
grep -q '^APP_DEBUG=' .env || echo 'APP_DEBUG=0' >> .env

rm -rf node_modules assets tests bin/build-release.sh bin/phpunit bin/dev-router.php package.json package-lock.json tsconfig.json vite.config.ts \
       phpunit.dist.xml phpstan.dist.neon .env.test .env.dev .gitignore .editorconfig docs
mkdir -p var
chmod 0775 var

cd "$work"
base="$root/var/release/workspace-$version"
mkdir -p "$root/var/release"
rm -f "$base-neuinstallation.zip" "$base-update.zip"
zip -qr -X "$base-neuinstallation.zip" workspace
zip -qr -X "$base-update.zip" workspace -x 'workspace/var/' 'workspace/var/*'
echo "$base-neuinstallation.zip"
echo "$base-update.zip"
