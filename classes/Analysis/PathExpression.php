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
 *   - dirname('<literal>'):       entsteht aus dirname( __FILE__ ), wenn die magischen
 *                                 Konstanten vorher zu Literalen aufgelöst wurden
 *   - Ganzzahlen, true/false/null: für Werte von Konstanten-Definitionen
 *   - Benutzerkonstanten:         bleiben als symbolisches Segment stehen und werden
 *                                 erst im Graph-Durchlauf mit der Konstantentabelle
 *                                 eingesetzt (resolveWith()). resolve() liefert für
 *                                 solche Ausdrücke NULL.
 *   - Verkettungen daraus
 */
class PathExpression
{
    /** Platzhalter-Segment für __DIR__ (Verzeichnis der Ursprungsdatei). */
    public const SEGMENT_DIR = "\0DIR\0";

    /** Platzhalter-Segment für __FILE__ (Pfad der Ursprungsdatei). */
    public const SEGMENT_FILE = "\0FILE\0";

    /**
     * Präfix eines Konstanten-Segments. Dahinter steht der Name, wie er im Code
     * steht: mit führendem Backslash, wenn er vollqualifiziert geschrieben ist.
     */
    public const SEGMENT_CONST_PREFIX = "\0CONST\0";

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
     * @param PhpToken[] $tokens Die Tokens des Ausdrucks (ohne Schlüsselwort, ohne Semikolon).
     */
    public static function fromTokens( array $tokens ): self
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

                // dirname( '/abs/datei.php' ): So sieht dirname( __FILE__ ) aus,
                // nachdem der MagicConstantResolver __FILE__ ersetzt hat.
                $literal = self::matchDirnameOfLiteral( $significant, $i );

                if ( $literal !== NULL ) {

                    $segments[]    = dirname( $literal[ 0 ] );
                    $i             = $literal[ 1 ];
                    $expectOperand = FALSE;
                    continue;

                }

                return self::dynamic( $raw, 'dirname() mit nicht auswertbarem Argument.' );

            }

            // Ganzzahl: verkettet wie ihr Dezimalwert
            if ( $token->id === T_LNUMBER ) {

                $segments[]    = (string) self::parseInteger( $token->text );
                $expectOperand = FALSE;
                continue;

            }

            // true/false/null verketten wie PHP: '1', '', ''
            if ( $token->id === T_STRING && in_array( strtolower( $token->text ), [ 'true', 'false', 'null' ], TRUE )
                 && !self::isCall( $significant, $i ) ) {

                $segments[]    = strtolower( $token->text ) === 'true' ? '1' : '';
                $expectOperand = FALSE;
                continue;

            }

            // Konstante: eingebaute bleiben dynamisch, Benutzerkonstanten symbolisch
            if ( ( $token->id === T_STRING || $token->id === T_NAME_QUALIFIED || $token->id === T_NAME_FULLY_QUALIFIED )
                 && !self::isCall( $significant, $i ) ) {

                $bare = ltrim( $token->text, '\\' );

                if ( self::isBuiltinConstant( $bare ) ) {
                    return self::dynamic( $raw, "Eingebaute Konstante $bare im Pfad." );
                }

                $segments[]    = self::SEGMENT_CONST_PREFIX . $token->text;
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
        if ( !$this->static || $this->hasConstants() ) return NULL;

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

    /**
     * Löst den Ausdruck mit Werten für Benutzerkonstanten auf.
     *
     * @param string                       $ownerFile Absoluter Pfad der Datei, in der der Ausdruck steht.
     * @param callable(string): ?string    $lookup    Liefert den Wert einer Konstante (Name wie im Code)
     *                                                oder NULL, wenn er unbekannt ist.
     *
     * @return string|null NULL, wenn der Ausdruck nicht statisch ist oder ein Wert fehlt.
     */
    public function resolveWith( string $ownerFile, callable $lookup ): ?string
    {
        if ( !$this->static ) return NULL;

        $parts = [];

        foreach ( $this->segments as $segment ) {

            if ( str_starts_with( $segment, self::SEGMENT_CONST_PREFIX ) ) {

                $value = $lookup( substr( $segment, strlen( self::SEGMENT_CONST_PREFIX ) ) );

                if ( $value === NULL ) return NULL;

                $parts[] = $value;
                continue;

            }

            $parts[] = match ( $segment ) {
                self::SEGMENT_DIR  => dirname( $ownerFile ),
                self::SEGMENT_FILE => $ownerFile,
                default            => $segment,
            };

        }

        return implode( '', $parts );
    }

    /**
     * Die verwendeten Benutzerkonstanten, wie im Code geschrieben (ohne führenden
     * Backslash), in Reihenfolge und ohne Duplikate.
     *
     * @return string[]
     */
    public function getConstantNames(): array
    {
        return array_values( array_unique( array_map(
            static fn( string $name ) => ltrim( $name, '\\' ),
            $this->getConstantReferences()
        ) ) );
    }

    /**
     * Die verwendeten Benutzerkonstanten genau wie im Code geschrieben, also mit
     * führendem Backslash bei vollqualifizierten Namen. Das braucht die
     * Namensraum-Regel beim Nachschlagen.
     *
     * @return string[]
     */
    public function getConstantReferences(): array
    {
        $names = [];

        foreach ( $this->segments as $segment ) {

            if ( str_starts_with( $segment, self::SEGMENT_CONST_PREFIX ) ) {
                $names[] = substr( $segment, strlen( self::SEGMENT_CONST_PREFIX ) );
            }

        }

        return array_values( array_unique( $names ) );
    }

    public function hasConstants(): bool
    {
        return $this->getConstantReferences() !== [];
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
     * Prüft, ob ab Position $i die Sequenz dirname( '<literal>' ) steht.
     *
     * @param PhpToken[] $tokens
     *
     * @return array{0: string, 1: int}|null Literalwert und Index des schließenden ")".
     */
    private static function matchDirnameOfLiteral( array $tokens, int $i ): ?array
    {
        if ( ( $tokens[ $i + 1 ]->text ?? NULL ) !== '(' ) return NULL;
        if ( ( $tokens[ $i + 2 ]->id ?? NULL ) !== T_CONSTANT_ENCAPSED_STRING ) return NULL;
        if ( ( $tokens[ $i + 3 ]->text ?? NULL ) !== ')' ) return NULL;

        return [ self::unquote( $tokens[ $i + 2 ]->text ), $i + 3 ];
    }

    /**
     * Folgt auf das Token an Position $i eine öffnende Klammer (Funktionsaufruf)?
     *
     * @param PhpToken[] $tokens
     */
    private static function isCall( array $tokens, int $i ): bool
    {
        return ( $tokens[ $i + 1 ]->text ?? NULL ) === '(';
    }

    /**
     * Ist der Name eine Konstante, die PHP oder eine Erweiterung mitbringt?
     *
     * Geprüft im laufenden Prozess: definiert, aber nicht vom Benutzer.
     */
    private static function isBuiltinConstant( string $name ): bool
    {
        /** @var array<string, true>|null $builtin Eingebaute Konstanten ändern sich zur Laufzeit nicht. */
        static $builtin = NULL;

        if ( $builtin === NULL ) {

            $builtin = [];

            foreach ( get_defined_constants( TRUE ) as $category => $constants ) {

                if ( $category === 'user' ) continue;

                foreach ( array_keys( $constants ) as $constant ) $builtin[ $constant ] = TRUE;

            }
        }

        return isset( $builtin[ $name ] );
    }

    /**
     * Wert eines Ganzzahl-Literals (dezimal, hex, oktal, binär, mit Unterstrichen).
     */
    private static function parseInteger( string $literal ): int
    {
        $literal = str_replace( '_', '', strtolower( $literal ) );

        return match ( TRUE ) {
            str_starts_with( $literal, '0x' )                       => (int) hexdec( substr( $literal, 2 ) ),
            str_starts_with( $literal, '0b' )                       => (int) bindec( substr( $literal, 2 ) ),
            str_starts_with( $literal, '0o' )                       => (int) octdec( substr( $literal, 2 ) ),
            strlen( $literal ) > 1 && $literal[ 0 ] === '0'         => (int) octdec( substr( $literal, 1 ) ),
            default                                                 => (int) $literal,
        };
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
