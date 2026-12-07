<?php

namespace General\File;

use General\File\Include\FileInclude;
use RuntimeException;

class FileRepository
{
    private FileHandler $handler;
    private FileFactory $factory;

    public function __construct( FileHandler $handler, FileFactory $factory )
    {
        $this->handler = $handler;
        $this->factory = $factory;
    }

    /** @return File[] */
    public function getAllIncludedFiles(): array
    {
        $filesFound = get_included_files();

        $returnFiles = [];
        foreach ( $filesFound as $filePath ) $returnFiles[] = $this->factory->createFile( $filePath );

        return $returnFiles;
    }

    public function getFileByPath( string $filePath ): File
    {
        $absolutePath = $this->handler->resolvePath( $filePath );

        // resolvePath() liefert NULL, nicht FALSE — die frühere Prüfung auf FALSE
        // hat nie gegriffen und stattdessen einen TypeError in createFile() erzeugt.
        if ( $absolutePath === NULL ) {
            throw new RuntimeException( "File not found: $filePath" );
        }

        return $this->factory->createFile( $absolutePath );
    }

    /**
     * Erhält ein File-Objekt aus einem Include-Objekt. Das Include-Objekt enthält den relativen Pfad, der aufgelöst werden muss.
     *
     * @param FileInclude $include  Das Include-Objekt, das den Pfad zur Datei enthält.
     * @param string|null $basePath Der Basis-Pfad, von dem aus der relative Pfad aufgelöst werden soll. Wenn NULL, wird der aktuelle Arbeitsverzeichnis-Pfad verwendet.
     *
     * @return File Die gefundene Datei.
     * @throws RuntimeException
     */
    public function getFileFromInclude( FileInclude $include, ?string $basePath = NULL ): File
    {
        $resolvedPath = $this->handler->resolveIncludePath( $include, $basePath );

        if ( $resolvedPath === NULL ) {
            throw new RuntimeException( "Included file not found: {$include->getPath()}" );
        }

        return $this->factory->createFile( $resolvedPath );
    }

    /**
     * Erhält alle File-Objekte aus den Includes der gegebenen Datei.
     *
     * @param File $file
     *
     * @return File[] Eine Liste der gefundenen Dateien.
     * @throws RuntimeException
     * @uses self::getFileFromInclude()
     */
    public function getFilesFromIncludes( File $file ): array
    {
        $includes = $file->getIncludes();
        $basePath = dirname( $file->getPath() );
        $files    = [];

        foreach ( $includes as $include ) {

            try {

                $files[] = $this->getFileFromInclude( $include, $basePath );

            } catch ( RuntimeException $e ) {

                echo( "Error resolving include: {$e->getMessage()}" );
                continue;

            }
        }

        return $files;
    }

    public function getCurrentFile(): File
    {
        return $this->getFileByPath( $_SERVER[ 'SCRIPT_FILENAME' ] );
    }
}
