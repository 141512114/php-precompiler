#!/bin/bash
# Statische Abdeckung des Include-Graphen am WordPress-Korpus (läuft auf dem Mac, steuert per `container exec`).
# Misst beide Wege der Konstantenauflösung gegen die Aufzeichnungen aus preload-e2e.sh:
#   statisch (Konstanten nur aus dem Code) und mit Laufzeitwerten (echte Konstanten nach dem Boot).
# Danach die Fragment-Analyse am Korpus (fragments.php, Spec vom 20.12.2026).
# Voraussetzung: build/recordings aus `bash preload-e2e.sh`. Dieses Skript ändert daran nichts.
set -e
DIR="$(cd "$(dirname "$0")" && pwd)"
BUILD="$DIR/build"
CBASE=/var/www/project/corpus/wordpress
PHPPC=/var/www/project/bin/phppc

if ! ls "$BUILD"/recordings/*.ndjson >/dev/null 2>&1; then
	echo "Keine Aufzeichnungen in build/recordings. Erst 'bash corpus/wordpress/preload-e2e.sh' laufen lassen." >&2
	exit 1
fi

echo "== 1. Echte Konstanten nach dem Boot sichern (GET /)"
container exec wp-app php "$CBASE/dump-constants.php" "$CBASE/site" "$CBASE/build/constants.json" /

echo "== 2. Statisch"
container exec wp-app bash -c "time php $PHPPC coverage $CBASE/site/index.php $CBASE/build/recordings --report=$CBASE/build/coverage-static.json"

echo "== 3. Mit Laufzeitwerten"
container exec wp-app bash -c "time php $PHPPC coverage $CBASE/site/index.php $CBASE/build/recordings --constants=$CBASE/build/constants.json --report=$CBASE/build/coverage-runtime.json"

echo "== 4. Fragment-Analyse (Includes und ausgebende Dateien, Annahmen S0 bis S2)"
container exec wp-app php "$CBASE/fragments.php" "$CBASE/site" "$CBASE/build/recordings" "$CBASE/build/fragments-report.json"

echo "Berichte: build/coverage-static.json, build/coverage-runtime.json, build/fragments-report.json"
