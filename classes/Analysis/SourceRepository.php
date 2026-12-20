<?php

namespace General\Analysis;

/**
 * Liest Dateien, bereitet sie auf und analysiert sie — genau einmal pro Pfad.
 *
 * "Aufbereiten" heißt derzeit: magische Konstanten auflösen. Entscheidend ist,
 * dass die Analyse den *aufbereiteten* Quelltext sieht und nicht das Original.
 * Nur dann stimmen die Byte-Offsets der gefundenen Includes mit dem Text
 * überein, den der Compiler später ersetzt.
 *
 * Der Nebeneffekt ist angenehm: Ein `require __DIR__ . '/config.php'` wird durch
 * die Auflösung zu `require '/var/www/app/config.php'` und ist damit für die
 * Pfadanalyse ein triviales Literal.
 */
class SourceRepository
{
    private TokenScanner $scanner;

    private ?MagicConstantResolver $resolver;

    /** @var array<string, PreparedSource|null> */
    private array $cache = [];

    /**
     * @param TokenScanner|null           $scanner
     * @param MagicConstantResolver|null  $resolver NULL deaktiviert die Auflösung.
     */
    public function __construct( ?TokenScanner $scanner = NULL, ?MagicConstantResolver $resolver = NULL )
    {
        $this->scanner  = $scanner ?? new TokenScanner();
        $this->resolver = $resolver ?? new MagicConstantResolver();
    }

    /**
     * Variante ohne Auflösung magischer Konstanten.
     *
     * Sinnvoll, wenn das Kompilat an einen anderen Ort wandern soll als den, an
     * dem es entstanden ist — dann dürfen keine absoluten Pfade eingebacken
     * werden, und Dateien mit __DIR__ bleiben stattdessen uneingebettet.
     */
    public static function withoutMagicConstantResolution( ?TokenScanner $scanner = NULL ): self
    {
        $repository = new self( $scanner );

        $repository->resolver = NULL;

        return $repository;
    }

    /**
     * Liefert die aufbereitete Fassung einer Datei.
     *
     * @return PreparedSource|null NULL, wenn die Datei nicht lesbar ist.
     */
    public function get( string $path ): ?PreparedSource
    {
        if ( array_key_exists( $path, $this->cache ) ) return $this->cache[ $path ];

        return $this->cache[ $path ] = $this->load( $path );
    }

    /**
     * Haken für Unterklassen: formt den Rohtext vor der Analyse um.
     *
     * Der Hash der Quelle bleibt der des Originals.
     */
    protected function transform( string $raw, string $path ): string
    {
        return $raw;
    }

    private function load( string $path ): ?PreparedSource
    {
        if ( !is_file( $path ) || !is_readable( $path ) ) return NULL;

        $raw = file_get_contents( $path );

        if ( $raw === FALSE ) return NULL;

        $text     = $this->transform( $raw, $path );
        $replaced = 0;
        $source   = $this->resolver !== NULL
            ? $this->resolver->resolve( $text, $path, $replaced )
            : $text;

        $facts = $this->scanner->scanSource( $source, $path );

        return new PreparedSource( $path, $source, $facts, $replaced, md5( $raw ) );
    }

    public function resolvesMagicConstants(): bool
    {
        return $this->resolver !== NULL;
    }

    public function getScanner(): TokenScanner
    {
        return $this->scanner;
    }
}
