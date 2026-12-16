#!/bin/sh
# Build the JSON and assemble the GitHub Pages site. Used by .github/workflows/build-newbooks.yml,
# and runnable locally:  scripts/ci-build.sh build/data build/site [config]
#
#   DATA_DIR  previous output (newbooks/*.json, cover-cache.json); updated in place
#   SITE_DIR  rebuilt from scratch: newbooks/*.json + newbooks-widget.js, ready to publish
#
# Exit codes: 0 all subjects built; 1 some subjects failed (their previous files were kept; still publish);
#             2 do NOT publish (a key-like string was found in the site, or nothing to publish).
set -u
cd "$(dirname "$0")/.."
DATA_DIR=${1:?usage: ci-build.sh DATA_DIR SITE_DIR [CONFIG]}
SITE_DIR=${2:?usage: ci-build.sh DATA_DIR SITE_DIR [CONFIG]}
CONFIG=${3:-ci/config.ci.php}

mkdir -p "$DATA_DIR/newbooks"
NB_DATA_DIR=$(cd "$DATA_DIR" && pwd) php server/build_newbooks.php "$CONFIG"
status=$?

rm -rf "$SITE_DIR"
mkdir -p "$SITE_DIR/newbooks"
cp "$DATA_DIR"/newbooks/*.json "$SITE_DIR/newbooks/" 2>/dev/null
cp public/newbooks/newbooks-widget.js "$SITE_DIR/newbooks/"
touch "$SITE_DIR/.nojekyll"
cat > "$SITE_DIR/index.html" <<'HTML'
<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>New Books data</title></head>
<body><p>Data for the library's New Books widget. Subjects: <a href="newbooks/index.json">newbooks/index.json</a>.</p></body></html>
HTML

if [ ! -f "$SITE_DIR/newbooks/index.json" ]; then
  echo "ci-build: no index.json was produced; not publishing." >&2
  exit 2
fi
if grep -rEiq "apikey[=:\"' ]+[A-Za-z0-9_-]{12,}" "$SITE_DIR" ||
   { [ -n "${ALMA_API_KEY:-}" ] && grep -rFq -- "$ALMA_API_KEY" "$SITE_DIR"; }; then
  echo "ci-build: something that looks like an API key is in the site; not publishing." >&2
  exit 2
fi
exit $status
