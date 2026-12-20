<?php

namespace General\Fragment;

/**
 * Warum ein Include kein Fragment ist: eine feste Kategorie und ein Detail.
 *
 * Die Kategorie lässt sich zählen (Paper), das Detail nennt die Stelle,
 * etwa den Namen der Variablen oder der Funktion.
 */
final class FragmentReason
{
    public const PFAD           = 'pfad';
    public const WERT           = 'wert';
    public const ONCE           = 'once';
    public const SEITE_SCOPE    = 'seite-scope';
    public const SEITE_UMGEBUNG = 'seite-umgebung';
    public const VARIABLE       = 'variable';
    public const SUPERGLOBAL    = 'superglobal';
    public const FUNKTION       = 'funktion';
    public const KONSTRUKT      = 'konstrukt';
    public const INCLUDE        = 'include';
    public const AUSSENWIRKUNG  = 'aussenwirkung';

    public function __construct(
        private readonly string $category,
        private readonly string $detail = ''
    ) {
    }

    public function getCategory(): string
    {
        return $this->category;
    }

    public function getDetail(): string
    {
        return $this->detail;
    }

    public function __toString(): string
    {
        return $this->detail === '' ? $this->category : $this->category . ': ' . $this->detail;
    }
}
