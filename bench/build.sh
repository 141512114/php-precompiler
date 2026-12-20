#!/usr/bin/env bash
#
# Build-Schritt fuer Variante 4. Kompiliert jede Einstiegsseite des Korpus
# einmal vorab nach bench/app-compiled/ - Deployment-Modell C aus
# dem Konzept vom 25.08.2026, Abschnitt 6. Die Kompilierung liegt damit
# ausdruecklich nicht im Request-Pfad.
#
# Die Kompilate enthalten durch die Aufloesung magischer Konstanten absolute
# Pfade und gelten nur an diesem Ort. Nach einem Verschieben des Projekts
# muss neu gebaut werden.

set -euo pipefail

ROOT="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"
SRC="$ROOT/bench/app"
DST="$ROOT/bench/app-compiled"
STA="$ROOT/bench/app-static"
LOG="$ROOT/bench/results/build"
FRG="$ROOT/bench/app-fragments"
FLOG="$ROOT/bench/results/build-fragments"

# Cache-Verzeichnis des Fragment-Caches (Variante 6). Absolut, weil der Pfad
# woertlich im Kompilat steht, und ausserhalb jeder Dokumentwurzel: Wer es
# beschreiben kann, kann HTML in die Seite schleusen.
# Standard ist /tmp, also das Dateisystem des Containers. Im vom Mac
# eingehaengten Projektordner ging jeder Dateizugriff ueber die Grenze zur VM
# und hat Variante 6 um rund 0,08 ms je Request verfaelscht (Messung 20.12.).
# BENCH_FRAG_DIR legt den Cache woanders hin. build.sh und run.sh muessen
# denselben Wert sehen, der Pfad steht im Kompilat.
FRAG="${BENCH_FRAG_DIR:-/tmp/phppc-fragment-cache}"

PAGES=( flat nested deep )

rm -rf "$DST" "$STA" "$LOG" "$FRG" "$FLOG"
mkdir -p "$DST" "$STA" "$LOG" "$FRG" "$FLOG" "$FRAG"

echo "Kompiliere Korpus nach bench/app-compiled/"

for page in "${PAGES[@]}"; do
    echo "  $page.php"
    php "$ROOT/bin/phppc" compile "$SRC/$page.php" "$DST/$page.php" 2> "$LOG/$page.txt"
    sed 's/\x1b\[[0-9;]*m//g' "$LOG/$page.txt" | sed 's/^/    /'
done

# Preload-Dateien, von Hand geschrieben statt generiert: fuer die Messung
# reicht das, ein Generator waere eine eigene Ausbaustufe (siehe Konzept
# vom 25.08.2026, Abschnitt 2).
# opcache_compile_file() kompiliert, ohne auszufuehren - deshalb sind auch
# Dateien mit Top-Level-return unbedenklich.
# $1 = Zieldatei, danach die Dateiliste ueber stdin.
write_preload () {
    local target="$1"
    {
        echo '<?php'
        echo ''
        echo '/* Erzeugt von bench/build.sh - nicht von Hand aendern. */'
        echo ''
        echo 'foreach ( ['
        sort | sed "s|^|    '|; s|$|',|"
        echo '] as $file ) {'
        echo ''
        echo '    if ( is_file( $file ) ) {'
        echo '        opcache_compile_file( $file );'
        echo '    }'
        echo ''
        echo '}'
    } > "$target"
}

# ---------------------------------------------------------------------------
# Variante 5: die Obergrenze.
#
# Jede Seite wird einmal gerendert, und ausgeliefert wird nur noch dieses
# Ergebnis. PHP durchlaeuft weiterhin den vollen Request-Zyklus, berechnet aber
# nichts mehr - mehr als das kann keine Form von Ergebnis-Wiederverwendung je
# einsparen. Der Wert ist deshalb keine Implementierung, sondern eine Schranke:
# echtes Output-Fragment-Caching muss den Cache lesen und dynamische Loecher
# fuellen und liegt damit zwangslaeufig darueber.
echo "Erzeuge Obergrenzen-Variante in bench/app-static/"

for page in "${PAGES[@]}"; do

    # Direkt in die Datei rendern. Eine Kommandosubstitution wuerde den
    # abschliessenden Zeilenumbruch verschlucken - die Ausgabe waere dann um
    # ein Byte kuerzer als die der anderen Varianten und die Identitaetspruefung
    # schluege fehl.
    php "$SRC/$page.php" > "$STA/$page.out"

    bytes=$( wc -c < "$STA/$page.out" | tr -d ' ' )

    # Enthielte die Ausgabe selbst eine PHP-Oeffnung, waere sie als Literal
    # nicht sicher einsetzbar - dann ueber readfile ausliefern.
    if grep -q '<?' "$STA/$page.out"; then
        mv "$STA/$page.out" "$STA/$page.html"
        printf '<?php readfile( __DIR__ . %s/%s.html%s );\n' "'" "$page" "'" > "$STA/$page.php"
        echo "  $page.php ($bytes Bytes ueber readfile, Ausgabe enthaelt '<?')"
    else
        mv "$STA/$page.out" "$STA/$page.php"
        echo "  $page.php ($bytes Bytes als Literal)"
    fi

done

# Variante 3 laedt den Quellkorpus vollstaendig.
#
# list.php und ihre Partials stehen in keiner der bisherigen Listen: list.php
# wird getrennt gemessen, die eingefrorenen Zahlen der alten Seiten sollen
# unberuehrt bleiben.
find "$SRC" -name '*.php' -type f -not -name 'list*' | write_preload "$ROOT/bench/preload.php"

# Variante 4 laedt die Kompilate plus die Teildateien des Quellkorpus - die
# nicht eingebetteten Includes zeigen aus dem Kompilat heraus dorthin.
#
# Ausdruecklich NICHT die Einstiegsseiten unter bench/app: sie existieren dann
# doppelt, einmal als Quelle und einmal als Kompilat. Preloading registriert
# Funktionen dauerhaft, und zwei Dateien mit derselben Funktion kollidieren
# ("Cannot redeclare"). -mindepth 2 laesst genau diese Ebene aus.
{
    find "$DST" -name '*.php' -type f -not -name 'list*'
    find "$SRC" -mindepth 2 -name '*.php' -type f -not -name 'list*'
} | write_preload "$ROOT/bench/preload-compiled.php"

# Die Obergrenzen-Variante bindet nichts ein; ihr Preload umfasst nur sie selbst.
find "$STA" -name '*.php' -type f -not -name 'list*' | write_preload "$ROOT/bench/preload-static.php"

# ---------------------------------------------------------------------------
# Variante 6: Fragment-Cache.
#
# Die Seiten werden mit --fragments kompiliert. Cachebare Includes werden zu
# Aufrufen von FragmentCache::render(), der Rest wird eingebettet wie in
# Variante 4. Die Logs gehen nach results/build-fragments/, damit die
# Einbettungsquote in report.php weiter nur aus results/build/ kommt.
echo "Kompiliere Korpus mit Fragment-Cache nach bench/app-fragments/"

for page in "${PAGES[@]}" list; do
    echo "  $page.php"
    php "$ROOT/bin/phppc" compile --fragments="$FRAG" "$SRC/$page.php" "$FRG/$page.php" 2> "$FLOG/$page.txt"
    sed 's/\x1b\[[0-9;]*m//g' "$FLOG/$page.txt" | sed 's/^/    /'
done

# Gleiche Regel wie fuer Variante 4, dazu die Laufzeitklasse des Caches.
{
    find "$FRG" -name '*.php' -type f -not -name 'list*'
    find "$SRC" -mindepth 2 -name '*.php' -type f -not -name 'list*'
    echo "$ROOT/classes/Fragment/FragmentCache.php"
} | write_preload "$ROOT/bench/preload-fragments.php"

# ---------------------------------------------------------------------------
# list.php, getrennt gemessen unter der festen URL list.php?page=3.
#
# Kompilat fuer K4 (Log nach build-fragments/, nicht nach build/) und die
# Obergrenze fuer K5. Die Obergrenze entsteht ueber einen echten HTTP-Request
# an php -S, nicht per CLI: nur so stimmen $_GET und REQUEST_METHOD.
echo "Erzeuge list.php fuer die getrennte Messung"

php "$ROOT/bin/phppc" compile "$SRC/list.php" "$DST/list.php" 2> "$FLOG/list-compiled.txt"
sed 's/\x1b\[[0-9;]*m//g' "$FLOG/list-compiled.txt" | sed 's/^/    /'

LPORT="${BENCH_BUILD_PORT:-8078}"
php -S "127.0.0.1:$LPORT" -t "$SRC" > "$FLOG/list-server.log" 2>&1 &
lpid=$!

for _ in $(seq 1 50); do
    if php -r '$c=@fsockopen("127.0.0.1",(int)$argv[1],$e,$s,0.2); exit($c?0:1);' "$LPORT" 2>/dev/null; then
        break
    fi
    sleep 0.1
done

if ! php -r '$b=@file_get_contents($argv[1]); if($b===FALSE) exit(1); file_put_contents($argv[2],$b);' \
        "http://127.0.0.1:$LPORT/list.php?page=3" "$STA/list.out"; then
    kill "$lpid" 2>/dev/null || true
    echo "  list.php?page=3 liess sich nicht abrufen. Meldung des Servers:"
    sed 's/^/    /' "$FLOG/list-server.log" | head -10
    exit 1
fi

kill "$lpid" 2>/dev/null || true
wait "$lpid" 2>/dev/null || true

bytes=$( wc -c < "$STA/list.out" | tr -d ' ' )

if grep -q '<?' "$STA/list.out"; then
    mv "$STA/list.out" "$STA/list.html"
    printf '<?php readfile( __DIR__ . %s/list.html%s );\n' "'" "'" > "$STA/list.php"
    echo "  app-static/list.php ($bytes Bytes ueber readfile)"
else
    mv "$STA/list.out" "$STA/list.php"
    echo "  app-static/list.php ($bytes Bytes als Literal)"
fi

# Eigene Preload-Listen fuer list.php, je Variante 3 bis 6
{
    echo "$SRC/list.php"
    find "$SRC" -mindepth 2 -name '*.php' -type f
} | write_preload "$ROOT/bench/preload-list.php"

{
    echo "$DST/list.php"
    find "$SRC" -mindepth 2 -name '*.php' -type f
} | write_preload "$ROOT/bench/preload-list-compiled.php"

echo "$STA/list.php" | write_preload "$ROOT/bench/preload-list-static.php"

{
    echo "$FRG/list.php"
    find "$SRC" -mindepth 2 -name '*.php' -type f
    echo "$ROOT/classes/Fragment/FragmentCache.php"
} | write_preload "$ROOT/bench/preload-list-fragments.php"

echo "Fertig. Kompilate in bench/app-compiled/ und bench/app-fragments/, Obergrenze in bench/app-static/, Preload-Dateien geschrieben."
