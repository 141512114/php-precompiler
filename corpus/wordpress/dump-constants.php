<?php
/*
 * Bootet WordPress per CLI für einen Request und sichert die echten
 * Benutzerkonstanten und die geladenen Dateien (Ansatz 3 der Spec vom 29.11.2026).
 * Grundlage für `phppc coverage --constants=…`.
 *
 *   php dump-constants.php <site-dir> <out.json> [request-uri]
 *
 * Läuft im Container wp-app (braucht die Datenbank). Konstanten, deren Name
 * nach Zugangsdaten aussieht (Passwort, Schlüssel, Salts, DB_*), werden nicht
 * geschrieben: Sie spielen für Pfade keine Rolle.
 */
[ , $site, $out ] = $argv + [ NULL, NULL, NULL ];

if ( $site === NULL || $out === NULL ) {
    fwrite( STDERR, "Aufruf: php dump-constants.php <site-dir> <out.json> [request-uri]\n" );
    exit( 1 );
}

$_SERVER['HTTP_HOST']      = '127.0.0.1:8082';
$_SERVER['SERVER_NAME']    = '127.0.0.1';
$_SERVER['SERVER_PORT']    = '8082';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI']    = $argv[3] ?? '/';
$_SERVER['SCRIPT_NAME']    = '/index.php';
$_SERVER['PHP_SELF']       = '/index.php';

register_shutdown_function( function () use ( $out ) {

    $values = [];

    foreach ( get_defined_constants( TRUE )['user'] ?? [] as $name => $value ) {

        if ( preg_match( '/KEY|SALT|PASS|SECRET|TOKEN|NONCE|AUTH|^DB_/', $name ) === 1 ) continue;

        if ( is_string( $value ) || is_int( $value ) ) $values[ $name ] = (string) $value;

    }

    $included = array_values( array_filter( get_included_files(), fn( $f ) => $f !== __FILE__ ) );

    file_put_contents( $out, json_encode( [ 'constants' => $values, 'included' => $included ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) . "\n" );
    fwrite( STDERR, count( $values ) . " Konstanten, " . count( $included ) . " geladene Dateien -> $out\n" );

} );

ob_start();
require $site . '/index.php';
ob_end_clean();
