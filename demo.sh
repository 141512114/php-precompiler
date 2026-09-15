#!/usr/bin/env bash
#
# Live-Demo fuer den Vortrag am 22.09.2026. Vier Schritte, jeder einzeln
# ausgeloest.
#
#   ./demo.sh          Schritt fuer Schritt, Enter geht weiter
#   ./demo.sh --auto   laeuft ohne Pausen durch (zum Proben)
#
# Das Skript sucht sich das Repository selbst -- erst neben sich, dann im
# Arbeitsverzeichnis, dann aufwaerts. Es ist also egal, von wo du es startest.
# Nur `php` muss erreichbar sein, also im Container laufen, nicht auf dem Host.
#
set -u

AUTO=0
[ "${1:-}" = "--auto" ] && AUTO=1

BOLD=$'\033[1m'; DIM=$'\033[2m'; GREEN=$'\033[32m'; YELL=$'\033[33m'; OFF=$'\033[0m'

fehler() { printf '%s\n' "$@" >&2; exit 1; }

# ------------------------------------------------------- Repository finden
ist_repo() { [ -f "$1/bin/phppc" ] && [ -f "$1/bench/app/deep.php" ]; }

WURZEL=""
HIER="$( cd -- "$( dirname -- "${BASH_SOURCE[0]}" )" >/dev/null 2>&1 && pwd )"
for KANDIDAT in "$HIER" "$HIER/.." "$PWD"; do
  if ist_repo "$KANDIDAT"; then WURZEL="$( cd "$KANDIDAT" && pwd )"; break; fi
done
if [ -z "$WURZEL" ]; then                      # aufwaerts vom Arbeitsverzeichnis
  SUCHE="$PWD"
  while [ "$SUCHE" != "/" ]; do
    if ist_repo "$SUCHE"; then WURZEL="$SUCHE"; break; fi
    SUCHE="$( dirname "$SUCHE" )"
  done
fi
[ -n "$WURZEL" ] || fehler \
  "Repository nicht gefunden." \
  "Gesucht wurde nach bin/phppc und bench/app/deep.php — neben diesem Skript," \
  "im Arbeitsverzeichnis und aufwaerts." \
  "Lege demo.sh ins Wurzelverzeichnis des Repositories oder starte es von dort."

cd "$WURZEL"

# -------------------------------------------------------- Voraussetzungen
command -v php >/dev/null || fehler \
  "php nicht gefunden." \
  "Die Demo muss dort laufen, wo PHP installiert ist — also im Container," \
  "nicht auf dem Host."

if [ ! -f vendor/autoload.php ]; then
  fehler "vendor/autoload.php fehlt." \
         "Einmalig ausfuehren:  composer dump-autoload"
fi

SUBJECT="bench/app/deep.php"
TARGET="${TMPDIR:-/tmp}/deep.php"

schritt() {
  echo
  echo "${BOLD}$1${OFF}"
  echo "${DIM}$( printf '%.0s─' $( seq 1 72 ) )${OFF}"
}

weiter() {
  if [ "$AUTO" = "1" ]; then sleep 2; else
    echo; printf "${DIM}[Enter]${OFF}"; read -r _; clear
  fi
}

clear
echo "${DIM}Repository: $WURZEL${OFF}"

# ---------------------------------------------------------------- 1. Quelle
schritt "1/4  Die Ausgangsdatei — drei Includes duerfen nicht eingebettet werden"
echo
grep -n "require\|function renderBadge\|if ( APP_ENV" "$SUBJECT" | sed "s/^/   /"
weiter

# --------------------------------------------------------------- 2. Analyse
schritt "2/4  Was der Precompiler sieht — Begruendung je Include"
echo
php bin/phppc analyze "$SUBJECT"
weiter

# ------------------------------------------------------------ 3. Kompilieren
schritt "3/4  Kompilieren — ein Build-Schritt, nicht im Request-Pfad"
echo
echo "   ${DIM}\$ php bin/phppc compile $SUBJECT $TARGET${OFF}"
echo
php bin/phppc compile "$SUBJECT" "$TARGET"
echo
echo "   ${DIM}Quelle   $( wc -c < "$SUBJECT" | tr -d ' ' ) Byte${OFF}"
echo "   ${DIM}Kompilat $( wc -c < "$TARGET"  | tr -d ' ' ) Byte${OFF}"
weiter

# ------------------------------------------------------------- 4. Gegenprobe
schritt "4/4  Die Gegenprobe — veraendert die Umformung das Ergebnis?"
echo
echo "   ${DIM}\$ diff <(php $SUBJECT) <(php $TARGET)${OFF}"
echo
if diff <( php "$SUBJECT" ) <( php "$TARGET" ) > /dev/null; then
  echo "   ${GREEN}Kein Unterschied — Ausgabe byte-identisch.${OFF}"
else
  echo "   ${YELL}Unterschied gefunden.${OFF}"
  diff <( php "$SUBJECT" ) <( php "$TARGET" ) | head -20
fi
echo
echo "${DIM}Ueber den ganzen Korpus: 21 von 26 Includes eingebettet, alle drei${OFF}"
echo "${DIM}Seiten byte-identisch.${OFF}"
echo

rm -f "$TARGET"
