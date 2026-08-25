<?php

namespace General\Analysis;

/**
 * Beschreibt, in welchem syntaktischen Kontext ein include/require steht.
 *
 * Der Kontext entscheidet darüber, ob ein Include überhaupt eingebettet werden darf.
 * Ein Include in einer Funktion hat einen anderen Variablen-Scope, ein bedingtes
 * Include wird beim Einbetten unbedingt ausgeführt, und ein Include in Wert-Position
 * liefert einen Rückgabewert, der beim Einbetten verloren ginge.
 */
class IncludeContext
{
    private bool $inFunction;
    private bool $inConditional;
    private bool $inValuePosition;
    private bool $inClass;
    private ?string $namespace;

    public function __construct(
        bool    $inFunction = FALSE,
        bool    $inConditional = FALSE,
        bool    $inValuePosition = FALSE,
        bool    $inClass = FALSE,
        ?string $namespace = NULL
    ) {
        $this->inFunction      = $inFunction;
        $this->inConditional   = $inConditional;
        $this->inValuePosition = $inValuePosition;
        $this->inClass         = $inClass;
        $this->namespace       = $namespace;
    }

    /**
     * Steht das Include auf oberster Ebene und als eigenständige Anweisung?
     *
     * Nur solche Includes kommen für eine Einbettung überhaupt in Frage.
     */
    public function isTopLevelStatement(): bool
    {
        return !$this->inFunction
            && !$this->inConditional
            && !$this->inValuePosition
            && !$this->inClass;
    }

    /**
     * Liefert die Gründe, warum der Kontext eine Einbettung verhindert.
     *
     * @return string[]
     */
    public function getBlockingReasons(): array
    {
        $reasons = [];

        if ( $this->inFunction )      $reasons[] = 'Include steht innerhalb einer Funktion, Methode oder Closure.';
        if ( $this->inConditional )   $reasons[] = 'Include steht in einem bedingten Kontext (if/Schleife/try/switch).';
        if ( $this->inValuePosition ) $reasons[] = 'Include wird als Wert verwendet (z.B. Zuweisung oder Argument).';
        if ( $this->inClass )         $reasons[] = 'Include steht direkt im Klassenrumpf.';

        return $reasons;
    }

    ####################################
    # Getter
    ####################################

    public function isInFunction(): bool
    {
        return $this->inFunction;
    }

    public function isInConditional(): bool
    {
        return $this->inConditional;
    }

    public function isInValuePosition(): bool
    {
        return $this->inValuePosition;
    }

    public function isInClass(): bool
    {
        return $this->inClass;
    }

    public function getNamespace(): ?string
    {
        return $this->namespace;
    }
}
