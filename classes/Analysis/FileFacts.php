<?php

namespace General\Analysis;

use General\File\Include\FileInclude;

/**
 * Das Ergebnis einer vollständigen Token-Analyse einer PHP-Datei.
 *
 * Enthält alles, was für die Entscheidung „darf diese Datei eingebettet werden?"
 * nötig ist — ohne die Datei jemals auszuführen.
 */
class FileFacts
{
    private string $path;

    /** @var FileInclude[] */
    private array $includes;

    private bool $hasTopLevelReturn;
    private bool $usesMagicPathConstants;
    private bool $hasDeclare;
    private bool $hasInlineHtml;
    private bool $endsInsidePhp;
    private bool $hasHaltCompiler;
    private bool $hasUseImports;
    private bool $hasLabels;

    /** @var string[] */
    private array $namespaces;

    /** @var string[] Voll qualifizierte Namen deklarierter Klassen/Funktionen/Konstanten. */
    private array $declaredSymbols;

    /** @var list<FileInclude|ConstantDefinition> */
    private array $events;

    /** @var array<string, list<FileInclude|ConstantDefinition>> */
    private array $functionEvents;

    /** @var list<FileInclude|ConstantDefinition> */
    private array $orphanFunctionEvents;

    /**
     * @param FileInclude[] $includes
     * @param string[]      $namespaces
     * @param string[]      $declaredSymbols
     * @param list<FileInclude|ConstantDefinition>                $events
     * @param array<string, list<FileInclude|ConstantDefinition>> $functionEvents
     * @param list<FileInclude|ConstantDefinition>                $orphanFunctionEvents
     */
    public function __construct(
        string $path,
        array  $includes,
        bool   $hasTopLevelReturn,
        bool   $usesMagicPathConstants,
        bool   $hasDeclare,
        bool   $hasInlineHtml,
        bool   $endsInsidePhp,
        array  $namespaces,
        array  $declaredSymbols,
        bool   $hasHaltCompiler = FALSE,
        array  $events = [],
        array  $functionEvents = [],
        array  $orphanFunctionEvents = [],
        bool   $hasUseImports = FALSE,
        bool   $hasLabels = FALSE
    ) {
        $this->hasUseImports        = $hasUseImports;
        $this->hasLabels            = $hasLabels;
        $this->events               = $events;
        $this->functionEvents       = $functionEvents;
        $this->orphanFunctionEvents = $orphanFunctionEvents;
        $this->hasHaltCompiler = $hasHaltCompiler;
        $this->path                   = $path;
        $this->includes               = $includes;
        $this->hasTopLevelReturn      = $hasTopLevelReturn;
        $this->usesMagicPathConstants = $usesMagicPathConstants;
        $this->hasDeclare             = $hasDeclare;
        $this->hasInlineHtml          = $hasInlineHtml;
        $this->endsInsidePhp          = $endsInsidePhp;
        $this->namespaces             = $namespaces;
        $this->declaredSymbols        = $declaredSymbols;
    }

    ####################################
    # Getter
    ####################################

    public function getPath(): string
    {
        return $this->path;
    }

    /** @return FileInclude[] */
    public function getIncludes(): array
    {
        return $this->includes;
    }

    /**
     * Includes und Konstanten-Definitionen außerhalb von Funktions-, Methoden-
     * und Closure-Rümpfen, in der Reihenfolge des Quelltexts. Das ist die
     * Reihenfolge, in der PHP sie beim Einbinden der Datei ausführt.
     *
     * @return list<FileInclude|ConstantDefinition>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    /**
     * Ereignisse in Rümpfen benannter Funktionen auf oberster Ebene.
     *
     * @return array<string, list<FileInclude|ConstantDefinition>> Funktionsname (klein, vollqualifiziert) => Ereignisse
     */
    public function getFunctionEvents(): array
    {
        return $this->functionEvents;
    }

    /**
     * Ereignisse in Methoden und Closures.
     *
     * @return list<FileInclude|ConstantDefinition>
     */
    public function getOrphanFunctionEvents(): array
    {
        return $this->orphanFunctionEvents;
    }

    /**
     * Alle Ereignisse in irgendeinem Funktionsrumpf.
     *
     * @return list<FileInclude|ConstantDefinition>
     */
    public function getAllFunctionEvents(): array
    {
        $all = $this->orphanFunctionEvents;

        foreach ( $this->functionEvents as $events ) {
            array_push( $all, ...$events );
        }

        return $all;
    }

    /**
     * Enthält die Datei ein return auf oberster Ebene?
     *
     * Solche Dateien liefern einen Wert an den include-Ausdruck zurück und dürfen
     * niemals eingebettet werden — das return würde sonst die umgebende Funktion
     * verlassen oder das Skript beenden.
     */
    public function hasTopLevelReturn(): bool
    {
        return $this->hasTopLevelReturn;
    }

    /**
     * Nutzt die Datei __DIR__, __FILE__ oder __LINE__?
     *
     * Nach dem Einbetten würden diese auf die Zieldatei statt auf die
     * Ursprungsdatei zeigen.
     */
    public function usesMagicPathConstants(): bool
    {
        return $this->usesMagicPathConstants;
    }

    /**
     * Enthält die Datei ein declare()? (z.B. strict_types)
     *
     * declare(strict_types=1) gilt pro Datei und muss die erste Anweisung sein —
     * beim Einbetten ist beides nicht mehr gegeben.
     */
    public function hasDeclare(): bool
    {
        return $this->hasDeclare;
    }

    /**
     * Enthält die Datei Text außerhalb von PHP-Tags?
     */
    public function hasInlineHtml(): bool
    {
        return $this->hasInlineHtml;
    }

    /**
     * Endet die Datei innerhalb eines offenen PHP-Blocks (also ohne "?>")?
     */
    public function endsInsidePhp(): bool
    {
        return $this->endsInsidePhp;
    }

    /**
     * Enthält die Datei ein __halt_compiler()?
     *
     * Das beendet die Kompilierung der Datei, in der es steht. Beim Einbetten
     * würde es alles abschneiden, was in der einbettenden Datei danach folgt —
     * die Datei darf deshalb niemals eingebettet werden.
     */
    public function hasHaltCompiler(): bool
    {
        return $this->hasHaltCompiler;
    }

    /** Importiert die Datei Namen per use auf oberster Ebene? */
    public function hasUseImports(): bool
    {
        return $this->hasUseImports;
    }

    /** Enthält die Datei eine Sprungmarke (Ziel eines goto)? */
    public function hasLabels(): bool
    {
        return $this->hasLabels;
    }

    /** @return string[] */
    public function getNamespaces(): array
    {
        return $this->namespaces;
    }

    /** @return string[] */
    public function getDeclaredSymbols(): array
    {
        return $this->declaredSymbols;
    }
}
