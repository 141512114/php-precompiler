# Konzept: PHP Precompiler

> Arbeitsdokument. Legt fest, *was* das Projekt tut, *warum* das schneller ist und
> *woran* wir merken, dass es funktioniert. Alles, was hier nicht steht, ist
> ausdrücklich nicht Teil des Projekts.

---

## 1. Die Ausgangsfrage: Wo geht die Zeit wirklich hin?

Bevor irgendetwas optimiert wird, muss klar sein, was ein PHP-Request eigentlich kostet.
Der Lebenszyklus:

| Phase | Was passiert | Kosten |
|---|---|---|
| 1. SAPI | Apache/FPM nimmt den Request an | fix, nicht beeinflussbar |
| 2. Compile | Lexing → Parsing → Bytecode | **von OPcache bereits eliminiert** |
| 3. Bootstrap | Autoloader, Config, DI-Container, Routing | läuft bei **jedem** Request neu |
| 4. Applikation | DB-Queries, externe APIs, Business-Logik | dominiert typischerweise |
| 5. Rendering | Templates → HTML | moderat |

### Was OPcache bereits löst

Seit PHP 5.5 ist OPcache Teil des Kerns und hält den kompilierten Bytecode **pro Datei**
im Shared Memory. Seit 7.4 gibt es Preloading (`opcache.preload`), das Klassen und
Funktionen persistent über Requests hinweg im Speicher hält. Seit 8.0 gibt es JIT.

**Konsequenz:** Phase 2 ist gelöst. Dateien zusammenzuführen, um „Parsing zu sparen",
spart in der Praxis nur einige `stat()`-Aufrufe — Mikrosekunden. Das ist kein Produkt.

### Was OPcache *nicht* löst

Hier liegt der eigentliche Hebel:

- **Bootstrap wird jedes Mal ausgeführt.** Der Bytecode ist gecacht, aber der Container
  wird bei jedem Request neu aufgebaut, die Config neu geparst, Routen neu registriert.
  OPcache cached *Code*, nicht *Zustand*.
- **Autoloading kostet.** Pro Klasse ein `spl_autoload`-Aufruf plus Dateisystem-Lookups.
- **Tote Zweige werden ausgewertet.** `if (ENV === 'prod')` wird zur Laufzeit geprüft,
  obwohl das Ergebnis zur Deploy-Zeit feststeht.
- **Applikationslogik und I/O** — außerhalb unseres Zugriffs.

> **Neuformulierung des Projektziels:** Nicht *„Parsing sparen"*, sondern
> ***„Ausführung sparen"***. Alles, was zur Deploy-Zeit entschieden werden kann,
> soll nicht zur Request-Zeit entschieden werden.

---

## 2. Das Stufenmodell

Fünf Stufen, jede einzeln nutzbar und einzeln messbar. Keine Stufe wird begonnen,
bevor die vorherige verifiziert ist.

### Stufe 0 — Statische Analyse *(Fundament)*

Vollständiger Include-Graph über einen echten PHP-Parser (AST), nicht über Reguläre
Ausdrücke. Liefert für jeden Include: Typ, Position, Pfadausdruck, Kontext
(Top-Level? bedingt? in Funktion?) und ob der Pfad statisch auflösbar ist.

*Performance-Gewinn: keiner. Voraussetzung für alles Weitere.*

### Stufe 1 — Preload-Generator

Aus dem Graph automatisch eine `opcache.preload`-Datei generieren, die alle
erreichbaren Klassen beim Serverstart in den Speicher lädt.

*Gewinn: real und messbar. Risiko: sehr gering, da PHP-eigene Infrastruktur.*
*Bestes Verhältnis von Aufwand zu Wirkung.*

### Stufe 2 — Sicheres Include-Inlining

Includes einbetten — aber **nur dort, wo Semantik-Erhaltung bewiesen ist**
(Kriterien in Abschnitt 3). Alle übrigen bleiben unverändert.

*Gewinn: gering. Wert liegt im Aufbau der Transformations-Infrastruktur.*

### Stufe 3 — Partial Evaluation *(der eigentliche Kern)*

Was zur Deploy-Zeit feststeht, wird zur Deploy-Zeit berechnet:

- Konstanten falten (`define`-Werte direkt einsetzen)
- Tote Zweige eliminieren (`if (false)` und alles darin entfernen)
- Autoloader eliminieren: Klassenauflösung statisch in eine Classmap überführen
- Bootstrap-Zustand vorab berechnen und als Code serialisieren

*Hier liegt der Unterschied zwischen „nettes Experiment" und „nützliches Werkzeug".*

### Stufe 4 — Output-Fragment-Caching

Nicht Code cachen, sondern gerenderten HTML-Output mit markierten dynamischen Löchern
(ESI-artig). Größter denkbarer Gewinn — Faktor 10–100 statt einstelliger Prozente.

*Anderes Problem, anderes Projekt. Hier nur als Perspektive vermerkt.*

---

## 3. Korrektheitsmodell

> **Grundregel: Im Zweifel nicht transformieren.**
>
> Ein Precompiler, der 30 % schneller ist und 1 % der Seiten kaputt macht, ist
> unbrauchbar. Ein Precompiler, der 5 % schneller ist und nie etwas kaputt macht,
> ist ein Werkzeug.

Daraus folgt eine **Whitelist-Architektur**: Eine Transformation wird nur angewendet,
wenn bewiesen ist, dass sie sicher ist. Alles Unbekannte bleibt unangetastet.
Nicht: „alles transformieren außer den bekannten Problemfällen".

### Warum `include` kein Textbaustein ist

`include` ist ein **Laufzeit-Ausdruck** mit eigener Semantik. Naives Einfügen des
Dateiinhalts bricht mindestens:

| Fall | Was bricht |
|---|---|
| `return` in inkludierter Datei | wird zum Rückgabewert des Includes — beim Inlining verlässt es plötzlich die umgebende Funktion |
| `include_once` / `require_once` | Laufzeit-Buchhaltung; Inlining kann Code doppeln → `Cannot redeclare` |
| `__DIR__`, `__FILE__`, `__LINE__` | zeigen nach dem Inlining auf die falsche Datei — **gelöst, siehe unten** |
| `__halt_compiler()` | beendet die Kompilierung der Datei; würde beim Einbetten den Rest der Elterndatei abschneiden |
| bedingter Include | `if (…) include …` wird bedingungslos eingebettet |
| gemischte HTML/PHP-Dateien | naives Tag-Strippen erzeugt syntaktisch invaliden Code |
| dynamischer Pfad | `include $file;` ist statisch nicht auflösbar |
| Include als Wert | `$config = include 'cfg.php';` |

### Bedingungen für sicheres Inlining

**Alle** müssen erfüllt sein:

1. Pfad ist statisch auswertbar (Literal, `__DIR__ . 'literal'`, Konstante mit bekanntem Wert)
2. Include steht im Top-Level-Scope — nicht in Funktion, Methode oder Closure
3. Include steht nicht in bedingtem Kontext (`if`, Schleife, `try`, `switch`, `match`)
4. Der Include-Ausdruck wird nicht als Wert verwendet
5. Die Zieldatei enthält kein Top-Level-`return`
6. Bei `*_once`: die Datei wird im gesamten Graph genau einmal erreicht
7. Die Zieldatei enthält kein `__halt_compiler()`
8. Die Zieldatei deklariert keinen kollidierenden `namespace` und kein abweichendes
   `declare(strict_types=…)`
9. Der Include-Graph ist zyklenfrei

`__DIR__`, `__FILE__` und `__LINE__` erscheinen bewusst **nicht** in dieser Liste —
sie werden vorher aufgelöst.

### Magische Konstanten: auflösen statt blockieren

Diese drei Konstanten hängen ausschließlich davon ab, in welcher Datei und Zeile
sie stehen. Beides ist zur Compile-Zeit exakt bekannt. Sie zu blockieren würde
Information wegwerfen, die wir bereits haben.

Stattdessen werden sie vor der Analyse zu Literalen aufgelöst:

```php
// views/head.php, Zeile 4
$logo = __DIR__ . '/img/logo.svg';

// wird zu:
$logo = '/var/www/app/views' . '/img/logo.svg';
```

Drei Eigenschaften machen das sicher:

- **Token-Ebene statt Text.** Der Tokenizer liefert `T_DIR` nur dort, wo die
  Konstante tatsächlich ausgewertet wird — nicht in `"__DIR__"` und nicht in
  `// __DIR__`.
- **Keine Zeilenverschiebung.** Die Ersetzung fügt keine Umbrüche hinzu. Ein
  `__LINE__` weiter unten in derselben Datei löst deshalb weiterhin korrekt auf.
- **`__LINE__` behält die Originalzeile.** Eine Fehlermeldung zeigt damit auf die
  Quelldatei, nicht auf die Position im Kompilat.

Die Auflösung geschieht in `SourceRepository`, *bevor* analysiert wird. Analyse und
Compiler sehen deshalb denselben Text — und nur dann passen die Byte-Offsets der
Includes zu dem, was ersetzt wird. Nebeneffekt: Aus
`require __DIR__ . '/config.php'` wird ein triviales Literal, das die Pfadanalyse
ohne Sonderbehandlung auflöst.

**Der Preis:** Das Kompilat enthält absolute Pfade und gilt nur an dem Ort, an dem
es entstanden ist. Konkret heißt das:

- Die Kompilierung muss **am Zielort** laufen, nicht auf einem Buildserver mit
  anderer Verzeichnisstruktur.
- Bei Symlink-Deployments (`current` → `releases/42`) wird der aufgelöste
  Release-Pfad eingebacken. Das ist korrekt — PHP löst in `__FILE__` ebenfalls
  Symlinks auf — erzwingt aber eine Neukompilierung pro Release.
- Der Cache-Schlüssel enthält den absoluten Pfad der Wurzeldatei und sorgt dafür
  von selbst: ein anderer Ort ergibt einen anderen Schlüssel.

Wer das nicht will, schaltet die Auflösung ab
(`Compiler::withoutMagicConstantResolution()`). Dann gilt wieder der alte Blocker,
und das Kompilat bleibt verschiebbar — auf Kosten der Einbettungsquote.

**Nicht aufgelöst** werden `__FUNCTION__`, `__METHOD__`, `__CLASS__` und
`__TRAIT__`. Sie hängen am umgebenden Scope, nicht an der Datei; da nur auf
oberster Ebene eingebettet wird, ändert sich ihr Wert durch das Einbetten nicht.
`__NAMESPACE__` fällt bereits unter Kriterium 8.

### Was das Einbetten sonst noch verändert

Zwei Verhaltensänderungen bleiben, die keinen Blocker rechtfertigen, aber bekannt
sein sollten:

- `get_included_files()` listet eingebettete Dateien nicht mehr auf.
- Stacktraces und `debug_backtrace()` nennen die einbettende Datei.

### Korrekte Konkatenation

Statt PHP-Tags zu strippen, wird der eingebettete Inhalt als **eigenständiger Block**
eingesetzt und der umgebende PHP-Kontext sauber geschlossen und wieder geöffnet:

```php
// aus:
<?php include 'view.php'; ?>

// wird:
<?php /* >>> inlined: view.php */ ?><div>…</div><?php /* <<< end */ ?>
```

Damit sind gemischte HTML/PHP-Dateien kein Sonderfall mehr, sondern der Normalfall.

### Ein belassenes Include ist kein Fehler

Die Kriterien oben führen dazu, dass viele Includes stehen bleiben — auf `index.php`
etwa die Hälfte. Das ist der Normalfall und kein Mangel: Das `include`-Statement
bleibt unverändert im Kompilat und funktioniert zur Laufzeit exakt wie zuvor.

Daraus folgen drei Regeln:

1. **Der Compiler bricht deswegen nie ab.** Er überspringt das Include, protokolliert
   den Grund und macht weiter.
2. **Das Caching setzt deswegen nie aus.** Ein nicht gecachtes Ergebnis würde bei
   *jedem* Request neu berechnet — der Precompiler machte die Seite dann langsamer
   statt schneller.
3. **Die Ausgabe stellt es nicht wie einen Fehler dar.** Rot ist echten Problemen
   vorbehalten, sonst liest sich eine völlig gesunde Analyse wie eine Fehlerliste.

Der Bericht trennt deshalb zwei Arten von Gründen:

| Art | Bedeutung | Beispiele |
|---|---|---|
| **Blocker** | Entscheidung. Alles in Ordnung. | steht in einer Funktion, bedingter Kontext, Top-Level-`return`, dynamischer Pfad |
| **Problem** | Da stimmt etwas nicht. | Zieldatei fehlt oder ist unlesbar, Include-Zyklus |

Ein Problem ist auch ohne Precompiler eines: eine fehlende Include-Datei lässt die
Seite zur Laufzeit ohnehin sterben. Nur diese Kategorie rechtfertigt eine Meldung —
und nur sie färbt den Exit-Code von `phppc analyze`.

### Der Rückfall: im schlimmsten Fall wirkungslos, nie schädlich

Genau ein Fall geht wirklich schief: Das zusammengesetzte Ergebnis lässt sich nicht
mehr parsen. Das wäre ein Fehler im Precompiler selbst.

Auch dann wird nicht abgebrochen. Der Lauf fällt auf die unveränderte Quelle zurück,
meldet den Parse-Fehler — und das Ergebnis bleibt cachebar. Der Precompiler ist damit
im schlimmsten Fall ein No-op.

| Status | Bedeutung | Cachebar |
|---|---|---|
| `COMPILED` | mindestens ein Include eingebettet, Ergebnis gültig | ja |
| `UNCHANGED` | nichts war sicher einbettbar | ja |
| `FALLBACK` | Kompilat war ungültig → Rückfall auf die Quelle | ja |
| `SOURCE_INVALID` | schon die Quelldatei parst nicht | ja |

Dass die letzte Spalte durchgehend „ja" lautet, ist Absicht und der ganze Punkt
dieser Tabelle.

### Verifikation

- **Syntaxprüfung** des Ergebnisses vor jeder Auslieferung, in-process über
  `PhpToken::tokenize($source, TOKEN_PARSE)`. PHP parst dabei vollständig und wirft
  bei Fehlern einen `ParseError`, ohne den Code auszuführen — im Gegensatz zu
  `php -l` ohne Unterprozess, was zählt, sobald die Prüfung im Request-Pfad landet.
  Die Abdeckung ist dieselbe: beide parsen nur und erkennen etwa keine doppelten
  Deklarationen.
- **Differential Testing** ist der einzige Test, der wirklich zählt:
  Original ausführen → kompiliert ausführen → Output byte-genau vergleichen.
  Zusätzlich verglichen werden: Exit-Code, ausgelöste Fehler/Warnungen, Header.
- **Negativ-Fixtures**: Für jede Bruchstelle aus der Tabelle oben existiert eine
  Fixture, und der Test besteht darin, dass der Analyzer sie als *nicht inline-fähig*
  klassifiziert. Ein Fehlalarm in diese Richtung ist harmlos; das Gegenteil nicht.

---

## 4. Cache-Invalidierung

Der aktuelle Cache prüft nur die `mtime` der Hauptdatei. Für eine Datei, die aus
*n* Quellen zusammengesetzt ist, ist das strukturell falsch — eine Änderung an einem
Include bleibt unbemerkt.

**Zielmodell:**

- Cache-Eintrag besteht aus *Inhalt* + *Manifest*
- Manifest enthält alle Dateien des Graphen mit Pfad und Hash
- `has()` gilt nur als erfüllt, wenn **jede** Datei des Manifests unverändert ist
- Der Cache-Key enthält eine **Compiler-Versionsnummer**, damit ein Upgrade des
  Precompilers sämtliche Caches automatisch invalidiert
- Schreiben erfolgt atomar (temp-Datei + `rename`), sonst liest ein paralleler
  Request halbfertigen Code

---

## 5. Benchmark-Disziplin

Ohne Messung ist jede Aussage über Performance eine Vermutung.

**Baseline-Matrix** — gemessen wird immer gegen alle vier:

1. OPcache aus
2. OPcache an ← **die einzige faire Baseline**
3. OPcache + Preloading
4. OPcache + Preloading + Precompiler

Gegen Variante 1 zu messen wäre unehrlich, weil kein Produktionssystem so läuft.

**Setup:** identische Container, `wrk` oder `ab`, Auswertung über p50/p95/p99 —
nicht über Mittelwerte, die Ausreißer verstecken.

**Erfolgskriterium vorab festlegen**, nicht nachträglich:
> ≥ 5 % Verbesserung bei p95 gegenüber Variante 3, bei byte-identischem Output.

Wird das nicht erreicht, ist die betreffende Stufe gescheitert — und das ist ein
verwertbares Ergebnis, kein Misserfolg.

---

## 6. Deployment-Modell

| Weg | Beschreibung | Bewertung |
|---|---|---|
| **A** | `auto_prepend_file` in php.ini/vhost | Kein Eingriff in fremden Code, greift vor jedem Request. Kommt dem README-Ziel am nächsten. |
| **B** | Composer-Paket + manuelles `require` | Explizit und gut testbar. Ideal während der Entwicklung. |
| **C** | CLI-Build-Step (`phppc compile`) | **Sicherster Weg für Produktion**, weil die Kompilierung nicht im Request-Pfad liegt. |
| **D** | PHP-Extension in C | README „Version 2". Erst sinnvoll, wenn das Konzept in PHP validiert ist. |

**Empfehlung:** **C** als Produktionsmodell, **A** als Komfort-Schicht, die bei
fehlendem Cache auf C zurückfällt. **B** für die Entwicklung.

Wichtig: Kompilierung im Request-Pfad (der aktuelle Stand) bedeutet, dass der *erste*
Besucher nach einem Deploy die volle Kompilierzeit bezahlt — und bei parallelen
Requests mehrere Besucher gleichzeitig dasselbe kompilieren. Deshalb ist C das Ziel.

---

## 7. Scope-Abgrenzung

Ausdrücklich **nicht** Teil dieses Projekts:

- **Kein Ersatz für OPcache.** Das Projekt baut darauf auf, es konkurriert nicht damit.
- **Kein HTTP-/Page-Cache.** Varnish, Nginx-Cache und ESI lösen ein anderes Problem.
- **Kein Bundler.** Dies ist nicht Webpack für PHP.
- **Keine Framework-Integration** in Version 1. Erst muss der Kern stimmen.

---

## 8. Nächste Schritte

- [x] Konzept festhalten *(dieses Dokument)*
- [x] Stufe 0: Token-basierte Analyse
- [x] Negativ-Fixtures für alle Bruchstellen aus Abschnitt 3
- [x] Differential-Test-Harness
- [x] Cache-Manifest statt einfacher mtime-Prüfung
- [x] Magische Konstanten auflösen statt blockieren
- [ ] Benchmark-Setup und Baseline-Messung
- [ ] Stufe 1: Preload-Generator
- [ ] Konstanten aus `define()`/`const` in die Pfadauflösung einspeisen
      *(`TokenScanner` nimmt bereits eine Konstantenliste entgegen — sie wird nur
      noch nicht befüllt)*
