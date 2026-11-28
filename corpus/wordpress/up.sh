#!/bin/bash
# Baut das Image wp-corpus und startet wp-db und wp-app
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"
REPO="$(cd "$DIR/../.." && pwd)"
cd "$DIR"

if [ ! -f corpus.env ]; then
	echo "corpus.env fehlt, kopiere corpus.env.example (lokale Dummy-Werte)"
	cp corpus.env.example corpus.env
fi
set -a; . ./versions.env; . ./corpus.env; set +a

echo "Baue Image wp-corpus..."
container build -t wp-corpus --build-arg "WPCLI_VERSION=$WPCLI_VERSION" "$DIR"
container image ls | grep wp-corpus || true

mkdir -p "$DIR/build"
container volume create wp-db-data >/dev/null 2>&1 || true

# Datenbank
if ! container ls -a | awk '{print $1}' | grep -qx wp-db; then
	container run -d --name wp-db \
		--volume wp-db-data:/var/lib/mysql \
		--env "MARIADB_ROOT_PASSWORD=$DB_ROOT_PASSWORD" \
		--env "MARIADB_DATABASE=$DB_NAME" \
		--env "MARIADB_USER=$DB_USER" \
		--env "MARIADB_PASSWORD=$DB_PASSWORD" \
		"$MARIADB_IMAGE"
else
	container start wp-db >/dev/null 2>&1 || true
fi

ip_of() {
	container inspect "$1" | php -r '$j=json_decode(stream_get_contents(STDIN),TRUE);echo @explode("/",@$j[0]["status"]["networks"][0]["ipv4Address"])[0];'
}
DB_IP=""
for i in $(seq 1 30); do
	DB_IP="$(ip_of wp-db 2>/dev/null || true)"
	[ -n "$DB_IP" ] && break
	sleep 1
done
[ -n "$DB_IP" ] || { echo "Keine IP fuer wp-db" >&2; exit 1; }
echo "wp-db: $DB_IP"

# App (immer neu, damit DB-Adresse und Image aktuell sind)
container stop wp-app >/dev/null 2>&1 || true
container rm wp-app >/dev/null 2>&1 || true
container run -d --name wp-app \
	--publish 127.0.0.1:8082:80 \
	--volume "$REPO:/var/www/project" \
	--env "WORDPRESS_DB_HOST=$DB_IP" \
	--env "WORDPRESS_DB_NAME=$DB_NAME" \
	--env "WORDPRESS_DB_USER=$DB_USER" \
	--env "WORDPRESS_DB_PASSWORD=$DB_PASSWORD" \
	--env "WORDPRESS_DB_ROOT_PASSWORD=$DB_ROOT_PASSWORD" \
	--env "WP_ADMIN_USER=$WP_ADMIN_USER" \
	--env "WP_ADMIN_PASSWORD=$WP_ADMIN_PASSWORD" \
	wp-corpus

# DB-Adresse in bestehender wp-config.php nachziehen
sleep 2
if [ -f "$DIR/site/wp-config.php" ]; then
	container exec wp-app wp --allow-root --path=/var/www/project/corpus/wordpress/site config set DB_HOST "$DB_IP" >/dev/null
fi
container ls | grep -E "wp-(db|app)"
