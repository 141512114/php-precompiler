<?php

namespace General\Preload;

/**
 * Startet einen Prozess ohne Shell, liest stdout und stderr gemeinsam und
 * bricht nach einer Frist ab.
 *
 * Nach Ablauf der Frist wird der Prozess beendet (proc_terminate, danach SIGKILL)
 * und das Ergebnis als Zeitüberschreitung gemeldet.
 */
final class ProcessRunner
{
    /**
     * @param list<string> $command Programm und Argumente.
     * @param int          $timeout Frist in Sekunden.
     *
     * @return array{started: bool, exit: int, stdout: string, stderr: string, timedOut: bool}
     */
    public static function run( array $command, int $timeout ): array
    {
        $result  = [ 'started' => FALSE, 'exit' => -1, 'stdout' => '', 'stderr' => '', 'timedOut' => FALSE ];
        $process = @proc_open( $command, [ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );

        if ( !is_resource( $process ) ) {
            return $result;
        }

        $result['started'] = TRUE;

        fclose( $pipes[0] );

        $buffers  = [ 1 => '', 2 => '' ];
        $open     = [ 1 => $pipes[1], 2 => $pipes[2] ];
        $deadline = microtime( TRUE ) + $timeout;

        // Beide Pipes gemeinsam abfragen, sonst blockiert eine volle Pipe den Prozess.
        while ( $open !== [] ) {

            $left = $deadline - microtime( TRUE );

            if ( $left <= 0 ) {
                $result['timedOut'] = TRUE;
                break;
            }

            $read = $open;
            $w    = $e = NULL;

            if ( stream_select( $read, $w, $e, 0, (int) min( 200000, $left * 1000000 ) ) === FALSE ) {
                break;
            }

            foreach ( $read as $stream ) {

                $index = array_search( $stream, $open, TRUE );

                // stream_select() liefert nur Streams aus $open zurück.
                if ( $index === FALSE ) continue;

                $buffers[$index] .= (string) fread( $stream, 8192 );

                if ( feof( $stream ) ) {
                    fclose( $stream );
                    unset( $open[$index] );
                }

            }

        }

        if ( $result['timedOut'] ) {

            proc_terminate( $process );
            usleep( 200000 );

            if ( proc_get_status( $process )['running'] ) {
                proc_terminate( $process, 9 );
            }

            foreach ( $open as $stream ) fclose( $stream );

        }

        $result['exit']   = proc_close( $process );
        $result['stdout'] = $buffers[1];
        $result['stderr'] = $buffers[2];

        return $result;
    }
}
