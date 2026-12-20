# Benchmark-Harness

Erzeugt die Zahlen für Abschnitt 4 des Papers und füllt das Platzhalter-Register
aus `Paper_Geruest.docx`.

## Ausführen

Im Container, aus dem Projektverzeichnis:

```bash
bash bench/build.sh          # Kompilate für Variante 4 erzeugen
bash bench/run.sh 2000 100 5 # Requests je Messpunkt, Warmup, Durchgänge
```

`run.sh` ruft am Ende selbst `report.php` auf. Ergebnisse:

| Datei | Inhalt |
|---|---|
| `bench/results/platzhalter.txt` | alle Werte, die im Paper als `[[…]]` stehen — direkt übertragbar |
| `bench/results/results.json` | vollständige Zahlen inklusive Werte je Durchgang |
| `bench/results/environment.json` | PHP-Version, Requestzahl, Zeitpunkt |
| `bench/results/raw/runN/` | Rohdaten, eine NDJSON-Zeile je Request |

`report.php` lässt sich auch allein auf einem anderen Ordner ausführen: `BENCH_RESULTS_DIR=<ordner> php bench/report.php` liest `<ordner>/raw/` und schreibt die Ergebnisse dorthin. Fehlen v6- oder list-Rohdaten, steht beim Fragment-Cache „—“ statt „ja“ oder „NEIN“.

## Was in `platzhalter.txt` steht

Jeder rote Platzhalter aus `Paper_v1.docx` hat dort einen Wert. Neben den
Messreihen sind das:

| Platzhalter | Herkunft |
|---|---|
| `[[N_RUNS]]` | Anzahl der Durchgänge |
| `[[DELTA_v3v2]]` | Beitrag des Preloadings allein, CPU-Zeit |
| `[[DELTA_cpu]]` | Precompiler gegenüber Konfiguration 3 |
| `[[DELTA_ceiling]]` | Obergrenze gegenüber Konfiguration 3 |
| `[[ANTEIL_REALISIERT]]` | wie viel der Obergrenze der Precompiler ausschöpft |
| `[[KRITERIUM]]` | „erfüllt" oder „verfehlt", passt in den Satz im Paper |
| `[[CO2_FAKTOR]]` | Emissionsfaktor aus `energy.json` |
| `[[REPO_URL]]` | aus `.git/config`, SSH wird zu HTTPS umgeschrieben |

Ist ein Wert als *nicht robust* markiert, steht der Hinweis direkt daneben.
Solche Werte gehören nicht ins Paper.

## Die sechs Varianten

| | OPcache | Preloading | Quelle |
|---|---|---|---|
| v1 | aus | – | `bench/app` |
| v2 | an | – | `bench/app` |
| v3 | an | ja | `bench/app` |
| v4 | an | ja | `bench/app-compiled` |
| v5 | an | ja | `bench/app-static` — Obergrenze |
| v6 | an | ja | `bench/app-fragments` — Kompilat mit `--fragments` |

v6 nutzt das Cache-Verzeichnis `/tmp/phppc-fragment-cache/` (änderbar über `BENCH_FRAG_DIR`). Es liegt bewusst nicht im Projektordner: Der ist vom Mac in den Container eingehängt, und jeder Dateizugriff dort hat v6 in der ersten Messung deutlich verlangsamt. `run.sh` leert es
vor jedem Durchgang von v6, der Warmup füllt es, und ist es danach leer, bricht der
Lauf ab. `report.php` weist für v6 den Anteil der Obergrenze `(K3 − K6) / (K3 − K5)`
aus. Der Abstand zu v5 enthält auch den Speicherweg: v6 liest Dateien, v5 liefert
eine vorgerenderte Seite aus OPcache.

Verglichen wird **v4 gegen v3**, nicht gegen v1. Gegen „OPcache aus" zu messen
wäre unehrlich, weil kein Produktionssystem so läuft (Konzept vom 25.08.2026, Abschnitt 5).

## Was gemessen wird

`bench/probe.php` hängt sich über `auto_prepend_file` vor jeden Request und über
eine Shutdown-Funktion dahinter. Berichtet wird die **Differenz** zwischen beiden
Zeitpunkten — der Rohwert von `getrusage()` wäre der kumulierte Verbrauch des
Worker-Prozesses und damit unbrauchbar. Ebenso wird der Speicher-Hochwasserstand
je Request zurückgesetzt (`memory_reset_peak_usage()`, PHP ≥ 8.2).

Der Lasttreiber `bench/drive.php` nutzt curl, seriell, Nebenläufigkeit 1. Für
eine CPU-Zeit-Messung je Request ist Parallelität nur Rauschen.

## Warum mehrere Durchgänge

Die vier Varianten werden verschachtelt durchlaufen: erst Durchgang 1 über alle
vier, dann Durchgang 2. Sonst aliast langsame Drift der Maschine in den
Variantenvergleich hinein.

`report.php` bildet die Deltas **je Durchgang** und prüft, ob das Vorzeichen
stabil bleibt. Wechselt es, wird die Kennzahl als *nicht robust* markiert und
gehört nicht ins Paper. Das ist kein Schönheitsfehler des Harness, sondern seine
wichtigste Funktion: Bei Antwortzeiten um 0,25 ms liegt die Messung nahe am
Boden, und ein p95-Unterschied von 20 % kann reines Rauschen sein.

**Faustregel:** Die CPU-Zeit ist die belastbare Kennzahl, p95 die nachrangige.
Wenn nur eine Zahl ins Paper passt, dann die CPU-Zeit.

## Energie

`bench/energy.json` enthält drei Kennzahlen, die den gesamten
Nachhaltigkeitsteil tragen. Solange sie `null` sind, lässt `report.php` die
Hochrechnung aus. Jede Zahl braucht einen Beleg im Feld `quellen` — die
Diskussion der Modellgrenzen gehört ins Paper.

Rechenweg: `CPU-Sekunden × Wh je CPU-Sekunde × PUE` → Wh je Request, hochgerechnet
auf eine Million Requests und über den CO₂-Faktor in Kilogramm umgerechnet.

## Der Korpus

Drei Seiten in `bench/app/` mit steigender Include-Tiefe, dazu `list.php` für den
Fragment-Cache. `list.php` wird getrennt gemessen, unter der festen URL
`list.php?page=3`, nur mit v3 bis v6 und eigenen Preload-Listen
(`preload-list*.php`), Rohdaten unter `results/raw/runN/list/`. So bleiben die
eingefrorenen Zahlen der drei alten Seiten unberührt. Ihre Tabelle hängt nur von
`$_GET['page']` und `ROW_COUNT` ab und wird zum Fragment, die Zeile mit der
Request-Methode bleibt dynamisch.

Von den drei alten Seiten enthält `deep.php`
bewusst Fälle, die der Whitelist-Prüfung nicht genügen — einen bedingten Include
und einen im Funktions-Scope. Beide müssen stehen bleiben; die Einbettungsquote
fällt dadurch realistisch aus statt geschönt.

Der Korpus ist reine PHP- und Template-Arbeit, ohne Datenbank und ohne externe
Aufrufe. Das isoliert den untersuchten Effekt, überzeichnet ihn aber gegenüber
einer echten Anwendung, in der Applikationslogik und I/O dominieren. Diese
Einschränkung gehört in die Grenzen-Diskussion.

## Grenzen des Aufbaus

- Gemessen wird mit dem eingebauten PHP-Server, nicht mit Apache. Ein Neustart je
  Variante würde in einem Container mit `apache2-foreground` als PID 1 den
  Container beenden, und OPcache lässt sich ohne Neustart nicht umkonfigurieren.
  Berichtet werden relative Unterschiede unter identischen Bedingungen.
- `opcache.preload` verlangt unter uid 0 zusätzlich `opcache.preload_user`;
  `run.sh` setzt das selbst, wenn es als root läuft.
- Preloading registriert Funktionen dauerhaft. Kompilat und Quelle derselben
  Einstiegsseite dürfen deshalb nie gemeinsam im Preload stehen — sonst
  `Cannot redeclare`. `build.sh` schließt die Quell-Einstiegsseiten aus.
