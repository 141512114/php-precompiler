<?php

namespace General\File\Include;

use General\Analysis\IncludeContext;
use General\Analysis\PathExpression;

/**
 * Ein einzelnes include/require-Statement mit allem, was der Scanner darüber weiß.
 */
class FileInclude
{
    private IncludeType $includeType;

    private ?string $fullMatch = NULL;

    private ?string $path;

    private ?string $ownerPath = NULL;

    private ?PathExpression $pathExpression = NULL;

    private ?IncludeContext $context = NULL;

    private int $start      = 0;
    private int $end        = 0;
    private int $lineNumber = 0;

    public function __construct( IncludeType|string $type = IncludeType::INCLUDE, ?string $path = NULL )
    {
        $this->setIncludeType( $type );
        $this->path = $path;
    }

    /**
     * Ist der Pfad dieses Includes zur Compile-Zeit bekannt?
     */
    public function hasStaticPath(): bool
    {
        return $this->pathExpression !== NULL && $this->pathExpression->isStatic();
    }

    /**
     * Hat dieses Include *_once-Semantik?
     */
    public function isOnce(): bool
    {
        return $this->includeType === IncludeType::REQUIRE_ONCE
               || $this->includeType === IncludeType::INCLUDE_ONCE;
    }

    ####################################
    # Setter
    ####################################

    public function setIncludeType( IncludeType|string $type ): self
    {
        if ( is_string( $type ) ) {
            $type = IncludeType::tryFrom( $type ) ?? IncludeType::INCLUDE;
        }

        $this->includeType = $type;
        return $this;
    }

    public function setPath( ?string $path ): self
    {
        $this->path = $path;
        return $this;
    }

    public function setFullMatch( ?string $fullMatch ): self
    {
        $this->fullMatch = $fullMatch;
        return $this;
    }

    public function setOwnerPath( ?string $ownerPath ): self
    {
        $this->ownerPath = $ownerPath;
        return $this;
    }

    public function setPathExpression( ?PathExpression $expression ): self
    {
        $this->pathExpression = $expression;
        return $this;
    }

    public function setContext( ?IncludeContext $context ): self
    {
        $this->context = $context;
        return $this;
    }

    public function setStart( int $start ): self
    {
        $this->start = $start;
        return $this;
    }

    public function setEnd( int $end ): self
    {
        $this->end = $end;
        return $this;
    }

    public function setLineNumber( int $lineNumber ): self
    {
        $this->lineNumber = $lineNumber;
        return $this;
    }

    ####################################
    # Getter
    ####################################

    public function getIncludeType(): IncludeType
    {
        return $this->includeType;
    }

    public function getFullMatch(): ?string
    {
        return $this->fullMatch;
    }

    /**
     * Der aufgelöste Pfad — nur gesetzt, wenn er statisch auswertbar war.
     */
    public function getPath(): ?string
    {
        return $this->path;
    }

    public function getOwnerPath(): ?string
    {
        return $this->ownerPath;
    }

    public function getPathExpression(): ?PathExpression
    {
        return $this->pathExpression;
    }

    public function getContext(): ?IncludeContext
    {
        return $this->context;
    }

    public function getStart(): int
    {
        return $this->start;
    }

    public function getEnd(): int
    {
        return $this->end;
    }

    public function getLineNumber(): int
    {
        return $this->lineNumber;
    }
}
