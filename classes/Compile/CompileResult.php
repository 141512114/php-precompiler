<?php

namespace General\Compile;

use General\Analysis\SafetyReport;
use General\File\Include\FileInclude;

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

    /**
     * Enthält das Ergebnis eingebackene absolute Pfade?
     */
    private bool $boundToPath = FALSE;

    public function __construct( string $rootPath )
    {
        $this->rootPath = $rootPath;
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
        $this->content = $content;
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
     * Nutzt den Linter von PHP selbst. Das ersetzt keinen Differential-Test,
     * fängt aber die gröbsten Fehler ab, bevor irgendetwas ausgeliefert wird.
     */
    public function isSyntacticallyValid(): bool
    {
        $tmp = tempnam( sys_get_temp_dir(), 'phppc_' );

        if ( $tmp === FALSE ) return FALSE;

        file_put_contents( $tmp, $this->content );

        $output = [];
        $status = 0;

        exec( escapeshellcmd( PHP_BINARY ) . ' -l ' . escapeshellarg( $tmp ) . ' 2>&1', $output, $status );

        unlink( $tmp );

        return $status === 0;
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
}
