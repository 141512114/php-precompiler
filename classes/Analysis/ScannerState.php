<?php

namespace General\Analysis;

use PhpToken;

/**
 * Der veränderliche Zustand während eines Token-Durchlaufs.
 *
 * Ausgelagert aus dem TokenScanner, damit dieser sich auf die Interpretation der
 * Tokens beschränken kann und die Buchführung über Blöcke, Klammern und
 * Statement-Grenzen an einer Stelle liegt.
 *
 * @internal
 */
class ScannerState
{
    public const KIND_FUNCTION      = 'function';
    public const KIND_CONDITIONAL   = 'conditional';
    public const KIND_CLASS         = 'class';
    public const KIND_PLAIN         = 'plain';
    public const KIND_INTERPOLATION = 'interpolation';

    public const FRAME_BRACE       = 'brace';
    public const FRAME_ALTERNATIVE = 'alternative';
    public const FRAME_SINGLE      = 'single';

    /** @var array<int, array{kind: string, type: string, parenDepth: int, guard: ?string, name: ?string}> */
    private array $frames = [];

    ####################################
    # Anstehendes Konstrukt
    ####################################

    public ?string $pendingKind          = NULL;
    public bool    $pendingNeedsHeader   = FALSE;
    public bool    $pendingIsArrowFn     = FALSE;
    public int     $pendingParenBaseline = 0;
    public bool    $headerComplete       = FALSE;
    public bool    $awaitingCaseColon    = FALSE;

    /** Name aus einem Kopf if ( ! defined( 'NAME' ) ), für guarded Definitionen. */
    public ?string $pendingGuard = NULL;

    /** Name einer Funktion auf oberster Ebene, deren Rumpf gleich beginnt. */
    public ?string $pendingName = NULL;

    ####################################
    # Laufende Zähler
    ####################################

    public int  $parenDepth          = 0;
    public bool $statementHasContent = FALSE;

    ####################################
    # Gesammelte Datei-Fakten
    ####################################

    public bool $hasTopLevelReturn      = FALSE;
    public bool $usesMagicPathConstants = FALSE;
    public bool $hasDeclare             = FALSE;
    public bool $hasHaltCompiler        = FALSE;
    public bool $hasInlineHtml          = FALSE;
    public bool $insidePhp              = FALSE;

    /** @var string[] */
    public array $namespaces = [];

    /** @var string[] */
    public array $declaredSymbols = [];

    ####################################
    # Anstehendes Konstrukt verwalten
    ####################################

    public function beginPending( string $kind, bool $needsHeader, bool $isArrowFn = FALSE ): void
    {
        $this->pendingKind          = $kind;
        $this->pendingNeedsHeader   = $needsHeader;
        $this->pendingIsArrowFn     = $isArrowFn;
        $this->pendingParenBaseline = $this->parenDepth;
        $this->headerComplete       = !$needsHeader;
    }

    public function clearPending(): void
    {
        $this->pendingKind        = NULL;
        $this->pendingNeedsHeader = FALSE;
        $this->pendingIsArrowFn   = FALSE;
        $this->headerComplete     = FALSE;
        $this->pendingGuard       = NULL;
        $this->pendingName        = NULL;
    }

    /**
     * Entscheidet nach dem Kopf einer Kontrollstruktur, welche Form der Rumpf hat.
     *
     * Drei Möglichkeiten:
     *   if (…) { … }      → geschweifter Block, Frame entsteht beim "{"
     *   if (…): … endif;  → alternative Syntax, Frame entsteht beim ":"
     *   if (…) foo();     → Einzelanweisung, Frame muss hier entstehen
     *
     * @param PhpToken[] $tokens
     * @param int        $i Index des Tokens, das den Kopf abgeschlossen hat.
     */
    public function resolveConditionalBody( array $tokens, int $i ): void
    {
        $next = $this->peekSignificant( $tokens, $i + 1 );

        if ( $next === NULL ) {
            $this->clearPending();
            return;
        }

        // Geschweifter Block oder alternative Syntax: Frame entsteht später
        if ( $next->text === '{' || $next->text === ':' ) return;

        // Leere Anweisung: if (…) ;
        if ( $next->text === ';' ) {
            $this->clearPending();
            return;
        }

        // Einzelanweisung ohne Klammern — gilt bis zum nächsten Semikolon
        $this->pushFrame( self::KIND_CONDITIONAL, self::FRAME_SINGLE );
        $this->clearPending();
    }

    /**
     * @param PhpToken[] $tokens
     */
    private function peekSignificant( array $tokens, int $from ): ?PhpToken
    {
        for ( $j = $from, $count = count( $tokens ); $j < $count; $j++ ) {

            if ( !$tokens[ $j ]->isIgnorable() ) return $tokens[ $j ];

        }

        return NULL;
    }

    ####################################
    # Frames verwalten
    ####################################

    public function pushFrame( string $kind, string $type ): void
    {
        // Guard und Funktionsname gehören zum anstehenden Konstrukt, nicht etwa
        // zu einer Interpolation, die zufällig dazwischen geöffnet wird.
        $own = $kind === $this->pendingKind;

        $this->frames[] = [
            'kind'       => $kind,
            'type'       => $type,
            'parenDepth' => $this->parenDepth,
            'guard'      => $own ? $this->pendingGuard : NULL,
            'name'       => $own ? $this->pendingName : NULL,
        ];
    }

    public function popFrame(): void
    {
        array_pop( $this->frames );
    }

    /**
     * Entfernt das oberste Frame der alternativen Syntax (endif, endwhile, …).
     */
    public function popAlternativeFrame(): void
    {
        for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {

            if ( $this->frames[ $i ][ 'type' ] === self::FRAME_ALTERNATIVE ) {

                array_splice( $this->frames, $i, 1 );
                return;

            }
        }
    }

    /**
     * Schließt Einzelanweisungs-Frames am Ende einer Anweisung.
     *
     * @param int|null $minParenDepth Nur Frames ab dieser Klammertiefe entfernen.
     */
    public function unwindSingleFrames( ?int $minParenDepth = NULL ): void
    {
        while ( $this->frames !== [] ) {

            $top = $this->frames[ count( $this->frames ) - 1 ];

            if ( $top[ 'type' ] !== self::FRAME_SINGLE ) break;

            if ( $minParenDepth !== NULL && $top[ 'parenDepth' ] < $minParenDepth ) break;

            array_pop( $this->frames );

        }
    }

    ####################################
    # Statement-Grenzen
    ####################################

    public function markStatementContent(): void
    {
        $this->statementHasContent = TRUE;
    }

    public function resetStatement(): void
    {
        $this->statementHasContent = FALSE;
    }

    ####################################
    # Abfragen
    ####################################

    public function isInFunction(): bool
    {
        foreach ( $this->frames as $frame ) {

            if ( $frame[ 'kind' ] === self::KIND_FUNCTION ) return TRUE;

        }

        return FALSE;
    }

    public function isInConditional(): bool
    {
        foreach ( $this->frames as $frame ) {

            if ( $frame[ 'kind' ] === self::KIND_CONDITIONAL ) return TRUE;

        }

        return FALSE;
    }

    /**
     * Steht der aktuelle Punkt unmittelbar in einem Klassenrumpf
     * (also nicht in einer Methode dieser Klasse)?
     */
    public function isInClassBody(): bool
    {
        for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {

            $kind = $this->frames[ $i ][ 'kind' ];

            if ( $kind === self::KIND_INTERPOLATION ) continue;

            return $kind === self::KIND_CLASS;

        }

        return FALSE;
    }

    /**
     * Name aus if ( ! defined( 'NAME' ) ), wenn der aktuelle Punkt unmittelbar im
     * Rumpf eines solchen if steht.
     */
    public function currentGuard(): ?string
    {
        for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {

            if ( $this->frames[ $i ][ 'kind' ] === self::KIND_INTERPOLATION ) continue;

            return $this->frames[ $i ][ 'kind' ] === self::KIND_CONDITIONAL ? $this->frames[ $i ][ 'guard' ] : NULL;

        }

        return NULL;
    }

    /**
     * Steht der aktuelle Punkt in einer Bedingung außer dem innersten Guard?
     */
    public function isInConditionalBeyondGuard(): bool
    {
        $skippedGuard = FALSE;

        for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {

            $frame = $this->frames[ $i ];

            if ( $frame[ 'kind' ] !== self::KIND_CONDITIONAL ) continue;

            if ( !$skippedGuard && $frame[ 'guard' ] !== NULL && $i === $this->innermostIndex() ) {
                $skippedGuard = TRUE;
                continue;
            }

            return TRUE;

        }

        return FALSE;
    }

    /**
     * Name der äußersten Funktion, wenn sie eine benannte Funktion auf oberster
     * Ebene ist. NULL bei Methoden, Closures und außerhalb von Funktionen.
     */
    public function currentFunctionName(): ?string
    {
        foreach ( $this->frames as $frame ) {

            if ( $frame[ 'kind' ] === self::KIND_FUNCTION ) return $frame[ 'name' ];

        }

        return NULL;
    }

    private function innermostIndex(): int
    {
        for ( $i = count( $this->frames ) - 1; $i >= 0; $i-- ) {

            if ( $this->frames[ $i ][ 'kind' ] !== self::KIND_INTERPOLATION ) return $i;

        }

        return -1;
    }

    public function currentNamespace(): ?string
    {
        return $this->namespaces === [] ? NULL : $this->namespaces[ count( $this->namespaces ) - 1 ];
    }

    public function getDepth(): int
    {
        return count( $this->frames );
    }
}
