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

STATUS_FILE="$DIR/site/phppc-preload-status.php"

# Liefert den Preload-Status aus FPM heraus (JSON: Zähler oder null)
preload_status() {
	curl -s --max-time 20 "$URL/phppc-preload-status.php"
}

# Am Ende (auch bei Abbruch) Sonde und Preload nicht liegen lassen: ini entfernen und FPM neu laden
cleanup() {
	rm -f "$STATUS_FILE"
	probe_off >/dev/null 2>&1 || true
	preload_off >/dev/null 2>&1 || true
	container exec wp-app bash -c 'kill -USR2 $(cat /run/php-fpm.pid)' >/dev/null 2>&1 || true
}
trap cleanup EXIT

rm -rf "$BUILD/recordings" "$BUILD/out-warm" "$BUILD/out-a" "$BUILD/out-b" "$BUILD/preload.php" "$BUILD/preload-report.json"
mkdir -p "$BUILD/recordings"
chmod 777 "$BUILD/recordings"
# Statusskript nur für diesen Lauf ins (git-ignorierte) Docroot kopieren, Aufräumen im trap
cp "$DIR/status/preload-status.php" "$STATUS_FILE"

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
STATUS_A="$(preload_status)"
echo "Preload-Status A: $STATUS_A"
if [ "$STATUS_A" != "null" ]; then
	echo "Lauf A: Preload ist aktiv, erwartet war aus." >&2
	exit 1
fi
php "$DIR/drive.php" "$URL" "$BUILD/out-a" --normalize="$DIR/normalize.json" > /dev/null
cp "$BUILD/php-error.log" "$BUILD/log-a.txt"

echo "== 5. Lauf B (mit Preload)"
bash "$DIR/reset.sh" > /dev/null
container exec wp-app cp /usr/local/etc/php/preload.ini.disabled "$INI"
fpm_reload
# Meldungen des Preload-Starts (vor dem ersten Request) getrennt sichern
cp "$BUILD/php-error.log" "$BUILD/log-b-start.txt"
STATUS_B="$(preload_status)"
echo "Preload-Status B: $STATUS_B"
if ! echo "$STATUS_B" | php -r '$s = json_decode( stream_get_contents( STDIN ), TRUE ); exit( is_array( $s ) && ( $s["functions"] + $s["classes"] + $s["scripts"] ) > 0 ? 0 : 1 );'; then
	echo "Lauf B: Preload ist nicht aktiv (opcache.preload wurde nicht ausgeführt)." >&2
	exit 1
fi
php "$DIR/drive.php" "$URL" "$BUILD/out-b" --normalize="$DIR/normalize.json" > /dev/null
cp "$BUILD/php-error.log" "$BUILD/log-b.txt"

echo "== 6. Vergleich"
php -r '
$r = json_decode( file_get_contents( $argv[1] ), TRUE );
foreach ( $r as $k => $v ) {
	echo "  $k: " . ( is_array( $v ) ? count( $v ) . " Einträge" : ( is_scalar( $v ) ? $v : json_encode( $v ) ) ) . "\n";
}
' "$BUILD/preload-report.json"

STATUS=0
if ! diff -rq -x '*.raw.html' "$BUILD/out-a" "$BUILD/out-b" > "$BUILD/diff.txt"; then
	echo "Abweichungen in den Antworten:"
	cat "$BUILD/diff.txt"
	STATUS=1
fi
# (b) Request-Phase: Log von B ohne die Startzeilen muss dem Log von A entsprechen
START_LINES=$(wc -l < "$BUILD/log-b-start.txt" | tr -d ' ')
tail -n +$(( START_LINES + 1 )) "$BUILD/log-b.txt" > "$BUILD/log-b-requests.txt"
if ! diff "$BUILD/log-a.txt" "$BUILD/log-b-requests.txt" > "$BUILD/log-diff.txt"; then
	echo "Abweichungen im PHP-Log der Request-Phase:"
	cat "$BUILD/log-diff.txt"
	STATUS=1
fi
# (c) Startzeilen: nur "Can't preload unlinked class X" mit X im Bericht (unlinked) sind erwartet
php -r '
$report = json_decode( file_get_contents( $argv[1] ), TRUE );
$known = [];
foreach ( $report[ "unlinked" ] ?? [] as $k => $v ) {
	$known[] = is_string( $k ) ? $k : ( is_array( $v ) ? ( $v[ "class" ] ?? "" ) : "" );
}
$bad = 0;
foreach ( file( $argv[2], FILE_IGNORE_NEW_LINES ) as $line ) {
	if ( preg_match( "/PHP Warning:  Can\\x27t preload unlinked class ([^:]+):/", $line, $m ) && in_array( $m[ 1 ], $known, TRUE ) ) {
		echo "erwartet (im Bericht): " . $m[ 1 ] . "\n";
	} else {
		echo "UNERWARTET beim Preload-Start: $line\n";
		$bad++;
	}
}
exit( $bad > 0 ? 1 : 0 );
' "$BUILD/preload-report.json" "$BUILD/log-b-start.txt" || STATUS=1
echo "Preload A: $STATUS_A | Preload B: $STATUS_B"
[ "$STATUS" -eq 0 ] && echo "Keine Abweichungen: Antworten identisch, Request-Log identisch, Startwarnungen alle im Bericht."
exit $STATUS
