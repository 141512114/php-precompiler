#!/usr/bin/env bash
#
# Build-Schritt fuer Variante 4. Kompiliert jede Einstiegsseite des Korpus
# einmal vorab nach bench/app-compiled/ - Deployment-Modell C aus
# docs/CONCEPT.md Abschnitt 6. Die Kompilierung liegt damit ausdruecklich
# nicht im Request-Pfad.
#
# Die Kompilate enthalten durch die Aufloesung magischer Konstanten absolute
# Pfade und gelten nur an diesem Ort. Nach einem Verschieben des Projekts
# muss neu gebaut werden.

set -euo pipefail

ROOT="$( cd "$( dirname "${BASH_SOURCE[0]}" )/.." && pwd )"
SRC="$ROOT/bench/app"
DST="$ROOT/bench/app-compiled"
LOG="$ROOT/bench/results/build"

PAGES=( flat nested deep )

rm -rf "$DST" "$LOG"
mkdir -p "$DST" "$LOG"

echo "Kompiliere Korpus nach bench/app-compiled/"

for page in "${PAGES[@]}"; do
    echo "  $page.php"
    php "$ROOT/bin/phppc" compile "$SRC/$page.php" "$DST/$page.php" 2> "$LOG/$page.txt"
    sed 's/\x1b\[[0-9;]*m//g' "$LOG/$page.txt" | sed 's/^/    /'
done

# Preload-Dateien, von Hand geschrieben statt generiert: fuer die Messung
# reicht das, ein Generator waere eine eigene Ausbaustufe (siehe CONCEPT §2).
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

echo "Fertig. Kompilate in bench/app-compiled/, Preload-Dateien geschrieben."
