<?php
/*
 * Messsonde. Wird ueber auto_prepend_file vor jedem Request geladen und haengt
 * sich per Shutdown-Funktion hinten an. Gemessen wird die Differenz zwischen
 * beiden Zeitpunkten - nur so ist der Wert requestbezogen und nicht der
 * kumulierte Verbrauch des Worker-Prozesses.
 *
 * Ausgabe: eine NDJSON-Zeile je Request nach $BENCH_PROBE_OUT.
 */

$__benchOut = getenv( 'BENCH_PROBE_OUT' );

if ( $__benchOut !== FALSE && $__benchOut !== '' ) {

    $__benchStartUsage = getrusage();
    $__benchStartTime  = hrtime( TRUE );

    /*
     * memory_get_peak_usage() ist ein Prozess-Hochwasserstand und wuerde in
     * einem persistenten Worker monoton steigen. Seit PHP 8.2 laesst er sich
     * je Request zuruecksetzen; davor faellt die Messung auf die Differenz
     * des aktuellen Verbrauchs zurueck.
     */
    $__benchCanResetPeak = function_exists( 'memory_reset_peak_usage' );

    if ( $__benchCanResetPeak ) {
        memory_reset_peak_usage();
    }

    $__benchStartMem = memory_get_usage( TRUE );

    register_shutdown_function( static function () use (
        $__benchOut, $__benchStartUsage, $__benchStartTime, $__benchStartMem, $__benchCanResetPeak
    ): void {

        $end = getrusage();

        $cpuUser = ( $end[ 'ru_utime.tv_sec' ] - $__benchStartUsage[ 'ru_utime.tv_sec' ] )
                 + ( $end[ 'ru_utime.tv_usec' ] - $__benchStartUsage[ 'ru_utime.tv_usec' ] ) / 1e6;

        $cpuSys  = ( $end[ 'ru_stime.tv_sec' ] - $__benchStartUsage[ 'ru_stime.tv_sec' ] )
                 + ( $end[ 'ru_stime.tv_usec' ] - $__benchStartUsage[ 'ru_stime.tv_usec' ] ) / 1e6;

        $peak = $__benchCanResetPeak
            ? memory_get_peak_usage( TRUE )
            : max( 0, memory_get_usage( TRUE ) - $__benchStartMem );

        $line = json_encode( [
            'cpu_user_ms' => round( $cpuUser * 1000, 4 ),
            'cpu_sys_ms'  => round( $cpuSys * 1000, 4 ),
            'cpu_ms'      => round( ( $cpuUser + $cpuSys ) * 1000, 4 ),
            'server_ms'   => round( ( hrtime( TRUE ) - $__benchStartTime ) / 1e6, 4 ),
            'peak_bytes'  => $peak,
        ], JSON_UNESCAPED_SLASHES );

        file_put_contents( $__benchOut, $line . "\n", FILE_APPEND | LOCK_EX );

    } );

}
