# php-precompiler

Precompilation und automatisches Caching für PHP-Webanwendungen (Praxisteil einer Seminararbeit). PHP 8.4 ohne externe Laufzeit-Abhängigkeiten, läuft in einem Apple Container (`php:8.4-apache`).

## Befehle

- Image bauen: `./build.sh`, dann starten: `./run.sh` → https://php-precompiler.test bzw. http://127.0.0.1:8081
- Tests: `composer test` (`php tests/run.php`)
- Statische Analyse: `composer analyse` (PHPStan, Level 6)
- **Alles prüfen wie im CI:** `composer check`

## Regeln

- Commits auf Englisch im Imperativ ohne Typ („Add …“, „Verify …“), wie in der bisherigen Historie.
- Arbeit auf einem Branch, PR gegen `master`. Gemergt wird erst nach Nolans Review.
- Keine neuen Laufzeit-Abhängigkeiten. Composer dient nur für Entwicklungswerkzeuge.

## Projektwissen

Konzept, Messergebnisse, Entscheidungen und bekannte Fallstricke liegen im Obsidian-Vault unter `Entwicklung/Projekte/php-precompiler/`, nicht in diesem Repo. Beim Sitzungsstart lädt ein Hook den aktuellen Stand.
