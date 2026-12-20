<?php

namespace General\Fragment;

/**
 * Laufzeitteil des Fragment-Caches.
 *
 * Das Kompilat ruft render() statt des ursprünglichen Includes auf. Die Klasse
 * hängt an keiner anderen Projektklasse, damit das Kompilat sie mit einem
 * einzelnen require laden kann.
 */
final class FragmentCache
{
    /**
     * Gibt das Fragment aus, aus dem Cache oder frisch erzeugt.
     *
     * @param list<string> $getKeys   $_GET-Schlüssel, von denen die Ausgabe abhängt.
     * @param list<string> $constants Benutzerkonstanten, von denen die Ausgabe abhängt.
     * @param \Closure     $render    Führt den ursprünglichen Include aus.
     */
    public static function render( string $id, array $getKeys, array $constants, string $dir, \Closure $render ): void
    {
        $key = self::key( $id, $getKeys, $constants );

        // Ohne Schlüssel (fehlende Konstante) läuft der Include wie im Original,
        // samt der Fehlermeldung, die er dann wirft.
        if ( $key === NULL ) {
            $render();
            return;
        }

        $path = $dir . '/' . $key;

        if ( is_file( $path ) ) {

            $content = @file_get_contents( $path );

            if ( $content !== FALSE ) {
                echo $content;
                return;
            }

        }

        error_clear_last();
        ob_start();

        try {
            $render();
        } catch ( \Throwable $e ) {
            ob_end_flush();
            throw $e;
        }

        $content = (string) ob_get_clean();

        // Jede Meldung, auch ein Deprecated, kann von Request zu Request anders
        // ausfallen. Solche Ausgaben werden nicht gespeichert.
        if ( error_get_last() === NULL && is_dir( $dir ) && is_writable( $dir ) ) {
            self::writeAtomic( $path, $content );
        }

        echo $content;
    }

    /**
     * Cache-Schlüssel, NULL wenn eine der Konstanten nicht definiert ist.
     *
     * @param list<string> $getKeys
     * @param list<string> $constants
     */
    private static function key( string $id, array $getKeys, array $constants ): ?string
    {
        $parts = [ $id, PHP_VERSION ];

        foreach ( $constants as $name ) {

            if ( !defined( $name ) ) return NULL;

            $parts[] = $name . '=' . serialize( constant( $name ) );

        }

        sort( $getKeys );

        foreach ( $getKeys as $name ) {
            $parts[] = array_key_exists( $name, $_GET )
                ? $name . '=' . serialize( $_GET[ $name ] )
                : $name . '!';
        }

        return hash( 'sha256', serialize( $parts ) );
    }

    /**
     * Schreibt eine Datei atomar, ohne Warnungen.
     *
     * Muster aus FileCache::writeAtomic(). Ein paralleler Request darf nie eine
     * halb geschriebene Datei ausgeben. Der temp-Name hängt nicht nur an der
     * PID, weil sich Threads eines Prozesses (ZTS) dieselbe PID teilen.
     */
    private static function writeAtomic( string $path, string $content ): void
    {
        $temporary = $path . '.tmp' . getmypid() . '.' . uniqid( '', TRUE );

        if ( @file_put_contents( $temporary, $content ) === FALSE ) {
            @unlink( $temporary );
            return;
        }

        if ( !@rename( $temporary, $path ) ) @unlink( $temporary );
    }
}
