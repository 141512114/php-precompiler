#!/bin/bash
# Setzt die Datenbank auf db/baseline.sql zurück und leert das PHP-Fehlerlog.
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"
container exec wp-app bash -c '
set -e
BASE=/var/www/project/corpus/wordpress
mariadb -h "$WORDPRESS_DB_HOST" -u root -p"$WORDPRESS_DB_ROOT_PASSWORD" \
	-e "DROP DATABASE IF EXISTS \`$WORDPRESS_DB_NAME\`; CREATE DATABASE \`$WORDPRESS_DB_NAME\`"
mariadb -h "$WORDPRESS_DB_HOST" -u root -p"$WORDPRESS_DB_ROOT_PASSWORD" "$WORDPRESS_DB_NAME" < "$BASE/db/baseline.sql"
: > "$BASE/build/php-error.log"
'
echo "Datenbank zurückgesetzt, Fehlerlog geleert."
