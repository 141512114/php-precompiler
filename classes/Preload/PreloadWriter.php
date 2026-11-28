<?php

namespace General\Preload;

/**
 * Erzeugt die Preload-Datei aus einer Dateiliste.
 *
 * Das Format entspricht bench/preload.php: Je Datei ein opcache_compile_file().
 * Pfade werden per var_export gequotet, nie per Verkettung, damit Leerzeichen
 * und Anführungszeichen in Pfaden die erzeugte Datei nicht zerstören.
 */
final class PreloadWriter
{
    /**
     * Liefert den PHP-Quelltext der Preload-Datei. Die Reihenfolge bleibt erhalten.
     *
     * @param string[] $files
     */
    public function render( array $files ): string
    {
        $lines = '';

        foreach ( $files as $file ) {
            $lines .= '    ' . var_export( (string) $file, TRUE ) . ",\n";
        }

        return "<?php\n\n"
            . "/* Erzeugt von phppc preload - nicht von Hand aendern. */\n\n"
            . "foreach ( [\n"
            . $lines
            . "] as \$file ) {\n\n"
            . "    if ( is_file( \$file ) ) {\n"
            . "        opcache_compile_file( \$file );\n"
            . "    }\n\n"
            . "}\n";
    }

    /**
     * Schreibt die Preload-Datei atomar (Temp-Datei + rename).
     *
     * Ohne rename() könnte PHP beim Start eine halbe Datei laden.
     *
     * @param string[] $files
     *
     * @throws \RuntimeException wenn die Temp-Datei nicht geschrieben oder nicht umbenannt werden kann
     */
    public function write( array $files, string $target ): void
    {
        $temporary = $target . '.tmp' . getmypid();

        if ( @file_put_contents( $temporary, $this->render( $files ) ) === FALSE ) {
            throw new \RuntimeException( "Preload-Datei konnte nicht geschrieben werden: $temporary" );
        }

        if ( !@rename( $temporary, $target ) ) {

            @unlink( $temporary );

            throw new \RuntimeException( "Preload-Datei konnte nicht nach $target verschoben werden." );

        }
    }
}
