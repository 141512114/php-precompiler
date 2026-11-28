<?php

namespace General\Preload;

/**
 * Erzeugt eine Preload-Datei und schließt Dateien aus, an denen der Start scheitert.
 *
 * Ausgeschlossen wird nur nach nachgewiesenem Scheitern, nie auf Verdacht:
 * Schreiben, in eigenem Prozess starten, bei einem Fatal mit Schuldigem aus der
 * Liste diesen entfernen und wiederholen. Nennt ein Fatal keinen Schuldigen aus
 * der Liste, bricht der Generator ab, statt zu raten.
 */
final class PreloadGenerator
{
    public function __construct(
        private readonly PreloadWriter $writer,
        private readonly PreloadProbe $probe
    ) {}

    /**
     * @throws \RuntimeException Keine Dateien, Fatal ohne Schuldigen aus der Liste
     *                           oder zu viele Durchläufe.
     */
    public function generate( RecordingSet $set, string $target ): PreloadReport
    {
        $files = $set->files();

        if ( $files === [] ) {
            throw new \RuntimeException( 'Keine aufgezeichneten Dateien, ein leeres Preload wird nicht geschrieben.' );
        }

        $recorded = count( $files );
        $excluded = [];
        $maxRuns  = $recorded + 1;
        $runs     = 0;

        while ( $runs < $maxRuns ) {

            if ( $files === [] ) {
                throw new \RuntimeException( 'Alle Dateien wurden ausgeschlossen, ein leeres Preload wird nicht geschrieben.' );
            }

            $this->writer->write( $files, $target );
            $result = $this->probe->run( $target );
            $runs++;

            if ( $result->ok() ) {

                return new PreloadReport(
                    $recorded,
                    $files,
                    $excluded,
                    $set->missing(),
                    $result->unlinked(),
                    $set->requestCount(),
                    $set->brokenLines(),
                    $runs
                );

            }

            $culprit = $result->culprit();
            $key     = $culprit === NULL ? FALSE : $this->indexOf( $files, $culprit );

            if ( $key === FALSE ) {

                throw new \RuntimeException(
                    'Preload-Start scheitert ohne Schuldigen aus der Dateiliste: '
                    . ( $result->fatalMessage() ?? $result->output() )
                    . " (Preload-Datei: $target)"
                );

            }

            $excluded[ $files[ $key ] ] = (string) $result->fatalMessage();
            array_splice( $files, $key, 1 );

        }

        throw new \RuntimeException( "Preload-Start nach $runs Durchläufen nicht sauber (Preload-Datei: $target)." );
    }

    /**
     * Sucht den Pfad in der Liste, Vergleich über realpath auf beiden Seiten.
     *
     * @param string[] $files
     */
    private function indexOf( array $files, string $path ): int|false
    {
        $wanted = realpath( $path ) ?: $path;

        foreach ( $files as $i => $file ) {

            if ( ( realpath( $file ) ?: $file ) === $wanted ) {
                return $i;
            }

        }

        return FALSE;
    }
}
