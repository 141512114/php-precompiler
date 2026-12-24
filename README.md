# PHP Precompiler/Caching
Das Projekt „PHP Precompiler/Caching“ untersucht effiziente Möglichkeiten zur Verwaltung, Optimierung und Bereitstellung von PHP-Dateien mit verbesserter Leistung.
Das Projekt zielt zwar nicht darauf ab, den Markt zu revolutionieren, konzentriert sich jedoch auf das Experimentieren mit praktischen Techniken wie Vorkompilierung, intelligentem Caching und minimalem Laufzeitaufwand. Sein vorrangiges Ziel ist es, als Testumgebung für die persönliche Weiterentwicklung zu dienen und ein besseres Verständnis dafür zu gewinnen, wie die PHP-Leistung in kontrollierten Umgebungen verbessert werden kann.

Im Laufe der Zeit kann sich das Projekt weiterentwickeln, je nachdem, welche Erkenntnisse gewonnen werden und welche Herausforderungen sich ergeben.

## Stand

Das Konzept vom 25.08.2026 ist in den Projektnotizen außerhalb des Repos
festgehalten — inklusive der Begründung, warum reines Zusammenführen von Dateien
in einer Welt mit OPcache kaum etwas bringt, und wo der Hebel stattdessen liegt.

Die Analyse arbeitet über den PHP-Tokenizer statt über reguläre Ausdrücke und kommt
ohne externe Abhängigkeiten aus. Eingebettet wird nur, was nachweislich
semantik-erhaltend ist; alles andere bleibt unangetastet.

```bash
php bin/phppc analyze bench/app/deep.php         # Include-Graph und Sicherheitsbewertung
php bin/phppc compile bench/app/deep.php [ziel.php] # Kompilieren (Ausgabe nach stdout oder Ziel)
php bin/phppc compile --fragments=/abs/cache bench/app/deep.php ziel.php   # mit Fragment-Cache
php bin/phppc preload <aufnahmen> <preload.php>  # OPcache-Preload-Datei aus Aufzeichnungen
php bin/phppc coverage bench/app/deep.php <aufnahmen> # Abdeckung des Graphen gegen Aufzeichnungen
composer test                                    # Testsuite
```

Der Analyse-Befehl begründet für jedes Include einzeln, warum es eingebettet werden
darf oder eben nicht — zum Beispiel „Zieldatei enthält ein return auf oberster Ebene"
oder „Include steht in einem bedingten Kontext".

`__DIR__`, `__FILE__` und `__LINE__` werden vor der Analyse zu Literalen aufgelöst,
statt eine Einbettung zu verhindern. Das Kompilat ist dadurch an seinen Entstehungsort
gebunden; `Compiler::withoutMagicConstantResolution()` schaltet das ab.

### Konstanten im Include-Pfad

Pfade wie `ABSPATH . WPINC . '/load.php'` löst der Graph auf, indem er `define()` und
`const` in Ausführungsreihenfolge mitführt. Jede solche Auflösung ist `sicher` (Wert
eindeutig) oder `unsicher` mit Gründen, etwa einer zweiten, abweichenden Definition.
Das dient nur der Analyse: Ein Include mit Konstante im Pfad wird nie eingebettet.
`phppc coverage` misst, wie viele der aufgezeichneten Dateien der Graph findet, mit
`--constants=<datei.json>` zum Vergleich auch ausgehend von den echten Werten nach dem
Booten.

### Fragment-Cache

`phppc compile --fragments=<verzeichnis>` ersetzt jeden Include, dessen Ausgabe nur
von festen `$_GET`-Schlüsseln und Benutzerkonstanten abhängt, durch einen Aufruf von
`General\Fragment\FragmentCache::render()`. Beim ersten Request wird der Include
ausgeführt und seine Ausgabe gespeichert, danach nur noch die Datei ausgegeben. Der
Cache-Schlüssel enthält die Fragment-ID (Pfad und Inhalt aller beteiligten Dateien),
die PHP-Version, die Werte der Konstanten und der `$_GET`-Schlüssel.

Ob ein Include cachebar ist, entscheidet eine Whitelist über die Tokens des Ziels
(erlaubte Funktionen, Konstrukte, lokale Variablen, lesender Zugriff auf
`$_GET['…']`). Alles andere bleibt dynamisch und wird wie bisher eingebettet oder
belassen. `phppc analyze` zeigt je Include die Einstufung, bei dynamischen mit Grund,
etwa `dynamisch (variable: $rows)` oder `dynamisch (superglobal: $_SERVER)`.

Kommt auf der Seite ein Include vor, dessen Ziel nicht feststeht, wird dort gar nichts
gecacht (`seite-scope: include`). Das gilt auch für Pfade mit Benutzerkonstanten wie
`require ROOT . '/x.php'`: Ihr Wert kann zur Laufzeit ein anderer sein als in der Analyse.

Wirft ein Fragment oder meldet es eine Warnung, wird die Ausgabe nicht gespeichert.
Fehlt das Verzeichnis oder ist es nicht beschreibbar, läuft der Include jedes Mal.

Grenzen und Risiken:

- **Das Cache-Verzeichnis ist eine Angriffsfläche.** Wer es beschreiben kann, kann
  HTML in die Seite schleusen. Es gehört außerhalb des Document Root und darf nur für
  den PHP-Nutzer beschreibbar sein. Der Pfad muss absolut sein, er steht wörtlich im
  Kompilat.
- **Speicherplatz:** Jeder neue Wert eines `$_GET`-Schlüssels erzeugt einen neuen
  Eintrag. Für die Messung egal, im Produktivbetrieb bräuchte es eine Begrenzung.
- **Nach jeder Änderung neu bauen.** Ohne neuen Build liefern Treffer die alte
  Ausgabe. Ein neuer Build ändert die Fragment-ID, alte Einträge werden nicht mehr
  getroffen (aber auch nicht gelöscht).
- **ini-Einstellungen** wie `default_charset` oder `display_errors` gelten zwischen
  Build und Request als gleich.
- **Kleine Verhaltensunterschiede** wie beim Einbetten: Bei einem Treffer fehlen die
  Dateien des Fragments in `get_included_files()`, und `error_get_last()` ist vor
  jedem frischen Rendern zurückgesetzt.

### Preloading

`bin/preload-recorder.php` wird per `auto_prepend_file` vor jeden Request gehängt und
zeichnet auf, welche Dateien tatsächlich geladen werden. `phppc preload` macht daraus
eine Preload-Datei, prüft sie in einem eigenen PHP-Prozess (`--bootstrap`,
`--preload-user`) und trägt fehlende Elternklassen nach. `--report` schreibt dazu
einen JSON-Bericht mit Abdeckung und nicht verlinkbaren Klassen.

### Korpus und Messungen

- `corpus/wordpress/`: reproduzierbarer WordPress-Shop (WooCommerce, Yoast SEO,
  Contact Form 7, Storefront) als realistischer Prüfstein für den Preload-Generator.
  Ablauf in [`corpus/wordpress/README.md`](corpus/wordpress/README.md).
- `bench/`: Benchmark-Harness für die Zahlen im Paper. Sechs Varianten von „OPcache aus"
  bis zur statischen Obergrenze, darunter der Fragment-Cache, verschachtelte Durchgänge, Robustheitsprüfung je
  Kennzahl. Details in [`bench/README.md`](bench/README.md).

### Caching auf Abruf: `auto_cache.php`

Wer keinen Build-Schritt einrichten will, bindet `auto_cache.php` als erste Anweisung
des Einstiegsskripts ein:

```php
<?php
require_once __DIR__ . '/php-precompiler/auto_cache.php';
```

Alternativ ganz ohne Änderung am Projekt per `php.ini`:
`auto_prepend_file = /pfad/zu/php-precompiler/auto_cache.php`.

Der erste Request kompiliert das Skript und legt es mit Manifest im Cache ab, alle
weiteren führen nur noch das Kompilat aus (per `include`, damit OPcache greift).
Ändert sich eine beteiligte Datei, wird neu kompiliert. Gibt es nichts einzubetten,
merkt sich der Cache das und das Original läuft unverändert.

Optional vor dem Einbinden: `define( 'PHPPC_CACHE_DIR', … )` (Standard: `cache/`
neben `auto_cache.php`) und `define( 'PHPPC_DISABLE', TRUE )` zum Abschalten.

Grenzen:

- Code vor dem Einbinden ist schon gelaufen und wird aus dem Kompilat entfernt; nur
  `declare`, `namespace` und `use` bleiben stehen. Steht das Einbinden nicht auf
  oberster Ebene (etwa in einem `if`), läuft dieser Code doppelt.
- Die Gültigkeit prüft das Manifest über einen Hash jeder beteiligten Datei, und zwar
  bei jedem Request. Das ist korrekt, kostet aber Zeit.
- Unter Apache sperrt eine `.htaccess` das Cache-Verzeichnis. Bei anderen Servern gehört
  es aus dem Document Root heraus, sonst ist der kompilierte Quelltext abrufbar.
- Laut Konzept (Abschnitt 6) gehört die Kompilierung in den Build-Schritt, nicht in den
  Request-Pfad. `auto_cache.php` ist die bequeme Variante; empfohlen bleibt
  `phppc compile` beim Deployment.

## Geplant

Eine kurze Auflistung der für dieses Projekt geplanten Funktionen und ihrer möglichen Verwendung.

Ursprünglich standen hier auch `phppc compile` und das Caching auf Abruf über
`auto_cache.php`. Beides ist inzwischen umgesetzt (siehe oben).

Dieses Projekt wird im Wesentlichen eine primitivere Form des Cachings sein (glaube ich), sodass es seinen „Konkurrenten“ unterlegen sein wird.

### Version 2

Könnte eine robustere, in C/C++ programmierte Software sein und einige Verbesserungen gegenüber der PHP-Version bieten.
