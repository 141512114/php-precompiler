<?php

namespace General\Fragment;

use General\Analysis\IncludeGraph;
use General\File\Include\FileInclude;

/**
 * Entscheidet je Include, ob seine Zieldatei ein Fragment ist (Spec Fragment-Cache, §5.2).
 *
 * Geprüft wird in der Reihenfolge A (Include-Stelle), B (Seite), C (Inhalt),
 * D (Wirkung nach außen). Der erste Verstoß bestimmt den Grund. Es gilt eine
 * Whitelist: Was nicht ausdrücklich erlaubt ist, bleibt dynamisch.
 */
final class FragmentAnalyzer
{
    /** @var array<string, true>|null Beschriebene Variablen aller Dateien des Graphen (Annahme „Eingaben“). */
    private ?array $graphWrites = NULL;

    /** @var array<string, true> Funktionen, die als rein gelten (Annahme, nur für Auswertungen). */
    private array $assumedPure = [];

    /**
     * @param list<string> $assumedPure  Funktionen, die Regel C zusätzlich erlaubt. Gedankenexperiment
     *                                   für Auswertungen, Compiler und analyze übergeben nichts.
     * @param bool         $assumeInputs Variablen, die eine Datei liest, aber nirgends beschreibt,
     *                                   gelten als Eingabe statt als Verstoß; `global` mit solchen
     *                                   Variablen ist dann erlaubt.
     *
     * @throws \InvalidArgumentException Ein Name aus Regel B soll als rein gelten.
     */
    public function __construct(
        private readonly IncludeGraph $graph,
        array $assumedPure = [],
        private readonly bool $assumeInputs = FALSE
    ) {
        foreach ( $assumedPure as $name ) {

            if ( self::forbiddenReason( $name ) !== NULL ) {
                throw new \InvalidArgumentException( "Regel B verbietet $name, es kann nicht als rein gelten." );
            }

            $this->assumedPure[ strtolower( ltrim( $name, '\\' ) ) ] = TRUE;

        }
    }

    /** Reine Funktionen, die ein Fragment aufrufen darf (Spec §5.2 C). */
    private const FUNCTIONS = [
        'htmlspecialchars', 'number_format', 'strtolower', 'strtoupper', 'ucfirst', 'trim', 'strlen',
        'count', 'max', 'min', 'abs', 'intdiv', 'range', 'array_slice', 'in_array', 'str_repeat', 'implode',
    ];

    /** Eingebaute Konstanten, die ein Fragment lesen darf (Spec §5.2 C). */
    private const BUILTIN_CONSTANTS = [
        'PHP_EOL', 'PHP_INT_MAX', 'PHP_INT_MIN', 'ENT_QUOTES', 'ENT_COMPAT', 'ENT_HTML5', 'ENT_SUBSTITUTE', 'COUNT_RECURSIVE',
    ];

    /** Superglobals außer $_GET: jeder Zugriff macht dynamisch. */
    private const SUPERGLOBALS = [
        '$GLOBALS', '$_SERVER', '$_POST', '$_COOKIE', '$_SESSION', '$_REQUEST', '$_ENV', '$_FILES',
    ];

    /** Token-Arten, die ohne weitere Prüfung erlaubt sind. */
    private const PLAIN_TOKENS = [
        T_INLINE_HTML, T_OPEN_TAG, T_OPEN_TAG_WITH_ECHO, T_ECHO, T_PRINT, T_DOUBLE_ARROW, T_CASE, T_DEFAULT,
        T_BREAK, T_ISSET, T_EMPTY, T_ARRAY, T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_LNUMBER,
        T_DNUMBER, T_INT_CAST, T_STRING_CAST, T_BOOL_CAST, T_DOUBLE_CAST, T_COALESCE, T_IS_EQUAL,
        T_IS_NOT_EQUAL, T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_SMALLER_OR_EQUAL, T_IS_GREATER_OR_EQUAL,
        T_BOOLEAN_AND, T_BOOLEAN_OR, T_LOGICAL_AND, T_LOGICAL_OR, T_LOGICAL_XOR, T_SPACESHIP, T_POW, T_SL, T_SR,
    ];

    /** Ein-Zeichen-Tokens, die erlaubt sind. Klammern, ';' und ':' behandelt der Durchlauf selbst. */
    private const PLAIN_CHARS = [ ',', '.', '[', ']', '?', '+', '-', '*', '/', '%', '!', '<', '>', '"', '|', '^', '~' ];

    /** Funktionen, die den Scope unterlaufen (Regel B). */
    private const SCOPE_FUNCTIONS = [ 'extract', 'compact', 'get_defined_vars', 'call_user_func', 'call_user_func_array' ];

    /** Funktionen, die die Umgebung ändern (Regel B). */
    private const ENVIRONMENT_FUNCTIONS = [
        'setlocale', 'ini_set', 'ini_alter', 'ini_restore', 'mb_internal_encoding', 'error_reporting',
        'set_error_handler', 'set_exception_handler',
    ];

    /** Operatoren, die eine Variable beschreiben. */
    private const WRITE_OPERATORS = [
        T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL, T_MOD_EQUAL,
        T_COALESCE_EQUAL, T_INC, T_DEC, T_POW_EQUAL, T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL,
        T_SL_EQUAL, T_SR_EQUAL,
    ];

    /** Ergebnis von Regel B, einmal je Analyzer berechnet. */
    private FragmentReason|false|null $pageReason = NULL;

    /** @var array<string, list<\PhpToken>> Tokens je Datei, ohne Leerraum und Kommentare. */
    private array $tokenCache = [];

    /** @var array<string, true>|null Eingebaute Konstanten dieses PHP, für die Unterscheidung von Benutzerkonstanten. */
    private ?array $internalConstants = NULL;

    public function analyze( FileInclude $include ): FragmentVerdict
    {
        $site = $this->checkSite( $include );

        if ( $site instanceof FragmentReason ) return FragmentVerdict::dynamic( $site );

        $page = $this->checkPage();

        if ( $page instanceof FragmentReason ) return FragmentVerdict::dynamic( $page );

        $visiting = [];
        $content  = $this->checkContent( $site, $visiting );

        if ( $content instanceof FragmentReason ) return FragmentVerdict::dynamic( $content );

        $leak = $this->checkSideEffects( $content[ 'files' ], $content[ 'assigned' ] );

        if ( $leak instanceof FragmentReason ) return FragmentVerdict::dynamic( $leak );

        return FragmentVerdict::fragment( $site, $content[ 'files' ], $content[ 'keys' ], $content[ 'constants' ] );
    }

    /**
     * Nur Regel C für eine Datei als Wurzel (Datei-Ebene der WordPress-Auswertung).
     * Regeln A, B und D setzen eine Seite voraus und entfallen.
     */
    public function analyzeFile( string $path ): FragmentVerdict
    {
        $visiting = [];
        $content  = $this->checkContent( $path, $visiting );

        if ( $content instanceof FragmentReason ) return FragmentVerdict::dynamic( $content );

        return FragmentVerdict::fragment( $path, $content[ 'files' ], $content[ 'keys' ], $content[ 'constants' ] );
    }

    /**
     * Ergebnis von Regel B für den Graphen, NULL ohne Befund.
     */
    public function pageReason(): ?FragmentReason
    {
        return $this->checkPage();
    }

    ####################################
    # A. Include-Stelle
    ####################################

    /**
     * Regeln A1–A3. Liefert die Zieldatei oder den Grund.
     */
    private function checkSite( FileInclude $include ): string|FragmentReason
    {
        $expression = $include->getPathExpression();

        if ( !$include->hasStaticPath() || $expression === NULL || $expression->hasConstants() ) {
            return new FragmentReason( FragmentReason::PFAD );
        }

        $target = $this->graph->resolveTarget( $include );

        if ( $target === NULL ) return new FragmentReason( FragmentReason::PFAD );

        if ( $include->getContext()?->isInValuePosition() ) return new FragmentReason( FragmentReason::WERT );

        if ( $include->isOnce() || $this->isIncludedOnce( $target ) ) return new FragmentReason( FragmentReason::ONCE );

        return $target;
    }

    /**
     * Wird die Datei irgendwo im Graphen per *_once eingebunden?
     */
    private function isIncludedOnce( string $path ): bool
    {
        foreach ( $this->graph->getAllIncludes() as $includes ) {

            foreach ( $includes as $other ) {

                if ( $other->isOnce() && $this->graph->resolveTarget( $other ) === $path ) return TRUE;

            }

        }

        return FALSE;
    }

    ####################################
    # C. Inhalt des Fragments
    ####################################

    /**
     * Prüft eine Datei des Fragments und rekursiv alles, was sie einbindet.
     *
     * @param array<string, true> $visiting Dateien auf dem aktuellen Pfad (Zyklen).
     *
     * @return array{files: list<string>, keys: list<string>, constants: list<string>, assigned: list<string>}|FragmentReason
     */
    private function checkContent( string $path, array &$visiting ): array|FragmentReason
    {
        $prepared = $this->graph->getSource( $path );

        if ( $prepared === NULL ) return new FragmentReason( FragmentReason::INCLUDE, $path );

        $visiting[ $path ] = TRUE;

        $includesAt = [];

        foreach ( $prepared->getFacts()->getIncludes() as $include ) $includesAt[ $include->getStart() ] = $include;

        $tokens  = $this->tokens( $path );
        $writes  = $this->graphWrites();

        $files     = [ $path ];
        $keys      = [];
        $constants = [];
        $assigned  = [];     // Form (b): auf oberster Ebene zugewiesen
        $inner     = [];     // Variablen, die eingebundene Dateien zuweisen (für Regel D)
        $loopNames = [];     // Variablen der Form (a)
        $blocks    = [];     // offene Blöcke: [ 'type' => …, 'alt' => bool, 'vars' => list<string> ]
        $headers   = [];     // offene Kopfzeilen: [ 'type' => …, 'depth' => int, 'vars' => list<string>, 'afterAs' => bool ]
        $parens    = 0;
        $pending   = NULL;   // Variable einer laufenden Zuweisung der Form (b)
        $atStart   = TRUE;   // steht der Durchlauf am Anfang einer Anweisung?
        $count     = count( $tokens );

        for ( $i = 0; $i < $count; $i++ ) {

            $token     = $tokens[ $i ];
            $next      = $tokens[ $i + 1 ] ?? NULL;
            $wasStart  = $atStart;
            $atStart   = FALSE;
            $topLevel  = $blocks === [] && $headers === [] && $parens === 0;

            // Anweisungsende
            if ( $token->text === ';' || $token->is( T_CLOSE_TAG ) ) {

                if ( $pending !== NULL ) { $assigned[ $pending ] = TRUE; $pending = NULL; }

                $atStart = TRUE;
                continue;

            }

            if ( $token->is( T_OPEN_TAG ) ) { $atStart = TRUE; continue; }

            // Verschachtelter Include
            if ( $token->is( [ T_INCLUDE, T_REQUIRE, T_INCLUDE_ONCE, T_REQUIRE_ONCE ] ) ) {

                $include = $includesAt[ $token->pos ] ?? NULL;

                if ( $include === NULL ) return new FragmentReason( FragmentReason::KONSTRUKT, strtolower( $token->text ) );

                $target = $this->checkSite( $include );

                if ( $target instanceof FragmentReason ) {
                    return new FragmentReason( FragmentReason::INCLUDE, (string) ( $include->getPath() ?? $include->getFullMatch() ) );
                }

                if ( isset( $visiting[ $target ] ) || $this->graph->hasCycle( $target ) ) {
                    return new FragmentReason( FragmentReason::INCLUDE, $target );
                }

                $nested = $this->checkContent( $target, $visiting );

                if ( $nested instanceof FragmentReason ) return new FragmentReason( FragmentReason::INCLUDE, $target );

                array_push( $files, ...$nested[ 'files' ] );
                array_push( $keys, ...$nested[ 'keys' ] );
                array_push( $constants, ...$nested[ 'constants' ] );
                array_push( $inner, ...$nested[ 'assigned' ] );

                // Bis zum Ende des Includes springen (es endet mit Semikolon oder Close-Tag)
                while ( $i + 1 < $count && $tokens[ $i + 1 ]->pos < $include->getEnd() ) $i++;

                $atStart = TRUE;
                continue;

            }

            // Kopfzeilen von if, elseif, foreach, switch, match
            if ( $token->is( [ T_IF, T_ELSEIF, T_FOREACH, T_SWITCH, T_MATCH ] ) ) {

                if ( $next?->text !== '(' ) return new FragmentReason( FragmentReason::KONSTRUKT, strtolower( $token->text ) );

                $headers[] = [ 'type' => strtolower( $token->text ), 'depth' => $parens, 'vars' => [], 'afterAs' => FALSE ];
                continue;

            }

            if ( $token->text === '(' ) { $parens++; continue; }

            if ( $token->text === ')' ) {

                $parens--;

                $header = end( $headers );

                if ( $header === FALSE || $header[ 'depth' ] !== $parens ) continue;

                array_pop( $headers );

                $opener = $next?->text;

                if ( $opener === ':' && $header[ 'type' ] !== 'match' ) {

                    if ( $header[ 'type' ] !== 'elseif' ) $blocks[] = [ 'type' => $header[ 'type' ], 'alt' => TRUE, 'vars' => $header[ 'vars' ] ];
                    $i++;
                    $atStart = TRUE;
                    continue;

                }

                if ( $opener === '{' ) {

                    $blocks[] = [ 'type' => $header[ 'type' ], 'alt' => FALSE, 'vars' => $header[ 'vars' ] ];
                    $i++;
                    $atStart = TRUE;
                    continue;

                }

                return new FragmentReason( FragmentReason::KONSTRUKT, $header[ 'type' ] );

            }

            if ( $token->is( T_ELSE ) ) {

                if ( $next?->text === ':' ) { $i++; $atStart = TRUE; continue; }
                if ( $next?->text === '{' ) { $blocks[] = [ 'type' => 'else', 'alt' => FALSE, 'vars' => [] ]; $i++; $atStart = TRUE; continue; }
                if ( $next !== NULL && $next->is( T_IF ) ) continue;

                return new FragmentReason( FragmentReason::KONSTRUKT, 'else' );

            }

            if ( $token->is( [ T_ENDIF, T_ENDFOREACH, T_ENDSWITCH ] ) || $token->text === '}' ) {

                if ( array_pop( $blocks ) === NULL ) return new FragmentReason( FragmentReason::KONSTRUKT, $token->text );

                $atStart = TRUE;
                continue;

            }

            if ( $token->text === ':' ) { $atStart = TRUE; continue; }

            if ( $token->is( T_AS ) ) {

                $last = count( $headers ) - 1;

                if ( $last < 0 || $headers[ $last ][ 'type' ] !== 'foreach' ) return new FragmentReason( FragmentReason::KONSTRUKT, 'as' );

                $headers[ $last ][ 'afterAs' ] = TRUE;
                continue;

            }

            if ( $token->is( T_VARIABLE ) ) {

                $name = $token->text;
                $last = count( $headers ) - 1;

                // Ziel eines foreach: wird Variable der Form (a)
                if ( $last >= 0 && $headers[ $last ][ 'afterAs' ] ) {

                    if ( $name === '$_GET' || in_array( $name, self::SUPERGLOBALS, TRUE ) || $name === '$this' ) {
                        return new FragmentReason( FragmentReason::SUPERGLOBAL, $name );
                    }

                    $headers[ $last ][ 'vars' ][] = $name;
                    $loopNames[] = $name;
                    continue;

                }

                if ( $name === '$_GET' ) {

                    $key    = $tokens[ $i + 2 ] ?? NULL;
                    $close  = $tokens[ $i + 3 ] ?? NULL;
                    $after  = $tokens[ $i + 4 ] ?? NULL;

                    $literal = $next?->text === '[' && $key !== NULL && $key->is( T_CONSTANT_ENCAPSED_STRING )
                        && $close?->text === ']' && !str_contains( $key->text, '$' )
                        // Escapes werden je nach Anführungszeichen anders gelesen. Ohne
                        // Backslash ist der Schlüssel eindeutig.
                        && !str_contains( $key->text, '\\' );

                    $written = $after !== NULL && ( $after->text === '=' || $after->text === '[' || $after->is( self::WRITE_OPERATORS ) );

                    $previous = $tokens[ $i - 1 ] ?? NULL;

                    if ( !$literal || $written || $previous?->text === '&' || $previous?->is( [ T_INC, T_DEC ] ) ) {
                        return new FragmentReason( FragmentReason::SUPERGLOBAL, '$_GET' );
                    }

                    /** @var \PhpToken $key */
                    $keys[] = stripcslashes( substr( $key->text, 1, -1 ) );
                    $i += 3;
                    continue;

                }

                if ( in_array( $name, self::SUPERGLOBALS, TRUE ) ) return new FragmentReason( FragmentReason::SUPERGLOBAL, $name );

                if ( ( $tokens[ $i - 1 ] ?? NULL )?->text === '&' ) return new FragmentReason( FragmentReason::KONSTRUKT, '&' );

                // Zuweisung der Form (b): auf oberster Ebene, am Anfang einer Anweisung
                if ( $next?->text === '=' ) {

                    if ( !$topLevel || !$wasStart || $pending !== NULL ) return new FragmentReason( FragmentReason::VARIABLE, $name );

                    $pending = $name;
                    $i++;
                    continue;

                }

                if ( $name === $pending ) return new FragmentReason( FragmentReason::VARIABLE, $name );

                if ( isset( $assigned[ $name ] ) ) continue;

                foreach ( $blocks as $block ) {
                    if ( in_array( $name, $block[ 'vars' ], TRUE ) ) continue 2;
                }

                if ( $this->isInput( $name, $writes ) ) continue;

                return new FragmentReason( FragmentReason::VARIABLE, $name );

            }

            if ( $token->is( [ T_STRING, T_NAME_FULLY_QUALIFIED ] ) ) {

                $name  = ltrim( $token->text, '\\' );
                $lower = strtolower( $name );

                if ( $next?->text === '(' ) {

                    if ( !in_array( $lower, self::FUNCTIONS, TRUE ) && !isset( $this->assumedPure[ $lower ] ) ) {
                        return new FragmentReason( FragmentReason::FUNKTION, $lower );
                    }
                    continue;

                }

                if ( in_array( $lower, [ 'true', 'false', 'null' ], TRUE ) ) continue;
                if ( in_array( $name, self::BUILTIN_CONSTANTS, TRUE ) ) continue;
                if ( $this->isInternalConstant( $name ) ) return new FragmentReason( FragmentReason::KONSTRUKT, $name );

                $constants[] = $name;
                continue;

            }

            if ( $token->is( self::PLAIN_TOKENS ) ) continue;

            // Annahme „Eingaben“: global auf oberster Ebene, nur mit Eingaben
            if ( $token->is( T_GLOBAL ) && $this->assumeInputs && $topLevel && $wasStart ) {

                $end = $this->globalEnd( $tokens, $i, $writes );

                if ( $end !== NULL ) { $i = $end - 1; continue; }

            }

            if ( $token->text === '&' ) {
                if ( $next !== NULL && $next->is( T_VARIABLE ) ) return new FragmentReason( FragmentReason::KONSTRUKT, '&' );
                continue;
            }

            if ( strlen( $token->text ) === 1 && in_array( $token->text, self::PLAIN_CHARS, TRUE ) ) continue;

            return new FragmentReason( FragmentReason::KONSTRUKT, strtolower( $token->text ) );

        }

        unset( $visiting[ $path ] );

        if ( $blocks !== [] || $headers !== [] ) return new FragmentReason( FragmentReason::KONSTRUKT, 'block' );

        $assignedNames = array_merge( array_keys( $assigned ), $loopNames, $inner );

        return [
            'files'     => array_values( array_unique( $files ) ),
            'keys'      => $keys,
            'constants' => $constants,
            'assigned'  => array_values( array_unique( $assignedNames ) ),
        ];
    }

    /**
     * Ist der Name eine eingebaute Konstante dieses PHP (nicht von einem Skript definiert)?
     */
    private function isInternalConstant( string $name ): bool
    {
        if ( $this->internalConstants === NULL ) {

            $this->internalConstants = [];

            foreach ( get_defined_constants( TRUE ) as $group => $constants ) {

                if ( $group === 'user' ) continue;

                foreach ( array_keys( $constants ) as $constant ) $this->internalConstants[ $constant ] = TRUE;

            }

        }

        return isset( $this->internalConstants[ $name ] );
    }

    ####################################
    # B. Seite
    ####################################

    /**
     * Regel B: Konstrukte irgendwo im Graphen, die Namensregel oder ini-Annahme unterlaufen.
     */
    private function checkPage(): ?FragmentReason
    {
        if ( $this->pageReason === NULL ) {

            $this->pageReason = FALSE;

            foreach ( $this->graph->getAllIncludes() as $includes ) {

                foreach ( $includes as $include ) {

                    // Ein Pfad mit Benutzerkonstanten kann zur Laufzeit auf eine Datei zeigen,
                    // die der Graph nicht kennt, auch wenn die Auflösung als sicher gilt.
                    if ( $include->getPathExpression()?->hasConstants() || $this->graph->resolveTarget( $include ) === NULL ) {
                        return $this->pageReason = new FragmentReason( FragmentReason::SEITE_SCOPE, 'include' );
                    }

                }

            }

            foreach ( $this->graph->getFiles() as $path ) {

                $reason = $this->scanPageFile( $path );

                if ( $reason !== NULL ) return $this->pageReason = $reason;

            }

        }

        return $this->pageReason === FALSE ? NULL : $this->pageReason;
    }

    private function scanPageFile( string $path ): ?FragmentReason
    {
        $tokens = $this->tokens( $path );

        foreach ( $tokens as $i => $token ) {

            $next     = $tokens[ $i + 1 ] ?? NULL;
            $previous = $tokens[ $i - 1 ] ?? NULL;

            if ( $token->is( T_EVAL ) ) return new FragmentReason( FragmentReason::SEITE_SCOPE, 'eval' );

            if ( $token->text === '$' && $next !== NULL && ( $next->is( T_VARIABLE ) || $next->text === '{' ) ) {
                return new FragmentReason( FragmentReason::SEITE_SCOPE, '$$' );
            }

            // "${$name}" und "${'x'}" sind variable Variablen im String, "${x}" nicht
            if ( $token->is( T_DOLLAR_OPEN_CURLY_BRACES ) && ( $next === NULL || !$next->is( T_STRING_VARNAME ) ) ) {
                return new FragmentReason( FragmentReason::SEITE_SCOPE, '$$' );
            }

            // Funktionsname als String: Callback ('setlocale' in array_map) oder
            // Aufruf über den Namen ('ini_set'(…)). Wohin der String geht, prüft
            // die Analyse nicht, deshalb zählt jeder String mit genau diesem Namen.
            if ( $token->is( T_CONSTANT_ENCAPSED_STRING ) ) {

                $reason = self::forbiddenReason( $this->stringValue( $token->text ) );

                if ( $reason !== NULL ) return $reason;

                continue;

            }

            if ( $token->is( T_VARIABLE ) ) {

                if ( $token->text === '$GLOBALS' ) return new FragmentReason( FragmentReason::SEITE_SCOPE, '$GLOBALS' );
                if ( $next?->text === '(' ) return new FragmentReason( FragmentReason::SEITE_SCOPE, $token->text . '()' );

                continue;

            }

            if ( !$token->is( [ T_STRING, T_NAME_FULLY_QUALIFIED ] ) || $next?->text !== '(' ) continue;

            if ( $previous !== NULL && $previous->is( [ T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ] ) ) continue;

            $name = strtolower( ltrim( $token->text, '\\' ) );

            if ( $name === 'parse_str' ) {

                if ( $this->argumentCount( $tokens, $i + 1 ) < 2 ) return new FragmentReason( FragmentReason::SEITE_SCOPE, $name );

                continue;

            }

            $reason = self::forbiddenReason( $name );

            if ( $reason !== NULL ) return $reason;

        }

        return NULL;
    }

    /**
     * Regel B für einen Funktionsnamen, direkt aufgerufen oder als String.
     *
     * parse_str zählt als String immer: Über einen Callback ist die Zahl der
     * Argumente nicht zu sehen.
     */
    public static function forbiddenReason( string $name ): ?FragmentReason
    {
        $name = strtolower( ltrim( $name, '\\' ) );

        if ( $name === 'parse_str' || in_array( $name, self::SCOPE_FUNCTIONS, TRUE ) ) {
            return new FragmentReason( FragmentReason::SEITE_SCOPE, $name );
        }

        if ( in_array( $name, self::ENVIRONMENT_FUNCTIONS, TRUE ) ) return new FragmentReason( FragmentReason::SEITE_UMGEBUNG, $name );

        return NULL;
    }

    /**
     * Wert eines String-Literals ohne Variablen, so wie PHP ihn liest.
     */
    private function stringValue( string $literal ): string
    {
        $literal = ltrim( $literal, 'bB' );
        $body    = substr( $literal, 1, -1 );

        // Einfache Anführungszeichen kennen nur \' und \\
        if ( str_starts_with( $literal, "'" ) ) return strtr( $body, [ "\\'" => "'", '\\\\' => '\\' ] );

        return stripcslashes( $body );
    }

    /**
     * Zahl der Argumente eines Aufrufs, dessen '(' bei $open steht.
     *
     * @param list<\PhpToken> $tokens
     */
    private function argumentCount( array $tokens, int $open ): int
    {
        $depth = 0;
        $args  = 0;

        for ( $i = $open, $n = count( $tokens ); $i < $n; $i++ ) {

            $text = $tokens[ $i ]->text;

            if ( $text === '(' || $text === '[' ) { $depth++; continue; }
            if ( $text === ')' || $text === ']' ) { $depth--; if ( $depth === 0 ) break; continue; }

            if ( $depth === 1 && $args === 0 ) $args = 1;
            if ( $depth === 1 && $text === ',' ) $args++;

        }

        return $args;
    }

    ####################################
    # D. Wirkung nach außen
    ####################################

    /**
     * Regel D: Keine im Fragment zugewiesene Variable kommt in einer anderen Datei vor.
     *
     * @param list<string> $files    Dateien des Fragments.
     * @param list<string> $assigned Im Fragment zugewiesene Variablen.
     */
    private function checkSideEffects( array $files, array $assigned ): ?FragmentReason
    {
        if ( $assigned === [] ) return NULL;

        foreach ( $this->graph->getFiles() as $path ) {

            if ( in_array( $path, $files, TRUE ) ) continue;

            foreach ( $this->tokens( $path ) as $token ) {

                if ( $token->is( T_VARIABLE ) && in_array( $token->text, $assigned, TRUE ) ) {
                    return new FragmentReason( FragmentReason::AUSSENWIRKUNG, $token->text );
                }

                // "${x}" liest $x, der Name steht dort ohne Dollarzeichen
                if ( $token->is( T_STRING_VARNAME ) && in_array( '$' . $token->text, $assigned, TRUE ) ) {
                    return new FragmentReason( FragmentReason::AUSSENWIRKUNG, '$' . $token->text );
                }

            }

        }

        return NULL;
    }

    /**
     * Annahme „Eingaben“: gilt die Variable als Eingabe?
     *
     * @param array<string, true> $written
     */
    private function isInput( string $name, array $written ): bool
    {
        return $this->assumeInputs && $name !== '$this' && $name !== '$_GET'
            && !in_array( $name, self::SUPERGLOBALS, TRUE ) && !isset( $written[ $name ] );
    }

    /**
     * Annahme „Eingaben“: Variablen, die irgendeine Datei des Graphen beschreibt.
     * Eingebundene Dateien teilen den Scope, deshalb zählt jede Datei, nicht nur
     * die gerade geprüfte. Ohne die Annahme leer.
     *
     * @return array<string, true>
     */
    private function graphWrites(): array
    {
        if ( !$this->assumeInputs ) return [];

        if ( $this->graphWrites === NULL ) {

            $this->graphWrites = [];

            foreach ( $this->graph->getFiles() as $path ) $this->graphWrites += $this->writtenNames( $this->tokens( $path ) );

        }

        return $this->graphWrites;
    }

    /**
     * Variablen, die eine Datei irgendwo beschreibt: Zuweisung (auch nach Index-Gruppen),
     * zusammengesetzte Zuweisung, ++/--, Referenz, Ziel eines foreach.
     *
     * @param list<\PhpToken> $tokens
     *
     * @return array<string, true>
     */
    private function writtenNames( array $tokens ): array
    {
        $written = [];
        $afterAs = FALSE;
        $depth   = 0;
        $count   = count( $tokens );

        for ( $i = 0; $i < $count; $i++ ) {

            $token = $tokens[ $i ];

            if ( $token->is( T_AS ) ) { $afterAs = TRUE; $depth = 0; continue; }

            if ( $afterAs && $token->text === '(' ) $depth++;

            if ( $afterAs && $token->text === ')' ) {
                if ( $depth === 0 ) $afterAs = FALSE; else $depth--;
                continue;
            }

            if ( !$token->is( T_VARIABLE ) ) continue;

            $previous = $tokens[ $i - 1 ] ?? NULL;

            if ( $afterAs || $previous?->text === '&' || $previous?->is( [ T_INC, T_DEC ] ) ) {
                $written[ $token->text ] = TRUE;
                continue;
            }

            // Index-Gruppen überspringen: $x[…][…]
            $j = $i + 1;

            while ( ( $tokens[ $j ] ?? NULL )?->text === '[' ) {

                $level = 0;

                for ( ; $j < $count; $j++ ) {
                    if ( $tokens[ $j ]->text === '[' ) $level++;
                    if ( $tokens[ $j ]->text === ']' && --$level === 0 ) break;
                }

                $j++;

            }

            $after = $tokens[ $j ] ?? NULL;

            if ( $after !== NULL && ( $after->text === '=' || $after->is( self::WRITE_OPERATORS ) ) ) $written[ $token->text ] = TRUE;

        }

        return $written;
    }

    /**
     * Prüft `global $a, $b;` ab Position $i. Liefert die Position des Semikolons,
     * wenn alle Namen Eingaben sind, sonst NULL.
     *
     * @param list<\PhpToken>    $tokens
     * @param array<string, true> $written
     */
    private function globalEnd( array $tokens, int $i, array $written ): ?int
    {
        $count = count( $tokens );

        for ( $j = $i + 1; $j < $count; $j += 2 ) {

            if ( !$tokens[ $j ]->is( T_VARIABLE ) || !$this->isInput( $tokens[ $j ]->text, $written ) ) return NULL;

            $separator = $tokens[ $j + 1 ] ?? NULL;

            if ( $separator?->text === ';' ) return $j + 1;
            if ( $separator?->text !== ',' ) return NULL;

        }

        return NULL;
    }

    /**
     * Tokens des aufbereiteten Quelltexts ohne Leerraum und Kommentare.
     *
     * @return list<\PhpToken>
     */
    private function tokens( string $path ): array
    {
        if ( !isset( $this->tokenCache[ $path ] ) ) {

            $source = $this->graph->getSource( $path )?->getSource() ?? '';

            $this->tokenCache[ $path ] = array_values( array_filter(
                \PhpToken::tokenize( $source ),
                static fn( \PhpToken $t ) => !$t->is( [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ] )
            ) );

        }

        return $this->tokenCache[ $path ];
    }
}
