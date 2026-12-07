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

    /** Prüfcode: Der Preload muss tatsächlich gelaufen sein, sonst wird opcache.preload still ignoriert. */
    private const CODE = <<<'PHP'
if ( !function_exists( 'opcache_get_status' ) ) { exit( 0 ); }
$s = opcache_get_status( FALSE );
if ( !is_array( $s ) || empty( $s['preload_statistics'] ) || !is_array( $s['preload_statistics'] ) ) { exit( 0 ); }
echo 'PHPPC_PROBE_OK';
PHP;

    /**
     * @param array<string, string> $extraIni z. B. [ 'opcache.preload_user' => 'www-data' ]
     * @param int $timeout Frist für den Probestart in Sekunden.
     */
    public function __construct(
        private readonly string $phpBinary = PHP_BINARY,
        private readonly array $extraIni = [],
        private readonly int $timeout = 120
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
            // Fehler beim Preload sind Startfehler. php.ini-production blendet sie aus
            // (display_startup_errors=Off), dann fänden wir weder Schuldigen noch Unlinked-Klassen.
            '-d', 'display_startup_errors=1',
            '-d', 'log_errors=0',
        ];

        foreach ( $ini as $key => $value ) {
            $command[] = '-d';
            $command[] = $key . '=' . $value;
        }

        array_push( $command, '-r', self::CODE );

        $run = ProcessRunner::run( $command, $this->timeout );

        if ( !$run['started'] ) {
            return new ProbeResult( FALSE, 'PHP-Prozess konnte nicht gestartet werden: ' . $this->phpBinary );
        }

        $output = $run['stderr'] . $run['stdout'];
        $exit   = $run['exit'];

        if ( $run['timedOut'] ) {
            return new ProbeResult( FALSE, 'Zeitüberschreitung beim Probestart (' . $this->timeout . ' s)', NULL, [], $output );
        }

        $unlinked = [];

        if ( preg_match_all( self::UNLINKED, $output, $matches, PREG_SET_ORDER ) ) {
            foreach ( $matches as $match ) {
                $unlinked[$match[1]] = $match[2];
            }
        }

        $ok = $exit === 0 && str_contains( $run['stdout'], 'PHPPC_PROBE_OK' );

        $fatal   = NULL;
        $culprit = NULL;

        if ( !$ok ) {

            if ( $exit === 0 && !str_contains( $run['stdout'], 'PHPPC_PROBE_OK' ) ) {
                $fatal = 'Preload nicht aktiv: OPcache fehlt oder Preload wurde nicht ausgeführt';
            } elseif ( preg_match( '/^(?:PHP )?Fatal error:\s*(.+)$/m', $output, $m ) ) {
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
