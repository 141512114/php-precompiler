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
- `normalize.json`: Muster nur für Werte, die sich nachweislich zwischen zwei Läufen ohne Preload ändern (Nonces, Zeitstempel, `uniqid`, CF7-Hash). Jedes Muster hat einen Namen und eine Begründung (`reason`). Der Typ `product-items` ersetzt bei zufällig gewählten Produktlisten (verwandte, beliebte Produkte) nur die einzelnen Produkteinträge durch einen Platzhalter. Abschnittsrahmen, Überschrift und Anzahl der Einträge bleiben im Vergleich. Die Auswahl selbst ist zufällig (die ID-Menge wich zwischen Läufen ab), daher wird nur die Anzahl verglichen.
- `status/preload-status.php`: meldet als JSON die Anzahl vorgeladener Funktionen, Klassen und Skripte aus `opcache_get_status()` (oder `null`). Der End-to-End-Lauf kopiert die Datei für die Dauer des Laufs in das git-ignorierte Docroot und entfernt sie am Ende.
- `bash corpus/wordpress/preload-e2e.sh`: Reset, Aufwärmen mit Sonde, `phppc preload`, Lauf A (ohne) und B (mit Preload), dann der Vergleich:
  1. **Preload AUS/AN wird in FPM geprüft:** A muss `null` melden, B einen nicht leeren Status. Sonst Abbruch mit Exit 1 (ein stilles Ignorieren von `opcache.preload` fiele sonst nicht auf).
  2. **Antworten** (normalisiert) von A und B müssen identisch sein.
  3. **PHP-Log der Request-Phase:** Das Log von B ohne die Startzeilen muss dem Log von A entsprechen.
  4. **Startwarnungen von B** (vor dem ersten Request) sind nur erlaubt, wenn es `Can't preload unlinked class X` ist und X im Bericht unter `unlinked` steht. Alles andere ist ein Fehler.
  Exit 0 nur, wenn alles zutrifft. Ergebnisse unter `build/` (`preload-report.json`, `out-a`, `out-b`, `log-a.txt`, `log-b-start.txt`, `log-b-requests.txt`). Der Bericht wird mit Zählern ausgegeben (nicht mit den Dateilisten). Am Ende ist der Preload ausgeschaltet.
- Reihenfolge: `up.sh` -> `setup.sh` -> `preload-e2e.sh`.

## Statische Abdeckung (Konstantenauflösung)

- `bash corpus/wordpress/coverage.sh`: misst, wie viele der aufgezeichneten Dateien der Include-Graph ab `site/index.php` findet, auf beiden Wegen der Konstantenauflösung:
  1. `dump-constants.php` bootet WordPress per CLI für `GET /` und schreibt die echten Benutzerkonstanten nach `build/constants.json`. Namen, die nach Zugangsdaten aussehen (Passwort, Schlüssel, Salts, `DB_*`), lässt es weg.
  2. `phppc coverage` statisch: Konstanten nur aus dem Code, in Ausführungsreihenfolge (`build/coverage-static.json`).
  3. `phppc coverage --constants=build/constants.json`: Start mit den echten Werten (`build/coverage-runtime.json`).
  4. `fragments.php`: Fragment-Einstufung der Includes ab `site/index.php` und der ausgebenden Dateien, geschält unter den Annahmen S0 bis S2 (`build/fragments-report.json`). Läuft auch einzeln: `php fragments.php <site> <aufzeichnungen> <bericht.json>` im Container.
- Voraussetzung sind die Aufzeichnungen aus `preload-e2e.sh` in `build/recordings`. `coverage.sh` ändert daran nichts.
- Der Bericht nennt gefunden (sicher/unsicher), fehlend, zusätzlich, die Quote, die häufigsten Lückengründe, die fehlenden Dateien nach Bereich, die Einstiegspunkte und die Annahmen der Analyse.
