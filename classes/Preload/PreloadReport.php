<?php

namespace General\Preload;

/**
 * Ergebnis eines Generatorlaufs: was vorgeladen wird und was nicht, und warum.
 */
final class PreloadReport
{
    /**
     * @param string[]              $preloaded   Dateien in der fertigen Preload-Datei.
     * @param array<string, string> $excluded    Datei => Grund (Fatal-Meldung).
     * @param string[]              $missing     Aufgezeichnete, aber nicht mehr vorhandene Dateien.
     * @param array<string, string> $unlinked    Klasse => Grund, aus dem letzten erfolgreichen Probestart.
     * @param array<string, string> $added       Datei => Klasse, für die sie über den Bootstrap nachgetragen wurde.
     * @param string[]              $recordedFiles Aufgezeichnete Dateien, Grundlage der Quote.
     */
    public function __construct(
        private readonly int $recorded,
        private readonly array $preloaded,
        private readonly array $excluded,
        private readonly array $missing,
        private readonly array $unlinked,
        private readonly int $requests,
        private readonly int $brokenLines,
        private readonly int $probeRuns,
        private readonly array $added = [],
        private readonly array $recordedFiles = []
    ) {}

    /** Anzahl aufgezeichneter (vorhandener) Dateien. */
    public function recorded(): int
    {
        return $this->recorded;
    }

    /** @return string[] */
    public function preloaded(): array
    {
        return $this->preloaded;
    }

    /** @return array<string, string> */
    public function excluded(): array
    {
        return $this->excluded;
    }

    /** @return string[] */
    public function missing(): array
    {
        return $this->missing;
    }

    /** @return array<string, string> */
    public function unlinked(): array
    {
        return $this->unlinked;
    }

    /** @return array<string, string> */
    public function added(): array
    {
        return $this->added;
    }

    public function requests(): int
    {
        return $this->requests;
    }

    public function brokenLines(): int
    {
        return $this->brokenLines;
    }

    public function probeRuns(): int
    {
        return $this->probeRuns;
    }

    /** Anteil der aufgezeichneten Dateien, die vorgeladen werden (nachgetragene zählen nicht), 0.0 ohne Aufzeichnung. */
    public function ratio(): float
    {
        return $this->recorded === 0 ? 0.0 : count( array_intersect( $this->preloaded, $this->recordedFiles ) ) / $this->recorded;
    }

    /** @return array<string, mixed> Alle Felder für JSON. */
    public function toArray(): array
    {
        return [
            'recorded'    => $this->recorded,
            'preloaded'   => $this->preloaded,
            'excluded'    => $this->excluded,
            'missing'     => $this->missing,
            'unlinked'    => $this->unlinked,
            'requests'    => $this->requests,
            'brokenLines' => $this->brokenLines,
            'probeRuns'   => $this->probeRuns,
            'added'       => $this->added,
            'ratio'       => $this->ratio(),
        ];
    }
}
