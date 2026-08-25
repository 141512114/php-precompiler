<?php

namespace General\File;

use General\File\Include\FileInclude;
use RuntimeException;

class FileHandler
{
    public function resolvePath( string $path ): ?string
    {
        $realPath = realpath( $path );

        return ( $realPath !== FALSE && is_file( $realPath ) ) ? $realPath : NULL;
    }

    public function resolveIncludePath( FileInclude $fileInclude, ?string $basePath = NULL ): ?string
    {
        $includePath = $fileInclude->getPath();

        // Dynamische Pfade sind zur Compile-Zeit nicht bekannt — das ist kein
        // Fehler, sondern eine legitime Eigenschaft des analysierten Codes.
        if ( $includePath === NULL || $includePath === '' ) return NULL;

        // Der TokenScanner hat __DIR__ und __FILE__ bereits gegen die
        // Ursprungsdatei aufgelöst; der Pfad ist dann schon absolut.
        if ( $this->isAbsolutePath( $includePath ) ) return $this->resolvePath( $includePath );

        // Relativ zum Verzeichnis der Datei, in der das Include steht
        $ownerPath = $fileInclude->getOwnerPath();

        if ( $ownerPath !== NULL ) {

            $resolved = $this->resolvePath( dirname( $ownerPath ) . DIRECTORY_SEPARATOR . $includePath );
            if ( $resolved !== NULL ) return $resolved;

        }

        // Relativen Pfad auflösen
        if ( $basePath !== NULL ) {

            $resolved = $this->resolvePath( $basePath . DIRECTORY_SEPARATOR . $includePath );
            if ( $resolved !== NULL ) return $resolved;

        }

        // Fallback: include_path durchsuchen
        $resolvedPath = stream_resolve_include_path( $includePath );

        return ( $resolvedPath !== FALSE ) ? $resolvedPath : NULL;
    }

    public function isAbsolutePath( string $path ): bool
    {
        // Windows absolute path (z.B. C:\)
        if ( preg_match( '/^[A-Z]:/i', $path ) === 1 ) {
            return TRUE;
        }

        return str_starts_with( $path, '/' );
    }

    public function getFileContents( string $filePath ): string|false
    {
        if ( is_file( $filePath ) ) {
            return file_get_contents( $filePath );
        }
        return FALSE;
    }
}
