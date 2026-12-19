#!/usr/bin/env bash
# Test app of the CI (and of tests/ci/run-local.sh): a Pimcore skeleton with
# this bundle as path repository, installed into the database of DATABASE_URL.
#
#   APP_DIR            where the app goes (kept between runs: only composer is skipped)
#   DATABASE_URL       mysql://user:password@host:3306/name (empty database)
#   DB_SERVER_VERSION  e.g. 8.4.0 or mariadb-10.11.0
#   PIMCORE_OPENSEARCH_DSN  e.g. opensearch://opensearch:9200?ssl=false
#   PIMCORE_VERSION    skeleton constraint, default ~<PIMCORE_MINOR>.0 or ^2026.3
#   PIMCORE_MINOR      e.g. 2026.4: Pimcore and Studio of that minor version (default: the newest
#                      the bundle allows) - only for a new app, an existing one keeps its version
#   PIMCORE_ENCRYPTION_SECRET, PIMCORE_INSTANCE_IDENTIFIER, PIMCORE_PRODUCT_KEY
#                      a registered Pimcore product (https://license.pimcore.com/register) -
#                      without them only composer runs (lint, phpstan, unit tests)
set -euo pipefail

BUNDLE_DIR="$(cd "$(dirname "$0")/../.." && pwd)"
: "${APP_DIR:?}" "${DATABASE_URL:?}" "${DB_SERVER_VERSION:?}" "${PIMCORE_OPENSEARCH_DSN:?}"
step() { printf '\e[0;36m>> %s\e[m\n' "$*"; }

if [ ! -f "$APP_DIR/composer.lock" ]; then
  # the skeleton of a minor version requires that Pimcore
  SKELETON="${PIMCORE_VERSION:-${PIMCORE_MINOR:+~${PIMCORE_MINOR}.0}}"
  SKELETON="${SKELETON:-^2026.3}"
  step "Pimcore skeleton $SKELETON"
  composer create-project "pimcore/skeleton:$SKELETON" "$APP_DIR" --no-install --no-interaction --no-scripts
  cd "$APP_DIR"
  composer config repositories.job-runner "{\"type\": \"path\", \"url\": \"$BUNDLE_DIR\", \"options\": {\"symlink\": true}}"
  composer config minimum-stability dev
  composer config prefer-stable true
  if [ -n "${PIMCORE_MINOR:-}" ]; then
    # platform-version (required by the skeleton) fixes the versions of all Pimcore packages of a
    # release - set before anything is resolved, a locked app cannot change its minor version
    composer require --no-update --no-interaction "pimcore/platform-version:~${PIMCORE_MINOR}.0"
  fi
fi
cd "$APP_DIR"
step "Composer"
composer require --no-interaction --no-scripts -W 'itspirit/pimcore-job-runner-bundle:*@dev' symfony/doctrine-messenger
composer require --dev --no-interaction --no-scripts phpstan/phpstan friendsofphp/php-cs-fixer
# The search client of the same minor version as Pimcore: the generic data index of 2026.3 allows the
# client 2026.4, whose OpenSearch library reports a missing alias as existing - the install then fails
# creating the search index ("alias [...] missing").
INSTALLED_MINOR="$(composer show pimcore/pimcore --format=json | php -r 'preg_match("/^v?(\d+\.\d+)\./", json_decode(stream_get_contents(STDIN), true)["versions"][0], $m); echo $m[1];')"
composer require --no-interaction --no-scripts -W "pimcore/opensearch-client:~${INSTALLED_MINOR}.0"
step "Installed: Pimcore $(composer show pimcore/pimcore --format=json | php -r 'echo json_decode(stream_get_contents(STDIN), true)["versions"][0];'), Studio UI $(composer show pimcore/studio-ui-bundle --format=json | php -r 'echo json_decode(stream_get_contents(STDIN), true)["versions"][0];')"

step "Configuration"
grep -q JobRunnerBundle config/bundles.php \
  || sed -i "s#^];#    Itspirit\\\\JobRunnerBundle\\\\JobRunnerBundle::class => ['all' => true],\n];#" config/bundles.php
# the skeleton fixes MariaDB 10.11
sed -i "s#server_version: '[^']*'#server_version: '%env(DB_SERVER_VERSION)%'#" config/config.yaml
cat > config/routes/job_runner.yaml <<'YAML'
job_runner:
    resource: '@JobRunnerBundle/config/routes.yaml'
YAML
cat > config/packages/job_runner.yaml <<'YAML'
job_runner:
    allowed_commands: ['app:*', 'job-runner:*']
    enable_demo_jobs: true
YAML
cat > .env.local <<ENV
DATABASE_URL=$DATABASE_URL
PIMCORE_TEST_DB_DSN=$DATABASE_URL
DB_SERVER_VERSION=$DB_SERVER_VERSION
PIMCORE_OPENSEARCH_DSN=$PIMCORE_OPENSEARCH_DSN
# no RabbitMQ: queues in the database (the tests run the Job Runner's handlers themselves)
PIMCORE_MESSENGER_TRANSPORT_DSN_PREFIX=doctrine://default?queue_name=
ENV
cp .env.local .env.test.local # Symfony does not read .env.local in the test environment

if [ -z "${PIMCORE_PRODUCT_KEY:-}" ]; then
  step "No PIMCORE_PRODUCT_KEY: Pimcore is not installed (unit tests, lint and phpstan only)"
  exit 0
fi

step "Waiting for the database and OpenSearch"
for i in $(seq 1 60); do
  php -r '$u = parse_url(getenv("DATABASE_URL")); try { new PDO("mysql:host={$u["host"]};port=".($u["port"] ?? 3306), urldecode($u["user"]), urldecode($u["pass"] ?? "")); } catch (Throwable) { exit(1); }' && break
  sleep 2
done
SEARCH_URL="$(php -r '$u = parse_url(getenv("PIMCORE_OPENSEARCH_DSN")); echo "http://{$u["host"]}:".($u["port"] ?? 9200);')"
for i in $(seq 1 60); do curl -sf "$SEARCH_URL" >/dev/null && break; sleep 2; done

step "Pimcore install"
PIMCORE_ADMIN_USER=admin PIMCORE_ADMIN_PASSWORD=admin \
  vendor/bin/pimcore-install --install-profile='App\Installer\SkeletonProfile' --skip-validation --no-interaction
php bin/console pimcore:bundle:install JobRunnerBundle --no-interaction
