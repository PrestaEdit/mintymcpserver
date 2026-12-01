#!/bin/bash
# Installs a PrestaShop 1.7.8 build of the module in a throwaway shop (Docker) and smoke tests it.
#
#   build/prestashop-1.7.8/ci/smoke.sh <build dir>
#
# Checks: every PHP file parses on the shop's PHP, the module installs, the back office still
# boots (a broken services.yml takes it all down on Symfony 3.4), and the MCP endpoint answers
# (smoke.py). Containers are removed at the end; their logs are printed on failure.
set -euo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
BUILD=$(cd "${1:?usage: smoke.sh <build dir>}" && pwd)
IMAGE=${PS_IMAGE:-prestashop/prestashop-flashlight:1.7.8.11-7.4-nginx}
DB_IMAGE=${DB_IMAGE:-mariadb:11.4}
PORT=${PORT:-8178}
EXPECTED_TOOLS=${EXPECTED_TOOLS:-170}
NET=mmcp178-net; DB=mmcp178-db; SHOP=mmcp178-shop

cleanup() {
    status=$?
    if [ $status -ne 0 ]; then
        echo "::group::shop logs"; docker logs "$SHOP" 2>&1 | tail -50 || true
        docker exec "$SHOP" sh -c 'tail -n 40 var/logs/*.log' 2>/dev/null || true; echo "::endgroup::"
    fi
    docker rm -f "$SHOP" "$DB" >/dev/null 2>&1 || true
    docker network rm "$NET" >/dev/null 2>&1 || true
    exit $status
}
trap cleanup EXIT

echo "== PHP syntax on $IMAGE"
docker run --rm --entrypoint "" -v "$BUILD":/m:ro "$IMAGE" sh -c \
    'php -v | head -1; find /m -name "*.php" -print0 | xargs -0 -n1 php -l | grep -v "^No syntax errors" || true' | tee /tmp/mmcp178-lint.txt
if grep -q "error" /tmp/mmcp178-lint.txt; then echo "PHP syntax errors"; exit 1; fi

echo "== Shop"
docker network create "$NET" >/dev/null
docker run -d --name "$DB" --network "$NET" -e MARIADB_ROOT_PASSWORD=prestashop -e MARIADB_DATABASE=prestashop "$DB_IMAGE" >/dev/null
for i in $(seq 1 60); do docker exec "$DB" mariadb -uroot -pprestashop -e 'select 1' >/dev/null 2>&1 && break; sleep 2; done
docker run -d --name "$SHOP" --network "$NET" -p "$PORT:80" \
    -e MYSQL_HOST="$DB" -e MYSQL_USER=root -e MYSQL_PASSWORD=prestashop -e MYSQL_DATABASE=prestashop \
    -e PS_DOMAIN="localhost:$PORT" -e DEBUG_MODE=true \
    -v "$BUILD":/var/www/html/modules/mintymcpserver "$IMAGE" >/dev/null
for i in $(seq 1 90); do
    [ "$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PORT/")" = 200 ] && break; sleep 2
done

echo "== Install"
out=$(docker exec -u www-data "$SHOP" php bin/console prestashop:module install mintymcpserver 2>&1 | grep -v WARNING || true)
echo "$out" | tail -3
echo "$out" | grep -q "succeeded"

echo "== Back office boots"
code=$(curl -s -o /dev/null -w '%{http_code}' "http://localhost:$PORT/admin-dev/index.php?controller=AdminLogin")
echo "AdminLogin: $code"; [ "$code" = 200 ]

echo "== MCP endpoint"
docker exec "$SHOP" mkdir -p /tmp/mmcp-ci
docker cp "$HERE/issue-token.php" "$SHOP":/tmp/mmcp-ci/issue-token.php
KEY=$(docker exec -u www-data -w /var/www/html "$SHOP" php /tmp/mmcp-ci/issue-token.php)
case "$KEY" in mcp_*) ;; *) echo "No access key: $KEY"; exit 1 ;; esac
python3 -I "$HERE/smoke.py" "http://localhost:$PORT" "$KEY" "$EXPECTED_TOOLS"
