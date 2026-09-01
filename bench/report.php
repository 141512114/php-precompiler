<?php
/*
 * Auswertung der Messreihe. Liest die Rohdaten aus bench/results/raw/ und
 * schreibt zwei Dateien:
 *
 *   bench/results/results.json    vollstaendige Zahlen, maschinenlesbar
 *   bench/results/platzhalter.txt die Werte des Registers aus dem Paper-Geruest
 *
 * Perzentile ueber Nearest-Rank. Mittelwerte werden bewusst nicht berichtet:
 * sie verstecken Ausreisser (docs/CONCEPT.md Abschnitt 5).
 */

$root    = dirname( __DIR__ );
$rawDir  = $root . '/bench/results/raw';
$resDir  = $root . '/bench/results';
$pages   = [ 'flat', 'nested', 'deep' ];
$variants = [
    'v1' => 'OPcache aus',
    'v2' => 'OPcache an',
    'v3' => '+ Preloading',
    'v4' => '+ Precompiler',
];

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

foreach ( $runDirs as $runDir ) {

    $run = basename( $runDir );

    foreach ( array_keys( $variants ) as $v ) {
        $proDurchgang[ $run ][ $v ] = variantStats( $runDir, $v, $pages );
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
$deltasP95 = $deltasCpu = [];

foreach ( $proDurchgang as $r ) {
    $dp = delta( $r[ 'v4' ][ 'p95_ms' ], $r[ 'v3' ][ 'p95_ms' ] );
    $dc = delta( $r[ 'v4' ][ 'cpu_ms' ], $r[ 'v3' ][ 'cpu_ms' ] );
    if ( $dp !== NULL ) { $deltasP95[] = $dp; }
    if ( $dc !== NULL ) { $deltasCpu[] = $dc; }
}

/* Robust heisst hier: in jedem Durchgang dasselbe Vorzeichen. */
$robust = static function ( array $d ): bool {
    if ( count( $d ) < 2 ) { return FALSE; }
    return ( min( $d ) < 0 && max( $d ) < 0 ) || ( min( $d ) > 0 && max( $d ) > 0 );
};

/* ------------------------------------------------- Byte-Identitaet pruefen */

$identisch = [];

foreach ( $pages as $page ) {

    /* Die Rohdaten liegen je Durchgang; geprueft wird der letzte. */
    $a = "$rawDir/$letzter/v3/$page.body";
    $b = "$rawDir/$letzter/v4/$page.body";

    $identisch[ $page ] = ( is_file( $a ) && is_file( $b ) )
        ? ( hash_file( 'sha256', $a ) === hash_file( 'sha256', $b ) )
        : NULL;

}

$alleIdentisch = !in_array( FALSE, $identisch, TRUE ) && !in_array( NULL, $identisch, TRUE );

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

        $cpuSek       = $cpuMs / 1000;
        $whJeRequest  = $cpuSek * $wh * $pue;
        $kwhJeMillion = $whJeRequest * 1_000_000 / 1000;

        return [
            'wh_je_request'    => round( $whJeRequest, 8 ),
            'kwh_je_million'   => round( $kwhJeMillion, 3 ),
            'kg_co2_je_million'=> round( $kwhJeMillion * $co2 / 1000, 3 ),
        ];

    };

    $energie = [
        'berechnet'  => TRUE,
        'parameter'  => [ 'wh_pro_cpu_sekunde' => $wh, 'pue' => $pue, 'g_co2_pro_kwh' => $co2 ],
        'quellen'    => $cfg[ 'quellen' ] ?? [],
        'v3'         => $rechne( (float) $data[ 'v3' ][ 'cpu_ms' ] ),
        'v4'         => $rechne( (float) $data[ 'v4' ][ 'cpu_ms' ] ),
    ];

    $energie[ 'ersparnis_kwh_je_million' ] =
        round( $energie[ 'v3' ][ 'kwh_je_million' ] - $energie[ 'v4' ][ 'kwh_je_million' ], 3 );

}

/* ------------------------------------------------------------- Kriterium */

$deltaP95 = median( $deltasP95 );
$deltaCpu = median( $deltasCpu );

$p95Robust = $robust( $deltasP95 );
$cpuRobust = $robust( $deltasCpu );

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

/* ---------------------------------------------------------------- Ausgabe */

$umgebung = json_decode( (string) @file_get_contents( "$resDir/environment.json" ), TRUE ) ?: [];

file_put_contents( "$resDir/results.json", json_encode( [
    'umgebung'          => $umgebung,
    'varianten'         => $data,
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
printf( "Output byte-identisch:       %s\n", $alleIdentisch ? 'ja' : 'NEIN' );
printf( "Kriterium erfuellt:          %s\n", $kriterium[ 'erfuellt' ] ? 'ja' : 'nein' );

if ( $kriterium[ 'hinweis' ] !== NULL ) {
    echo "\n! " . $kriterium[ 'hinweis' ] . "\n";
}

if ( !$energie[ 'berechnet' ] ) {
    echo "\nEnergie-Hochrechnung ausgelassen - bench/energy.json ist noch nicht gefuellt.\n";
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
$ph[ '[[EINBETT_QUOTE]]' ] = $quote ?? '—';
$ph[ '[[KENNZAHL_WH]]' ]   = $wh  === NULL ? 'offen — bench/energy.json' : (string) $wh;
$ph[ '[[PUE]]' ]           = $pue === NULL ? 'offen — bench/energy.json' : (string) $pue;
$ph[ '[[E_KWH_MIO]]' ]     = $energie[ 'berechnet' ] ? fmt( $energie[ 'v4' ][ 'kwh_je_million' ], 3 ) : 'offen';
$ph[ '[[CO2_MIO]]' ]       = $energie[ 'berechnet' ] ? fmt( $energie[ 'v4' ][ 'kg_co2_je_million' ], 3 ) : 'offen';

$out = "Platzhalter aus Paper_Geruest.docx\n";
$out .= 'Stand: ' . ( $umgebung[ 'zeitpunkt' ] ?? date( 'c' ) ) . "\n";
$out .= str_repeat( '=', 60 ) . "\n\n";

foreach ( $ph as $key => $value ) {
    $out .= sprintf( "%-22s %s\n", $key, $value );
}

file_put_contents( "$resDir/platzhalter.txt", $out );

echo "\nGeschrieben: bench/results/results.json und bench/results/platzhalter.txt\n";
