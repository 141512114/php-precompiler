<?php

namespace General\Analysis;

/**
 * Eine Konstanten-Definition im Quelltext: define( 'NAME', … ) oder const NAME = …;
 *
 * Der Wert ist ein Ausdruck in derselben Grammatik wie Include-Pfade. Er wird
 * erst im Graph-Durchlauf ausgewertet, mit den Konstanten, die an dieser Stelle
 * bekannt sind, und im Kontext der definierenden Datei.
 */
final class ConstantDefinition
{
    public function __construct(
        private readonly string          $name,
        private readonly ?PathExpression $value,
        private readonly int             $position,
        private readonly int             $line,
        private readonly bool            $guarded,
        private readonly bool            $conditional,
        private readonly bool            $inFunction,
        private readonly ?string         $functionName,
        private readonly ?string         $namespace
    ) {
    }

    /** Vollqualifiziert, ohne führenden Backslash. */
    public function name(): string
    {
        return $this->name;
    }

    /** NULL, wenn der Wert nicht statisch auswertbar ist. */
    public function value(): ?PathExpression
    {
        return $this->value;
    }

    /** Byte-Offset, vergleichbar mit FileInclude::getStart(). */
    public function position(): int
    {
        return $this->position;
    }

    public function line(): int
    {
        return $this->line;
    }

    /** Unter if ( ! defined( 'NAME' ) ) bzw. defined( 'NAME' ) || define( … ). */
    public function guarded(): bool
    {
        return $this->guarded;
    }

    /** In einer anderen Bedingung (if/else/switch …). */
    public function conditional(): bool
    {
        return $this->conditional;
    }

    /** Im Rumpf einer Funktion, Methode oder Closure. */
    public function inFunction(): bool
    {
        return $this->inFunction;
    }

    /** Name der umschließenden Funktion auf oberster Ebene, kleingeschrieben und vollqualifiziert. */
    public function functionName(): ?string
    {
        return $this->functionName;
    }

    /** Namensraum der Stelle, nach dem Konstanten im Wert nachgeschlagen werden. */
    public function namespace(): ?string
    {
        return $this->namespace;
    }

    /**
     * Die Art für die ConstantTable.
     */
    public function kind(): string
    {
        return match ( TRUE ) {
            $this->inFunction  => ConstantTable::KIND_FUNCTION,
            $this->guarded     => ConstantTable::KIND_GUARDED,
            $this->conditional => ConstantTable::KIND_CONDITIONAL,
            default            => ConstantTable::KIND_TOP,
        };
    }
}
