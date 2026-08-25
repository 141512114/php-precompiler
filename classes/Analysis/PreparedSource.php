<?php

namespace General\Analysis;

/**
 * Eine Datei in der Form, in der Analyse und Compiler sie beide sehen.
 *
 * Der Punkt dieser Klasse ist, dass es nur *eine* Repräsentation gibt. Würden
 * Analyse und Compiler jeweils selbst die Datei lesen und aufbereiten, könnten
 * ihre Byte-Offsets auseinanderlaufen — und Offsets sind genau das, woran der
 * Compiler die Include-Statements ersetzt. Ein Auseinanderlaufen wäre kein
 * sichtbarer Fehler, sondern stillschweigend zerschnittener Code.
 */
class PreparedSource
{
    private string $path;

    private string $source;

    private FileFacts $facts;

    private int $resolvedConstants;

    public function __construct( string $path, string $source, FileFacts $facts, int $resolvedConstants = 0 )
    {
        $this->path              = $path;
        $this->source            = $source;
        $this->facts             = $facts;
        $this->resolvedConstants = $resolvedConstants;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    /**
     * Der aufbereitete Quelltext — die Grundlage sowohl der Analyse als auch
     * der Ausgabe. Die Offsets in getFacts() beziehen sich auf genau diesen Text.
     */
    public function getSource(): string
    {
        return $this->source;
    }

    public function getFacts(): FileFacts
    {
        return $this->facts;
    }

    /**
     * Wie viele magische Konstanten wurden beim Aufbereiten aufgelöst?
     */
    public function getResolvedConstants(): int
    {
        return $this->resolvedConstants;
    }

    public function hasResolvedConstants(): bool
    {
        return $this->resolvedConstants > 0;
    }
}
