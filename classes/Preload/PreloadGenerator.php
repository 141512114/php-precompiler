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
    public function generate( RecordingSet $set, string $target, ?DependencyLocator $locator = NULL ): PreloadReport
    {
        $files = $set->files();

        if ( $files === [] ) {
            throw new \RuntimeException( 'Keine aufgezeichneten Dateien, ein leeres Preload wird nicht geschrieben.' );
        }

        $recorded = count( $files );
        $recordedFiles = $files;
        $excluded = [];
        $maxRuns  = $recorded + 1;
        $runs     = 0;
        $added    = [];
        $tried    = [];

        while ( $runs < $maxRuns ) {

            if ( $files === [] ) {
                throw new \RuntimeException( 'Alle Dateien wurden ausgeschlossen, ein leeres Preload wird nicht geschrieben.' );
            }

            $this->writer->write( $files, $target );
            $result = $this->probe->run( $target );
            $runs++;

            if ( $result->ok() ) {

                $new = $locator === NULL ? [] : $this->locateMissing( $result->unlinked(), $locator, $files, $excluded, $tried );

                if ( $new !== [] ) {

                    foreach ( $new as $file => $class ) {

                        $files[]       = $file;
                        $added[ $file ] = $class;

                    }

                    $maxRuns += count( $new );
                    continue;

                }

                return new PreloadReport(
                    $recorded,
                    $files,
                    $excluded,
                    $set->missing(),
                    $result->unlinked(),
                    $set->requestCount(),
                    $set->brokenLines(),
                    $runs,
                    array_intersect_key( $added, array_flip( $files ) ),
                    $recordedFiles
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
     * Sucht für unbekannte Eltern, Interfaces und Traits die Datei über den Locator.
     *
     * Dateien, die schon in der Liste stehen oder ausgeschlossen wurden, und Klassen,
     * die schon gesucht wurden, kommen nicht noch einmal dazu (keine Schleifen).
     *
     * @param array<string, string> $unlinked Klasse => Grund
     * @param string[]              $files
     * @param array<string, string> $excluded
     * @param array<string, bool>   $tried
     * @return array<string, string> Datei => gesuchte Klasse
     */
    private function locateMissing( array $unlinked, DependencyLocator $locator, array $files, array $excluded, array &$tried ): array
    {
        $known = array_flip( array_map( static fn ( string $f ): string => realpath( $f ) ?: $f, $files ) );
        $new   = [];

        foreach ( $unlinked as $reason ) {

            if ( !preg_match( '/^Unknown (?:parent|interface|trait) (\S+)$/', $reason, $m ) ) {
                continue;
            }

            $class = ltrim( $m[ 1 ], '\\' );

            if ( isset( $tried[ $class ] ) ) {
                continue;
            }

            $tried[ $class ] = TRUE;
            $file            = $locator->locate( $class );

            if ( $file === NULL || isset( $known[ $file ] ) || isset( $excluded[ $file ] ) ) {
                continue;
            }

            $known[ $file ] = TRUE;
            $new[ $file ]   = $class;

        }

        return $new;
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
