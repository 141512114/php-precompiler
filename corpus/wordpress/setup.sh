#!/bin/bash
# Richtet den WordPress-Korpus ein. Läuft im Container wp-app, idempotent:
#   container exec wp-app bash /var/www/project/corpus/wordpress/setup.sh
set -e

BASE=/var/www/project/corpus/wordpress
SITE=$BASE/site
BUILD=$BASE/build
. "$BASE/versions.env"

SITE_URL="http://127.0.0.1:8082"

wpc() {
	php -d display_errors=stderr -d memory_limit=512M /usr/local/bin/wp --allow-root --path="$SITE" "$@"
}

# Option setzen; manche Optionen melden bei gleichem Wert einen Fehler
setopt() { # name wert [--format=json]
	local name="$1" value="$2"
	shift 2
	wpc option update "$name" "$value" "$@" >/dev/null 2>&1 && return 0
	[ "$(wpc option get "$name" --format=json 2>/dev/null)" = "$(printf '%s' "$value" | php -r '$v=stream_get_contents(STDIN);$d=json_decode($v);echo json_encode($d===NULL?$v:$d);' 2>/dev/null)" ] || \
		[ "$(wpc option get "$name" 2>/dev/null)" = "$value" ] || { echo "Option $name nicht gesetzt" >&2; return 1; }
}

mkdir -p "$SITE" "$BUILD" "$BASE/db"
touch "$BUILD/php-error.log"
chmod 666 "$BUILD/php-error.log"

# Datenbank abwarten
echo "Warte auf Datenbank..."
for i in $(seq 1 60); do
	if mariadb -h "$WORDPRESS_DB_HOST" -u "$WORDPRESS_DB_USER" -p"$WORDPRESS_DB_PASSWORD" -e 'SELECT 1' "$WORDPRESS_DB_NAME" >/dev/null 2>&1; then
		break
	fi
	sleep 1
done

# 1. WordPress laden
if [ ! -f "$SITE/wp-load.php" ]; then
	echo "Lade WordPress $WP_VERSION..."
	wpc core download --version="$WP_VERSION" --locale=en_US --force
fi

# 2. wp-config.php (zunächst ohne Sperr-Konstanten, sonst scheitern die Downloads)
if [ ! -f "$SITE/wp-config.php" ]; then
	wpc config create --dbname="$WORDPRESS_DB_NAME" --dbuser="$WORDPRESS_DB_USER" \
		--dbpass="$WORDPRESS_DB_PASSWORD" --dbhost="$WORDPRESS_DB_HOST" --skip-check
fi
wpc config set DB_HOST "$WORDPRESS_DB_HOST"

# 3. Installieren
FRESH=0
if ! wpc core is-installed 2>/dev/null; then
	FRESH=1
	echo "Installiere WordPress..."
	wpc core install --url="$SITE_URL" --title="Korpus" \
		--admin_user="$WP_ADMIN_USER" --admin_password="$WP_ADMIN_PASSWORD" \
		--admin_email="admin@example.test" --skip-email
fi
setopt blogdescription "Fester Korpus für Preload-Tests" >/dev/null
setopt timezone_string "Europe/Berlin" >/dev/null

# 4. Plugins, Theme, Importer in fester Version (vor den Sperr-Konstanten)
install_plugin() { # slug version
	if ! wpc plugin is-installed "$1" 2>/dev/null; then
		echo "Installiere Plugin $1 $2..."
		wpc plugin install "$1" --version="$2"
	fi
}
install_plugin woocommerce "$WOOCOMMERCE_VERSION"
install_plugin wordpress-seo "$YOAST_VERSION"
install_plugin contact-form-7 "$CF7_VERSION"
install_plugin wordpress-importer "$IMPORTER_VERSION"
if ! wpc theme is-installed storefront 2>/dev/null; then
	echo "Installiere Theme storefront $STOREFRONT_VERSION..."
	wpc theme install storefront --version="$STOREFRONT_VERSION"
fi

for p in woocommerce wordpress-seo contact-form-7; do
	wpc plugin is-active "$p" 2>/dev/null || wpc plugin activate "$p"
done
wpc theme is-active storefront 2>/dev/null || wpc theme activate storefront

# 5. Stabilisierende Konstanten, erst jetzt
wpc config set DISABLE_WP_CRON true --raw
wpc config set WP_HTTP_BLOCK_EXTERNAL true --raw
wpc config set AUTOMATIC_UPDATER_DISABLED true --raw
wpc config set WP_DEBUG true --raw
wpc config set WP_DEBUG_DISPLAY false --raw
wpc config set WP_DEBUG_LOG "$BUILD/php-error.log"

# 6. WooCommerce: Einrichtungsassistent überspringen, feste Shop-Daten
setopt woocommerce_onboarding_profile '{"skipped":true}' --format=json >/dev/null
setopt woocommerce_task_list_hidden yes >/dev/null
setopt woocommerce_allow_tracking no >/dev/null
setopt woocommerce_show_marketplace_suggestions no >/dev/null
setopt woocommerce_store_address "Musterstraße 1" >/dev/null
setopt woocommerce_store_address_2 "" >/dev/null
setopt woocommerce_store_city "Berlin" >/dev/null
setopt woocommerce_store_postcode "10115" >/dev/null
setopt woocommerce_default_country "DE:BE" >/dev/null
setopt woocommerce_currency "EUR" >/dev/null
setopt woocommerce_coming_soon no >/dev/null
setopt woocommerce_store_pages_only no >/dev/null
if [ -z "$(wpc post list --post_type=page --name=cart --format=ids)" ]; then
	wpc wc tool run install_pages --user="$WP_ADMIN_USER"
fi

# 7. Inhalte importieren, ohne Anhänge (kein Netzzugriff)
import_file() { # datei
	wpc plugin activate wordpress-importer
	wpc import "$1" --authors=skip --skip=attachment --user="$WP_ADMIN_USER"
	wpc plugin deactivate wordpress-importer
}
if [ "$(wpc post list --post_type=product --format=count)" = "0" ]; then
	echo "Importiere WooCommerce-Beispielprodukte..."
	import_file "$SITE/wp-content/plugins/woocommerce/sample-data/sample_products.xml"
fi
if [ -z "$(wpc post list --post_type=post --name=kaffee-richtig-zubereiten --format=ids)" ]; then
	echo "Importiere Blog-Inhalte..."
	import_file "$BASE/content/blog.xml"
fi

# 8. Startseite, Blog-Seite, Kontaktseite
make_page() { # slug titel inhalt
	if [ -z "$(wpc post list --post_type=page --name="$1" --post_status=publish --format=ids)" ]; then
		wpc post create --post_type=page --post_status=publish --post_name="$1" \
			--post_title="$2" --post_content="$3" --post_author=1 \
			--post_date="2026-01-01 12:10:00" --porcelain
	fi
}
make_page startseite "Startseite" "Willkommen im Korpus." >/dev/null
make_page blog "Blog" "" >/dev/null
CF7_ID="$(wpc post list --post_type=wpcf7_contact_form --orderby=ID --order=ASC --field=ID | head -1)"
make_page kontakt "Kontakt" "[contact-form-7 id=\"$CF7_ID\"]" >/dev/null
setopt show_on_front page >/dev/null
setopt page_on_front "$(wpc post list --post_type=page --name=startseite --field=ID)" >/dev/null
setopt page_for_posts "$(wpc post list --post_type=page --name=blog --field=ID)" >/dev/null

# 9. Permalinks
wpc rewrite structure '/%postname%/' >/dev/null
wpc rewrite flush >/dev/null

# 10. Rechte für den FPM-Benutzer (Uploads, Logs von WooCommerce)
mkdir -p "$SITE/wp-content/uploads"
chown -R www-data:www-data "$SITE/wp-content" 2>/dev/null || chmod -R a+rwX "$SITE/wp-content"

# 11. Zeitabhängigen Zustand vor dem Dump entfernen
#     (Reihenfolge wichtig: nach dem letzten wp-Aufruf, der Transients neu anlegen könnte)
cleanup_for_dump() {
	echo "Räume zeitabhängigen Zustand auf..."
	# fällige Action-Scheduler-Aktionen ausführen, bis keine mehr fällig ist
	for i in 1 2 3 4 5; do
		wpc action-scheduler run --force >/dev/null 2>&1 || true
		due="$(wpc db query "SELECT COUNT(*) FROM wp_actionscheduler_actions WHERE status='pending' AND scheduled_date_gmt <= UTC_TIMESTAMP()" --skip-column-names 2>/dev/null)" || { echo "Abfrage fälliger Aktionen fehlgeschlagen" >&2; exit 1; }
		[ "$due" = "0" ] && break
	done
	if [ "$due" != "0" ]; then
		echo "Fällige Aktionen nicht ausführbar, lösche $due Stück" >&2
		wpc db query "DELETE FROM wp_actionscheduler_actions WHERE status='pending' AND scheduled_date_gmt <= UTC_TIMESTAMP()"
	fi
	# Sitzungen und Transients (letzter wp-Aufruf, danach nur noch SQL)
	wpc db query "TRUNCATE TABLE wp_woocommerce_sessions"
	wpc db query "DELETE FROM wp_options WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'"
}

# 12. DB-Dump (nur beim ersten Lauf oder mit FORCE_DUMP=1)
if [ "$FRESH" = 1 ] || [ ! -f "$BASE/db/baseline.sql" ] || [ "${FORCE_DUMP:-0}" = 1 ]; then
	cleanup_for_dump
	echo "Schreibe db/baseline.sql..."
	mariadb-dump -h "$WORDPRESS_DB_HOST" -u root -p"$WORDPRESS_DB_ROOT_PASSWORD" \
		--single-transaction --skip-dump-date --skip-comments "$WORDPRESS_DB_NAME" > "$BASE/db/baseline.sql"
	ls -l "$BASE/db/baseline.sql"
fi
echo "Setup fertig."
