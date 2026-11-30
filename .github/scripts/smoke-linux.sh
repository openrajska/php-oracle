#!/bin/sh
# Runs inside an official php:8.4 image: installs the Extension with PIE and
# Core with Composer from Packagist, as a user does, and runs a query through
# them against ORACLE_CONNECT_STRING. Needs TS, EXTENSION_VERSION,
# CORE_VERSION, ORACLE_USER and ORACLE_PASSWORD, and COMPOSER_AUTH with a
# GitHub token for PIE's release lookups.
set -eu

scripts=$(cd "$(dirname "$0")" && pwd)

if command -v apt-get > /dev/null; then
  apt-get update -qq > /dev/null
  apt-get install -y -qq unzip > /dev/null
fi

"$scripts/smoke-extension.sh" "openrajska/php-oracledb-ext:$EXTENSION_VERSION" oracledb

curl -fsSL -o /usr/local/bin/composer https://getcomposer.org/download/latest-stable/composer.phar
chmod +x /usr/local/bin/composer
export COMPOSER_ALLOW_SUPERUSER=1

mkdir /smoke-app
cd /smoke-app
composer init -n --name smoke/app --stability stable
composer require -n --no-progress "openrajska/php-oracledb:$CORE_VERSION"

php "$scripts/smoke-query.php"
