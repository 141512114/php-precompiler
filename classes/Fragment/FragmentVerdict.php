<?php

namespace General\Fragment;

/**
 * Ergebnis der Fragment-Analyse für einen Include: Fragment oder dynamisch.
 */
final class FragmentVerdict
{
    /**
     * @param list<string> $files
     * @param list<string> $getKeys
     * @param list<string> $constants
     */
    private function __construct(
        private readonly ?string         $target,
        private readonly array           $files,
        private readonly array           $getKeys,
        private readonly array           $constants,
        private readonly ?FragmentReason $reason
    ) {
    }

    /**
     * @param list<string> $files     Alle Dateien des Fragments, die Zieldatei zuerst.
     * @param list<string> $getKeys   Gelesene $_GET-Schlüssel.
     * @param list<string> $constants Gelesene Benutzerkonstanten.
     */
    public static function fragment( string $target, array $files, array $getKeys, array $constants ): self
    {
        return new self( $target, $files, self::normalize( $getKeys ), self::normalize( $constants ), NULL );
    }

    public static function dynamic( FragmentReason $reason ): self
    {
        return new self( NULL, [], [], [], $reason );
    }

    public function isFragment(): bool
    {
        return $this->reason === NULL;
    }

    public function getTarget(): ?string
    {
        return $this->target;
    }

    /** @return list<string> */
    public function getFiles(): array
    {
        return $this->files;
    }

    /** @return list<string> */
    public function getGetKeys(): array
    {
        return $this->getKeys;
    }

    /** @return list<string> */
    public function getConstants(): array
    {
        return $this->constants;
    }

    public function getReason(): ?FragmentReason
    {
        return $this->reason;
    }

    /**
     * Hash über Pfad und Inhalt aller Dateien, Schlüsselmenge und Konstantenliste.
     * Ändert sich eine Datei, entsteht beim nächsten Build eine neue ID.
     */
    public function getId(): string
    {
        if ( !$this->isFragment() ) return '';

        $files = $this->files;
        sort( $files );

        $parts = [];

        foreach ( $files as $file ) {
            $parts[] = $file . "\0" . hash( 'sha256', (string) @file_get_contents( $file ) );
        }

        $parts[] = implode( ',', $this->getKeys );
        $parts[] = implode( ',', $this->constants );

        return hash( 'sha256', implode( "\n", $parts ) );
    }

    /**
     * @param list<string> $values
     *
     * @return list<string>
     */
    private static function normalize( array $values ): array
    {
        $values = array_values( array_unique( $values ) );
        sort( $values );

        return $values;
    }
}
