#!/usr/bin/env bash
#
# Messreihe ueber die vier Varianten aus dem Konzept vom 25.08.2026, Abschnitt 5.
#
#   1  OPcache aus                          Quellkorpus
#   2  OPcache an                           Quellkorpus   <- faire Baseline
#   3  OPcache an + Preloading              Quellkorpus   <- Referenz des Kriteriums
#   4  OPcache an + Preloading + Precompiler  Kompilat
#   5  Obergrenze: PHP gibt nur noch das fertige Ergebnis aus  vorgerendert
#   6  OPcache an + Preloading + Fragment-Cache  Kompilat mit --fragments
#
# list.php laeuft danach in jedem Durchgang getrennt unter der festen URL
# list.php?page=3, nur mit den Varianten 3 bis 6 und eigenen Preload-Listen.
# Rohdaten dafuer unter results/raw/runN/list/.
#
# Variante 5 ist keine Implementierung, sondern eine Schranke. Sie beziffert,
# was vollstaendige Ergebnis-Wiederverwendung hoechstens einsparen koennte -
# und damit, welchen Anteil davon der Precompiler tatsaechlich realisiert.
#
# Jede Variante laeuft in einem eigenen PHP-Prozess mit eigenen -d-Flags.
# Bewusst nicht gegen den laufenden Apache: ein Neustart je Variante wuerde in
# einem Container mit apache2-foreground als PID 1 den Container beenden, und
# OPcache laesst sich ohne Neustart nicht umkonfigurieren. Der eingebaute
# Server ist dafuer der kontrollierbare Weg - die Einschraenkung gehoert in
# die Grenzen-Diskussion des Papers.
#
# Die vier Varianten werden mehrfach durchlaufen und dabei verschachtelt: erst
# Durchgang 1 ueber alle vier, dann Durchgang 2 und so fort. Nur so aliast
# langsame Drift der Maschine nicht in den Variantenvergleich hinein. Berichtet
# wird spaeter der Median ueber die Durchgaenge samt Spannweite.
#
#   bash bench/run.sh [anzahl] [warmup] [durchgaenge]

set -euo pipefail

ROOT="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"
PORT="${BENCH_PORT:-8079}"
N="${1:-500}"
WARMUP="${2:-50}"
REPEATS="${3:-3}"
RAWROOT="$ROOT/bench/results/raw"
# Standard ist /tmp, also das Dateisystem des Containers. Im vom Mac
# eingehaengten Projektordner ging jeder Dateizugriff ueber die Grenze zur VM
# und hat Variante 6 um rund 0,08 ms je Request verfaelscht (Messung 20.12.).
# BENCH_FRAG_DIR legt den Cache woanders hin. build.sh und run.sh muessen
# denselben Wert sehen, der Pfad steht im Kompilat.
FRAG="${BENCH_FRAG_DIR:-/tmp/phppc-fragment-cache}"

PAGES=( flat nested deep )

# Von run_variant gelesen: Seiten, Query-String und Unterordner der Rohdaten.
# Fuer list.php werden sie umgestellt.
CUR_PAGES=( "${PAGES[@]}" )
QUERY=""
SUB=""

command -v php >/dev/null || { echo "php nicht gefunden."; exit 1; }
php -r 'exit(extension_loaded("curl")?0:1);' || { echo "PHP-Erweiterung curl fehlt."; exit 1; }

for d in app-compiled app-static app-fragments; do
    if [ ! -d "$ROOT/bench/$d" ]; then
        echo "bench/$d fehlt - erst 'bash bench/build.sh' ausfuehren."
        exit 1
    fi
done

rm -rf "$RAWROOT"
mkdir -p "$RAWROOT"

# --- Umgebung protokollieren, damit Abschnitt 4 des Papers sie zitieren kann ---
{
    echo "{"
    echo "  \"php\": \"$( php -r 'echo PHP_VERSION;' )\","
    echo "  \"opcache_verfuegbar\": $( php -r 'echo extension_loaded("Zend OPcache") ? "true" : "false";' ),"
    echo "  \"server\": \"php -S (eingebauter Server)\","
    echo "  \"apache\": \"$( (apachectl -v 2>/dev/null || httpd -v 2>/dev/null || apache2 -v 2>/dev/null || echo 'nicht ermittelt') | head -1 | sed 's/"/\\"/g' )\","
    echo "  \"uname\": \"$( uname -srm )\","
    echo "  \"requests_je_messpunkt\": $N,"
    echo "  \"warmup\": $WARMUP,"
    echo "  \"durchgaenge\": $REPEATS,"
    echo "  \"nebenlaeufigkeit\": 1,"
    echo "  \"seiten\": $( printf '%s\n' "${PAGES[@]}" | wc -l | tr -d ' ' ),"
    echo "  \"zeitpunkt\": \"$( date -u +%Y-%m-%dT%H:%M:%SZ )\""
    echo "}"
} > "$ROOT/bench/results/environment.json"

OPC_ON="-d opcache.enable=1 -d opcache.enable_cli=1 -d opcache.validate_timestamps=0 -d opcache.memory_consumption=128"
OPC_OFF="-d opcache.enable=0 -d opcache.enable_cli=0"

# PHP verweigert den Start mit opcache.preload unter uid 0, solange kein
# preload_user gesetzt ist. In Containern laeuft man haeufig als root.
PRELOAD_USER=""
if [ "$( id -u )" -eq 0 ]; then
    PRELOAD_USER="-d opcache.preload_user=$( id -un )"
fi

# Leert das Cache-Verzeichnis des Fragment-Caches. Der Warmup fuellt es neu.
reset_fragment_cache () {
    rm -rf "$FRAG"
    mkdir -p "$FRAG"
}

run_variant () {
    local id="$1" docroot="$2"; shift 2
    local flags=( "$@" )
    local dir="$RAWROOT/run$RUN/$SUB$id"

    mkdir -p "$dir"
    echo ""
    echo "  Variante $id  (docroot: ${docroot#$ROOT/})"

    for page in "${CUR_PAGES[@]}"; do

        local probe="$dir/$page.probe.ndjson"
        : > "$probe"

        local serverlog="$dir/$page.server.log"

        BENCH_PROBE_OUT="$probe" php "${flags[@]}" \
            -d auto_prepend_file="$ROOT/bench/probe.php" \
            -S "127.0.0.1:$PORT" -t "$docroot" >"$serverlog" 2>&1 &
        local pid=$!

        # Auf Bereitschaft warten, statt blind zu schlafen.
        local ready=0
        for _ in $(seq 1 50); do
            if php -r '$c=@fsockopen("127.0.0.1",(int)$argv[1],$e,$s,0.2); exit($c?0:1);' "$PORT" 2>/dev/null; then
                ready=1; break
            fi
            sleep 0.1
        done

        if [ "$ready" -ne 1 ]; then
            echo "  Server kam nicht hoch. Meldung des Servers:"
            sed 's/^/    /' "$serverlog" | head -10
            kill "$pid" 2>/dev/null || true
            exit 1
        fi

        printf '    %-8s' "$page"
        php "$ROOT/bench/drive.php" \
            "http://127.0.0.1:$PORT/$page.php$QUERY" "$N" "$WARMUP" \
            "$dir/$page.wall.ndjson" "$dir/$page.body"

        # Ohne Dateien im Cache haette Variante 6 still ohne Cache gemessen.
        if [ "$docroot" = "$ROOT/bench/app-fragments" ] && [ -z "$( ls -A "$FRAG" )" ]; then
            echo ""
            echo "  Fragment-Cache ist nach dem Warmup leer ($FRAG). Abbruch."
            kill "$pid" 2>/dev/null || true
            exit 1
        fi

        # Die Warmup-Requests haben ebenfalls Sondenzeilen geschrieben; sie
        # gehoeren nicht in die Auswertung und werden hier abgeschnitten.
        if [ "$WARMUP" -gt 0 ]; then
            tail -n "$N" "$probe" > "$probe.tmp" && mv "$probe.tmp" "$probe"
        fi

        kill "$pid" 2>/dev/null || true
        wait "$pid" 2>/dev/null || true

    done
}

for RUN in $( seq 1 "$REPEATS" ); do

    echo ""
    echo "=== Durchgang $RUN von $REPEATS ==="

    run_variant v1 "$ROOT/bench/app"          $OPC_OFF
    run_variant v2 "$ROOT/bench/app"          $OPC_ON
    run_variant v3 "$ROOT/bench/app"          $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload.php"
    run_variant v4 "$ROOT/bench/app-compiled" $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-compiled.php"
    run_variant v5 "$ROOT/bench/app-static"   $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-static.php"
    reset_fragment_cache
    run_variant v6 "$ROOT/bench/app-fragments" $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-fragments.php"

    echo ""
    echo "  -- list.php?page=3 --"

    CUR_PAGES=( list ); QUERY="?page=3"; SUB="list/"

    run_variant v3 "$ROOT/bench/app"          $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-list.php"
    run_variant v4 "$ROOT/bench/app-compiled" $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-list-compiled.php"
    run_variant v5 "$ROOT/bench/app-static"   $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-list-static.php"
    reset_fragment_cache
    run_variant v6 "$ROOT/bench/app-fragments" $OPC_ON $PRELOAD_USER -d opcache.preload="$ROOT/bench/preload-list-fragments.php"

    CUR_PAGES=( "${PAGES[@]}" ); QUERY=""; SUB=""

done

echo ""
echo "Rohdaten in bench/results/raw/. Auswertung:"
php "$ROOT/bench/report.php"
