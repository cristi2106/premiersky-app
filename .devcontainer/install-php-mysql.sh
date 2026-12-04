#!/usr/bin/env bash
# Installs PHP's MySQL/MariaDB driver (pdo_mysql) and the MariaDB command-line
# client. Run by devcontainer.json (postCreateCommand) after every Codespace
# rebuild, since a rebuild starts from a fresh image. Safe to run by hand.
#
# php8.4-mysql comes from the ondrej/php PPA, which is sometimes briefly
# unavailable (HTTP 503), so this retries for a few minutes.
#
# In Nov 2026 the PPA renamed its Release Label to "PPA for PHP (deprecated)".
# apt refuses such a change by default, keeps its stale package index, and the
# install then 404s on a .deb the PPA no longer serves. Accepting the Label
# change (only the Label, nothing else) fixes it. The install may also bring
# the other php8.4-* packages up to the same patch release.
set -uo pipefail

if php -m 2>/dev/null | grep -qi '^pdo_mysql$' && command -v mariadb >/dev/null; then
    echo "install-php-mysql: pdo_mysql and mariadb client already installed"
    exit 0
fi

PHP_MINOR=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')

LOG=$(mktemp)
for attempt in 1 2 3 4 5 6; do
    sudo apt-get update -qq --allow-releaseinfo-change-label >"$LOG" 2>&1 || true
    if sudo apt-get install -y -qq "php${PHP_MINOR}-mysql" mariadb-client >>"$LOG" 2>&1; then
        echo "install-php-mysql: installed php${PHP_MINOR}-mysql and mariadb-client"
        exit 0
    fi
    echo "install-php-mysql: attempt $attempt failed:" >&2
    grep -E '^(E|W|Err):' "$LOG" | tail -5 | sed 's/^/    /' >&2
    [ "$attempt" -lt 6 ] && { echo "install-php-mysql: retrying in 30s..." >&2; sleep 30; }
done

echo "install-php-mysql: could not install php${PHP_MINOR}-mysql; see README (MySQL in the Codespace)." >&2
exit 1
