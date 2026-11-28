<?php

namespace General\Preload;

/**
 * Findet die Datei einer Klasse, indem ein Bootstrap in einem eigenen PHP-Prozess
 * geladen und der Autoloader befragt wird.
 *
 * Klassenname und Bootstrap-Pfad gehen nur als Argument in den Prozess, nie in den
 * Code. Der Pfad wird mit einer Markierungszeile ausgegeben, damit Ausgaben des
 * Bootstraps (WordPress gibt gern etwas aus) das Ergebnis nicht verfälschen.
 * Ergebnisse werden je Klasse zwischengespeichert.
 */
final class DependencyLocator
{
    private const MARKER = 'PHPPC_LOCATE:';

    private const CODE = <<<'PHP'
try {
    require $argv[1];
    $c = $argv[2];
    $file = ( class_exists( $c ) || interface_exists( $c ) || trait_exists( $c ) )
        ? ( new ReflectionClass( $c ) )->getFileName() : FALSE;
} catch ( \Throwable $e ) {
    $file = FALSE;
}
if ( $file !== FALSE ) { fwrite( STDOUT, "\nPHPPC_LOCATE:" . $file . "\n" ); }
PHP;

    /** @var array<string, ?string> */
    private array $cache = [];

    public function __construct(
        private readonly string $bootstrap,
        private readonly string $phpBinary = PHP_BINARY,
        private readonly int $timeout = 120
    ) {}

    /** Liefert den realpath der Datei, die die Klasse definiert, oder NULL. */
    public function locate( string $class ): ?string
    {
        if ( array_key_exists( $class, $this->cache ) ) {
            return $this->cache[ $class ];
        }

        return $this->cache[ $class ] = $this->run( $class );
    }

    private function run( string $class ): ?string
    {
        $run = ProcessRunner::run( [ $this->phpBinary, '-r', self::CODE, '--', $this->bootstrap, $class ], $this->timeout );

        if ( !$run['started'] || $run['timedOut'] ) {
            return NULL;
        }

        $output = $run['stdout'];

        $found = NULL;

        foreach ( explode( "\n", $output ) as $line ) {

            if ( str_starts_with( $line, self::MARKER ) ) {
                $found = substr( $line, strlen( self::MARKER ) );
            }

        }

        return $found === NULL || $found === '' ? NULL : ( realpath( $found ) ?: NULL );
    }
}
