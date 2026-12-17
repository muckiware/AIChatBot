#!/usr/bin/env bash
#
# AiChatPlugin — Shopware integration test harness.
#
# Provisions an isolated, installed Shopware (shopware/production checkout at
# a supported tag) against MySQL 8.0/8.4, copies this plugin checkout under
# custom/plugins/ (resolved through shopware/production's path repository),
# runs composer install, system:install, plugin:refresh, plugin:install
# --activate and finally PHPUnit from the Shopware root with this plugin's
# phpunit configuration.
#
# Contract — keep these values identical between this script, tests/bootstrap.php
# and the CI workflow (.github/workflows/php-tests.yml):
#   TEST_DATABASE_URL        database for the integration kernel, e.g.
#                             mysql://user:password@host:port/database
#   AICHAT_TEST_WORKSPACE     working directory for the checkouts
#                             (default /tmp/aichat-integration)
#   AICHAT_TEST_PLUGIN_VERSION  version of the harness copy (default 0.1.0;
#                             the source composer.json ships no version field)
#   AICHAT_TEST_DDEV_PROJECT  DDEV project name on the Mac (default sw67); the
#                             web container ddev-<project>-web runs the inner phase
#
# Usage:
#   tests/Integration/run-shopware.sh --shopware v6.6.10.32 --mysql 8.0
#   tests/Integration/run-shopware.sh --shopware v6.7.17.0 --mysql 8.4
#
# Execution environments:
#   * native: php + composer on PATH (CI runner) → inner phase runs locally
#   * mac:    php lives in the DDEV web container of the given project, reached
#             through docker exec (the local ddev CLI may be older than the
#             project); the database is started via docker on the host and is
#             reachable from the container through host.docker.internal

set -euo pipefail

readonly DEFAULT_SHOPWARE_TAG="v6.7.17.0"
readonly DEFAULT_MYSQL_VERSION="8.4"
readonly DEFAULT_WORKSPACE="/tmp/aichat-integration"
readonly MYSQL_PORT_80="3390"
readonly MYSQL_PORT_84="3394"
readonly MYSQL_ROOT_PASSWORD="root"
readonly PLUGIN_COMPOSER_NAME="muckiware/aichatbot"
readonly PLUGIN_CLASS_NAME="AiChatPlugin"

log() { printf '\033[1;36m[aichat-harness]\033[0m %s\n' "$*"; }
die() { printf '\033[1;31m[aichat-harness] ERROR:\033[0m %s\n' "$*" >&2; exit 1; }

SHOPWARE_TAG="${AICHAT_TEST_SHOPWARE:-$DEFAULT_SHOPWARE_TAG}"
MYSQL_VERSION="${AICHAT_TEST_MYSQL:-$DEFAULT_MYSQL_VERSION}"
WORKSPACE="${AICHAT_TEST_WORKSPACE:-$DEFAULT_WORKSPACE}"
DDEV_PROJECT="${AICHAT_TEST_DDEV_PROJECT:-sw67}"
INNER=0
FRESH=0

while [ $# -gt 0 ]; do
    case "$1" in
        --shopware) SHOPWARE_TAG="$2"; shift 2 ;;
        --mysql) MYSQL_VERSION="$2"; shift 2 ;;
        --inner) INNER=1; shift ;;
        --fresh) FRESH=1; shift ;;
        -h|--help) sed -n '2,36p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) die "unknown argument: $1 (see --help)" ;;
    esac
done

# ---------------------------------------------------------------------------
# inner phase — expects php, composer, git on PATH and TEST_DATABASE_URL set
# ---------------------------------------------------------------------------
run_inner() {
    [ -n "${TEST_DATABASE_URL:-}" ] || die "--inner requires TEST_DATABASE_URL"

    command -v php >/dev/null 2>&1 || die "php is not available in the inner phase"
    command -v composer >/dev/null 2>&1 || die "composer is not available in the inner phase"
    command -v git >/dev/null 2>&1 || die "git is not available in the inner phase"

    local plugin_src shop_dir plugin_dir
    plugin_src="$(cd "$(dirname "$0")/../.." && pwd)"
    grep -q "$PLUGIN_COMPOSER_NAME" "$plugin_src/composer.json" 2>/dev/null \
        || die "plugin composer.json not found at $plugin_src — wrong checkout?"

    shop_dir="$WORKSPACE/shop-$SHOPWARE_TAG"
    plugin_dir="$shop_dir/custom/plugins/$PLUGIN_CLASS_NAME"

    if [ "$FRESH" = "1" ]; then
        rm -rf "$shop_dir"
    fi

    log "workspace: $shop_dir"
    log "shopware:  $SHOPWARE_TAG, mysql: $MYSQL_VERSION"

    # 1) shopware/production checkout (cached across runs)
    if [ ! -f "$shop_dir/composer.json" ]; then
        rm -rf "$shop_dir"
        log "cloning shopware/production@$SHOPWARE_TAG"
        git clone --depth 1 --branch "$SHOPWARE_TAG" https://github.com/shopware/production.git "$shop_dir"
    fi
    mkdir -p "$shop_dir/custom/plugins"

    # 2) fresh copy of this plugin checkout (never stale, no git metadata)
    rm -rf "$plugin_dir"
    mkdir -p "$plugin_dir"
    (
        cd "$plugin_src"
        tar cf - \
            --exclude='*.git' \
            --exclude='./.github' \
            --exclude='*.phpunit.result.cache' \
            --exclude='*.DS_Store' \
            --exclude='./var' \
            --exclude='./vendor' \
            --exclude='./spike' \
            .
    ) | tar xf - -C "$plugin_dir"
    # The source composer.json carries no version: pin the version of the copy.
    composer config --working-dir="$plugin_dir" version "${AICHAT_TEST_PLUGIN_VERSION:-0.1.0}" >/dev/null

    # 3) shopware root dependencies
    cd "$shop_dir"
    if [ "$FRESH" = "1" ] || [ ! -d vendor/shopware ] || [ ! -f composer.lock ]; then
        log "composer install (shopware root)"
        # Identical to the CI workflow: Composer refuses versions affected by security
        # advisories; the pinned Shopware tags are tested regardless (CI-only).
        composer config --json policy.advisories.ignore '["twig/twig", "shopware/core", "shopware/storefront", "shopware/administration", "shopware/elasticsearch"]'
        composer install --no-dev --no-interaction --no-progress
    fi

    # 4) plugin through the composer graph (custom/plugins/* path repository)
    log "composer require $PLUGIN_COMPOSER_NAME"
    composer require "$PLUGIN_COMPOSER_NAME:*" --no-interaction --no-scripts --no-progress
    composer show "$PLUGIN_COMPOSER_NAME" --path | grep -q "custom/plugins/$PLUGIN_CLASS_NAME" \
        || die "$PLUGIN_COMPOSER_NAME is not installed from custom/plugins/$PLUGIN_CLASS_NAME"

    log "composer require --dev phpunit/phpstan/browser-kit"
    composer require --dev phpunit/phpunit:^11.5 phpstan/phpstan symfony/browser-kit \
        --no-interaction --no-scripts --no-progress

    # 5) fresh database (drop + create) and .env
    log "recreating database from TEST_DATABASE_URL"
    php -r '
        $url = parse_url(getenv("TEST_DATABASE_URL"));
        if (!is_array($url) || ($url["scheme"] ?? "") !== "mysql") {
            fwrite(STDERR, "TEST_DATABASE_URL must be a mysql:// URL\n");
            exit(1);
        }
        $pdo = new PDO(
            sprintf("mysql:host=%s;port=%d", $url["host"], $url["port"] ?? 3306),
            $url["user"] ?? null,
            $url["pass"] ?? null,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $database = ltrim($url["path"] ?? "", "/");
        $safe = str_replace("`", "``", $database);
        $pdo->exec("DROP DATABASE IF EXISTS `" . $safe . "`");
        $pdo->exec("CREATE DATABASE `" . $safe . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        echo "database " . $database . " recreated\n";
    '
    printf 'APP_ENV=dev\nAPP_URL=http://localhost\nAPP_SECRET=%s\nDATABASE_URL=%s\n' \
        "$(php -r 'echo bin2hex(random_bytes(16));')" \
        "$TEST_DATABASE_URL" > .env

    # 6) install shopware + plugin
    log "system:install --basic-setup --force"
    bin/console system:install --basic-setup --force

    log "plugin:refresh"
    bin/console plugin:refresh

    log "plugin:install --activate $PLUGIN_CLASS_NAME"
    bin/console plugin:install --activate "$PLUGIN_CLASS_NAME"

    # 7) PHPUnit from the shopware root with the plugin configuration
    log "phpunit (unit + integration) from the shopware root"
    export TEST_DATABASE_URL
    vendor/bin/phpunit --configuration="$plugin_dir/phpunit.xml.dist" --no-progress

    log "GREEN: shopware $SHOPWARE_TAG / mysql $MYSQL_VERSION"
}

# ---------------------------------------------------------------------------
# outer phase — provision MySQL, then run the inner phase where php lives
# ---------------------------------------------------------------------------
MYSQL_STARTED=0
MYSQL_CONTAINER=""

cleanup_mysql_container() {
    if [ "${MYSQL_STARTED:-0}" = "1" ] && [ "${AICHAT_TEST_KEEP_MYSQL:-0}" != "1" ]; then
        log "stopping mysql container $MYSQL_CONTAINER"
        docker stop "$MYSQL_CONTAINER" >/dev/null 2>&1 || true
    fi
}

run_outer() {
    local mysql_port db_name web_container
    case "$MYSQL_VERSION" in
        8.0) mysql_port="$MYSQL_PORT_80" ;;
        8.4) mysql_port="$MYSQL_PORT_84" ;;
        *) die "unsupported --mysql version: $MYSQL_VERSION (supported: 8.0, 8.4)" ;;
    esac

    db_name="aichat_$(printf '%s_%s' "$MYSQL_VERSION" "$SHOPWARE_TAG" | tr -c 'a-zA-Z0-9' '_' | tr -s '_' | sed 's/^_*//;s/_*$//')"
    MYSQL_CONTAINER="aichat-int-mysql-$MYSQL_VERSION"

    if [ -z "${TEST_DATABASE_URL:-}" ]; then
        command -v docker >/dev/null 2>&1 \
            || die "docker is required to start MySQL $MYSQL_VERSION (or provide TEST_DATABASE_URL)"

        log "starting mysql:$MYSQL_VERSION container on 127.0.0.1:$mysql_port"
        docker rm -f "$MYSQL_CONTAINER" >/dev/null 2>&1 || true
        docker run -d --name "$MYSQL_CONTAINER" \
            -p "127.0.0.1:$mysql_port:3306" \
            -e "MYSQL_ROOT_PASSWORD=$MYSQL_ROOT_PASSWORD" \
            "mysql:$MYSQL_VERSION" >/dev/null

        log "waiting for mysql:$MYSQL_VERSION to accept connections"
        local tries=0
        until docker exec "$MYSQL_CONTAINER" mysqladmin ping -uroot "-p$MYSQL_ROOT_PASSWORD" --silent >/dev/null 2>&1; do
            tries=$((tries + 1))
            if [ "$tries" -gt 90 ]; then
                docker rm -f "$MYSQL_CONTAINER" >/dev/null 2>&1 || true
                die "mysql:$MYSQL_VERSION did not become ready within 180s"
            fi
            sleep 2
        done
        MYSQL_STARTED=1
    fi

    trap cleanup_mysql_container EXIT

    local extra_flags=""
    [ "$FRESH" = "1" ] && extra_flags="--fresh"

    web_container="ddev-$DDEV_PROJECT-web"
    if docker ps --format '{{.Names}}' 2>/dev/null | grep -qx "$web_container"; then
        # Mac: php lives in the DDEV web container, reached through docker exec.
        local container_plugin_dir="${AICHAT_TEST_CONTAINER_PLUGIN_DIR:-/var/www/html/custom/static-plugins/$PLUGIN_CLASS_NAME}"

        docker exec "$web_container" test -f "$container_plugin_dir/composer.json" \
            || die "plugin checkout is not visible in $web_container at $container_plugin_dir"
        docker exec "$web_container" grep -q "$PLUGIN_COMPOSER_NAME" "$container_plugin_dir/composer.json" \
            || die "$web_container sees stale plugin files at $container_plugin_dir"

        export TEST_DATABASE_URL="mysql://root:${MYSQL_ROOT_PASSWORD}@host.docker.internal:${mysql_port}/${db_name}"
        log "execution mode: docker exec ($web_container:$container_plugin_dir) — database host.docker.internal:$mysql_port"

        docker exec -w /var/www/html "$web_container" sh -c "cd '$container_plugin_dir' \
            && TEST_DATABASE_URL='$TEST_DATABASE_URL' \
               WORKSPACE='$WORKSPACE' \
               ./tests/Integration/run-shopware.sh --inner --shopware '$SHOPWARE_TAG' --mysql '$MYSQL_VERSION' $extra_flags"
    elif command -v php >/dev/null 2>&1 && command -v composer >/dev/null 2>&1; then
        # native mode (CI runner): the DB runs on 127.0.0.1.
        if [ -z "${TEST_DATABASE_URL:-}" ]; then
            export TEST_DATABASE_URL="mysql://root:${MYSQL_ROOT_PASSWORD}@127.0.0.1:${mysql_port}/${db_name}"
        fi
        log "execution mode: native"
        "$0" --inner --shopware "$SHOPWARE_TAG" --mysql "$MYSQL_VERSION" $extra_flags
    else
        die "need php+composer on PATH (native/CI) or a running DDEV web container (Mac); alternatively provide TEST_DATABASE_URL"
    fi
}

if [ "$INNER" = "1" ]; then
    run_inner
else
    run_outer
fi
