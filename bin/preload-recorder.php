<?php
/*
 * Aufzeichnungs-Sonde fuer die Preload-Erzeugung. Wird ueber auto_prepend_file
 * vor jedem Request geladen und haengt sich per Shutdown-Funktion hinten an.
 * Die Shutdown-Funktion laeuft auch nach exit() und fatalen Fehlern.
 *
 * Ausgabe: eine NDJSON-Zeile je Request nach $PHPPC_RECORD_DIR/<pid>.ndjson.
 * Ohne PHPPC_RECORD_DIR tut die Sonde nichts.
 */

$__recDir = getenv( 'PHPPC_RECORD_DIR' );

if ( $__recDir !== FALSE && $__recDir !== '' ) {

    $__recSelf = __FILE__;

    register_shutdown_function( static function () use ( $__recDir, $__recSelf ): void {

        $status = http_response_code();

        $line = json_encode( [
            'uri'    => $_SERVER[ 'REQUEST_URI' ] ?? NULL,
            'method' => $_SERVER[ 'REQUEST_METHOD' ] ?? NULL,
            'status' => $status === FALSE ? NULL : $status,
            'files'  => array_values( array_filter(
                get_included_files(),
                static fn ( string $file ): bool => $file !== $__recSelf
            ) ),
        ], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );

        if ( $line === FALSE ) {
            return;
        }

        file_put_contents( $__recDir . '/' . getmypid() . '.ndjson', $line . "\n", FILE_APPEND | LOCK_EX );

    } );

}
