<?php

namespace General\Cache;

use General\Compile\Compiler;
use General\Compile\CompileStatus;

/**
 * Caching auf Abruf für ein Einstiegsskript — die Logik hinter auto_cache.php.
 *
 * Beim ersten Request wird das Skript kompiliert und mit Manifest gecacht,
 * danach führt auto_cache.php nur noch das Kompilat aus. Ändert sich eine
 * beteiligte Datei, verwirft das Manifest den Eintrag und es wird neu
 * kompiliert.
 *
 * Hat der Compiler nichts einzubetten (oder musste er zurückfallen), wird ein
 * leerer Eintrag gecacht. Er bedeutet: „Original ausführen". So wird auch dieser
 * Fall nicht bei jedem Request erneut versucht, und nichts läuft doppelt.
 *
 * Nach Konzept Abschnitt 6 gehört die Kompilierung eigentlich in den
 * Build-Schritt (phppc compile). Diese Klasse ist die bequeme Variante, die den
 * ersten Request dafür bezahlen lässt.
 */
final class AutoCache
{
    /**
     * Wurde in diesem Request schon entschieden? Schützt vor einer zweiten
     * Auswertung, falls das Kompilat auto_cache.php über einen anderen Pfad
     * erneut einbindet.
     */
    private static bool $handled = FALSE;

    private static ?string $target = NULL;

    private FileCache $cache;

    private Compiler $compiler;

    public function __construct( FileCache $cache, ?Compiler $compiler = NULL )
    {
        $this->cache    = $cache;
        $this->compiler = $compiler ?? new Compiler();
    }

    /**
     * Einstieg für auto_cache.php.
     *
     * Liefert TRUE, wenn statt des Originals das Kompilat unter target()
     * ausgeführt werden soll. Wirft nie: Schlägt irgendetwas fehl, läuft die
     * Seite unverändert weiter.
     */
    public static function boot( string $entry, string $cacheDirectory ): bool
    {
        if ( self::$handled ) return FALSE;

        self::$handled = TRUE;
        self::$target  = NULL;

        try {

            if ( !is_dir( $cacheDirectory ) && !@mkdir( $cacheDirectory, 0755, TRUE ) && !is_dir( $cacheDirectory ) ) {

                error_log( "phppc auto_cache: Cache-Verzeichnis $cacheDirectory lässt sich nicht anlegen" );

                return FALSE;

            }

            self::protect( $cacheDirectory );

            self::$target = ( new self( new FileCache( $cacheDirectory, 86400 ) ) )->resolve( $entry );

        } catch ( \Throwable $e ) {

            error_log( 'phppc auto_cache: ' . $e->getMessage() );

        }

        return self::$target !== NULL;
    }

    /**
     * Das Kompilat, das auto_cache.php ausführen soll.
     */
    public static function target(): string
    {
        return self::$target ?? '';
    }

    /**
     * Nur für Tests: den Zustand des Requests zurücksetzen.
     */
    public static function reset(): void
    {
        self::$handled = FALSE;
        self::$target  = NULL;
    }

    /**
     * Welche Datei soll für dieses Einstiegsskript ausgeführt werden?
     *
     * @return string|null Pfad des Kompilats, oder NULL für „Original ausführen".
     */
    public function resolve( string $entry ): ?string
    {
        $entry = realpath( $entry );

        if ( $entry === FALSE || !is_file( $entry ) ) return NULL;

        if ( $this->cache->has( $entry ) ) return $this->executable( $entry );

        // Nur ein Prozess kompiliert. Sonst könnten sich Inhalt und Manifest
        // zweier Läufe mischen, und jeder parallele Request kompilierte doppelt.
        $lock = @fopen( $this->cache->pathFor( $entry ) . '.lock', 'c' );

        if ( $lock !== FALSE ) flock( $lock, LOCK_EX );

        try {

            clearstatcache();

            if ( $lock !== FALSE && $this->cache->has( $entry ) ) return $this->executable( $entry );

            return $this->compileAndStore( $entry );

        } finally {

            if ( $lock !== FALSE ) fclose( $lock );

        }
    }

    /**
     * Kompiliert das Einstiegsskript und legt Kompilat und Manifest ab.
     */
    private function compileAndStore( string $entry ): ?string
    {
        try {

            $result = $this->compiler->compile( $entry );

        } catch ( \Throwable $e ) {

            error_log( "phppc auto_cache: Kompilieren von $entry fehlgeschlagen: " . $e->getMessage() );

            // Auch den Fehlschlag cachen, sonst wird es bei jedem Request erneut versucht.
            $hash = @md5_file( $entry );
            $this->cache->set( $entry, '', $hash === FALSE ? [] : [ $entry => $hash ] );

            return NULL;

        }

        if ( $result->getStatus()->needsAttention() ) {

            error_log( sprintf(
                'phppc auto_cache: %s: %s%s',
                $entry,
                $result->getStatus()->describe(),
                $result->getFailureReason() !== NULL ? ' — ' . $result->getFailureReason() : ''
            ) );

        }

        $content = $result->getStatus() === CompileStatus::COMPILED
            ? self::skipBootstrap( $result->getContent() )
            : '';

        if ( !$this->cache->set( $entry, $content, $result->buildManifest() ) ) {

            error_log( "phppc auto_cache: Cache-Eintrag für $entry ließ sich nicht schreiben" );

            return NULL;

        }

        return $this->executable( $entry );
    }

    /**
     * Entfernt aus dem Kompilat alles bis einschließlich des Einbindens von auto_cache.php.
     *
     * Dieser Teil ist zum Zeitpunkt der Ausführung des Kompilats schon gelaufen,
     * im selben globalen Scope — etwa ein define( 'PHPPC_CACHE_DIR', … ). Liefe er
     * ein zweites Mal, gäbe es doppelte Konstanten, Funktionen oder Ausgaben.
     * Erhalten bleiben nur declare, namespace und use: Sie wirken zur Compile-Zeit
     * je Datei und müssen im Kompilat wieder stehen.
     *
     * Wird kein solches Einbinden auf oberster Ebene gefunden (etwa als
     * auto_prepend_file) oder ist die Struktur ungewöhnlich (namespace mit
     * Klammern), bleibt der Inhalt unverändert.
     */
    public static function skipBootstrap( string $content ): string
    {
        $tokens = \PhpToken::tokenize( $content );

        if ( $tokens === [] || !$tokens[ 0 ]->is( T_OPEN_TAG ) ) return $content;

        $kept      = [];
        $statement = [];
        $depth     = 0;

        for ( $i = 1, $count = count( $tokens ); $i < $count; $i++ ) {

            $token = $tokens[ $i ];

            if ( $statement === [] && $token->isIgnorable() ) continue;

            // Bis zum Einbinden darf nur PHP-Code stehen, sonst wird es unübersichtlich.
            if ( $token->is( [ T_CLOSE_TAG, T_INLINE_HTML, T_OPEN_TAG_WITH_ECHO ] ) ) return $content;

            $statement[] = $token;

            if ( $token->text === '{' || $token->is( [ T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ] ) ) $depth++;
            if ( $token->text === '}' ) $depth--;

            $ends = $depth === 0 && ( $token->text === ';' || $token->text === '}' );

            if ( !$ends ) continue;

            $first = $statement[ 0 ];

            if ( $first->is( T_NAMESPACE ) && end( $statement )->text === '}' ) return $content;

            if ( $first->is( [ T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE ] ) && self::namesAutoCache( $statement ) ) {

                $rest = '';

                for ( $j = $i + 1; $j < $count; $j++ ) $rest .= $tokens[ $j ]->text;

                return $tokens[ 0 ]->text . implode( '', array_map( fn( array $s ) => self::text( $s ) . "\n", $kept ) ) . ltrim( $rest, "\r\n" );

            }

            if ( $first->is( [ T_DECLARE, T_NAMESPACE, T_USE ] ) ) $kept[] = $statement;

            $statement = [];

        }

        return $content;
    }

    /**
     * @param \PhpToken[] $statement
     */
    private static function namesAutoCache( array $statement ): bool
    {
        foreach ( $statement as $token ) {

            if ( $token->is( T_CONSTANT_ENCAPSED_STRING ) && preg_match( '~(^[\'"]|[/\\\\])auto_cache\.php[\'"]$~', $token->text ) === 1 ) return TRUE;

        }

        return FALSE;
    }

    /**
     * @param \PhpToken[] $statement
     */
    private static function text( array $statement ): string
    {
        return implode( '', array_map( fn( \PhpToken $t ) => $t->text, $statement ) );
    }

    /**
     * Pfad des Kompilats, sofern der Eintrag eines enthält.
     */
    private function executable( string $entry ): ?string
    {
        $path = $this->cache->pathFor( $entry );

        clearstatcache( TRUE, $path );

        $size = @filesize( $path );

        return $size !== FALSE && $size > 0 ? $path : NULL;
    }

    /**
     * Sperrt das Cache-Verzeichnis für direkte HTTP-Zugriffe.
     *
     * Liegt es im Document Root, wäre der kompilierte Quelltext sonst als .txt
     * abrufbar. Wirkt nur unter Apache mit AllowOverride; für andere Server
     * gehört das Verzeichnis aus dem Document Root heraus.
     */
    private static function protect( string $cacheDirectory ): void
    {
        $htaccess = rtrim( $cacheDirectory, '/\\' ) . '/.htaccess';

        if ( !is_file( $htaccess ) ) @file_put_contents( $htaccess, "Require all denied\n" );
    }
}
