<?php

namespace General\Compile;

/**
 * Wie ein Kompilierlauf ausgegangen ist.
 *
 * Entscheidend: *Kein* Zustand rechtfertigt es, das Caching auszusetzen. Selbst
 * der schlechteste Fall liefert einen Inhalt, der sich genauso verhält wie das
 * Original — und der darf und soll gecacht werden. Andernfalls würde bei jedem
 * Request erneut kompiliert, und der Precompiler machte die Seite langsamer
 * statt schneller.
 */
enum CompileStatus: string
{
    /** Es wurde mindestens ein Include eingebettet, das Ergebnis ist gültig. */
    case COMPILED = 'compiled';

    /**
     * Nichts war sicher einbettbar. Das Ergebnis entspricht der aufbereiteten
     * Quelle. Kein Fehler — der Precompiler hatte hier schlicht nichts zu tun.
     */
    case UNCHANGED = 'unchanged';

    /**
     * Das Kompilat war syntaktisch ungültig, deshalb wurde auf die unveränderte
     * Quelle zurückgefallen. Das ist ein Fehler *im Precompiler* und gehört
     * gemeldet — die Seite läuft aber weiter wie zuvor.
     */
    case FALLBACK = 'fallback';

    /**
     * Schon die Quelldatei lässt sich nicht parsen. Da ist nichts zu retten;
     * die Seite wäre auch ohne Precompiler kaputt.
     */
    case SOURCE_INVALID = 'source_invalid';

    /**
     * Darf das Ergebnis gecacht werden?
     *
     * Immer. Die Methode existiert, damit diese Zusage an einer Stelle steht
     * und nicht an jeder Aufrufstelle neu entschieden wird.
     */
    public function isCacheable(): bool
    {
        return TRUE;
    }

    /**
     * Sollte jemand darauf aufmerksam gemacht werden?
     */
    public function needsAttention(): bool
    {
        return $this === self::FALLBACK || $this === self::SOURCE_INVALID;
    }

    public function describe(): string
    {
        return match ( $this ) {
            self::COMPILED       => 'kompiliert',
            self::UNCHANGED      => 'unverändert (nichts sicher einbettbar)',
            self::FALLBACK       => 'Rückfall auf die Quelle (Kompilat war ungültig)',
            self::SOURCE_INVALID => 'Quelldatei ist selbst nicht parsebar',
        };
    }
}
