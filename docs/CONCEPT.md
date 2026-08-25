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
| `__DIR__`, `__FILE__`, `__LINE__` | zeigen nach dem Inlining auf die falsche Datei |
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
7. Die Zieldatei enthält keine `__DIR__`/`__FILE__`/`__LINE__`-Referenzen
   *(oder diese werden durch die korrekten Literale substituiert)*
8. Die Zieldatei deklariert keinen kollidierenden `namespace` und kein abweichendes
   `declare(strict_types=…)`
9. Der Include-Graph ist zyklenfrei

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

### Verifikation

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
- [ ] Stufe 0: AST-basierte Analyse *(in Arbeit)*
- [ ] Negativ-Fixtures für alle Bruchstellen aus Abschnitt 3
- [ ] Differential-Test-Harness
- [ ] Cache-Manifest statt einfacher mtime-Prüfung
- [ ] Benchmark-Setup und Baseline-Messung
- [ ] Stufe 1: Preload-Generator
