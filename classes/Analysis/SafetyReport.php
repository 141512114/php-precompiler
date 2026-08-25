<?php

namespace General\Analysis;

/**
 * Das Ergebnis der Sicherheitsprüfung für ein einzelnes Include.
 *
 * Wichtig für die Einordnung: Ein Include, das nicht eingebettet wird, ist kein
 * Fehler. Es ist eine Entscheidung. Der Precompiler lässt das include-Statement
 * dann einfach stehen, und es funktioniert zur Laufzeit exakt wie vorher.
 *
 * Deshalb unterscheidet der Bericht zwei Arten von Gründen:
 *
 *   - Blocker  — der Normalfall. "Steht in einer Funktion", "Zieldatei hat ein
 *                return auf oberster Ebene". Alles in Ordnung, nur eben nicht
 *                einbettbar. Rechtfertigt keine Warnung an den Entwickler.
 *
 *   - Probleme — hier stimmt tatsächlich etwas nicht: die Zieldatei fehlt, ist
 *                unlesbar, oder der Include-Graph hat einen Zyklus. Das sollte
 *                jemand ansehen, unabhängig vom Precompiler.
 *
 * Beide verhindern die Einbettung. Nur die zweite Art ist eine Meldung wert.
 */
class SafetyReport
{
    /** @var string[] */
    private array $blockers;

    /** @var string[] */
    private array $warnings;

    /** @var string[] */
    private array $problems;

    private ?string $resolvedTarget;

    /**
     * @param string[]    $blockers Gründe, die eine Einbettung ausschließen (Normalfall).
     * @param string[]    $warnings Hinweise, die nichts verhindern.
     * @param string|null $resolvedTarget
     * @param string[]    $problems Gründe, die auf einen tatsächlichen Missstand hindeuten.
     */
    public function __construct(
        array   $blockers = [],
        array   $warnings = [],
        ?string $resolvedTarget = NULL,
        array   $problems = []
    ) {
        $this->blockers       = $blockers;
        $this->warnings       = $warnings;
        $this->problems       = $problems;
        $this->resolvedTarget = $resolvedTarget;
    }

    /**
     * Darf dieses Include eingebettet werden?
     *
     * Der Grundsatz lautet: im Zweifel nein. Ein leeres Blocker- *und*
     * Problem-Array ist die einzige Bedingung für ein Ja.
     */
    public function isSafe(): bool
    {
        return $this->blockers === [] && $this->problems === [];
    }

    /**
     * Deutet etwas in diesem Bericht auf einen tatsächlichen Missstand hin?
     *
     * Nur dann lohnt es sich, den Entwickler darauf aufmerksam zu machen.
     */
    public function hasProblems(): bool
    {
        return $this->problems !== [];
    }

    /** @return string[] */
    public function getBlockers(): array
    {
        return $this->blockers;
    }

    /** @return string[] */
    public function getProblems(): array
    {
        return $this->problems;
    }

    /**
     * Alle Gründe, die gegen eine Einbettung sprechen — Probleme zuerst.
     *
     * @return string[]
     */
    public function getReasons(): array
    {
        return array_merge( $this->problems, $this->blockers );
    }

    /** @return string[] */
    public function getWarnings(): array
    {
        return $this->warnings;
    }

    public function getResolvedTarget(): ?string
    {
        return $this->resolvedTarget;
    }

    public function __toString(): string
    {
        if ( $this->isSafe() ) {
            return 'einbettbar' . ( $this->warnings === [] ? '' : ' (mit Hinweisen)' );
        }

        return ( $this->hasProblems() ? 'Problem: ' : 'belassen: ' )
            . implode( ' ', $this->getReasons() );
    }
}
