#!/usr/bin/env bash
# Build the SPA and publish it to public/ without destroying hand-managed assets.
#
# public/assets holds TWO kinds of files: the Vite build output (hashed, at the
# top level) and 23 hand-managed theme folders (bootstrap/, jquery/, fontaw/,
# DataTables/ ...) used by the Blade pages, including the login screen. Wiping
# public/assets during a deploy deletes the theme folders and breaks login —
# jQuery disappears, the two-step form stops hiding its own fields. So: merge,
# never delete. Only the optional --prune sweep touches old build output, and
# that stays at maxdepth 1 where the theme folders are never reached.
#
#   ./deploy-spa.sh              build + publish (staging)
#   TRIBIN_ENV=prod ./deploy-spa.sh
#   ./deploy-spa.sh --prune      also drop top-level build files >7 days old
set -euo pipefail

cd "$(dirname "$(readlink -f "$0")")"
ROOT=$(pwd)
ENV_NAME=${TRIBIN_ENV:-staging}
PRUNE=0
[[ "${1:-}" == "--prune" ]] && PRUNE=1

export NVM_DIR=${NVM_DIR:-/home/profitsol/.nvm}
# shellcheck disable=SC1091
. "$NVM_DIR/nvm.sh"
nvm use 20 >/dev/null 2>&1 || true

echo "== build ($ENV_NAME) =="
cd tribinapp
TRIBIN_ENV=$ENV_NAME npx quasar build -m spa
cd "$ROOT"

echo "== publish (merge) =="
cp -a tribinapp/dist/spa/assets/. public/assets/
cp -a tribinapp/dist/spa/index.html public/index.html

# The SPA is served by a Blade view, not by public/index.html — the route
# renders resources/views/tribinapp.blade.php, which is a byte-for-byte copy of
# the built index.html apart from the hashed entry names. Publishing only
# public/index.html left the running app on the previous build.
cp -a tribinapp/dist/spa/index.html resources/views/tribinapp.blade.php

if [[ $PRUNE -eq 1 ]]; then
  echo "== prune =="
  # maxdepth 1: the theme folders live one level down and are never scanned.
  find public/assets -maxdepth 1 -type f \( -name '*-*[0-9a-zA-Z].js' -o -name '*-*[0-9a-zA-Z].css' \) \
    -mtime +7 -print -delete | wc -l
fi

echo "== verify =="
for f in assets/jquery/jquery.min.js assets/bootstrap/css/bootstrap.min.css \
         assets/bootstrap/ovrcss/signin.css assets/fontaw/css/all.css; do
  [[ -f public/$f ]] || { echo "MISSING $f"; exit 1; }
done
echo "theme assets ok"

ENTRY=$(grep -o 'index-[A-Za-z0-9_-]*\.js' public/index.html)
echo "entry: $ENTRY $(stat -c%s "public/assets/$ENTRY") bytes"

# The blade copy must carry the same entry, or the deployed app keeps running
# the previous build.
BLADE_ENTRY=$(grep -o 'index-[A-Za-z0-9_-]*\.js' resources/views/tribinapp.blade.php)
[[ "$BLADE_ENTRY" == "$ENTRY" ]] || { echo "MISMATCH blade=$BLADE_ENTRY"; exit 1; }
echo "blade entry matches"
