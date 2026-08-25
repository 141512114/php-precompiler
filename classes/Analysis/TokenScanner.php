<?php

namespace General\Analysis;

use General\File\Include\FileInclude;
use General\File\Include\IncludeType;
use PhpToken;

/**
 * Analysiert PHP-Quelltext anhand des Token-Stroms statt per regulärem Ausdruck.
 *
 * Warum kein Regex?
 *   - Ein Regex findet include-Statements auch in Strings und Kommentaren.
 *   - Er kennt den syntaktischen Kontext nicht (Funktion? Bedingung? Wert-Position?).
 *   - Er erkennt keine dynamischen Pfade und kann sie folglich auch nicht ablehnen.
 *
 * Warum kein vollwertiger AST-Parser?
 *   - Das Werkzeug soll als Plugin auf fremden Servern laufen. Der Tokenizer ist
 *     Teil von PHP selbst und kostet keine Abhängigkeit.
 *   - Für die Fragen, die wir stellen (Wo steht das Include? In welchem Kontext?
 *     Ist der Pfad statisch?), reicht der Token-Strom aus.
 *
 * Der Scanner führt niemals Code aus.
 */
class TokenScanner
{
    /** Token-IDs, die ein include/require einleiten. */
    private const INCLUDE_TOKENS
        = [
            T_INCLUDE      => IncludeType::INCLUDE,
            T_INCLUDE_ONCE => IncludeType::INCLUDE_ONCE,
            T_REQUIRE      => IncludeType::REQUIRE,
            T_REQUIRE_ONCE => IncludeType::REQUIRE_ONCE,
        ];

    /** Kontroll-Konstrukte mit Kopf in runden Klammern. */
    private const CONDITIONAL_WITH_HEADER
        = [
            T_IF, T_ELSEIF, T_WHILE, T_FOR, T_FOREACH, T_SWITCH, T_MATCH, T_CATCH,
        ];

    /** Kontroll-Konstrukte ohne Kopf. */
    private const CONDITIONAL_WITHOUT_HEADER
        = [
            T_ELSE, T_DO, T_TRY, T_FINALLY,
        ];

    /** Konstrukte, die einen Klassenrumpf eröffnen. */
    private const CLASS_LIKE
        = [
            T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM,
        ];

    /**
     * Tokens, die den Wechsel zwischen PHP- und HTML-Modus markieren.
     *
     * Sie dürfen nie übersprungen werden, auch wenn PHP sie als "ignorierbar"
     * einstuft — sie entscheiden über endsInsidePhp() und über Statement-Grenzen.
     */
    private const MODE_TOKENS
        = [
            T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_CLOSE_TAG, T_INLINE_HTML,
        ];

    /** Marker für das Ende alternativer Syntax. */
    private const ALT_SYNTAX_END
        = [
            T_ENDIF, T_ENDWHILE, T_ENDFOR, T_ENDFOREACH, T_ENDSWITCH, T_ENDDECLARE,
        ];

    /** @var array<string, string> Bekannte Konstantenwerte für die Pfadauflösung. */
    private array $knownConstants;

    /**
     * @param array<string, string> $knownConstants Konstantenname => Wert.
     */
    public function __construct( array $knownConstants = [] )
    {
        $this->knownConstants = $knownConstants;
    }

    /**
     * Analysiert eine Datei.
     *
     * @param string $path Absoluter Pfad zur Datei.
     */
    public function scanFile( string $path ): ?FileFacts
    {
        if ( !is_file( $path ) || !is_readable( $path ) ) return NULL;

        $source = file_get_contents( $path );

        if ( $source === FALSE ) return NULL;

        return $this->scanSource( $source, $path );
    }

    /**
     * Analysiert Quelltext.
     *
     * @param string $source Der PHP-Quelltext.
     * @param string $path   Pfad, dem der Quelltext zugeordnet wird (für __DIR__-Auflösung).
     */
    public function scanSource( string $source, string $path = '' ): FileFacts
    {
        $tokens = PhpToken::tokenize( $source );

        $state = new ScannerState();

        $includes = [];

        for ( $i = 0, $count = count( $tokens ); $i < $count; $i++ ) {

            $token = $tokens[ $i ];

            /*
             * isIgnorable() meint "vom Parser ignorierbar" und umfasst deshalb
             * auch T_OPEN_TAG. Für uns sind die Tag-Wechsel aber bedeutungstragend:
             * an ihnen hängt, ob die Datei im PHP- oder im HTML-Modus endet — und
             * davon wiederum, ob der Compiler beim Einbetten ein schließendes Tag
             * setzen muss. Ohne diese Ausnahme bleibt endsInsidePhp() immer FALSE.
             *
             * (Bewusst als Block-Kommentar: ein schließendes PHP-Tag würde in
             * einem //-Kommentar den PHP-Modus tatsächlich beenden.)
             */
            if ( $token->isIgnorable() && !in_array( $token->id, self::MODE_TOKENS, TRUE ) ) {
                continue;
            }

            // ---- Datei-Fakten sammeln ----
            $this->collectFacts( $tokens, $i, $state );

            // ---- Include gefunden ----
            if ( isset( self::INCLUDE_TOKENS[ $token->id ] ) ) {

                $includes[] = $this->buildInclude( $tokens, $i, $state, $path );

                // Nach dem Include den Ausdruck überspringen, damit ein
                // verschachteltes include nicht doppelt gezählt wird? Nein —
                // wir lassen die Schleife weiterlaufen, verschachtelte Includes
                // sollen ebenfalls erfasst werden. Der Kontext bleibt korrekt,
                // weil sie dann in Wert-Position stehen.
                $state->markStatementContent();
                continue;

            }

            // ---- Struktur-Verfolgung ----
            $this->trackStructure( $tokens, $i, $state );

        }

        return new FileFacts(
            path:                   $path,
            includes:               $includes,
            hasTopLevelReturn:      $state->hasTopLevelReturn,
            usesMagicPathConstants: $state->usesMagicPathConstants,
            hasDeclare:             $state->hasDeclare,
            hasInlineHtml:          $state->hasInlineHtml,
            endsInsidePhp:          $state->insidePhp,
            namespaces:             array_values( array_unique( $state->namespaces ) ),
            declaredSymbols:        array_values( array_unique( $state->declaredSymbols ) ),
            hasHaltCompiler:        $state->hasHaltCompiler
        );
    }

    ####################################
    # Include-Erfassung
    ####################################

    /**
     * Baut ein FileInclude aus dem Token an Position $i.
     *
     * @param PhpToken[] $tokens
     */
    private function buildInclude( array $tokens, int $i, ScannerState $state, string $ownerPath ): FileInclude
    {
        $keywordToken = $tokens[ $i ];
        $type         = self::INCLUDE_TOKENS[ $keywordToken->id ];

        // Ausdruck bis zum Statement-Ende einsammeln
        [ $exprTokens, $endOffset ] = $this->collectExpressionTokens( $tokens, $i );

        $pathExpression = PathExpression::fromTokens( $exprTokens, $this->knownConstants );

        $context = new IncludeContext(
            $state->isInFunction(),
            $state->isInConditional(),
            $state->statementHasContent,
            $state->isInClassBody(),
            $state->currentNamespace()
        );

        $include = new FileInclude( $type, $pathExpression->resolve( $ownerPath ) );

        $include->setPathExpression( $pathExpression )
                ->setContext( $context )
                ->setOwnerPath( $ownerPath )
                ->setStart( $keywordToken->pos )
                ->setEnd( $endOffset )
                ->setLineNumber( $keywordToken->line )
                ->setFullMatch( $this->sliceText( $tokens, $i, $endOffset ) );

        return $include;
    }

    /**
     * Sammelt die Tokens des Pfad-Ausdrucks nach dem include-Schlüsselwort.
     *
     * Der Ausdruck endet beim ersten ";" oder "?>" auf Klammertiefe 0.
     *
     * @param PhpToken[] $tokens
     *
     * @return array{0: PhpToken[], 1: int} Ausdruck-Tokens und Byte-Offset hinter dem Statement-Ende.
     */
    private function collectExpressionTokens( array $tokens, int $i ): array
    {
        $expression = [];
        $parenDepth = 0;
        $endOffset  = $tokens[ $i ]->pos + strlen( $tokens[ $i ]->text );

        for ( $j = $i + 1, $count = count( $tokens ); $j < $count; $j++ ) {

            $token = $tokens[ $j ];

            if ( $token->text === '(' || $token->text === '[' ) $parenDepth++;
            if ( $token->text === ')' || $token->text === ']' ) {

                // Eine schließende Klammer unterhalb von 0 gehört bereits zum
                // umgebenden Ausdruck — z.B. bei  foo( include 'x' )
                if ( $parenDepth === 0 ) {
                    $endOffset = $token->pos;
                    break;
                }

                $parenDepth--;

            }

            if ( $parenDepth === 0 ) {

                if ( $token->text === ';' ) {
                    $endOffset = $token->pos + 1;
                    break;
                }

                if ( $token->id === T_CLOSE_TAG ) {
                    $endOffset = $token->pos + strlen( $token->text );
                    break;
                }

                if ( $token->text === ',' ) {
                    $endOffset = $token->pos;
                    break;
                }
            }

            $expression[] = $token;
            $endOffset    = $token->pos + strlen( $token->text );

        }

        return [ $expression, $endOffset ];
    }

    /**
     * @param PhpToken[] $tokens
     */
    private function sliceText( array $tokens, int $i, int $endOffset ): string
    {
        $start = $tokens[ $i ]->pos;
        $text  = '';

        foreach ( $tokens as $token ) {

            if ( $token->pos < $start ) continue;
            if ( $token->pos >= $endOffset ) break;

            $text .= $token->text;

        }

        return trim( $text );
    }

    ####################################
    # Datei-Fakten
    ####################################

    /**
     * @param PhpToken[] $tokens
     */
    private function collectFacts( array $tokens, int $i, ScannerState $state ): void
    {
        $token = $tokens[ $i ];

        switch ( $token->id ) {

            case T_INLINE_HTML:
                if ( trim( $token->text ) !== '' ) $state->hasInlineHtml = TRUE;
                $state->insidePhp = FALSE;
                return;

            case T_OPEN_TAG:
            case T_OPEN_TAG_WITH_ECHO:
                $state->insidePhp = TRUE;
                return;

            case T_CLOSE_TAG:
                $state->insidePhp = FALSE;
                return;

            case T_DIR:
            case T_FILE:
            case T_LINE:
                $state->usesMagicPathConstants = TRUE;
                return;

            case T_DECLARE:
                $state->hasDeclare = TRUE;
                return;

            case T_HALT_COMPILER:
                // Beendet die Kompilierung *der Datei*. Beim Einbetten würde es
                // alles abschneiden, was in der einbettenden Datei danach kommt.
                $state->hasHaltCompiler = TRUE;
                return;

            case T_RETURN:
                // Ein return zählt nur dann als "top level", wenn es weder in
                // einer Funktion noch in einer Klasse steht.
                if ( !$state->isInFunction() && !$state->isInClassBody() ) {
                    $state->hasTopLevelReturn = TRUE;
                }
                return;

            case T_NAMESPACE:
                $name = $this->readQualifiedName( $tokens, $i + 1 );
                if ( $name !== '' ) $state->namespaces[] = $name;
                return;

        }

        // Deklarierte Symbole erfassen (für die *_once-Kollisionsprüfung)
        if ( in_array( $token->id, self::CLASS_LIKE, TRUE ) || $token->id === T_FUNCTION ) {

            $name = $this->readNextName( $tokens, $i + 1 );

            // Anonyme Klassen und Closures haben keinen Namen
            if ( $name !== '' ) {

                $prefix                   = $state->currentNamespace();
                $state->declaredSymbols[] = $prefix !== NULL ? "$prefix\\$name" : $name;

            }
        }
    }

    /**
     * Liest einen qualifizierten Namen (Foo\Bar) ab Position $i.
     *
     * @param PhpToken[] $tokens
     */
    private function readQualifiedName( array $tokens, int $i ): string
    {
        $name = '';

        for ( $j = $i, $count = count( $tokens ); $j < $count; $j++ ) {

            $token = $tokens[ $j ];

            if ( $token->isIgnorable() ) {

                // Leerzeichen nur überspringen, solange noch nichts gelesen wurde
                if ( $name === '' ) continue;
                break;

            }

            if ( $token->id === T_STRING
                 || $token->id === T_NAME_QUALIFIED
                 || $token->id === T_NAME_FULLY_QUALIFIED ) {

                $name .= $token->text;
                continue;

            }

            break;

        }

        return ltrim( $name, '\\' );
    }

    /**
     * Liest den nächsten einfachen Bezeichner ab Position $i.
     *
     * @param PhpToken[] $tokens
     */
    private function readNextName( array $tokens, int $i ): string
    {
        for ( $j = $i, $count = count( $tokens ); $j < $count; $j++ ) {

            $token = $tokens[ $j ];

            if ( $token->isIgnorable() ) continue;

            // Referenz-Rückgabe: function &foo()
            if ( $token->text === '&' ) continue;

            return $token->id === T_STRING ? $token->text : '';

        }

        return '';
    }

    ####################################
    # Struktur-Verfolgung
    ####################################

    /**
     * Verfolgt Klammern, Kontrollstrukturen und Statement-Grenzen.
     *
     * @param PhpToken[] $tokens
     */
    private function trackStructure( array $tokens, int $i, ScannerState $state ): void
    {
        $token = $tokens[ $i ];

        // ---- PHP-Tags und HTML sind Anweisungsgrenzen ----

        // Nach "<?php" beginnt eine neue Anweisung. Nach "<?=" dagegen nicht:
        // das ist ein echo, ein darauf folgendes include stünde in Wert-Position.
        if ( $token->id === T_OPEN_TAG || $token->id === T_INLINE_HTML ) {
            $state->resetStatement();
            return;
        }

        if ( $token->id === T_OPEN_TAG_WITH_ECHO ) {
            $state->markStatementContent();
            return;
        }

        // ---- Konstrukte anmelden ----

        if ( $token->id === T_FUNCTION || $token->id === T_FN ) {
            $state->beginPending( ScannerState::KIND_FUNCTION, TRUE, $token->id === T_FN );
            $state->markStatementContent();
            return;
        }

        if ( in_array( $token->id, self::CLASS_LIKE, TRUE ) ) {
            $state->beginPending( ScannerState::KIND_CLASS, FALSE );
            $state->markStatementContent();
            return;
        }

        if ( in_array( $token->id, self::CONDITIONAL_WITH_HEADER, TRUE ) ) {
            $state->beginPending( ScannerState::KIND_CONDITIONAL, TRUE );
            $state->resetStatement();
            return;
        }

        if ( in_array( $token->id, self::CONDITIONAL_WITHOUT_HEADER, TRUE ) ) {
            $state->beginPending( ScannerState::KIND_CONDITIONAL, FALSE );
            $state->resetStatement();
            $state->resolveConditionalBody( $tokens, $i );
            return;
        }

        if ( $token->id === T_CASE || $token->id === T_DEFAULT ) {
            $state->awaitingCaseColon = TRUE;
            $state->resetStatement();
            return;
        }

        if ( in_array( $token->id, self::ALT_SYNTAX_END, TRUE ) ) {
            $state->popAlternativeFrame();
            $state->resetStatement();
            return;
        }

        // ---- Klammern ----

        if ( $token->text === '(' ) {

            $state->parenDepth++;
            $state->markStatementContent();
            return;

        }

        if ( $token->text === ')' ) {

            $state->parenDepth--;

            // Kopf einer Kontrollstruktur abgeschlossen?
            if ( $state->pendingKind !== NULL
                 && $state->pendingNeedsHeader
                 && $state->parenDepth === $state->pendingParenBaseline ) {

                $state->pendingNeedsHeader = FALSE;
                $state->headerComplete     = TRUE;

                // Nach dem Kopf beginnt eine neue Anweisung
                if ( $state->pendingKind === ScannerState::KIND_CONDITIONAL ) {
                    $state->resetStatement();
                    $state->resolveConditionalBody( $tokens, $i );
                }

                return;

            }

            $state->markStatementContent();
            return;

        }

        // ---- Blöcke ----

        if ( $token->text === '{'
             || $token->id === T_CURLY_OPEN
             || $token->id === T_DOLLAR_OPEN_CURLY_BRACES ) {

            // Geschweifte Klammern in Strings sind reine Interpolation
            if ( $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES ) {
                $state->pushFrame( ScannerState::KIND_INTERPOLATION, ScannerState::FRAME_BRACE );
                return;
            }

            $state->pushFrame( $state->pendingKind ?? ScannerState::KIND_PLAIN, ScannerState::FRAME_BRACE );
            $state->clearPending();
            $state->resetStatement();
            return;

        }

        if ( $token->text === '}' ) {

            $state->popFrame();
            $state->unwindSingleFrames();
            $state->resetStatement();
            return;

        }

        // ---- Alternative Syntax und Case-Labels ----

        if ( $token->text === ':' ) {

            if ( $state->awaitingCaseColon ) {
                $state->awaitingCaseColon = FALSE;
                $state->resetStatement();
                return;
            }

            if ( $state->pendingKind === ScannerState::KIND_CONDITIONAL && $state->headerComplete ) {
                $state->pushFrame( ScannerState::KIND_CONDITIONAL, ScannerState::FRAME_ALTERNATIVE );
                $state->clearPending();
                $state->resetStatement();
                return;
            }

            $state->markStatementContent();
            return;

        }

        // ---- Pfeilfunktion: fn() => Ausdruck ----

        if ( $token->id === T_DOUBLE_ARROW && $state->pendingIsArrowFn ) {

            $state->pushFrame( ScannerState::KIND_FUNCTION, ScannerState::FRAME_SINGLE );
            $state->clearPending();
            return;

        }

        // ---- Statement-Ende ----

        if ( $token->text === ';' ) {

            // Abstrakte Methode / Interface-Methode: kein Rumpf
            if ( $state->pendingKind === ScannerState::KIND_FUNCTION ) {
                $state->clearPending();
            }

            $state->unwindSingleFrames();
            $state->resetStatement();
            return;

        }

        if ( $token->id === T_CLOSE_TAG ) {

            $state->unwindSingleFrames();
            $state->resetStatement();
            return;

        }

        if ( $token->text === ',' || $token->text === ']' ) {

            // Beendet ggf. eine Pfeilfunktion
            $state->unwindSingleFrames( $state->parenDepth );

        }

        $state->markStatementContent();
    }
}
