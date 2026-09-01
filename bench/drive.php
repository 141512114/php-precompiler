<?php
/*
 * Lasttreiber. Bewusst ohne ab/wrk - das Projekt kommt ohne externe
 * Abhaengigkeiten aus, und der Treiber soll ueberall laufen, wo PHP laeuft.
 *
 *   php bench/drive.php <url> <anzahl> <warmup> <wall-ndjson> <body-datei>
 *
 * Requests laufen seriell (Nebenlaeufigkeit 1). Das ist Absicht: fuer eine
 * CPU-Zeit-Messung je Request ist Parallelitaet nur Rauschen.
 */

[ , $url, $count, $warmup, $wallOut, $bodyOut ] = $argv + [ NULL, NULL, NULL, NULL, NULL, NULL ];

if ( $url === NULL || $count === NULL ) {
    fwrite( STDERR, "Aufruf: php bench/drive.php <url> <anzahl> <warmup> <wall-ndjson> <body-datei>\n" );
    exit( 1 );
}

$count  = (int) $count;
$warmup = (int) $warmup;

$ch = curl_init();
curl_setopt_array( $ch, [
    CURLOPT_URL            => $url,
    CURLOPT_RETURNTRANSFER => TRUE,
    CURLOPT_FOLLOWLOCATION => FALSE,
    CURLOPT_TIMEOUT        => 30,
] );

/* Aufwaermen. Diese Antworten werden verworfen - sie fuellen nur die Caches. */
for ( $i = 0; $i < $warmup; $i++ ) {
    curl_exec( $ch );
}

$lines     = [];
$firstBody = NULL;
$status    = 0;

for ( $i = 0; $i < $count; $i++ ) {

    $t0   = hrtime( TRUE );
    $body = curl_exec( $ch );
    $ms   = ( hrtime( TRUE ) - $t0 ) / 1e6;

    $status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );

    if ( $body === FALSE || $status !== 200 ) {
        fwrite( STDERR, "Request fehlgeschlagen (HTTP $status): " . curl_error( $ch ) . "\n" );
        exit( 1 );
    }

    if ( $firstBody === NULL ) {
        $firstBody = $body;
    }

    $lines[] = json_encode( [ 'wall_ms' => round( $ms, 4 ) ] );

}

curl_close( $ch );

if ( $wallOut !== NULL ) {
    file_put_contents( $wallOut, implode( "\n", $lines ) . "\n" );
}

if ( $bodyOut !== NULL && $firstBody !== NULL ) {
    file_put_contents( $bodyOut, $firstBody );
}

fwrite( STDERR, sprintf( "  %d Requests, HTTP %d, %d Bytes\n", $count, $status, strlen( (string) $firstBody ) ) );
