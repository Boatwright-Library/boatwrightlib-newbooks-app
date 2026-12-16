#!/bin/sh
# Build the two upload bundles for Bluehost:
#   build/newbooks-private.zip  → extract in your HOME folder      → ~/newbooks/
#   build/newbooks-public.zip   → extract in public_html            → ~/public_html/newbooks/
# config.php, logs and generated JSON are never included.
set -eu
cd "$(dirname "$0")/.."
rm -rf build && mkdir -p build/stage/private/newbooks build/stage/public/newbooks

cp server/build_newbooks.php server/config.sample.php server/subjects.md server/.htaccess build/stage/private/newbooks/
cp public/newbooks/newbooks-widget.js public/newbooks/.htaccess build/stage/public/newbooks/

# Safety net: refuse to package anything that looks like a key, or the report list itself.
if grep -REi "apikey=[A-Za-z0-9_-]{12,}" build/stage | grep -v YOUR_KEY; then
  echo "package: found what looks like an API key in the bundle; aborting." >&2
  rm -rf build; exit 1
fi
if find build/stage -iname 'reports*.md' -o -iname 'config.php' | grep -q .; then
  echo "package: reports.md/config.php must never be in a bundle; aborting." >&2
  rm -rf build; exit 1
fi

(cd build/stage/private && zip -qrX ../../newbooks-private.zip newbooks)
(cd build/stage/public  && zip -qrX ../../newbooks-public.zip  newbooks)
rm -rf build/stage
echo "Built:"
ls -1 build/*.zip
