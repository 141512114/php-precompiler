<?php

namespace General\Analysis;

/**
 * Eine Auflösung eines Includes, dessen Pfad Benutzerkonstanten enthält.
 *
 * „Sicher“ heißt hier: Der Wert jeder verwendeten Konstante ist eindeutig.
 * Ob der Include zur Laufzeit überhaupt ausgeführt wird, sagt weiterhin der
 * IncludeContext. Eingebettet wird ein solcher Include nie.
 */
final class ResolvedInclude
{
    /**
     * @param string|null $target    Realpath des Ziels, NULL wenn nicht auflösbar.
     * @param string[]    $reasons   Warum unsicher, leer bei sicher.
     * @param string[]    $constants Verwendete Konstanten.
     * @param string|null $path      Der zusammengesetzte Pfad vor der Dateisuche.
     */
    public function __construct(
        private readonly ?string $target,
        private readonly array   $reasons,
        private readonly array   $constants,
        private readonly ?string $path = NULL
    ) {
    }

    public function target(): ?string
    {
        return $this->target;
    }

    public function safe(): bool
    {
        return $this->reasons === [];
    }

    /** @return string[] */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /** @return string[] */
    public function constants(): array
    {
        return $this->constants;
    }

    public function path(): ?string
    {
        return $this->path;
    }
}
