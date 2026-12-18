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

    /** @var list<FileInclude|ConstantDefinition> Ereignisse außerhalb von Funktionen, in Reihenfolge. */
    private array $events = [];

    /** @var array<string, list<FileInclude|ConstantDefinition>> */
    private array $functionEvents = [];

    /** @var list<FileInclude|ConstantDefinition> */
    private array $orphanEvents = [];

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

        $this->events         = [];
        $this->functionEvents = [];
        $this->orphanEvents   = [];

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

            // ---- Konstanten-Definition ----
            // Kein continue: Die Tokens der Definition laufen ganz normal durch
            // die Struktur-Verfolgung.
            $this->collectDefinitions( $tokens, $i, $state );

            // ---- Include gefunden ----
            if ( isset( self::INCLUDE_TOKENS[ $token->id ] ) ) {

                $include    = $this->buildInclude( $tokens, $i, $state, $path );
                $includes[] = $include;

                $this->addEvent( $include, $state );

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
            hasHaltCompiler:        $state->hasHaltCompiler,
            events:                 $this->events,
            functionEvents:         $this->functionEvents,
            orphanFunctionEvents:   $this->orphanEvents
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

        $pathExpression = PathExpression::fromTokens( $exprTokens );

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
     * Ordnet ein Ereignis der Datei, einer Funktion oder den verwaisten
     * Rümpfen (Methoden, Closures) zu.
     */
    private function addEvent( FileInclude|ConstantDefinition $event, ScannerState $state ): void
    {
        if ( !$state->isInFunction() ) {
            $this->events[] = $event;
            return;
        }

        $function = $state->currentFunctionName();

        if ( $function === NULL ) {
            $this->orphanEvents[] = $event;
            return;
        }

        $this->functionEvents[ $function ][] = $event;
    }

    ####################################
    # Konstanten-Definitionen
    ####################################

    /**
     * Erkennt define( 'NAME', … ) und const NAME = …; am Token $i.
     *
     * @param PhpToken[] $tokens
     */
    private function collectDefinitions( array $tokens, int $i, ScannerState $state ): void
    {
        $token = $tokens[ $i ];

        if ( $token->id === T_CONST ) {
            $this->collectConst( $tokens, $i, $state );
            return;
        }

        $isDefine = ( $token->id === T_STRING && strcasecmp( $token->text, 'define' ) === 0 )
                    || ( $token->id === T_NAME_FULLY_QUALIFIED && strcasecmp( $token->text, '\\define' ) === 0 );

        if ( !$isDefine ) return;

        $previous = $this->previousSignificant( $tokens, $i );

        // Methodenaufruf, statischer Aufruf, Deklaration: kein define()
        if ( $previous !== NULL
             && ( in_array( $previous->id, [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW, T_CONST ], TRUE ) ) ) {
            return;
        }

        $arguments = $this->collectArguments( $tokens, $i );

        if ( $arguments === NULL || count( $arguments ) < 2 ) return;

        $nameTokens = array_values( array_filter( $arguments[ 0 ], static fn( PhpToken $t ) => !$t->isIgnorable() ) );

        // Nur ein String-Literal als Name, sonst ist der Name dynamisch
        if ( count( $nameTokens ) !== 1 || $nameTokens[ 0 ]->id !== T_CONSTANT_ENCAPSED_STRING ) return;

        $name = ltrim( $this->unquote( $nameTokens[ 0 ]->text ), '\\' );

        if ( $name === '' ) return;

        $guarded = $state->currentGuard() === $name || $this->isGuardedByDefinedOr( $tokens, $i, $name );

        $this->addEvent( $this->buildDefinition( $name, $arguments[ 1 ], $token, $state, $guarded ), $state );
    }

    /**
     * const A = 1, B = 2; auf oberster Ebene oder im Namensraum.
     *
     * @param PhpToken[] $tokens
     */
    private function collectConst( array $tokens, int $i, ScannerState $state ): void
    {
        // Klassenkonstanten und use const sind keine Definitionen
        if ( $state->isInClassBody() ) return;

        $previous = $this->previousSignificant( $tokens, $i );

        if ( $previous !== NULL && $previous->id === T_USE ) return;

        $namespace = $state->currentNamespace();
        $count     = count( $tokens );
        $j         = $i + 1;

        while ( $j < $count ) {

            // Name
            while ( $j < $count && $tokens[ $j ]->isIgnorable() ) $j++;

            if ( $j >= $count || $tokens[ $j ]->id !== T_STRING ) return;

            $nameToken = $tokens[ $j ];
            $j++;

            while ( $j < $count && $tokens[ $j ]->isIgnorable() ) $j++;

            if ( $j >= $count || $tokens[ $j ]->text !== '=' ) return;

            $j++;

            // Ausdruck bis zum Komma oder Semikolon auf Klammertiefe 0
            $value = [];
            $depth = 0;

            for ( ; $j < $count; $j++ ) {

                $text = $tokens[ $j ]->text;

                if ( $text === '(' || $text === '[' ) $depth++;
                if ( $text === ')' || $text === ']' ) $depth--;

                if ( $depth === 0 && ( $text === ',' || $text === ';' || $tokens[ $j ]->id === T_CLOSE_TAG ) ) break;

                $value[] = $tokens[ $j ];

            }

            $name = $namespace !== NULL ? "$namespace\\{$nameToken->text}" : $nameToken->text;

            $this->addEvent( $this->buildDefinition( $name, $value, $nameToken, $state, FALSE ), $state );

            if ( $j >= $count || $tokens[ $j ]->text !== ',' ) return;

            $j++;

        }
    }

    /**
     * @param PhpToken[] $valueTokens
     */
    private function buildDefinition( string $name, array $valueTokens, PhpToken $at, ScannerState $state, bool $guarded ): ConstantDefinition
    {
        $expression = PathExpression::fromTokens( $valueTokens );

        return new ConstantDefinition(
            name:         $name,
            value:        $expression->isStatic() ? $expression : NULL,
            position:     $at->pos,
            line:         $at->line,
            guarded:      $guarded,
            conditional:  $guarded ? $state->isInConditionalBeyondGuard() : $state->isInConditional(),
            inFunction:   $state->isInFunction(),
            functionName: $state->currentFunctionName(),
            namespace:    $state->currentNamespace()
        );
    }

    /**
     * Steht vor define() ein defined( 'NAME' ) || bzw. defined( 'NAME' ) or?
     *
     * @param PhpToken[] $tokens
     */
    private function isGuardedByDefinedOr( array $tokens, int $i, string $name ): bool
    {
        $expected = [ [ T_BOOLEAN_OR, T_LOGICAL_OR ], ')', T_CONSTANT_ENCAPSED_STRING, '(', 'defined' ];
        $j        = $i;

        foreach ( $expected as $slot ) {

            $token = $this->previousSignificant( $tokens, $j, $j );

            if ( $token === NULL ) return FALSE;

            $ok = match ( TRUE ) {
                is_array( $slot )                       => in_array( $token->id, $slot, TRUE ),
                $slot === T_CONSTANT_ENCAPSED_STRING    => $token->id === $slot && ltrim( $this->unquote( $token->text ), '\\' ) === $name,
                $slot === 'defined'                     => strcasecmp( ltrim( $token->text, '\\' ), 'defined' ) === 0,
                default                                 => $token->text === $slot,
            };

            if ( !$ok ) return FALSE;

        }

        return TRUE;
    }

    /**
     * Die Argumente eines Aufrufs ab dem Namen an Position $i, getrennt an
     * Kommas auf oberster Ebene. NULL, wenn keine Klammer folgt.
     *
     * @param PhpToken[] $tokens
     *
     * @return list<list<PhpToken>>|null
     */
    private function collectArguments( array $tokens, int $i ): ?array
    {
        $count = count( $tokens );
        $j     = $i + 1;

        while ( $j < $count && $tokens[ $j ]->isIgnorable() ) $j++;

        if ( $j >= $count || $tokens[ $j ]->text !== '(' ) return NULL;

        $arguments = [ [] ];
        $depth     = 0;

        for ( $j++; $j < $count; $j++ ) {

            $text = $tokens[ $j ]->text;

            if ( $text === '(' || $text === '[' || $text === '{' ) $depth++;

            if ( $text === ')' || $text === ']' || $text === '}' ) {

                if ( $depth === 0 ) return $arguments;

                $depth--;

            }

            if ( $depth === 0 && $text === ',' ) {
                $arguments[] = [];
                continue;
            }

            $arguments[ count( $arguments ) - 1 ][] = $tokens[ $j ];

        }

        return NULL;
    }

    /**
     * Das nächste bedeutungstragende Token vor Position $i.
     *
     * @param PhpToken[] $tokens
     * @param int|null   $foundAt Wird mit dem Index des Treffers befüllt.
     * @param-out int    $foundAt
     */
    private function previousSignificant( array $tokens, int $i, ?int &$foundAt = NULL ): ?PhpToken
    {
        for ( $j = $i - 1; $j >= 0; $j-- ) {

            if ( !$tokens[ $j ]->isIgnorable() ) {
                $foundAt = $j;
                return $tokens[ $j ];
            }

        }

        $foundAt = -1;

        return NULL;
    }

    /**
     * Entfernt die Anführungszeichen eines String-Literals.
     */
    private function unquote( string $literal ): string
    {
        $inner = substr( $literal, 1, -1 );

        return $literal[ 0 ] === "'"
            ? str_replace( [ '\\\\', "\\'" ], [ '\\', "'" ], $inner )
            : stripcslashes( $inner );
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

    /**
     * Liest NAME aus einem Kopf der Form ( ! defined( 'NAME' ) ).
     *
     * @param PhpToken[] $tokens
     * @param int        $i Index von if/elseif.
     */
    private function matchNotDefinedHeader( array $tokens, int $i ): ?string
    {
        $significant = [];

        for ( $j = $i + 1, $count = count( $tokens ); $j < $count && count( $significant ) < 7; $j++ ) {

            if ( !$tokens[ $j ]->isIgnorable() ) $significant[] = $tokens[ $j ];

        }

        if ( count( $significant ) < 7 ) return NULL;

        [ $open, $not, $defined, $open2, $literal, $close2, $close ] = $significant;

        if ( $open->text !== '(' || $not->text !== '!' || $open2->text !== '(' || $close2->text !== ')' || $close->text !== ')' ) return NULL;

        if ( strcasecmp( ltrim( $defined->text, '\\' ), 'defined' ) !== 0 || $literal->id !== T_CONSTANT_ENCAPSED_STRING ) return NULL;

        return ltrim( $this->unquote( $literal->text ), '\\' );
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

            // Name nur für benannte Funktionen auf oberster Ebene, nicht für
            // Methoden und Closures
            $name = $token->id === T_FUNCTION && !$state->isInFunction() && !$state->isInClassBody()
                ? $this->readNextName( $tokens, $i + 1 )
                : '';

            $state->beginPending( ScannerState::KIND_FUNCTION, TRUE, $token->id === T_FN );

            if ( $name !== '' ) {
                $namespace          = $state->currentNamespace();
                $state->pendingName = strtolower( $namespace !== NULL ? "$namespace\\$name" : $name );
            }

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

            if ( $token->id === T_IF || $token->id === T_ELSEIF ) {
                $state->pendingGuard = $this->matchNotDefinedHeader( $tokens, $i );
            }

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
