<?php
/**
 * Treiber für den WordPress-Korpus: ruft pages.txt und flows.json per curl ab.
 *
 * Aufruf: php drive.php <basis-url> <out-dir> [--repeat=N] [--normalize=normalize.json]
 *
 * Je Lauf entsteht <out>/<laufnummer>/ mit je Abruf <name>.html (normalisiert, mit Kopfzeilen
 * "Status:" und "Content-Type:") und <name>.raw.html (unverändert).
 */

$args = array_slice( $argv, 1 );
$positional = [];
$repeat = 1;
$normalizeFile = __DIR__ . '/normalize.json';
foreach ( $args as $arg ) {
	if ( preg_match( '/^--repeat=(\d+)$/', $arg, $m ) ) {
		$repeat = max( 1, (int) $m[1] );
	} elseif ( preg_match( '/^--normalize=(.+)$/', $arg, $m ) ) {
		$normalizeFile = $m[1];
	} else {
		$positional[] = $arg;
	}
}
if ( count( $positional ) !== 2 ) {
	fwrite( STDERR, "Aufruf: php drive.php <basis-url> <out-dir> [--repeat=N] [--normalize=normalize.json]\n" );
	exit( 2 );
}
[ $base, $out ] = $positional;
$base = rtrim( $base, '/' );

$patterns = [];
if ( is_file( $normalizeFile ) ) {
	$patterns = json_decode( (string) file_get_contents( $normalizeFile ), TRUE );
	if ( !is_array( $patterns ) ) {
		fwrite( STDERR, "Ungültige Normalisierungsdatei: $normalizeFile\n" );
		exit( 2 );
	}
}

/**
 * Wendet alle Muster nacheinander an.
 */
function normalize( string $body, array $patterns ): string {
	foreach ( $patterns as $p ) {
		$body = preg_replace( $p['pattern'], $p['replacement'], $body );
	}
	return $body;
}

/**
 * Führt einen Abruf aus (ohne Redirects) und liefert [Status, Content-Type, Body].
 */
function fetch( string $url, string $method, string $jar, ?array $form, bool $multipart ): array {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, [
		CURLOPT_RETURNTRANSFER => TRUE,
		CURLOPT_FOLLOWLOCATION => FALSE,
		CURLOPT_COOKIEJAR      => $jar,
		CURLOPT_COOKIEFILE     => $jar,
		CURLOPT_TIMEOUT        => 60,
		CURLOPT_HTTPHEADER     => [ 'Accept-Language: en-US' ],
	] );
	if ( $method === 'POST' ) {
		curl_setopt( $ch, CURLOPT_POST, TRUE );
		// Array = multipart/form-data, String = application/x-www-form-urlencoded
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $multipart ? $form : http_build_query( $form ?? [] ) );
	}
	$body = curl_exec( $ch );
	if ( $body === FALSE ) {
		$err = curl_error( $ch );
		fwrite( STDERR, "curl-Fehler bei $url: $err\n" );
		exit( 1 );
	}
	$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	$type = (string) curl_getinfo( $ch, CURLINFO_CONTENT_TYPE );
	return [ $status, $type, $body ];
}

/**
 * Schreibt Roh- und normalisierte Fassung.
 */
function store( string $dir, string $name, int $status, string $type, string $body, array $patterns ): void {
	$head = "Status: $status\nContent-Type: $type\n\n";
	file_put_contents( "$dir/$name.raw.html", $head . $body );
	file_put_contents( "$dir/$name.html", $head . normalize( $body, $patterns ) );
	echo sprintf( "  %-40s %d %s\n", $name, $status, $type );
}

$pages = array_values( array_filter( array_map( 'trim', file( __DIR__ . '/pages.txt' ) ) ) );
$flows = json_decode( (string) file_get_contents( __DIR__ . '/flows.json' ), TRUE );

for ( $run = 1; $run <= $repeat; $run++ ) {
	$dir = "$out/$run";
	if ( !is_dir( $dir ) && !mkdir( $dir, 0777, TRUE ) ) {
		fwrite( STDERR, "Kann $dir nicht anlegen\n" );
		exit( 1 );
	}
	echo "Lauf $run\n";

	foreach ( $pages as $i => $path ) {
		$slug = trim( preg_replace( '/[^a-z0-9]+/i', '-', $path ), '-' ) ?: 'start';
		$jar = tempnam( sys_get_temp_dir(), 'wpjar' );
		[ $status, $type, $body ] = fetch( $base . $path, 'GET', $jar, NULL, FALSE );
		unlink( $jar );
		store( $dir, sprintf( 'seite-%02d-%s', $i + 1, $slug ), $status, $type, $body, $patterns );
	}

	foreach ( $flows as $flow ) {
		$jar = tempnam( sys_get_temp_dir(), 'wpjar' );
		foreach ( $flow['steps'] as $j => $step ) {
			$method = $step['method'] ?? 'GET';
			$multipart = ( $step['encoding'] ?? '' ) === 'multipart';
			[ $status, $type, $body ] = fetch( $base . $step['path'], $method, $jar, $step['form'] ?? NULL, $multipart );
			store( $dir, sprintf( 'flow-%s-%d', $flow['name'], $j + 1 ), $status, $type, $body, $patterns );
		}
		unlink( $jar );
	}
}
