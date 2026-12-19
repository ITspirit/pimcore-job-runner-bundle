#!/usr/bin/env bash
# Runs the CI locally in Docker: tests/ci/run-local.sh [mysql:8.4|mariadb:10.11|mariadb:11.4] [phpunit args]
# The app (composer packages) stays in the volume job-runner-ci-app; database and OpenSearch are new each run.
# PIMCORE_MINOR=2026.4 tests against that minor version of Pimcore and Studio (its own volume,
# job-runner-ci-app-2026.4); without it the newest version the bundle allows is installed once and kept.
# Pimcore needs a registered product: export PIMCORE_ENCRYPTION_SECRET, PIMCORE_INSTANCE_IDENTIFIER and
# PIMCORE_PRODUCT_KEY (https://license.pimcore.com/register) before - they are passed on, never stored.
set -euo pipefail

BUNDLE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
DB_IMAGE="${1:-mysql:8.4}"
shift || true
PHP_IMAGE="${PHP_IMAGE:-pimcore/pimcore:php8.5-supervisord-v5.2}"
NET=job-runner-ci
APP_VOLUME="job-runner-ci-app${PIMCORE_MINOR:+-$PIMCORE_MINOR}"
case "$DB_IMAGE" in
  mariadb:*) DB_SERVER_VERSION="mariadb-${DB_IMAGE#mariadb:}.0" ;;
  *) DB_SERVER_VERSION="${DB_IMAGE#mysql:}.0" ;;
esac

cleanup() { docker rm -f job-runner-ci-db job-runner-ci-search >/dev/null 2>&1 || true; docker network rm $NET >/dev/null 2>&1 || true; }
trap cleanup EXIT
cleanup
docker network create $NET >/dev/null
docker run --rm -v "$APP_VOLUME":/app -v job-runner-ci-composer:/composer alpine chown -R "$(id -u):$(id -g)" /app /composer
docker run -d --name job-runner-ci-db --network $NET -e MYSQL_ROOT_PASSWORD=root -e MARIADB_ROOT_PASSWORD=root -e MYSQL_DATABASE=pimcore -e MARIADB_DATABASE=pimcore "$DB_IMAGE" >/dev/null
docker run -d --name job-runner-ci-search --network $NET -e discovery.type=single-node -e DISABLE_SECURITY_PLUGIN=true -e DISABLE_INSTALL_DEMO_CONFIG=true -e OPENSEARCH_JAVA_OPTS='-Xms512m -Xmx512m' opensearchproject/opensearch:2 >/dev/null

docker run --rm --network $NET -u "$(id -u):$(id -g)" -e HOME=/tmp \
  -v "$BUNDLE_DIR":/bundle -v "$APP_VOLUME":/ci-app -v job-runner-ci-composer:/tmp/composer -e COMPOSER_HOME=/tmp/composer \
  -e APP_DIR=/ci-app -e DATABASE_URL="mysql://root:root@job-runner-ci-db:3306/pimcore" -e DB_SERVER_VERSION="$DB_SERVER_VERSION" \
  -e PIMCORE_OPENSEARCH_DSN="opensearch://job-runner-ci-search:9200?ssl=false" \
  -e PIMCORE_ENCRYPTION_SECRET -e PIMCORE_INSTANCE_IDENTIFIER -e PIMCORE_PRODUCT_KEY -e PIMCORE_MINOR \
  "$PHP_IMAGE" bash -c '
    set -e; cd /ci-app
    /bundle/tests/ci/setup-app.sh
    vendor/bin/php-cs-fixer check --config=/bundle/.php-cs-fixer.dist.php --diff
    vendor/bin/phpstan analyse --no-progress -c /bundle/phpstan.neon.dist
    vendor/bin/phpunit -c /bundle/phpunit.xml.dist "$@"
  ' -- "$@"
