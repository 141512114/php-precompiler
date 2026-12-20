<?php
/*
 * Auswertung der Messreihe. Liest die Rohdaten aus bench/results/raw/ und
 * schreibt zwei Dateien:
 *
 *   bench/results/results.json    vollstaendige Zahlen, maschinenlesbar
 *   bench/results/platzhalter.txt die Werte des Registers aus dem Paper-Geruest
 *
 * Perzentile ueber Nearest-Rank. Mittelwerte werden bewusst nicht berichtet:
 * sie verstecken Ausreisser (Konzept vom 25.08.2026, Abschnitt 5).
 */

$root    = dirname( __DIR__ );
/* BENCH_RESULTS_DIR verlegt Rohdaten und Ausgabe, etwa fuer die Tests. */
$resDir  = getenv( 'BENCH_RESULTS_DIR' ) ?: $root . '/bench/results';
$rawDir  = $resDir . '/raw';
$pages   = [ 'flat', 'nested', 'deep' ];
$variants = [
    'v1' => 'OPcache aus',
    'v2' => 'OPcache an',
    'v3' => '+ Preloading',
    'v4' => '+ Precompiler',
    'v5' => 'Obergrenze',
    'v6' => '+ Fragmente',
];

/*
 * list.php wird getrennt gemessen (feste URL list.php?page=3, eigene
 * Preload-Listen), damit die eingefrorenen Zahlen der drei alten Seiten
 * unberuehrt bleiben. Dort laufen nur v3 bis v6.
 */
$listVariants = [ 'v3', 'v4', 'v5', 'v6' ];

if ( !is_dir( $rawDir ) ) {
    fwrite( STDERR, "Keine Rohdaten. Erst 'bash bench/run.sh' ausfuehren.\n" );
    exit( 1 );
}

/* ----------------------------------------------------------------- Hilfen */

function readNdjson( string $path ): array
{
    if ( !is_file( $path ) ) {
        return [];
    }

    $out = [];

    foreach ( file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) as $line ) {

        $row = json_decode( $line, TRUE );

        if ( is_array( $row ) ) {
            $out[] = $row;
        }

    }

    return $out;
}

function percentile( array $values, float $p ): ?float
{
    if ( $values === [] ) {
        return NULL;
    }

    sort( $values );

    $rank = (int) ceil( $p / 100 * count( $values ) );
    $rank = max( 1, min( count( $values ), $rank ) );

    return round( $values[ $rank - 1 ], 3 );
}

function median( array $values ): ?float
{
    return percentile( $values, 50 );
}

/* Prozentuale Aenderung; negativ bedeutet schneller beziehungsweise sparsamer. */
function delta( ?float $neu, ?float $ref ): ?float
{
    if ( $neu === NULL || $ref === NULL || $ref == 0.0 ) {
        return NULL;
    }

    return round( ( $neu - $ref ) / $ref * 100, 2 );
}

/*
 * Deltas einer Kennzahl zwischen zwei Varianten, je Durchgang einzeln gebildet.
 * Ein Delta aus zusammengeworfenen Messwerten waere optimistischer, als die
 * Daten hergeben.
 */
function deltaSerie( array $proDurchgang, string $neu, string $ref, string $metrik ): array
{
    $out = [];

    foreach ( $proDurchgang as $r ) {

        $d = delta( $r[ $neu ][ $metrik ] ?? NULL, $r[ $ref ][ $metrik ] ?? NULL );

        if ( $d !== NULL ) {
            $out[] = $d;
        }

    }

    return $out;
}

function fmt( ?float $v, int $dec = 2 ): string
{
    return $v === NULL ? '—' : number_format( $v, $dec, ',', '.' );
}

/* ------------------------------------------------------------- Einsammeln */

$runDirs = glob( "$rawDir/run*", GLOB_ONLYDIR ) ?: [];
sort( $runDirs );

if ( $runDirs === [] ) {
    fwrite( STDERR, "Keine Durchgaenge in bench/results/raw/ gefunden.\n" );
    exit( 1 );
}

/* Kennzahlen einer Variante innerhalb eines einzelnen Durchgangs. */
function variantStats( string $runDir, string $v, array $pages ): array
{
    $allWall = $allCpu = $allPeak = [];
    $perPage = [];

    foreach ( $pages as $page ) {

        $wall  = array_column( readNdjson( "$runDir/$v/$page.wall.ndjson" ), 'wall_ms' );
        $probe = readNdjson( "$runDir/$v/$page.probe.ndjson" );

        $cpu  = array_column( $probe, 'cpu_ms' );
        $peak = array_map( static fn( $b ) => $b / 1048576, array_column( $probe, 'peak_bytes' ) );

        $perPage[ $page ] = [
            'requests' => count( $wall ),
            'p50_ms'   => percentile( $wall, 50 ),
            'p95_ms'   => percentile( $wall, 95 ),
            'p99_ms'   => percentile( $wall, 99 ),
            'cpu_ms'   => median( $cpu ),
            'peak_mb'  => median( $peak ),
        ];

        $allWall = array_merge( $allWall, $wall );
        $allCpu  = array_merge( $allCpu, $cpu );
        $allPeak = array_merge( $allPeak, $peak );

    }

    return [
        'requests' => count( $allWall ),
        'p50_ms'   => percentile( $allWall, 50 ),
        'p95_ms'   => percentile( $allWall, 95 ),
        'p99_ms'   => percentile( $allWall, 99 ),
        'cpu_ms'   => median( $allCpu ),
        'peak_mb'  => median( $allPeak ),
        'seiten'   => $perPage,
    ];
}

/* Je Durchgang und Variante die Kennzahlen berechnen. */
$proDurchgang = [];

$proDurchgangListe = [];

foreach ( $runDirs as $runDir ) {

    $run = basename( $runDir );

    foreach ( array_keys( $variants ) as $v ) {
        $proDurchgang[ $run ][ $v ] = variantStats( $runDir, $v, $pages );
    }

    foreach ( $listVariants as $v ) {
        $proDurchgangListe[ $run ][ $v ] = variantStats( "$runDir/list", $v, [ 'list' ] );
    }

}

$runNamen = array_keys( $proDurchgang );
$letzter  = end( $runNamen );

/*
 * Zusammenfassen ueber die Durchgaenge: berichtet wird der Median, dazu die
 * Spannweite. Die Spannweite ist hier keine Zierde - bei Antwortzeiten im
 * Bereich von Zehntelmillisekunden entscheidet sie darueber, ob ein
 * Unterschied ueberhaupt eine Aussage traegt.
 */
$data = [];

foreach ( array_keys( $variants ) as $v ) {

    $werte = [];

    foreach ( [ 'p50_ms', 'p95_ms', 'p99_ms', 'cpu_ms', 'peak_mb' ] as $metrik ) {
        $werte[ $metrik ] = array_values( array_filter(
            array_map( static fn( $r ) => $r[ $v ][ $metrik ], $proDurchgang ),
            static fn( $x ) => $x !== NULL
        ) );
    }

    $cpuMedian = median( $werte[ 'cpu_ms' ] );

    $data[ $v ] = [
        'label'    => $variants[ $v ],
        'requests' => array_sum( array_map( static fn( $r ) => $r[ $v ][ 'requests' ], $proDurchgang ) ),
        'p50_ms'   => median( $werte[ 'p50_ms' ] ),
        'p95_ms'   => median( $werte[ 'p95_ms' ] ),
        'p99_ms'   => median( $werte[ 'p99_ms' ] ),
        'cpu_ms'   => $cpuMedian,
        'peak_mb'  => median( $werte[ 'peak_mb' ] ),
        'req_pro_cpu_sekunde' => $cpuMedian ? round( 1000 / $cpuMedian, 1 ) : NULL,
        'spannweite' => [
            'p95_ms' => $werte[ 'p95_ms' ] ? [ min( $werte[ 'p95_ms' ] ), max( $werte[ 'p95_ms' ] ) ] : NULL,
            'cpu_ms' => $werte[ 'cpu_ms' ] ? [ min( $werte[ 'cpu_ms' ] ), max( $werte[ 'cpu_ms' ] ) ] : NULL,
        ],
        'seiten'   => $proDurchgang[ $letzter ][ $v ][ 'seiten' ],
    ];

}

/*
 * Die Deltas werden je Durchgang gebildet und dann zusammengefasst. Ein Delta
 * aus zusammengeworfenen Messwerten waere optimistischer, als die Daten
 * hergeben.
 */
$deltasP95     = deltaSerie( $proDurchgang, 'v4', 'v3', 'p95_ms' );
$deltasCpu     = deltaSerie( $proDurchgang, 'v4', 'v3', 'cpu_ms' );

/* Was Preloading allein beitraegt - im Paper eine eigene Aussage. */
$deltasPreload = deltaSerie( $proDurchgang, 'v3', 'v2', 'cpu_ms' );

/*
 * Robust heisst: kein Vorzeichenwechsel zwischen den Durchgaengen. Einzelne
 * Nullwerte sind erlaubt - sie bedeuten nicht, dass der Effekt kippt, sondern
 * dass er in diesem Durchgang unterhalb der Messaufloesung lag. Ein echter
 * Wechsel von Minus nach Plus dagegen heisst: da ist kein Effekt, nur Rauschen.
 */
$robust = static function ( array $d ): bool {
    if ( count( $d ) < 2 ) { return FALSE; }

    $negativ = count( array_filter( $d, static fn( $x ) => $x < 0 ) );
    $positiv = count( array_filter( $d, static fn( $x ) => $x > 0 ) );

    return ( $negativ > 0 && $positiv === 0 ) || ( $positiv > 0 && $negativ === 0 );
};

/* Wie viele Durchgaenge lieferten exakt 0 - also keinen aufloesbaren Unterschied? */
$nullDurchgaenge = static fn( array $d ): int => count( array_filter( $d, static fn( $x ) => $x == 0.0 ) );

/* ------------------------------------------------- Byte-Identitaet pruefen */

$identisch = [];

foreach ( $pages as $page ) {

    /* Die Rohdaten liegen je Durchgang; geprueft wird der letzte. */
    $ref = "$rawDir/$letzter/v3/$page.body";

    foreach ( [ 'v4', 'v5', 'v6' ] as $v ) {

        $cand = "$rawDir/$letzter/$v/$page.body";

        $identisch[ "$page ($v)" ] = ( is_file( $ref ) && is_file( $cand ) )
            ? ( hash_file( 'sha256', $ref ) === hash_file( 'sha256', $cand ) )
            : NULL;

    }

}

/* list.php gegen ihre eigene Referenz v3 */
foreach ( [ 'v4', 'v5', 'v6' ] as $v ) {

    $ref  = "$rawDir/$letzter/list/v3/list.body";
    $cand = "$rawDir/$letzter/list/$v/list.body";

    $identisch[ "list ($v)" ] = ( is_file( $ref ) && is_file( $cand ) )
        ? ( hash_file( 'sha256', $ref ) === hash_file( 'sha256', $cand ) )
        : NULL;

}

/*
 * Das Kriterium bezieht sich wie bisher nur auf v4 und v5 der alten Seiten.
 * Der Fragment-Cache wird daneben geprueft, damit eine Auswertung der
 * eingefrorenen Rohdaten (ohne v6) dasselbe Ergebnis liefert wie damals.
 */
$kriteriumsVergleich = array_filter(
    $identisch,
    static fn( $key ) => !str_starts_with( $key, 'list ' ) && !str_ends_with( $key, '(v6)' ),
    ARRAY_FILTER_USE_KEY
);
$fragmentVergleich = array_diff_key( $identisch, $kriteriumsVergleich );

$alleIdentisch = !in_array( FALSE, $kriteriumsVergleich, TRUE ) && !in_array( NULL, $kriteriumsVergleich, TRUE );

/*
 * Dreiwertig: FALSE bei einer Abweichung, NULL wenn v6- oder list-Rohdaten
 * fehlen (nicht geprueft), sonst TRUE.
 */
$fragmentIdentisch = match ( TRUE ) {
    in_array( FALSE, $fragmentVergleich, TRUE ) => FALSE,
    in_array( NULL, $fragmentVergleich, TRUE )  => NULL,
    default                                     => TRUE,
};

/* ------------------------------------------------- Einbettungsquote lesen */

$eingebettet = $belassen = 0;

foreach ( glob( "$resDir/build/*.txt" ) ?: [] as $file ) {

    $text = (string) file_get_contents( $file );

    if ( preg_match( '/(\d+)\s+eingebettet,\s*(\d+)\s+belassen/u', $text, $m ) ) {
        $eingebettet += (int) $m[ 1 ];
        $belassen    += (int) $m[ 2 ];
    }

}

$gesamtIncludes = $eingebettet + $belassen;
$quote = $gesamtIncludes > 0 ? "$eingebettet/$gesamtIncludes" : NULL;

/* ------------------------------------------------------- Energie-Rechnung */

$energie = [ 'berechnet' => FALSE ];
$cfg     = json_decode( (string) @file_get_contents( $root . '/bench/energy.json' ), TRUE ) ?: [];

$wh  = $cfg[ 'wh_per_cpu_second' ] ?? NULL;
$pue = $cfg[ 'pue' ] ?? NULL;
$co2 = $cfg[ 'g_co2_per_kwh' ] ?? NULL;

if ( $wh !== NULL && $pue !== NULL && $co2 !== NULL && $data[ 'v4' ][ 'cpu_ms' ] !== NULL ) {

    $rechne = static function ( float $cpuMs ) use ( $wh, $pue, $co2 ): array {

        $cpuSek      = $cpuMs / 1000;
        $whJeRequest = $cpuSek * $wh * $pue;

        /*
         * Einheit bewusst Wh und Gramm je Million Requests, nicht kWh und
         * Kilogramm: bei Seiten dieser Groesse sind eine Million Requests nur
         * rund hundert CPU-Sekunden, und in kWh rundet das auf null.
         */
        $whJeMillion = $whJeRequest * 1_000_000;

        return [
            'cpu_sekunden_je_million' => round( $cpuSek * 1_000_000, 1 ),
            'wh_je_request'           => round( $whJeRequest, 10 ),
            'wh_je_million'           => round( $whJeMillion, 3 ),
            'g_co2_je_million'        => round( $whJeMillion / 1000 * $co2, 3 ),
        ];

    };

    $energie = [
        'berechnet'  => TRUE,
        'parameter'  => [ 'wh_pro_cpu_sekunde' => $wh, 'pue' => $pue, 'g_co2_pro_kwh' => $co2 ],
        'quellen'    => $cfg[ 'quellen' ] ?? [],
        'v3'         => $rechne( (float) $data[ 'v3' ][ 'cpu_ms' ] ),
        'v4'         => $rechne( (float) $data[ 'v4' ][ 'cpu_ms' ] ),
    ];

    $energie[ 'ersparnis_wh_je_million' ] =
        round( $energie[ 'v3' ][ 'wh_je_million' ] - $energie[ 'v4' ][ 'wh_je_million' ], 3 );

    $energie[ 'ersparnis_g_co2_je_million' ] =
        round( $energie[ 'v3' ][ 'g_co2_je_million' ] - $energie[ 'v4' ][ 'g_co2_je_million' ], 3 );

}

/* ------------------------------------------------------------- Kriterium */

$deltaP95 = median( $deltasP95 );
$deltaCpu = median( $deltasCpu );

$deltaPreload = median( $deltasPreload );

$p95Robust     = $robust( $deltasP95 );
$cpuRobust     = $robust( $deltasCpu );
$preloadRobust = $robust( $deltasPreload );

$kriterium = [
    'formulierung' => 'mindestens 5 % Verbesserung bei p95 gegenueber Variante 3, bei byte-identischem Output',
    'delta_p95'    => $deltaP95,
    'output_identisch' => $alleIdentisch,
    'erfuellt'     => ( $deltaP95 !== NULL && $deltaP95 <= -5.0 && $alleIdentisch && $p95Robust ),
    'p95_robust'   => $p95Robust,
    'hinweis'      => $p95Robust
        ? NULL
        : 'Das Vorzeichen des p95-Unterschieds wechselt zwischen den Durchgaengen. Der Wert traegt keine Aussage - als Kennzahl die CPU-Zeit berichten.',
];

/*
 * Liegt der Effekt so nahe an der Aufloesung, dass einzelne Durchgaenge ihn gar
 * nicht mehr zeigen, gehoert das ins Paper - sonst liest sich ein kleiner Wert
 * praeziser, als er ist.
 */
$cpuNullen = $nullDurchgaenge( $deltasCpu );

/*
 * Die Obergrenze. Variante 5 rechnet gar nichts mehr, sondern gibt nur noch das
 * fertige Ergebnis aus. Der Abstand von Variante 3 dorthin ist alles, was
 * Ergebnis-Wiederverwendung ueberhaupt einsparen kann; der Abstand von 3 nach 4
 * ist, was der Precompiler davon realisiert.
 */
$deltasCeiling = deltaSerie( $proDurchgang, 'v5', 'v3', 'cpu_ms' );

$deltaCeiling  = median( $deltasCeiling );
$ceilingRobust = $robust( $deltasCeiling );

/* Anteil des Moeglichen, den der Precompiler ausschoepft. */
$anteilRealisiert = ( $deltaCeiling !== NULL && $deltaCeiling < 0 && $deltaCpu !== NULL )
    ? round( $deltaCpu / $deltaCeiling * 100, 1 )
    : NULL;

/*
 * Fragment-Cache (v6): welcher Anteil der Obergrenze (K3 - K6) / (K3 - K5)
 * erreicht wird, getrennt fuer die alten Seiten und list.php. Gebildet wie
 * oben aus den Medianen der je Durchgang berechneten Deltas.
 */
$anteilObergrenze = static function ( array $proRun ): array {

    $zuK6 = deltaSerie( $proRun, 'v6', 'v3', 'cpu_ms' );
    $zuK5 = deltaSerie( $proRun, 'v5', 'v3', 'cpu_ms' );

    $k6 = median( $zuK6 );
    $k5 = median( $zuK5 );

    return [
        'cpu_v6_zu_v3_prozent'  => $k6,
        'cpu_v6_je_durchgang'   => $zuK6,
        'cpu_v5_zu_v3_prozent'  => $k5,
        'anteil_obergrenze_prozent' => ( $k5 !== NULL && $k5 < 0 && $k6 !== NULL ) ? round( $k6 / $k5 * 100, 1 ) : NULL,
    ];

};

$fragmentAlt   = $anteilObergrenze( $proDurchgang );
$fragmentListe = $anteilObergrenze( $proDurchgangListe );

$speicherweg = 'Der Abstand von K6 zu K5 enthaelt auch den Speicherweg: K6 liest die Fragmente als Dateien, K5 liefert eine vorgerenderte, von OPcache gehaltene Seite. Der Anteil auf list.php folgt aus deren Seitenaufbau und wird nicht verallgemeinert.';

$aufloesung = $cpuNullen > 0
    ? sprintf(
        'Der CPU-Unterschied ist richtungsstabil, aber klein: in %d von %d Durchgaengen war er nicht mehr aufloesbar (exakt 0,00 %%). Als Groessenordnung berichten, nicht als exakte Zahl.',
        $cpuNullen, count( $deltasCpu )
    )
    : NULL;

/* ------------------------------------------------------- Repository-URL */

/*
 * Die URL fuer den Anhang des Papers wird aus .git/config gelesen, nicht ueber
 * einen Unterprozess. Eine SSH-Adresse wird in die zitierfaehige HTTPS-Form
 * umgeschrieben.
 */
$repoUrl = NULL;
$gitCfg  = $root . '/.git/config';

if ( is_file( $gitCfg ) ) {

    $cfgText = (string) file_get_contents( $gitCfg );

    if ( preg_match( '/\[remote "origin"\][^\[]*?url\s*=\s*(\S+)/s', $cfgText, $m ) ) {

        $repoUrl = trim( $m[ 1 ] );

        if ( preg_match( '#^(?:ssh://)?git@([^:/]+)[:/](.+?)(?:\.git)?$#', $repoUrl, $g ) ) {
            $repoUrl = 'https://' . $g[ 1 ] . '/' . $g[ 2 ];
        } else {
            $repoUrl = preg_replace( '#\.git$#', '', $repoUrl );
        }

    }

}

/* ---------------------------------------------------------------- Ausgabe */

$umgebung = json_decode( (string) @file_get_contents( "$resDir/environment.json" ), TRUE ) ?: [];

file_put_contents( "$resDir/results.json", json_encode( [
    'umgebung'          => $umgebung,
    'varianten'         => $data,
    'repository'        => $repoUrl,
    'delta_v3_zu_v2'    => [
        'beschreibung'     => 'Beitrag des Preloadings allein, CPU-Zeit.',
        'cpu_prozent'      => $deltaPreload,
        'cpu_je_durchgang' => $deltasPreload,
        'robust'           => $preloadRobust,
    ],
    'delta_v4_zu_v3'    => [
        'p95_prozent'         => $deltaP95,
        'p95_je_durchgang'    => $deltasP95,
        'p95_robust'          => $p95Robust,
        'cpu_prozent'         => $deltaCpu,
        'cpu_je_durchgang'    => $deltasCpu,
        'cpu_robust'          => $cpuRobust,
    ],
    'pro_durchgang'     => $proDurchgang,
    'output_identisch'  => $identisch,
    'einbettung'        => [ 'eingebettet' => $eingebettet, 'belassen' => $belassen, 'quote' => $quote ],
    'energie'           => $energie,
    'kriterium'         => $kriterium,
    'aufloesungshinweis'=> $aufloesung,
    'fragment_cache'    => [
        'beschreibung' => 'Variante 6 (Kompilat mit --fragments) gegenueber 3, als Anteil der Obergrenze (K3 - K6) / (K3 - K5).',
        'alte_seiten'  => $fragmentAlt,
        'list'         => $fragmentListe + [ 'varianten' => $proDurchgangListe[ $letzter ] ?? [] ],
        'hinweis'      => $speicherweg,
        'output_identisch' => $fragmentIdentisch,
    ],
    'obergrenze'        => [
        'beschreibung'        => 'Variante 5 gegenueber 3: maximal moegliche Einsparung durch vollstaendige Ergebnis-Wiederverwendung. Keine Implementierung, sondern eine Schranke - echtes Fragment-Caching muss den Cache lesen und dynamische Loecher fuellen und liegt darueber.',
        'cpu_prozent'         => $deltaCeiling,
        'cpu_je_durchgang'    => $deltasCeiling,
        'robust'              => $ceilingRobust,
        'anteil_realisiert_prozent' => $anteilRealisiert,
    ],
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );

/* --- Tabelle auf stdout --- */

printf( "\n%-16s %10s %10s %10s %10s %10s\n", 'Variante', 'p50 ms', 'p95 ms', 'p99 ms', 'CPU ms', 'Peak MB' );
echo str_repeat( '-', 70 ), "\n";

foreach ( $data as $v => $d ) {
    printf( "%-16s %10s %10s %10s %10s %10s\n",
        $v . ' ' . $d[ 'label' ],
        fmt( $d[ 'p50_ms' ] ), fmt( $d[ 'p95_ms' ] ), fmt( $d[ 'p99_ms' ] ),
        fmt( $d[ 'cpu_ms' ], 3 ), fmt( $d[ 'peak_mb' ] )
    );
}

echo "\n";
printf( "Durchgaenge: %d  (berichtet wird der Median, in Klammern die Spannweite)\n\n", count( $proDurchgang ) );

printf( "p95  Variante 4 gegenueber 3: %s %%  [%s]  %s\n",
    fmt( $deltaP95 ),
    $deltasP95 ? fmt( min( $deltasP95 ) ) . ' bis ' . fmt( max( $deltasP95 ) ) : '—',
    $p95Robust ? 'robust' : 'NICHT robust'
);
printf( "CPU  Variante 4 gegenueber 3: %s %%  [%s]  %s\n",
    fmt( $deltaCpu ),
    $deltasCpu ? fmt( min( $deltasCpu ) ) . ' bis ' . fmt( max( $deltasCpu ) ) : '—',
    $cpuRobust ? 'robust' : 'NICHT robust'
);
printf( "CPU  Preloading (v3) zu 2:    %s %%  [%s]  %s\n",
    fmt( $deltaPreload ),
    $deltasPreload ? fmt( min( $deltasPreload ) ) . ' bis ' . fmt( max( $deltasPreload ) ) : '—',
    $preloadRobust ? 'robust' : 'NICHT robust'
);

printf( "CPU  Obergrenze (v5) zu 3:   %s %%  [%s]  %s\n",
    fmt( $deltaCeiling ),
    $deltasCeiling ? fmt( min( $deltasCeiling ) ) . ' bis ' . fmt( max( $deltasCeiling ) ) : '—',
    $ceilingRobust ? 'robust' : 'NICHT robust'
);

if ( $anteilRealisiert !== NULL ) {
    printf( "     davon durch den Precompiler realisiert: %s %%\n", fmt( $anteilRealisiert, 1 ) );
}

printf( "CPU  Fragment-Cache (v6) zu 3: %s %%, Anteil der Obergrenze %s %%  (alte Seiten)\n",
    fmt( $fragmentAlt[ 'cpu_v6_zu_v3_prozent' ] ),
    fmt( $fragmentAlt[ 'anteil_obergrenze_prozent' ], 1 )
);
printf( "CPU  Fragment-Cache (v6) zu 3: %s %%, Anteil der Obergrenze %s %%  (list.php?page=3)\n",
    fmt( $fragmentListe[ 'cpu_v6_zu_v3_prozent' ] ),
    fmt( $fragmentListe[ 'anteil_obergrenze_prozent' ], 1 )
);
echo "     " . $speicherweg . "\n";

printf( "Output byte-identisch:       %s\n", $alleIdentisch ? 'ja' : 'NEIN' );
printf( "  Fragment-Cache (v6, list):  %s\n", match ( $fragmentIdentisch ) { TRUE => 'ja', FALSE => 'NEIN', NULL => '—' } );
printf( "Kriterium erfuellt:          %s\n", $kriterium[ 'erfuellt' ] ? 'ja' : 'nein' );

if ( $kriterium[ 'hinweis' ] !== NULL ) {
    echo "\n! " . $kriterium[ 'hinweis' ] . "\n";
}

if ( $aufloesung !== NULL ) {
    echo "\n! " . $aufloesung . "\n";
}

if ( !$energie[ 'berechnet' ] ) {

    echo "\nEnergie-Hochrechnung ausgelassen - bench/energy.json ist noch nicht gefuellt.\n";

} else {

    printf( "\nEnergie je einer Million Requests (%s Wh je CPU-Sekunde, PUE %s, %s g CO2 je kWh):\n",
        $wh, $pue, $co2 );
    printf( "  Variante 3: %s CPU-Sekunden, %s Wh, %s g CO2\n",
        fmt( $energie[ 'v3' ][ 'cpu_sekunden_je_million' ], 1 ),
        fmt( $energie[ 'v3' ][ 'wh_je_million' ], 3 ),
        fmt( $energie[ 'v3' ][ 'g_co2_je_million' ], 3 ) );
    printf( "  Variante 4: %s CPU-Sekunden, %s Wh, %s g CO2\n",
        fmt( $energie[ 'v4' ][ 'cpu_sekunden_je_million' ], 1 ),
        fmt( $energie[ 'v4' ][ 'wh_je_million' ], 3 ),
        fmt( $energie[ 'v4' ][ 'g_co2_je_million' ], 3 ) );
    printf( "  Ersparnis:  %s Wh, %s g CO2\n",
        fmt( $energie[ 'ersparnis_wh_je_million' ], 3 ),
        fmt( $energie[ 'ersparnis_g_co2_je_million' ], 3 ) );

}

/* --- Platzhalter fuer das Paper --- */

$ph = [];
/*
 * Im Paper muss stehen, was die Requests tatsaechlich bedient hat. Gemessen
 * wird mit dem eingebauten Server; die Apache-Version des Containers wird nur
 * als Kontext mitgefuehrt.
 */
$ph[ '[[APACHE_VER]]' ] = ( $umgebung[ 'server' ] ?? 'php -S' )
    . ' (Container: ' . ( $umgebung[ 'apache' ] ?? 'nicht ermittelt' ) . ')';
$ph[ '[[PHP_VER]]' ]    = $umgebung[ 'php' ] ?? '—';
$ph[ '[[KORPUS]]' ]     = (string) count( $pages );
$ph[ '[[N_REQ]]' ]      = (string) ( $umgebung[ 'requests_je_messpunkt' ] ?? '—' );
$ph[ '[[N_WARMUP]]' ]   = (string) ( $umgebung[ 'warmup' ] ?? '—' );
$ph[ '[[N_RUNS]]' ]     = (string) count( $proDurchgang );

foreach ( $data as $v => $d ) {
    $V = strtoupper( $v );
    $ph[ "[[{$V}_p50]]" ] = fmt( $d[ 'p50_ms' ] );
    $ph[ "[[{$V}_p95]]" ] = fmt( $d[ 'p95_ms' ] );
    $ph[ "[[{$V}_p99]]" ] = fmt( $d[ 'p99_ms' ] );
    $ph[ "[[{$V}_cpu]]" ] = fmt( $d[ 'cpu_ms' ], 3 );
    $ph[ "[[{$V}_mem]]" ] = fmt( $d[ 'peak_mb' ] );
}

$ph[ '[[DELTA_p95]]' ] = $deltaP95 === NULL
    ? '—'
    : fmt( $deltaP95 ) . ' %' . ( $p95Robust ? '' : '  (nicht robust — nicht berichten)' );

$ph[ '[[DELTA_cpu]]' ] = $deltaCpu === NULL
    ? '—'
    : fmt( $deltaCpu ) . ' %' . ( $cpuRobust ? '' : '  (nicht robust)' );
$ph[ '[[DELTA_v3v2]]' ] = $deltaPreload === NULL
    ? '—'
    : fmt( $deltaPreload ) . ' %' . ( $preloadRobust ? '' : '  (nicht robust)' );

$ph[ '[[EINBETT_QUOTE]]' ] = $quote ?? '—';

/* Fuegt sich in den Satz: „Das vorab festgelegte Erfolgskriterium wird damit …" */
$ph[ '[[KRITERIUM]]' ] = $kriterium[ 'erfuellt' ] ? 'erfüllt' : 'verfehlt';

$ph[ '[[REPO_URL]]' ] = $repoUrl ?? 'offen — kein origin in .git/config';
$ph[ '[[KENNZAHL_WH]]' ]   = $wh  === NULL ? 'offen — bench/energy.json' : (string) $wh;
$ph[ '[[PUE]]' ]           = $pue === NULL ? 'offen — bench/energy.json' : (string) $pue;
$ph[ '[[CO2_FAKTOR]]' ]    = $co2 === NULL ? 'offen — bench/energy.json' : (string) $co2;
/*
 * Beide Konfigurationen ausweisen und beschriften. Vorher stand hier nur der
 * v4-Wert, ohne dass der Platzhalter das sagte - beim Uebertragen ins Paper
 * laesst sich das mit dem Referenzwert verwechseln.
 */
$ph[ '[[E_KWH_MIO]]' ] = $energie[ 'berechnet' ]
    ? sprintf( '%s Wh je Mio. Requests (Konfiguration 3, Referenz) · %s Wh (Konfiguration 4)',
        fmt( $energie[ 'v3' ][ 'wh_je_million' ], 3 ),
        fmt( $energie[ 'v4' ][ 'wh_je_million' ], 3 ) )
    : 'offen';

$ph[ '[[CO2_MIO]]' ] = $energie[ 'berechnet' ]
    ? sprintf( '%s g je Mio. Requests (Konfiguration 3, Referenz) · %s g (Konfiguration 4)',
        fmt( $energie[ 'v3' ][ 'g_co2_je_million' ], 3 ),
        fmt( $energie[ 'v4' ][ 'g_co2_je_million' ], 3 ) )
    : 'offen';

/*
 * Die Obergrenze steht nicht im Register des Geruests - sie kam spaeter dazu
 * und gehoert in Abschnitt 5 (Ausblick), nicht in die Ergebnistabelle.
 */
$zusatz = [
    '[[DELTA_ceiling]]' => $deltaCeiling === NULL
        ? '—'
        : fmt( $deltaCeiling ) . ' %' . ( $ceilingRobust ? '' : '  (nicht robust)' ),
    '[[ANTEIL_REALISIERT]]' => $anteilRealisiert === NULL
        ? '—'
        : fmt( $anteilRealisiert, 1 ) . ' %',
];

$out = "Platzhalter aus Paper_Geruest.docx\n";
$out .= 'Stand: ' . ( $umgebung[ 'zeitpunkt' ] ?? date( 'c' ) ) . "\n";
$out .= str_repeat( '=', 60 ) . "\n\n";

foreach ( $ph as $key => $value ) {
    $out .= sprintf( "%-22s %s\n", $key, $value );
}

$out .= "\n";
$out .= "Zusaetzlich - Obergrenze, fuer Abschnitt 5 (Ausblick)\n";
$out .= str_repeat( '-', 60 ) . "\n\n";

foreach ( $zusatz as $key => $value ) {
    $out .= sprintf( "%-22s %s\n", $key, $value );
}

file_put_contents( "$resDir/platzhalter.txt", $out );

echo "\nGeschrieben: bench/results/results.json und bench/results/platzhalter.txt\n";
