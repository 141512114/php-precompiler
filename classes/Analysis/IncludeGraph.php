<?php

namespace General\Analysis;

use General\File\Include\FileInclude;

/**
 * Der statisch ermittelte Include-Graph eines Einstiegspunkts.
 *
 * Wird von einer Wurzeldatei aus aufgebaut und folgt allen Includes, deren Pfad
 * zur Compile-Zeit bekannt ist. Dynamische Includes werden erfasst, aber nicht
 * verfolgt — ihr Ziel ist unbekannt.
 *
 * Der Graph beantwortet die Fragen, die ein einzelnes Include allein nicht
 * beantworten kann:
 *   - Wie oft wird eine Datei im gesamten Graphen erreicht? (relevant für *_once)
 *   - Gibt es Zyklen?
 *   - Welche Dateien gehören überhaupt zum Ergebnis? (relevant für den Cache)
 */
class IncludeGraph
{
    private SourceRepository $sources;

    private string $rootPath;

    /** @var array<string, FileFacts> Pfad => Analyse-Ergebnis. */
    private array $nodes = [];

    /** @var array<string, string[]> Pfad => Pfade der statisch erreichbaren Ziele. */
    private array $edges = [];

    /** @var array<string, int> Pfad => Anzahl der Stellen, die darauf verweisen. */
    private array $referenceCounts = [];

    /** @var array<string, string> Ziel-Pfad => Pfad, über den ein Zyklus entsteht. */
    private array $cycles = [];

    /** @var string[] Dateien, die referenziert wurden, aber nicht lesbar sind. */
    private array $missing = [];

    /**
     * @param SourceRepository|null $sources Ohne Angabe wird eine Instanz mit
     *                                       Auflösung magischer Konstanten erzeugt.
     */
    public function __construct( ?SourceRepository $sources = NULL )
    {
        $this->sources = $sources ?? new SourceRepository();
    }

    /**
     * Baut den Graphen ausgehend von einer Wurzeldatei auf.
     */
    public function build( string $rootPath ): self
    {
        $real = realpath( $rootPath );

        $this->rootPath = $real !== FALSE ? $real : $rootPath;

        $this->walk( $this->rootPath, [] );

        return $this;
    }

    /**
     * @param list<string> $ancestry Pfade der aktuell offenen Aufrufkette (Zyklenerkennung).
     */
    private function walk( string $path, array $ancestry ): void
    {
        $revisitedAt = array_search( $path, $ancestry, TRUE );

        if ( $revisitedAt !== FALSE ) {

            // Nicht nur den Wiedereinstiegspunkt markieren, sondern jede Datei
            // des Rings — sonst gilt ein Include mitten im Zyklus als unbedenklich.
            foreach ( array_slice( $ancestry, $revisitedAt ) as $member ) {
                $this->cycles[ $member ] = $path;
            }

            return;

        }

        $alreadyScanned = isset( $this->nodes[ $path ] );

        if ( !$alreadyScanned ) {

            $prepared = $this->sources->get( $path );

            if ( $prepared === NULL ) {
                $this->missing[] = $path;
                return;
            }

            $this->nodes[ $path ] = $prepared->getFacts();
            $this->edges[ $path ] = [];

        }

        $ancestry[] = $path;

        foreach ( $this->nodes[ $path ]->getIncludes() as $include ) {

            $target = $this->resolveTarget( $include );

            if ( $target === NULL ) continue;

            $this->referenceCounts[ $target ] = ( $this->referenceCounts[ $target ] ?? 0 ) + 1;

            if ( !in_array( $target, $this->edges[ $path ], TRUE ) ) {
                $this->edges[ $path ][] = $target;
            }

            $this->walk( $target, $ancestry );

        }
    }

    /**
     * Löst das Ziel eines Includes zu einem absoluten Pfad auf.
     */
    public function resolveTarget( FileInclude $include ): ?string
    {
        if ( !$include->hasStaticPath() ) return NULL;

        $raw = $include->getPath();

        if ( $raw === NULL || $raw === '' ) return NULL;

        $candidates = [ $raw ];

        // Relative Pfade gegen das Verzeichnis der Ursprungsdatei auflösen
        if ( !$this->isAbsolute( $raw ) && $include->getOwnerPath() !== NULL ) {
            $candidates[] = dirname( $include->getOwnerPath() ) . DIRECTORY_SEPARATOR . $raw;
        }

        foreach ( $candidates as $candidate ) {

            $real = realpath( $candidate );

            if ( $real !== FALSE && is_file( $real ) ) return $real;

        }

        $this->missing[] = $raw;

        return NULL;
    }

    private function isAbsolute( string $path ): bool
    {
        return str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z]:[\\\\\/]/', $path ) === 1;
    }

    ####################################
    # Abfragen
    ####################################

    public function getRootPath(): string
    {
        return $this->rootPath;
    }

    /** @return array<string, FileFacts> */
    public function getNodes(): array
    {
        return $this->nodes;
    }

    public function getFacts( string $path ): ?FileFacts
    {
        return $this->nodes[ $path ] ?? NULL;
    }

    /**
     * Die aufbereitete Fassung einer Datei — derselbe Text, auf den sich die
     * Offsets in getFacts() beziehen.
     */
    public function getSource( string $path ): ?PreparedSource
    {
        return $this->sources->get( $path );
    }

    public function getSourceRepository(): SourceRepository
    {
        return $this->sources;
    }

    /** @return string[] */
    public function getFiles(): array
    {
        return array_keys( $this->nodes );
    }

    /**
     * Wie oft wird eine Datei im gesamten Graphen referenziert?
     */
    public function getReferenceCount( string $path ): int
    {
        return $this->referenceCounts[ $path ] ?? 0;
    }

    public function hasCycle( string $path ): bool
    {
        return isset( $this->cycles[ $path ] );
    }

    /** @return array<string, string> */
    public function getCycles(): array
    {
        return $this->cycles;
    }

    /** @return string[] */
    public function getMissing(): array
    {
        return array_values( array_unique( $this->missing ) );
    }

    /**
     * Alle Includes des Graphen, gebündelt nach Ursprungsdatei.
     *
     * @return array<string, FileInclude[]>
     */
    public function getAllIncludes(): array
    {
        return array_map( function ( $facts ) {
            return $facts->getIncludes();
        }, $this->nodes );
    }
}
