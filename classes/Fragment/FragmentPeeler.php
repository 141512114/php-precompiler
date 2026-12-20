<?php

namespace General\Fragment;

use General\Analysis\IncludeGraph;

/**
 * Schälen (Spec Fragment-Analyse am WordPress-Korpus, §5.3): Regel C für eine
 * Datei wiederholen und jede gemeldete Funktion als rein annehmen, bis die
 * Datei besteht oder an etwas anderem als einer Funktion scheitert.
 *
 * Ergebnis: die Funktionen bis zum letzten Hindernis und das Hindernis selbst.
 * Vollständig ist die Funktionsmenge nur, wenn die Datei besteht.
 */
final class FragmentPeeler
{
    /** Schutz vor einer Analyse, die dieselbe Funktion immer wieder meldet. */
    private const MAX_ROUNDS = 500;

    /**
     * @return array{passed: bool, functions: list<string>, obstacle: ?FragmentReason}
     */
    public static function peel( IncludeGraph $graph, string $path, bool $assumeInputs = FALSE ): array
    {
        $functions = [];

        for ( $round = 0; $round < self::MAX_ROUNDS; $round++ ) {

            $verdict = ( new FragmentAnalyzer( $graph, $functions, $assumeInputs ) )->analyzeFile( $path );
            $reason  = $verdict->getReason();

            if ( $reason === NULL ) return [ 'passed' => TRUE, 'functions' => $functions, 'obstacle' => NULL ];

            if ( $reason->getCategory() !== FragmentReason::FUNKTION || in_array( $reason->getDetail(), $functions, TRUE ) ) {
                return [ 'passed' => FALSE, 'functions' => $functions, 'obstacle' => $reason ];
            }

            $forbidden = FragmentAnalyzer::forbiddenReason( $reason->getDetail() );

            if ( $forbidden !== NULL ) return [ 'passed' => FALSE, 'functions' => $functions, 'obstacle' => $forbidden ];

            $functions[] = $reason->getDetail();

        }

        return [ 'passed' => FALSE, 'functions' => $functions, 'obstacle' => new FragmentReason( FragmentReason::KONSTRUKT, 'schälen' ) ];
    }
}
