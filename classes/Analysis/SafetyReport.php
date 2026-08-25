<?php

namespace General\Analysis;

/**
 * Das Ergebnis der Sicherheitsprüfung für ein einzelnes Include.
 *
 * Ein Include gilt nur dann als einbettbar, wenn *kein einziger* Blocker vorliegt.
 * Warnungen blockieren nicht, sind aber Hinweise für den Entwickler.
 */
class SafetyReport
{
    /** @var string[] */
    private array $blockers;

    /** @var string[] */
    private array $warnings;

    private ?string $resolvedTarget;

    /**
     * @param string[] $blockers
     * @param string[] $warnings
     */
    public function __construct( array $blockers = [], array $warnings = [], ?string $resolvedTarget = NULL )
    {
        $this->blockers       = $blockers;
        $this->warnings       = $warnings;
        $this->resolvedTarget = $resolvedTarget;
    }

    /**
     * Darf dieses Include eingebettet werden?
     *
     * Der Grundsatz lautet: im Zweifel nein. Ein leeres Blocker-Array ist die
     * einzige Bedingung für ein Ja.
     */
    public function isSafe(): bool
    {
        return $this->blockers === [];
    }

    /** @return string[] */
    public function getBlockers(): array
    {
        return $this->blockers;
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

        return 'nicht einbettbar: ' . implode( ' ', $this->blockers );
    }
}
