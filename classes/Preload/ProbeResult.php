<?php

namespace General\Preload;

/**
 * Ergebnis eines Probestarts der Preload-Datei (nur lesend).
 */
final class ProbeResult
{
    /**
     * @param array<string, string> $unlinked Klasse => Grund
     */
    public function __construct(
        private readonly bool $ok,
        private readonly ?string $fatalMessage = NULL,
        private readonly ?string $culprit = NULL,
        private readonly array $unlinked = [],
        private readonly string $output = ''
    ) {}

    /** Exit-Code 0. */
    public function ok(): bool
    {
        return $this->ok;
    }

    public function fatalMessage(): ?string
    {
        return $this->fatalMessage;
    }

    /** Datei der Redeclare-Meldung, genau wie PHP sie ausgibt; sonst NULL. */
    public function culprit(): ?string
    {
        return $this->culprit;
    }

    /** @return array<string, string> Klasse => Grund */
    public function unlinked(): array
    {
        return $this->unlinked;
    }

    /** Komplette Ausgabe (stdout und stderr) zum Nachlesen. */
    public function output(): string
    {
        return $this->output;
    }
}
