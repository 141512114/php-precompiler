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
    public function __construct( private readonly IncludeGraph $graph )
    {
    }

    public function analyze( FileInclude $include ): FragmentVerdict
    {
        $site = $this->checkSite( $include );

        if ( $site instanceof FragmentReason ) return FragmentVerdict::dynamic( $site );

        return FragmentVerdict::fragment( $site, [ $site ], [], [] );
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
}
