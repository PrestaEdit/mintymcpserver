#!/bin/bash
# Builds the PrestaShop 1.7.8 / PHP 7.4 variant of the module from the committed HEAD.
#
#   RECTOR=/path/to/vendor/bin/rector build/prestashop-1.7.8/build.sh <output dir>
#
# Rector 2.x is needed (composer require --dev rector/rector, or a separate install).
# The output dir is emptied, then filled with the module ready to zip or mount in a shop.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
FINAL=${1:?usage: build.sh <output dir>}
RECTOR=${RECTOR:-$ROOT/vendor/bin/rector}
OUT=$(mktemp -d)
chmod 755 "$OUT"  # mktemp creates it 0700, and cp -a below copies that mode to the output

git -C "$ROOT" archive HEAD | tar -x -C "$OUT"
# 1. What Rector cannot downgrade: enums, constants using them, throw expressions, 1.7.8 core differences.
python3 -I "$HERE/convert.py" "$OUT"
for f in $(cd "$OUT" && find classes controllers upgrade mintymcpserver.php -name '*.php'); do
    php -l "$OUT/$f" >/dev/null
done
# 2. PHP 8.1 -> 7.4.
M178=$OUT php "$RECTOR" process --config "$HERE/rector.php" --no-progress-bar --no-diffs
# 3. Module metadata and autoloader for PHP 7.4.
sed -i "s/'min' => '8.1.0'/'min' => '1.7.8.0'/" "$OUT/mintymcpserver.php"
(cd "$OUT" && composer config platform.php 7.4.0 && composer config platform-check false \
    && composer dump-autoload --no-dev --optimize -q)
rm -rf "$OUT/build"

mkdir -p "$FINAL"
find "$FINAL" -mindepth 1 -maxdepth 1 -exec rm -rf {} +
cp -a "$OUT"/. "$FINAL"/
rm -rf "$OUT"
echo "PrestaShop 1.7.8 build written to $FINAL"
