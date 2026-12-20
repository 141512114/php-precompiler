#!/usr/bin/env bash
#
# Startet die Messreihe im laufenden Apple Container.
#
# ACHTUNG: Dieses Skript laeuft auf dem Mac, nicht im Container.
# Nicht verwechseln mit ../build.sh und ../run.sh in der Projektwurzel -
# die bauen und starten den Container selbst.
#
#     bash bench/container-run.sh [anzahl] [warmup] [durchgaenge]
#
# Ergebnisse landen in bench/results/ im Projektordner, weil dieser als
# /var/www/html in den Container gemountet ist.

set -euo pipefail

CONTAINER="${BENCH_CONTAINER:-php-precompiler}"
WORKDIR="/var/www/html"

N="${1:-2000}"
W="${2:-100}"
R="${3:-5}"

# Cache-Verzeichnis des Fragment-Caches im Container, siehe build.sh
FRAGENV="${BENCH_FRAG_DIR:+BENCH_FRAG_DIR=$BENCH_FRAG_DIR}"

if ! command -v container >/dev/null 2>&1; then
    echo "Das Werkzeug 'container' wurde nicht gefunden."
    exit 1
fi

if ! container ls 2>/dev/null | grep -q "$CONTAINER"; then
    echo "Hinweis: '$CONTAINER' taucht in 'container ls' nicht auf."
    echo "Falls die Messung gleich fehlschlaegt, zuerst ./run.sh in der Projektwurzel."
    echo
fi

echo "== Kompilate und Obergrenze bauen =="
container exec "$CONTAINER" bash -lc "cd $WORKDIR && $FRAGENV bash bench/build.sh"

echo
echo "== Messreihe: $N Requests, $W Warmup, $R Durchgaenge =="
echo "   Dauer je nach Maschine rund 8 bis 15 Minuten."
echo
container exec "$CONTAINER" bash -lc "cd $WORKDIR && $FRAGENV bash bench/run.sh $N $W $R"

echo
echo "Fertig. Ergebnisse:"
echo "  bench/results/platzhalter.txt   alle Werte fuer das Paper"
echo "  bench/results/results.json      vollstaendige Zahlen"
