<?php

namespace General\Compile;

use General\Analysis\SafetyReport;
use General\File\Include\FileInclude;
use General\Fragment\FragmentVerdict;

/**
 * Ergebnis eines Kompilierlaufs.
 *
 * Neben dem erzeugten Inhalt wird protokolliert, was eingebettet wurde und was
 * nicht — samt Begründung. Das Protokoll ist kein Debug-Beiwerk: Ohne es lässt
 * sich nicht beurteilen, ob eine Kompilierung überhaupt etwas gebracht hat.
 */
class CompileResult
{
    private string $rootPath;

    private string $content = '';

    /** @var string[] Alle Dateien, aus denen das Ergebnis besteht. */
    private array $dependencies = [];

    /** @var array<int, array{file: string, include: FileInclude, report: SafetyReport}> */
    private array $inlined = [];

    /** @var array<int, array{file: string, include: FileInclude, report: SafetyReport}> */
    private array $skipped = [];

    /** @var list<array{file: string, include: FileInclude, verdict: FragmentVerdict}> */
    private array $fragments = [];

    /**
     * Enthält das Ergebnis eingebackene absolute Pfade?
     */
    private bool $boundToPath = FALSE;

    private CompileStatus $status = CompileStatus::UNCHANGED;

    private ?bool $validity = NULL;

    private ?string $parseError = NULL;

    private ?string $failureReason = NULL;

    public function __construct( string $rootPath )
    {
        $this->rootPath = $rootPath;
    }

    /**
     * Wie der Lauf ausgegangen ist.
     */
    public function getStatus(): CompileStatus
    {
        return $this->status;
    }

    /**
     * Darf das Ergebnis gecacht werden?
     *
     * Immer — siehe CompileStatus. Auch ein Rückfall auf die Quelle gehört in
     * den Cache, sonst wird bei jedem Request vergeblich neu kompiliert.
     */
    public function isCacheable(): bool
    {
        return $this->status->isCacheable();
    }

    /**
     * Warum musste zurückgefallen werden? NULL, wenn alles glatt lief.
     */
    public function getFailureReason(): ?string
    {
        return $this->failureReason;
    }

    public function setBoundToPath( bool $boundToPath ): void
    {
        $this->boundToPath = $boundToPath;
    }

    /**
     * Ist das Ergebnis an den Ort gebunden, an dem es entstanden ist?
     *
     * TRUE, sobald magische Konstanten zu Literalen aufgelöst wurden. Das
     * Kompilat darf dann nicht an eine andere Stelle im Dateisystem kopiert
     * werden — es muss dort neu erzeugt werden. Der Cache-Schlüssel enthält
     * den absoluten Pfad der Wurzeldatei und erzwingt das von selbst.
     */
    public function isBoundToPath(): bool
    {
        return $this->boundToPath;
    }

    public function setContent( string $content ): void
    {
        $this->content  = $content;
        $this->validity = NULL;

        $this->status = $this->inlined === [] && $this->fragments === []
            ? CompileStatus::UNCHANGED
            : CompileStatus::COMPILED;
    }

    public function addDependency( string $path ): void
    {
        if ( !in_array( $path, $this->dependencies, TRUE ) ) $this->dependencies[] = $path;
    }

    public function addInlined( string $file, FileInclude $include, SafetyReport $report ): void
    {
        $this->inlined[] = [ 'file' => $file, 'include' => $include, 'report' => $report ];
    }

    public function addSkipped( string $file, FileInclude $include, SafetyReport $report ): void
    {
        $this->skipped[] = [ 'file' => $file, 'include' => $include, 'report' => $report ];
    }

    /**
     * Ein Include, der durch einen Aufruf des Fragment-Caches ersetzt wurde.
     *
     * Der Ersatz enthält absolute Pfade (Zieldatei, Laufzeitklasse, Cache-Verzeichnis),
     * das Kompilat ist damit an seinen Ort gebunden.
     */
    public function addFragment( string $file, FileInclude $include, FragmentVerdict $verdict ): void
    {
        $this->fragments[] = [ 'file' => $file, 'include' => $include, 'verdict' => $verdict ];

        $this->setBoundToPath( TRUE );

        foreach ( $verdict->getFiles() as $path ) $this->addDependency( $path );
    }

    /**
     * Erzeugt ein Manifest für die Cache-Invalidierung.
     *
     * Enthält jede beteiligte Datei mit ihrem Inhalts-Hash. Erst wenn *alle*
     * Einträge unverändert sind, darf ein Cache-Eintrag als gültig gelten —
     * eine reine mtime-Prüfung der Wurzeldatei reicht dafür nicht aus.
     *
     * @return array<string, string>
     */
    public function buildManifest(): array
    {
        $manifest = [];

        foreach ( $this->dependencies as $path ) {

            $hash = @md5_file( $path );

            if ( $hash !== FALSE ) $manifest[ $path ] = $hash;

        }

        return $manifest;
    }

    /**
     * Ist der erzeugte Inhalt syntaktisch gültiges PHP?
     *
     * Geprüft wird in-process über den Tokenizer mit TOKEN_PARSE: PHP führt
     * dabei einen vollständigen Parse durch und wirft bei Fehlern einen
     * ParseError — ohne den Code auszuführen.
     *
     * Früher lief hier "php -l" in einem Unterprozess. Das kostet pro Aufruf
     * einen kompletten Interpreterstart, und diese Prüfung kann im Request-Pfad
     * landen. Die Abdeckung ist dieselbe: beide parsen nur, keiner von beiden
     * erkennt etwa doppelte Deklarationen.
     */
    public function isSyntacticallyValid(): bool
    {
        return $this->validity ??= self::parses( $this->content, $this->parseError );
    }

    /**
     * Die Meldung des Parsers, falls der Inhalt nicht gültig ist.
     */
    public function getParseError(): ?string
    {
        $this->isSyntacticallyValid();

        return $this->parseError;
    }

    /**
     * Prüft, ob ein Quelltext parsebar ist, ohne ihn auszuführen.
     *
     * @param string|null $error Wird mit der Fehlermeldung befüllt.
     */
    public static function parses( string $source, ?string &$error = NULL ): bool
    {
        $error = NULL;

        try {

            \PhpToken::tokenize( $source, TOKEN_PARSE );

            return TRUE;

        } catch ( \CompileError $e ) {

            // ParseError ist eine Unterklasse von CompileError
            $error = $e->getMessage() . ' (Zeile ' . $e->getLine() . ')';

            return FALSE;

        }
    }

    /**
     * Ersetzt den Inhalt durch eine unveränderte Fassung der Quelldatei.
     *
     * Wird aufgerufen, wenn das Kompilat nicht parsebar ist. Der Precompiler
     * darf eine Seite niemals kaputt machen — im schlimmsten Fall ist er ein
     * No-op. Genauso wichtig: das Ergebnis bleibt cachebar, sonst würde bei
     * jedem Request erneut vergeblich kompiliert.
     */
    public function fallBackToSource( string $source, string $reason ): void
    {
        $this->failureReason = $reason;
        $this->content       = $source;
        $this->validity      = NULL;
        $this->parseError    = NULL;

        $this->status = $this->isSyntacticallyValid()
            ? CompileStatus::FALLBACK
            : CompileStatus::SOURCE_INVALID;

        // Was eingebettet worden wäre, gilt jetzt als belassen
        $this->skipped = array_merge( $this->skipped, $this->inlined );
        $this->inlined = [];

        // Die Quelle enthält keine Aufrufe des Fragment-Caches
        $this->fragments = [];
    }

    ####################################
    # Getter
    ####################################

    public function getRootPath(): string
    {
        return $this->rootPath;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    /** @return string[] */
    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    /** @return array<int, array{file: string, include: FileInclude, report: SafetyReport}> */
    public function getInlined(): array
    {
        return $this->inlined;
    }

    /** @return array<int, array{file: string, include: FileInclude, report: SafetyReport}> */
    public function getSkipped(): array
    {
        return $this->skipped;
    }

    /** @return list<array{file: string, include: FileInclude, verdict: FragmentVerdict}> */
    public function getFragments(): array
    {
        return $this->fragments;
    }
}
