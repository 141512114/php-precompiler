<?php

namespace General\Preload;

/**
 * Startet PHP mit einer Preload-Datei in einem eigenen Prozess und wertet aus.
 *
 * Der Prozess läuft ohne Shell und ohne den Autoloader dieses Projekts, er
 * braucht nur die Preload-Datei.
 */
final class PreloadProbe
{
    private const REDECLARE = '/Cannot redeclare (?:function )?\S+ \(previously declared in .+?\) in (.+?) on line \d+/';
    private const UNLINKED  = '/Can\'t preload unlinked class (\S+): (.+?) in .+? on line \d+/';

    /**
     * @param array<string, string> $extraIni z. B. [ 'opcache.preload_user' => 'www-data' ]
     */
    public function __construct(
        private readonly string $phpBinary = PHP_BINARY,
        private readonly array $extraIni = []
    ) {}

    public function run( string $preloadFile ): ProbeResult
    {
        $ini = $this->extraIni;

        // Als root verweigert PHP das Preloading ohne preload_user (wie bench/run.sh).
        if ( !isset( $ini['opcache.preload_user'] ) && function_exists( 'posix_geteuid' ) && posix_geteuid() === 0 ) {

            $user = function_exists( 'posix_getpwuid' ) ? posix_getpwuid( posix_geteuid() ) : FALSE;

            if ( is_array( $user ) ) {
                $ini['opcache.preload_user'] = $user['name'];
            }

        }

        $command = [
            $this->phpBinary,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'opcache.preload=' . $preloadFile,
            '-d', 'display_errors=stderr',
            '-d', 'log_errors=0',
        ];

        foreach ( $ini as $key => $value ) {
            $command[] = '-d';
            $command[] = $key . '=' . $value;
        }

        array_push( $command, '-r', 'echo "PHPPC_PROBE_OK";' );

        $process = @proc_open( $command, [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );

        if ( !is_resource( $process ) ) {
            return new ProbeResult( FALSE, 'PHP-Prozess konnte nicht gestartet werden: ' . $this->phpBinary );
        }

        // Beide Pipes nacheinander zu lesen kann bei voller Pipe blockieren, daher gemeinsam abfragen.
        $buffers = [ 1 => '', 2 => '' ];
        $open    = [ 1 => $pipes[1], 2 => $pipes[2] ];

        while ( $open !== [] ) {

            $read = $open;
            $w    = $e = NULL;

            if ( stream_select( $read, $w, $e, 5 ) === FALSE ) {
                break;
            }

            foreach ( $read as $stream ) {

                $index          = array_search( $stream, $open, TRUE );
                $buffers[$index] .= (string) fread( $stream, 8192 );

                if ( feof( $stream ) ) {
                    fclose( $stream );
                    unset( $open[$index] );
                }

            }

        }

        $exit   = proc_close( $process );
        $output = $buffers[2] . $buffers[1];

        $unlinked = [];

        if ( preg_match_all( self::UNLINKED, $output, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) {
                $unlinked[$match[1]] = $match[2];
            }
        }

        $ok = $exit === 0 && str_contains( $buffers[1], 'PHPPC_PROBE_OK' );

        $fatal   = NULL;
        $culprit = NULL;

        if ( !$ok ) {

            if ( preg_match( '/^(?:PHP )?Fatal error:\s*(.+)$/m', $output, $m ) ) {
                $fatal = trim( $m[1] );
            } elseif ( preg_match( '/^(?:PHP )?(?:Parse|Warning|Notice).*$/m', $output, $m ) ) {
                $fatal = trim( $m[0] );
            } else {
                $fatal = 'Probestart fehlgeschlagen (Exit-Code ' . $exit . ')';
            }

            if ( preg_match( self::REDECLARE, $output, $m ) ) {
                $culprit = $m[1];
            }

        }

        return new ProbeResult( $ok, $fatal, $culprit, $unlinked, $output );
    }
}
