#!/usr/bin/env bash
# Builds dist/pathlab-<version>.zip: only what a client needs to run the software (an allow-list, not "everything minus a few things").
#
#   bin/make-release.sh                 build the zip (needs public/build; run `npm ci && npm run build` first, or pass --build)
#   bin/make-release.sh --with-vendor   also run `composer install --no-dev --optimize-autoloader` inside the release (needs network)
#   bin/make-release.sh --build         run `npm ci && npm run build` first
#   bin/make-release.sh --no-baseline   do not rewrite docs/migration-baseline.txt (default: it is refreshed, see docs/upgrade.md)
#   bin/make-release.sh --out DIR       write the zip into DIR instead of dist/
#
# Included: app, bootstrap, config, database, public (with built assets), resources, routes, an empty storage skeleton, bin, artisan,
# composer.json/lock, .env.example, Docker files, docs/guides, docs/README.md, docs/deploy.md, docs/upgrade.md, LICENSE, README.md, VERSION, CHANGELOG.md.
# Never included: .env, .git, tests, node_modules, storage data, docs/research, docs/pricing, docs/_private, docs/screenshots, anything else in docs/.
# The same exclusions are in .gitattributes (export-ignore), so `git archive` agrees with this script.
set -euo pipefail
cd "$(dirname "$0")/.."
ROOT="$(pwd)"

WITH_VENDOR=0; BUILD=0; BASELINE=1; OUT="$ROOT/dist"
while [ $# -gt 0 ]; do
  case "$1" in
    --with-vendor) WITH_VENDOR=1 ;;
    --build) BUILD=1 ;;
    --no-baseline) BASELINE=0 ;;
    --out) shift; OUT="$(mkdir -p "$1" && cd "$1" && pwd)" ;;
    -h|--help) sed -n '2,13p' "$0"; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
  shift
done

die() { echo "make-release: $*" >&2; exit 1; }
command -v zip >/dev/null 2>&1 || die "the 'zip' command is required."
[ -f VERSION ] || die "VERSION file is missing."
VERSION="$(tr -d '[:space:]' < VERSION)"
case "$VERSION" in ''|*[!0-9A-Za-z.+-]*) die "VERSION '$VERSION' is not a valid version string." ;; esac
grep -q "^## \[$VERSION\]" CHANGELOG.md || die "CHANGELOG.md has no entry for $VERSION."

if [ "$BUILD" = 1 ]; then npm ci --no-audit --no-fund && npm run build; fi
[ -f public/build/manifest.json ] || die "public/build is missing. Run 'npm ci && npm run build' (or pass --build)."
if [ "$BASELINE" = 1 ]; then sh bin/update-migration-baseline.sh; fi

NAME="pathlab-$VERSION"
STAGE="$(mktemp -d "${TMPDIR:-/tmp}/pathlab-release.XXXXXX")"
trap 'rm -rf "$STAGE"' EXIT
DEST="$STAGE/$NAME"
mkdir -p "$DEST"

# copy_tree <path> [tar --exclude patterns...]: copies a folder without symlinks to the outside, keeping the relative path
copy_tree() {
  local src="$1"; shift
  local args=()
  for pattern in "$@"; do args+=(--exclude="$pattern"); done
  [ -e "$src" ] || return 0
  tar -cf - "${args[@]}" "$src" | tar -xf - -C "$DEST"
}

copy_tree app
copy_tree bootstrap --exclude='bootstrap/cache/*.php'
copy_tree config
copy_tree database --exclude='*.sqlite'
copy_tree public --exclude='public/hot' --exclude='public/storage' --exclude='public/fonts-manifest.dev.json'
copy_tree resources
copy_tree routes
copy_tree bin
copy_tree docker
for f in artisan composer.json composer.lock .env.example Dockerfile docker-compose.yml LICENSE README.md VERSION CHANGELOG.md; do
  [ -f "$f" ] && cp "$f" "$DEST/$f"
done

# docs: guides, the index, deploy and upgrade only
mkdir -p "$DEST/docs"
copy_tree docs/guides
for f in docs/README.md docs/deploy.md docs/upgrade.md; do [ -f "$f" ] && cp "$f" "$DEST/$f"; done

# storage skeleton: empty folders that Laravel needs, nothing from this machine
for d in app/phi app/private app/private-files app/public framework/mpdf framework/cache/data framework/sessions framework/views framework/testing logs; do
  mkdir -p "$DEST/storage/$d"
  printf '*\n!.gitignore\n' > "$DEST/storage/$d/.gitignore"
done
mkdir -p "$DEST/bootstrap/cache"
printf '*\n!.gitignore\n' > "$DEST/bootstrap/cache/.gitignore"

if [ "$WITH_VENDOR" = 1 ]; then
  command -v composer >/dev/null 2>&1 || die "composer is required for --with-vendor."
  (cd "$DEST" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress)
fi

# Safety net: refuse to ship anything that must never leave the building.
bad="$(cd "$DEST" && find . \( -name '.env' -o -name '.env.*' ! -name '.env.example' -o -name '.git' -o -name 'node_modules' -o -name 'tests' -o -name '*.pem' -o -name 'install-key.txt' -o -name 'installed.json' \) -print)"
bad="$bad$(cd "$DEST" && find docs -type d \( -name research -o -name pricing -o -name _private -o -name screenshots \) -print 2>/dev/null)"
bad="$bad$(cd "$DEST" && find . -name 'competitor-prices.csv' -print)"
[ -z "$bad" ] || die "forbidden paths ended up in the release:"$'\n'"$bad"
if [ -n "$(cd "$DEST" && find storage -type f ! -name .gitignore -print)" ]; then die "storage data ended up in the release."; fi

mkdir -p "$OUT"
rm -f "$OUT/$NAME.zip"
(cd "$STAGE" && zip -q -r -X "$OUT/$NAME.zip" "$NAME")
( cd "$OUT" && sha256sum "$NAME.zip" > "$NAME.zip.sha256" 2>/dev/null || shasum -a 256 "$NAME.zip" > "$NAME.zip.sha256" )
echo "Built $OUT/$NAME.zip ($(du -h "$OUT/$NAME.zip" | cut -f1), $(unzip -Z1 "$OUT/$NAME.zip" | wc -l) entries)"
echo "SHA-256 in $OUT/$NAME.zip.sha256. Vendor included: $([ "$WITH_VENDOR" = 1 ] && echo yes || echo 'no (client runs composer install --no-dev)')"
