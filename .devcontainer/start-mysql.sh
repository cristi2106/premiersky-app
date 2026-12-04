#!/usr/bin/env bash
# Starts the development database (MariaDB 10.6, same major version as
# production on Hostico) in Docker. Run automatically on every Codespace
# start by devcontainer.json (postStartCommand); safe to run by hand.
#
# - Data lives in /workspaces/.premiersky-mysql: /workspaces survives
#   Codespace rebuilds, Docker volumes don't.
# - Credentials come from my-app/.env (DB_DATABASE, DB_USERNAME,
#   DB_PASSWORD, DB_ROOT_PASSWORD), never from git. The database and user
#   are created on the very first start only.
# - A separate test database, ${DB_DATABASE}_testing, is created (if missing)
#   on every start and granted to the same user. phpunit.xml points the tests
#   at it, so RefreshDatabase never touches the real data.
# - Listens on 127.0.0.1:3306 only.
set -euo pipefail

NAME=premiersky-mysql
IMAGE=mariadb:10.6
DATA_DIR=/workspaces/.premiersky-mysql
ENV_FILE="$(cd "$(dirname "$0")/.." && pwd)/my-app/.env"

env_value() { grep -E "^$1=" "$ENV_FILE" | tail -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'; }

if [ ! -f "$ENV_FILE" ]; then
    echo "start-mysql: $ENV_FILE not found; copy my-app/.env.example to my-app/.env and fill in DB_* first." >&2
    exit 1
fi

DB_DATABASE=$(env_value DB_DATABASE)
DB_USERNAME=$(env_value DB_USERNAME)
DB_PASSWORD=$(env_value DB_PASSWORD)
DB_ROOT_PASSWORD=$(env_value DB_ROOT_PASSWORD)
for v in DB_DATABASE DB_USERNAME DB_PASSWORD DB_ROOT_PASSWORD; do
    if [ -z "${!v}" ]; then echo "start-mysql: $v is empty in my-app/.env" >&2; exit 1; fi
done

# Docker can take a few seconds to come up after a Codespace start.
for _ in $(seq 1 30); do docker info >/dev/null 2>&1 && break; sleep 2; done
docker info >/dev/null 2>&1 || { echo "start-mysql: Docker is not running." >&2; exit 1; }

mkdir -p "$DATA_DIR"

if docker container inspect "$NAME" >/dev/null 2>&1; then
    docker start "$NAME" >/dev/null
else
    docker run -d --name "$NAME" \
        --restart unless-stopped \
        -p 127.0.0.1:3306:3306 \
        -v "$DATA_DIR":/var/lib/mysql \
        -e MARIADB_ROOT_PASSWORD="$DB_ROOT_PASSWORD" \
        -e MARIADB_DATABASE="$DB_DATABASE" \
        -e MARIADB_USER="$DB_USERNAME" \
        -e MARIADB_PASSWORD="$DB_PASSWORD" \
        "$IMAGE" \
        --character-set-server=utf8mb4 \
        --collation-server=utf8mb4_unicode_ci >/dev/null
fi

# Wait until it accepts connections (first start initialises the data dir).
for _ in $(seq 1 60); do
    if docker exec "$NAME" mariadb-admin ping -uroot -p"$DB_ROOT_PASSWORD" --silent >/dev/null 2>&1; then
        TEST_DB="${DB_DATABASE}_testing"
        docker exec -i "$NAME" mariadb -uroot -p"$DB_ROOT_PASSWORD" <<SQL
CREATE DATABASE IF NOT EXISTS \`$TEST_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON \`$TEST_DB\`.* TO '$DB_USERNAME'@'%';
SQL
        echo "start-mysql: $NAME ($IMAGE) is ready on 127.0.0.1:3306 (test database: $TEST_DB)"
        exit 0
    fi
    sleep 2
done

echo "start-mysql: $NAME did not become ready; see: docker logs $NAME" >&2
exit 1
