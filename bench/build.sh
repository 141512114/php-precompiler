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

PAGES=( flat nested deep )

rm -rf "$DST" "$STA" "$LOG"
mkdir -p "$DST" "$STA" "$LOG"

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
find "$SRC" -name '*.php' -type f | write_preload "$ROOT/bench/preload.php"

# Variante 4 laedt die Kompilate plus die Teildateien des Quellkorpus - die
# nicht eingebetteten Includes zeigen aus dem Kompilat heraus dorthin.
#
# Ausdruecklich NICHT die Einstiegsseiten unter bench/app: sie existieren dann
# doppelt, einmal als Quelle und einmal als Kompilat. Preloading registriert
# Funktionen dauerhaft, und zwei Dateien mit derselben Funktion kollidieren
# ("Cannot redeclare"). -mindepth 2 laesst genau diese Ebene aus.
{
    find "$DST" -name '*.php' -type f
    find "$SRC" -mindepth 2 -name '*.php' -type f
} | write_preload "$ROOT/bench/preload-compiled.php"

# Die Obergrenzen-Variante bindet nichts ein; ihr Preload umfasst nur sie selbst.
find "$STA" -name '*.php' -type f | write_preload "$ROOT/bench/preload-static.php"

echo "Fertig. Kompilate in bench/app-compiled/, Obergrenze in bench/app-static/, Preload-Dateien geschrieben."
