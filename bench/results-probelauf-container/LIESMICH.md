# Probelauf — NICHT die Zahlen für das Paper

Erzeugt am 01.09.2026 im **Cloud-Container**, nicht in deinem Apple Container.
2 Kerne, geteilte Hardware, unbekannte Nachbarlast.

Umfang: 2000 Requests je Messpunkt, 100 Warmup, 5 Durchgänge, 5 Varianten,
3 Seiten — 157.500 Requests. PHP 8.4.21.

Die **Rangfolge** der Varianten und das **Verhältnis** von Precompiler zu
Obergrenze dürften auf deiner Maschine ähnlich ausfallen, die **absoluten
Werte** nicht. Für Abschnitt 4 zählt nur dein eigener Lauf:

    bash bench/build.sh
    bash bench/run.sh 2000 100 5

Der überschreibt `bench/results/`, lässt diesen Ordner hier aber unberührt.

## Kurzfassung des Befunds

| Variante | CPU je Request | gegenüber v3 |
|---|---|---|
| 1 OPcache aus | 0,198 ms | |
| 2 OPcache an | 0,092 ms | |
| 3 + Preloading | 0,091 ms | — |
| 4 + Precompiler | 0,089 ms | −3,3 % (richtungsstabil) |
| 5 Obergrenze | 0,029 ms | **−67,8 %** |

Der Precompiler schöpft damit rund **5 %** dessen aus, was vollständige
Ergebnis-Wiederverwendung hergäbe. Das vorab festgelegte Kriterium
(≥ 5 % bei p95) ist verfehlt — laut CONCEPT §5 ein verwertbares Ergebnis.

Variante 5 ist **keine Implementierung**, sondern eine Schranke: PHP durchläuft
den vollen Request-Zyklus, gibt aber nur noch das vorgerenderte Ergebnis aus.
Echtes Output-Fragment-Caching muss den Cache lesen und dynamische Löcher
füllen und liegt zwangsläufig darüber. Der Wert gehört in Abschnitt 5
(Ausblick), nicht in die Ergebnistabelle.
