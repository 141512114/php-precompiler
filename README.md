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
php bin/phppc analyze index.php                  # Include-Graph und Sicherheitsbewertung
php bin/phppc compile index.php [ziel.php]       # Kompilieren (Ausgabe nach stdout oder Ziel)
php bin/phppc preload <aufnahmen> <preload.php>  # OPcache-Preload-Datei aus Aufzeichnungen
php bin/phppc coverage index.php <aufnahmen>     # Abdeckung des Graphen gegen Aufzeichnungen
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
- `bench/`: Benchmark-Harness für die Zahlen im Paper. Fünf Varianten von „OPcache aus"
  bis zur statischen Obergrenze, verschachtelte Durchgänge, Robustheitsprüfung je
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
