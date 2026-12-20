# php-precompiler

Precompilation und automatisches Caching für PHP-Webanwendungen (Praxisteil einer Seminararbeit). PHP 8.4 ohne externe Laufzeit-Abhängigkeiten, läuft in einem Apple Container (`php:8.4-apache`).

## Befehle

- Image bauen: `./build.sh`, dann starten: `./run.sh` (PHP 8.4 für `bin/phppc`, Document Root ist das Repo) → https://php-precompiler.test bzw. http://127.0.0.1:8081
- Tests: `composer test` (`php tests/run.php`)
- Statische Analyse: `composer analyse` (PHPStan, Level 8)
- **Alles prüfen wie im CI:** `composer check`

## Regeln

- Commits auf Englisch im Imperativ ohne Typ („Add …“, „Verify …“), wie in der bisherigen Historie.
- Keine neuen Laufzeit-Abhängigkeiten. Composer dient nur für Entwicklungswerkzeuge.

## Projektwissen

Konzept, Messergebnisse, Entscheidungen und bekannte Fallstricke liegen im Obsidian-Vault unter `Entwicklung/Projekte/php-precompiler/`, nicht in diesem Repo. Auf Nolans Mac lädt beim Sitzungsstart ein Hook den aktuellen Stand und die globalen Git-Regeln (Branches, Commits).

**Cloud-Sitzung:** Dort fehlt der Hook. Zuerst den Vault-Klon suchen: `find / -maxdepth 6 -path '*/Entwicklung/_System/Regeln/Cloud.md' -not -path '/proc/*' 2>/dev/null`. Gibt es einen Treffer, diese Datei lesen und befolgen: Regeln und Projektstand selbst lesen, am Ende den Vault nachpflegen. Ohne Treffer gibt es keinen Vault in der Sitzung.
