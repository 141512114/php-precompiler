# WordPress-Korpus

Reproduzierbarer WordPress-Shop (WordPress, WooCommerce, Yoast SEO, Contact Form 7, Storefront) zum Testen des Preload-Generators. Feste Versionen stehen in `versions.env`.

## Ablauf

1. **Hochfahren:** `bash corpus/wordpress/up.sh`
   Baut das Image `wp-corpus`, startet `wp-db` (MariaDB, Volume `wp-db-data`) und `wp-app` (nginx + PHP-FPM, Repo nach `/var/www/project` gemountet). Fehlt `corpus.env`, wird sie aus `corpus.env.example` kopiert (git-ignoriert, nur lokale Werte).
2. **Einrichten (einmalig, idempotent):** `container exec wp-app bash /var/www/project/corpus/wordpress/setup.sh`
   Lädt WordPress, Plugins, Theme und Importer nach `site/` (git-ignoriert), schreibt danach die Konstanten `WP_HTTP_BLOCK_EXTERNAL`, `DISABLE_WP_CRON`, `AUTOMATIC_UPDATER_DISABLED`, importiert die Inhalte (ohne Anhänge, also ohne Bilder) und erzeugt beim ersten Lauf `db/baseline.sql`. Neu erzeugen: `FORCE_DUMP=1`.
3. **Zurücksetzen vor jedem Durchgang:** `bash corpus/wordpress/reset.sh`
   Spielt `db/baseline.sql` ein und leert `build/php-error.log`.
4. **Herunterfahren:** `bash corpus/wordpress/down.sh`

## Ports und Adressen

- Seite: `http://127.0.0.1:8082` (Site-URL in der DB ist genau diese, der Port muss im Host-Header stehen).
- Die DB-Adresse ermittelt `up.sh` per `container inspect wp-db` und gibt sie als `WORDPRESS_DB_HOST` an `wp-app`; sie wird in `wp-config.php` nachgezogen.

## Logs (alle unter `build/`, git-ignoriert)

- `php-error.log`: PHP-Fehler und `WP_DEBUG_LOG` (gleiche Datei)
- `fpm-error.log`: PHP-FPM-Master
- `nginx-error.log`: nginx
- Zugriffslogs sind aus.

## Preload ein- und ausschalten (FPM neu laden)

In Schritt 1b geprüft: Ein Reload des FPM-Masters mit `USR2` liest die ini-Dateien neu ein und führt `opcache.preload` neu aus. Beides funktioniert in beide Richtungen.

```
# aktivieren (build/preload.php muss existieren)
container exec wp-app cp /usr/local/etc/php/preload.ini.disabled /usr/local/etc/php/conf.d/preload.ini
container exec wp-app bash -c 'kill -USR2 $(cat /run/php-fpm.pid)'

# deaktivieren
container exec wp-app rm /usr/local/etc/php/conf.d/preload.ini
container exec wp-app bash -c 'kill -USR2 $(cat /run/php-fpm.pid)'
```

FPM läuft als Daemon (`start.sh`), nicht als PID 1.

## Seiten und Abläufe

- `pages.txt`: 13 öffentliche Pfade (der 404-Pfad liefert 404, alle anderen 200).
- `flows.json`: zwei Abläufe mit Zustand (Warenkorb mit Cookie-Sitzung, Kontaktformular). Der CF7-Schritt muss als `multipart/form-data` gesendet werden (`"encoding": "multipart"`). CF7 antwortet im Container mit `mail_failed`, weil kein Mailserver vorhanden ist. Das ist deterministisch.

## Treiber und End-to-End-Prüfung

- `drive.php <basis-url> <out-dir> [--repeat=N] [--normalize=normalize.json]` ruft `pages.txt` und `flows.json` ab und schreibt je Abruf `<out>/<lauf>/<name>.html` (normalisiert) und `<name>.raw.html` (unverändert). Läuft auf dem Mac.
- `normalize.json`: Muster nur für Werte, die sich nachweislich zwischen zwei Läufen ohne Preload ändern (Nonces, Zeitstempel, `uniqid`, zufällig gewählte verwandte Produkte). Jedes Muster hat einen Namen.
- `bash corpus/wordpress/preload-e2e.sh`: Reset, Aufwärmen mit Sonde, `phppc preload`, Lauf A (ohne) und B (mit Preload), Vergleich von Antworten und PHP-Log. Exit 0 nur bei Gleichheit. Ergebnisse unter `build/` (`preload-report.json`, `out-a`, `out-b`, `log-a.txt`, `log-b.txt`). Am Ende ist der Preload ausgeschaltet.
- Reihenfolge: `up.sh` -> `setup.sh` -> `preload-e2e.sh`.
