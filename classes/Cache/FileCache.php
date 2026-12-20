<?php

namespace General\Cache;

class FileCache
{
    private string $cacheDirectory;
    private int    $cacheTTL;

    public function __construct( string $cacheDirectory = './cache', int $cacheTTL = 3600 )
    {
        $this->cacheDirectory = rtrim( $cacheDirectory, '/\\' );
        $this->cacheTTL       = $cacheTTL;

        if ( !is_dir( $this->cacheDirectory ) ) {
            mkdir( $this->cacheDirectory, 0755, TRUE );
        }
    }

    /**
     * Generates a cache key based on the provided file path.
     *
     * @param string $filePath The path of the file for which to generate the cache key.
     *
     * @return string The generated cache key as an MD5 hash.
     */
    private function getCacheKey( string $filePath ): string
    {
        return md5( realpath( $filePath ) ?: $filePath );
    }

    /**
     * Constructs the full cache file path for the given file.
     *
     * @param string $filePath The path of the file for which to generate the cache file path.
     *
     * @return string The full path to the cache file.
     */
    private function getCachePath( string $filePath ): string
    {
        return $this->cacheDirectory . '/' . $this->getCacheKey( $filePath ) . '.txt';
    }

    /**
     * Pfad zur Manifest-Datei eines Cache-Eintrags.
     */
    private function getManifestPath( string $filePath ): string
    {
        return $this->cacheDirectory . '/' . $this->getCacheKey( $filePath ) . '.manifest.json';
    }

    /**
     * Checks if a valid cache exists for the given file path.
     *
     * Ein kompilierter Eintrag besteht aus mehreren Quelldateien. Es genügt daher
     * nicht, die mtime der Hauptdatei zu prüfen — ändert sich ein Include, bliebe
     * das sonst unbemerkt und der Cache lieferte veralteten Code aus.
     *
     * @param string $filePath The path of the file to check for cached data.
     *
     * @return bool
     *
     * @phpstan-impure Liest das Dateisystem, zwei Aufrufe können verschieden ausgehen.
     */
    public function has( string $filePath ): bool
    {
        $cachePath = $this->getCachePath( $filePath );

        if ( !file_exists( $cachePath ) ) {
            return FALSE;
        }

        // Prüfe, ob der Cache noch gültig ist (TTL)
        $cacheTime = filemtime( $cachePath );
        if ( $cacheTime === FALSE || ( time() - $cacheTime ) > $this->cacheTTL ) {
            return FALSE;
        }

        // Liegt ein Manifest vor, ist es maßgeblich: jede beteiligte Datei zählt
        $manifest = $this->readManifest( $filePath );

        if ( $manifest !== NULL ) return $this->manifestIsCurrent( $manifest );

        // Ohne Manifest bleibt nur die alte, unzureichende mtime-Prüfung
        $originalTime = filemtime( $filePath );
        if ( $originalTime !== FALSE && $originalTime > $cacheTime ) {
            return FALSE;
        }

        return TRUE;
    }

    /**
     * Speichert den kompilierten Inhalt und optional ein Manifest der beteiligten Dateien.
     *
     * @param string                $filePath
     * @param string                $content
     * @param array<string, string> $manifest Beteiligte Dateien als Pfad => Inhalts-Hash.
     *
     * @return bool
     */
    public function set( string $filePath, string $content, array $manifest = [] ): bool
    {
        $cachePath = $this->getCachePath( $filePath );

        if ( !self::writeAtomic( $cachePath, $content ) ) return FALSE;

        if ( $manifest === [] ) {

            // Ein altes Manifest darf nicht stehen bleiben, sonst wird der neue
            // Eintrag gegen die falschen Dateien geprüft.
            @unlink( $this->getManifestPath( $filePath ) );

            return TRUE;

        }

        $json = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

        // Ohne Manifest fiele has() auf die mtime-Prüfung zurück, die geänderte
        // Includes nicht bemerkt. Dann lieber gar keinen Eintrag.
        if ( $json === FALSE ) {
            $this->delete( $filePath );
            return FALSE;
        }

        return self::writeAtomic( $this->getManifestPath( $filePath ), $json );
    }

    /**
     * Schreibt eine Datei atomar.
     *
     * Ohne rename() könnte ein paralleler Request halbfertigen Code lesen und
     * ausführen — bei einem Werkzeug, das PHP-Dateien erzeugt, wäre das fatal.
     * Der temp-Name hängt nicht nur an der PID, weil sich Threads eines
     * Prozesses (ZTS) dieselbe PID teilen. Auch PreloadWriter schreibt hierüber;
     * nur FragmentCache hat eine eigene Kopie, weil es ohne andere Klassen lädt.
     */
    public static function writeAtomic( string $path, string $content ): bool
    {
        $temporary = $path . '.tmp' . getmypid() . '.' . uniqid( '', TRUE );

        if ( @file_put_contents( $temporary, $content ) === FALSE ) {

            @unlink( $temporary );

            return FALSE;

        }

        if ( !@rename( $temporary, $path ) ) {

            @unlink( $temporary );

            return FALSE;

        }

        return TRUE;
    }

    /**
     * Liest das Manifest eines Cache-Eintrags.
     *
     * @return array<string, string>|null
     */
    private function readManifest( string $filePath ): ?array
    {
        $manifestPath = $this->getManifestPath( $filePath );

        if ( !file_exists( $manifestPath ) ) return NULL;

        $raw = file_get_contents( $manifestPath );

        if ( $raw === FALSE ) return NULL;

        $decoded = json_decode( $raw, TRUE );

        return is_array( $decoded ) ? $decoded : NULL;
    }

    /**
     * Ist jede Datei des Manifests noch unverändert?
     *
     * @param array<string, string> $manifest
     */
    private function manifestIsCurrent( array $manifest ): bool
    {
        foreach ( $manifest as $path => $expectedHash ) {

            if ( !is_file( $path ) ) return FALSE;

            if ( @md5_file( $path ) !== $expectedHash ) return FALSE;

        }

        return TRUE;
    }

    /**
     * Pfad der Datei, in der der Inhalt eines Eintrags liegt.
     *
     * Für Aufrufer, die das Kompilat direkt per include ausführen wollen,
     * statt es als String zu lesen — nur so kann OPcache es zwischenspeichern.
     * Ob der Eintrag gültig ist, sagt erst has().
     */
    public function pathFor( string $filePath ): string
    {
        return $this->getCachePath( $filePath );
    }

    /**
     * Löscht den Cache-Eintrag für die angegebene Datei, falls vorhanden.
     *
     * @param string $filePath Der Pfad der Datei, deren Cache-Eintrag gelöscht werden soll.
     *
     * @return bool
     */
    public function delete( string $filePath ): bool
    {
        $cachePath = $this->getCachePath( $filePath );

        @unlink( $this->getManifestPath( $filePath ) );

        if ( file_exists( $cachePath ) ) return unlink( $cachePath );

        return TRUE;
    }

    /**
     * Löscht alle Cache-Einträge im Cache-Verzeichnis.
     *
     * @return int Die Anzahl der erfolgreich gelöschten Cache-Dateien.
     */
    public function clear(): int
    {
        $count = 0;
        $files = glob( $this->cacheDirectory . '/*.{txt,manifest.json}', GLOB_BRACE );

        if ( $files === FALSE ) return 0;

        foreach ( $files as $file ) {

            if ( unlink( $file ) ) $count++;

        }

        return $count;
    }
}
