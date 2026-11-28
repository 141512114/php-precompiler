#!/bin/bash
# End-to-End-Prüfung des Preload-Generators am WordPress-Korpus (läuft auf dem Mac, steuert per `container exec`).
# Ablauf: Aufwärmen mit Sonde -> Preload erzeugen -> Lauf A (ohne) -> Lauf B (mit) -> Vergleich.
# Exit 0 nur, wenn Ausgaben und PHP-Log von A und B identisch sind.
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"
BUILD="$DIR/build"
CBASE=/var/www/project/corpus/wordpress
URL=http://127.0.0.1:8082
CONF=/usr/local/etc/php-fpm.d/www.conf
INI=/usr/local/etc/php/conf.d/preload.ini

fpm_reload() {
	container exec wp-app bash -c 'kill -USR2 $(cat /run/php-fpm.pid)'
	sleep 3
	for i in $(seq 1 30); do
		if curl -s -o /dev/null --max-time 20 "$URL/"; then return 0; fi
		sleep 1
	done
	echo "FPM antwortet nach dem Reload nicht." >&2
	exit 1
}

preload_off() {
	container exec wp-app rm -f "$INI"
}

probe_off() {
	# Pool-Konfiguration aus der Sicherung wiederherstellen (falls vorhanden)
	container exec wp-app bash -c "[ ! -f $CONF.e2e-orig ] || { cp $CONF.e2e-orig $CONF && rm $CONF.e2e-orig; }"
}

# Am Ende (auch bei Abbruch) Sonde und Preload nicht liegen lassen: ini entfernen und FPM neu laden
cleanup() {
	probe_off >/dev/null 2>&1 || true
	preload_off >/dev/null 2>&1 || true
	container exec wp-app bash -c 'kill -USR2 $(cat /run/php-fpm.pid)' >/dev/null 2>&1 || true
}
trap cleanup EXIT

rm -rf "$BUILD/recordings" "$BUILD/out-warm" "$BUILD/out-a" "$BUILD/out-b" "$BUILD/preload.php" "$BUILD/preload-report.json"
mkdir -p "$BUILD/recordings"
chmod 777 "$BUILD/recordings"

echo "== 1. Zurücksetzen, Preload aus"
bash "$DIR/reset.sh"
preload_off
fpm_reload

echo "== 2. Aufwärmen mit Sonde (3 Durchläufe)"
container exec wp-app bash -c "cp $CONF $CONF.e2e-orig && cat >> $CONF <<'POOL'
env[PHPPC_RECORD_DIR] = $CBASE/build/recordings
php_admin_value[auto_prepend_file] = /var/www/project/bin/preload-recorder.php
POOL"
fpm_reload
php "$DIR/drive.php" "$URL" "$BUILD/out-warm" --repeat=3 --normalize="$DIR/normalize.json" > /dev/null
probe_off
fpm_reload
echo "Aufzeichnungen: $(ls "$BUILD/recordings" | wc -l) Dateien"

echo "== 3. Preload erzeugen"
container exec wp-app php /var/www/project/bin/phppc preload "$CBASE/build/recordings" "$CBASE/build/preload.php" \
	--report="$CBASE/build/preload-report.json" --bootstrap="$CBASE/site/wp-load.php" --preload-user=www-data

echo "== 4. Lauf A (ohne Preload)"
bash "$DIR/reset.sh" > /dev/null
preload_off
fpm_reload
php "$DIR/drive.php" "$URL" "$BUILD/out-a" --normalize="$DIR/normalize.json" > /dev/null
cp "$BUILD/php-error.log" "$BUILD/log-a.txt"

echo "== 5. Lauf B (mit Preload)"
bash "$DIR/reset.sh" > /dev/null
container exec wp-app cp /usr/local/etc/php/preload.ini.disabled "$INI"
fpm_reload
# Meldungen des Preload-Starts (vor dem ersten Request) getrennt sichern
cp "$BUILD/php-error.log" "$BUILD/log-b-start.txt"
php "$DIR/drive.php" "$URL" "$BUILD/out-b" --normalize="$DIR/normalize.json" > /dev/null
cp "$BUILD/php-error.log" "$BUILD/log-b.txt"

echo "== 6. Vergleich"
php -r '
$r = json_decode( file_get_contents( $argv[1] ), TRUE );
foreach ( [ "requests", "recorded", "preloaded", "ratio" ] as $k ) {
	if ( isset( $r[ $k ] ) ) { echo "  $k: " . ( is_array( $r[ $k ] ) ? json_encode( $r[ $k ] ) : $r[ $k ] ) . "\n"; }
}
' "$BUILD/preload-report.json"

STATUS=0
if ! diff -rq -x '*.raw.html' "$BUILD/out-a" "$BUILD/out-b" > "$BUILD/diff.txt"; then
	echo "Abweichungen in den Antworten:"
	cat "$BUILD/diff.txt"
	STATUS=1
fi
if ! diff "$BUILD/log-a.txt" "$BUILD/log-b.txt" > "$BUILD/log-diff.txt"; then
	echo "Abweichungen im PHP-Log:"
	cat "$BUILD/log-diff.txt"
	STATUS=1
fi
echo "Davon beim Preload-Start (vor dem ersten Request): $(wc -l < "$BUILD/log-b-start.txt" | tr -d ' ') Zeilen, Request-Phase: $(( $(wc -l < "$BUILD/log-b.txt") - $(wc -l < "$BUILD/log-b-start.txt") )) Zeilen"
[ "$STATUS" -eq 0 ] && echo "Keine Abweichungen: Ausgaben und Log von A und B sind identisch."
exit $STATUS
