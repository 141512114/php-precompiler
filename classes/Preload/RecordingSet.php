<?php

namespace General\Preload;

/**
 * Vereinigung aller aufgezeichneten Dateien eines Aufzeichnungsverzeichnisses.
 *
 * Liest die NDJSON-Dateien der Sonde (eine Zeile je Request). Kaputte Zeilen,
 * etwa eine nach einem Abbruch abgeschnittene letzte Zeile, werden gezählt und
 * übersprungen. Ein Verzeichnis ohne eine einzige gültige Zeile ist ein Fehler:
 * Ein leeres Preload wäre still wirkungslos.
 */
final class RecordingSet
{
    /** @var string[] */
    private array $files = [];

    /** @var string[] */
    private array $missing = [];

    private int $requestCount = 0;

    /** @var array<string, int> Aufgezeichnete URI => Anzahl der Requests. */
    private array $uris = [];

    private int $brokenLines = 0;

    private function __construct()
    {
    }

    /**
     * Liest alle *.ndjson-Dateien des Verzeichnisses.
     *
     * @param string $dir          Aufzeichnungsverzeichnis.
     * @param string $recorderPath Pfad der Sonde, wird aus der Dateiliste entfernt.
     *
     * @throws \RuntimeException Verzeichnis fehlt oder enthält keine gültige Zeile.
     */
    public static function fromDirectory( string $dir, string $recorderPath ): self
    {
        if ( !is_dir( $dir ) ) {
            throw new \RuntimeException( "Aufzeichnungsverzeichnis nicht gefunden: $dir" );
        }

        $set      = new self();
        $recorder = realpath( $recorderPath ) ?: $recorderPath;
        $found    = [];
        $missing  = [];

        // Kein glob(): Sonderzeichen wie [ ] * im Verzeichnisnamen würden als Muster gelesen.
        $paths = [];

        foreach ( new \DirectoryIterator( $dir ) as $entry ) {

            if ( $entry->isFile() && $entry->getExtension() === 'ndjson' ) {
                $paths[] = $entry->getPathname();
            }

        }

        sort( $paths );

        foreach ( $paths as $path ) {

            $handle = fopen( $path, 'rb' );

            if ( $handle === FALSE ) {
                throw new \RuntimeException( "Aufzeichnung nicht lesbar: $path" );
            }

            while ( ( $line = fgets( $handle ) ) !== FALSE ) {

                $line = trim( $line );

                if ( $line === '' ) continue;

                $entry = json_decode( $line, TRUE );

                if ( !is_array( $entry ) || !isset( $entry[ 'files' ] ) || !is_array( $entry[ 'files' ] ) ) {
                    $set->brokenLines++;
                    continue;
                }

                $set->requestCount++;

                $uri               = is_string( $entry[ 'uri' ] ?? NULL ) ? $entry[ 'uri' ] : '(ohne URI)';
                $set->uris[ $uri ] = ( $set->uris[ $uri ] ?? 0 ) + 1;

                foreach ( $entry[ 'files' ] as $file ) {

                    if ( !is_string( $file ) ) continue;

                    $real = realpath( $file );

                    if ( $real === FALSE ) {
                        // Sonde selbst gar nicht erst als fehlend melden.
                        if ( $file !== $recorderPath ) $missing[ $file ] = TRUE;
                        continue;
                    }

                    if ( $real === $recorder ) continue;

                    $found[ $real ] = TRUE;
                }
            }

            fclose( $handle );
        }

        if ( $set->requestCount === 0 ) {
            throw new \RuntimeException( "Keine gültige Aufzeichnung in $dir ({$set->brokenLines} kaputte Zeilen)" );
        }

        $set->files   = array_keys( $found );
        $set->missing = array_keys( $missing );
        sort( $set->files );
        sort( $set->missing );

        return $set;
    }

    /**
     * @return string[] Sortiert, ohne Duplikate, nur vorhandene Dateien.
     */
    public function files(): array
    {
        return $this->files;
    }

    /**
     * @return string[] Aufgezeichnet, aber nicht mehr vorhanden.
     */
    public function missing(): array
    {
        return $this->missing;
    }

    /**
     * Die Einstiegspunkte der Aufzeichnungen.
     *
     * @return array<string, int> URI => Anzahl der Requests, in Reihenfolge des ersten Auftretens.
     */
    public function uris(): array
    {
        return $this->uris;
    }

    public function requestCount(): int
    {
        return $this->requestCount;
    }

    public function brokenLines(): int
    {
        return $this->brokenLines;
    }
}
