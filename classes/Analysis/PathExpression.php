<?php

namespace General\Analysis;

use PhpToken;

/**
 * Repräsentiert den Pfad-Ausdruck eines include/require-Statements.
 *
 * Ein Include-Pfad ist in PHP ein beliebiger Ausdruck. Für die Vorab-Kompilierung
 * interessiert uns nur, ob er sich *statisch* — also ohne Ausführung — auflösen lässt.
 * Alles andere (Variablen, Funktionsaufrufe, Interpolation) ist zur Compile-Zeit
 * unbekannt und muss unangetastet bleiben.
 *
 * Statisch auflösbar sind:
 *   - String-Literale:            'views/head.php'
 *   - Magische Konstanten:        __DIR__ . '/views/head.php'
 *   - dirname(__FILE__):          dirname( __FILE__ ) . '/head.php'
 *   - Benutzerkonstanten:         nur wenn ihr Wert übergeben wurde
 *   - Verkettungen daraus
 */
class PathExpression
{
    /** Platzhalter-Segment für __DIR__ (Verzeichnis der Ursprungsdatei). */
    public const SEGMENT_DIR = "\0DIR\0";

    /** Platzhalter-Segment für __FILE__ (Pfad der Ursprungsdatei). */
    public const SEGMENT_FILE = "\0FILE\0";

    /** @var string[] Die Bestandteile des Ausdrucks, in Reihenfolge. */
    private array $segments;

    private bool $static;

    private string $rawExpression;

    private ?string $reason;

    /**
     * @param string[]    $segments      Aufgelöste Segmente (Literale + Platzhalter).
     * @param bool        $static        Ob der Ausdruck vollständig statisch ist.
     * @param string      $rawExpression Der Ausdruck im Originaltext.
     * @param string|null $reason        Falls nicht statisch: warum nicht.
     */
    public function __construct( array $segments, bool $static, string $rawExpression, ?string $reason = NULL )
    {
        $this->segments      = $segments;
        $this->static        = $static;
        $this->rawExpression = $rawExpression;
        $this->reason        = $reason;
    }

    /**
     * Erzeugt einen nicht auflösbaren Ausdruck.
     */
    public static function dynamic( string $rawExpression, string $reason ): self
    {
        return new self( [], FALSE, $rawExpression, $reason );
    }

    /**
     * Analysiert die Tokens eines Include-Pfad-Ausdrucks.
     *
     * @param PhpToken[]            $tokens    Die Tokens des Ausdrucks (ohne Schlüsselwort, ohne Semikolon).
     * @param array<string, string> $constants Bekannte Konstantenwerte für die Auflösung.
     */
    public static function fromTokens( array $tokens, array $constants = [] ): self
    {
        $raw = self::renderRaw( $tokens );

        // Bedeutungslose Tokens entfernen
        $significant = array_values( array_filter( $tokens, static fn( PhpToken $t ) => !$t->isIgnorable() ) );

        // Eine komplett umschließende Klammer entfernen: include( 'x' );
        $significant = self::unwrapOuterParentheses( $significant );

        if ( $significant === [] ) {
            return self::dynamic( $raw, 'Leerer Pfad-Ausdruck.' );
        }

        $segments      = [];
        $expectOperand = TRUE;

        for ( $i = 0, $count = count( $significant ); $i < $count; $i++ ) {

            $token = $significant[ $i ];

            // Verkettungsoperator zwischen zwei Operanden
            if ( !$expectOperand ) {

                if ( $token->text === '.' ) {

                    $expectOperand = TRUE;
                    continue;

                }

                return self::dynamic(
                    $raw,
                    "Unerwarteter Operator '{$token->text}' — nur Verkettung (.) wird unterstützt."
                );

            }

            // ---- Operand auswerten ----

            // String-Literal ohne Interpolation
            if ( $token->id === T_CONSTANT_ENCAPSED_STRING ) {

                $segments[]    = self::unquote( $token->text );
                $expectOperand = FALSE;
                continue;

            }

            // Interpolierter String: "views/$name.php" — zur Compile-Zeit unbekannt
            if ( $token->text === '"' || $token->id === T_ENCAPSED_AND_WHITESPACE ) {
                return self::dynamic( $raw, 'String-Interpolation im Pfad.' );
            }

            if ( $token->id === T_DIR ) {

                $segments[]    = self::SEGMENT_DIR;
                $expectOperand = FALSE;
                continue;

            }

            if ( $token->id === T_FILE ) {

                $segments[]    = self::SEGMENT_FILE;
                $expectOperand = FALSE;
                continue;

            }

            // dirname( __FILE__ ) — klassisches Pre-5.3-Idiom, entspricht __DIR__
            if ( $token->id === T_STRING && strcasecmp( $token->text, 'dirname' ) === 0 ) {

                $consumed = self::matchDirnameOfFile( $significant, $i );

                if ( $consumed !== NULL ) {

                    $segments[]    = self::SEGMENT_DIR;
                    $i             = $consumed;
                    $expectOperand = FALSE;
                    continue;

                }

                return self::dynamic( $raw, 'dirname() mit nicht auswertbarem Argument.' );

            }

            // Benutzerkonstante mit bekanntem Wert
            if ( $token->id === T_STRING && array_key_exists( $token->text, $constants ) ) {

                $segments[]    = $constants[ $token->text ];
                $expectOperand = FALSE;
                continue;

            }

            if ( $token->id === T_VARIABLE ) {
                return self::dynamic( $raw, "Variable {$token->text} im Pfad." );
            }

            return self::dynamic( $raw, "Nicht statisch auswertbares Element '{$token->text}'." );

        }

        if ( $expectOperand ) {
            return self::dynamic( $raw, 'Unvollständiger Ausdruck (endet mit Operator).' );
        }

        return new self( $segments, TRUE, $raw );
    }

    /**
     * Löst den Ausdruck zu einem konkreten Pfad auf.
     *
     * @param string $ownerFile Absoluter Pfad der Datei, in der das Include steht.
     *
     * @return string|null Der aufgelöste (noch nicht normalisierte) Pfad, oder NULL wenn nicht statisch.
     */
    public function resolve( string $ownerFile ): ?string
    {
        if ( !$this->static ) return NULL;

        $parts = [];

        foreach ( $this->segments as $segment ) {

            $parts[] = match ( $segment ) {
                self::SEGMENT_DIR  => dirname( $ownerFile ),
                self::SEGMENT_FILE => $ownerFile,
                default            => $segment,
            };

        }

        return implode( '', $parts );
    }

    ####################################
    # Interne Hilfsfunktionen
    ####################################

    /**
     * Prüft, ob ab Position $i die Sequenz dirname( __FILE__ ) steht.
     *
     * @param PhpToken[] $tokens
     *
     * @return int|null Index des schließenden ")" oder NULL, wenn kein Treffer.
     */
    private static function matchDirnameOfFile( array $tokens, int $i ): ?int
    {
        $expected = [ '(', T_FILE, ')' ];
        $index    = $i;

        foreach ( $expected as $slot ) {

            $index++;

            if ( !isset( $tokens[ $index ] ) ) return NULL;

            $token = $tokens[ $index ];

            if ( is_int( $slot ) ) {
                if ( $token->id !== $slot ) return NULL;
            } elseif ( $token->text !== $slot ) {
                return NULL;
            }
        }

        return $index;
    }

    /**
     * Entfernt eine Klammer, die den gesamten Ausdruck umschließt.
     *
     * @param PhpToken[] $tokens
     *
     * @return PhpToken[]
     */
    private static function unwrapOuterParentheses( array $tokens ): array
    {
        while ( count( $tokens ) >= 2 && $tokens[ 0 ]->text === '(' && $tokens[ count( $tokens ) - 1 ]->text === ')' ) {

            // Nur entfernen, wenn die erste Klammer wirklich bis zum Ende reicht
            $depth = 0;
            $spans = TRUE;

            foreach ( $tokens as $position => $token ) {

                if ( $token->text === '(' ) $depth++;
                if ( $token->text === ')' ) {

                    $depth--;

                    if ( $depth === 0 && $position !== count( $tokens ) - 1 ) {
                        $spans = FALSE;
                        break;
                    }
                }
            }

            if ( !$spans ) break;

            $tokens = array_slice( $tokens, 1, -1 );

        }

        return $tokens;
    }

    /**
     * Entfernt Anführungszeichen und löst Escape-Sequenzen auf.
     */
    private static function unquote( string $literal ): string
    {
        $quote = $literal[ 0 ] ?? "'";
        $inner = substr( $literal, 1, -1 );

        if ( $quote === "'" ) {
            // Einfache Anführungszeichen kennen nur \\ und \'
            return str_replace( [ '\\\\', "\\'" ], [ '\\', "'" ], $inner );
        }

        // Doppelte Anführungszeichen: die für Pfade relevanten Sequenzen
        return str_replace(
            [ '\\\\', '\\"', '\\n', '\\r', '\\t', '\\$' ],
            [ '\\', '"', "\n", "\r", "\t", '$' ],
            $inner
        );
    }

    /**
     * @param PhpToken[] $tokens
     */
    private static function renderRaw( array $tokens ): string
    {
        return trim( implode( '', array_map( static fn( PhpToken $t ) => $t->text, $tokens ) ) );
    }

    ####################################
    # Getter
    ####################################

    public function isStatic(): bool
    {
        return $this->static;
    }

    /** @return string[] */
    public function getSegments(): array
    {
        return $this->segments;
    }

    public function getRawExpression(): string
    {
        return $this->rawExpression;
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }
}
