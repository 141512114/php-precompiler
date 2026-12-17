# php-precompiler

Precompilation und automatisches Caching für PHP-Webanwendungen (Praxisteil einer Seminararbeit). PHP 8.4 ohne externe Laufzeit-Abhängigkeiten, läuft in einem Apple Container (`php:8.4-apache`).

## Befehle

- Image bauen: `./build.sh`, dann starten: `./run.sh` → https://php-precompiler.test bzw. http://127.0.0.1:8081
- Tests: `composer test` (`php tests/run.php`)
- Statische Analyse: `composer analyse` (PHPStan, Level 8)
- **Alles prüfen wie im CI:** `composer check`

## Regeln

- Commits auf Englisch im Imperativ ohne Typ („Add …“, „Verify …“), wie in der bisherigen Historie.
- Keine neuen Laufzeit-Abhängigkeiten. Composer dient nur für Entwicklungswerkzeuge.

## Projektwissen

Konzept, Messergebnisse, Entscheidungen und bekannte Fallstricke liegen im Obsidian-Vault unter `Entwicklung/Projekte/php-precompiler/`, nicht in diesem Repo. Auf Nolans Mac lädt beim Sitzungsstart ein Hook den aktuellen Stand und die globalen Git-Regeln (Branches, Commits).

**Cloud-Sitzung:** Dort fehlt der Hook. Liegt der Vault als Klon von `141512114/obsidian-vault` in der Sitzung, zuerst dessen `Entwicklung/_System/Regeln/Claude/claude-cloud.md` lesen und befolgen: Regeln und Projektstand selbst lesen, am Ende den Vault nachpflegen.
