<?php
// Meldet, ob in diesem FPM-Prozess ein Preload gelaufen ist (nur für die End-to-End-Prüfung).
// Ausgabe: JSON mit Anzahl vorgeladener Funktionen, Klassen und Skripte, oder null.
header( 'Content-Type: application/json' );

$status = function_exists( 'opcache_get_status' ) ? opcache_get_status( FALSE ) : FALSE;
$stats  = is_array( $status ) ? ( $status['preload_statistics'] ?? NULL ) : NULL;

if ( !is_array( $stats ) || $stats === [] ) {
	echo 'null';
	return;
}

echo json_encode( [
	'functions' => count( $stats['functions'] ?? [] ),
	'classes'   => count( $stats['classes'] ?? [] ),
	'scripts'   => count( $stats['scripts'] ?? [] ),
] );
