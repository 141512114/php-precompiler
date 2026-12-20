<?php

namespace General\Analysis;

use General\File\Include\FileInclude;
use General\Preload\RecordingSet;

/**
 * Wie viel der zur Laufzeit geladenen Dateien findet die statische Analyse?
 *
 * Vergleicht die Dateien des Include-Graphen mit den aufgezeichneten Dateien
 * (Sonde aus dem Preload-Generator). Grundlage der Abdeckungszahl für das
 * zweite Paper, siehe Spec vom 29.11.2026.
 */
final class CoverageReport
{
    public const MODE_STATIC  = 'static';
    public const MODE_RUNTIME = 'runtime';

    /** Die Annahmen, unter denen die Zahlen gelten. */
    private const ASSUMPTIONS
        = [
            '„Sicher“ heißt: Der Wert ist im verfolgten Code eindeutig. Nicht modelliert sind Konstanten aus der Umgebung vor der Wurzel (auto_prepend_file, Server-Konfiguration), aus nicht verfolgten Includes (dynamische Pfade, Plugin-Schleifen, nicht gefundene Ziele) und aus define() mit dynamischem Namen; jede davon kann einen als sicher gemeldeten Wert vorher setzen.',
            'If/else-Zweige werden nacheinander mit gemeinsamer Tabelle durchlaufen: Eine im if definierte Konstante gilt im else als bekannt, und ein _once-Ziel aus dem ersten Zweig gilt im zweiten als ausgeführt. Das kann die Abdeckung über- oder unterschätzen und einen Include fälschlich als sicher melden.',
            'Was über einen Include aus einem Funktionsrumpf erreicht wird, läuft auf einer Kopie der End-Tabelle: Definitionen dort machen andere Stellen nicht mehrdeutig, und Includes darin gelten nicht als „Include in Funktion“.',
            'use const wird nicht ausgewertet; je Datei höchstens 64 Durchläufe, danach wird nicht weiter abgestiegen.',
            'Relative Pfade werden erst gegen das Arbeitsverzeichnis der Analyse, dann gegen den Ordner der einbindenden Datei gesucht. PHP nutzt dafür den include_path; das ist nicht modelliert.',
        ];

    /** @var string[] */
    private array $recordedFiles = [];

    /** @var string[] */
    private array $graphFiles = [];

    /** @var array<string, true> Über mindestens einen sicheren Weg erreichte Dateien. */
    private array $safeFiles = [];

    /** @var array<string, int> */
    private array $gapReasons = [];

    /** @var array<string, int> */
    private array $entryPoints = [];

    private string $mode = self::MODE_STATIC;

    private string $root = '';

    private function __construct()
    {
    }

    public static function build( IncludeGraph $graph, RecordingSet $set, string $mode = self::MODE_STATIC ): self
    {
        $report = new self();

        $report->mode          = $mode;
        $report->root          = dirname( $graph->getRootPath() );
        $report->recordedFiles = $set->files();
        $report->graphFiles    = $graph->getFiles();
        $report->entryPoints   = $set->uris();

        sort( $report->graphFiles );

        $report->collectSafeFiles( $graph );
        $report->collectGapReasons( $graph );

        return $report;
    }

    /**
     * Sicher erreicht ist eine Datei, wenn es von der Wurzel einen Weg gibt, der
     * nur über Includes ohne Konstanten oder über sichere Auflösungen läuft.
     */
    private function collectSafeFiles( IncludeGraph $graph ): void
    {
        $queue = [ $graph->getRootPath() ];

        while ( $queue !== [] ) {

            $path = array_pop( $queue );

            if ( isset( $this->safeFiles[ $path ] ) ) continue;

            $facts = $graph->getFacts( $path );

            if ( $facts === NULL ) continue;

            $this->safeFiles[ $path ] = TRUE;

            foreach ( $facts->getIncludes() as $include ) {

                foreach ( $this->safeTargets( $graph, $include ) as $target ) {
                    if ( !isset( $this->safeFiles[ $target ] ) ) $queue[] = $target;
                }

            }
        }
    }

    /**
     * @return string[]
     */
    private function safeTargets( IncludeGraph $graph, FileInclude $include ): array
    {
        if ( $include->getPathExpression()?->hasConstants() ) {

            $targets = [];

            foreach ( $graph->getResolutions( $include ) as $resolution ) {
                if ( $resolution->safe() && $resolution->target() !== NULL ) $targets[] = $resolution->target();
            }

            return $targets;

        }

        $target = $graph->resolveTarget( $include );

        return $target === NULL ? [] : [ $target ];
    }

    /**
     * Warum Include-Stellen im Graphen nicht aufgelöst werden konnten.
     */
    private function collectGapReasons( IncludeGraph $graph ): void
    {
        foreach ( $graph->getAllIncludes() as $includes ) {

            foreach ( $includes as $include ) {

                $expression = $include->getPathExpression();

                if ( $expression !== NULL && $expression->hasConstants() ) {

                    $resolutions = $graph->getResolutions( $include );

                    if ( $resolutions === [] ) {
                        $this->countGap( 'Konstanten-Include nicht erreicht (nicht durchlaufen)' );
                        continue;
                    }

                    foreach ( $resolutions as $resolution ) {

                        if ( $resolution->target() !== NULL ) continue;

                        foreach ( $resolution->reasons() as $reason ) {

                            if ( str_contains( $reason, 'unbekannt' ) || str_starts_with( $reason, 'Ziel nicht gefunden' ) ) {
                                $this->countGap( $reason );
                            }

                        }
                    }

                    continue;

                }

                if ( $expression === NULL || !$expression->isStatic() ) {
                    $this->countGap( 'Dynamischer Pfad: ' . ( $expression?->getReason() ?? 'unbekannt' ) );
                    continue;
                }

                if ( $graph->resolveTarget( $include ) === NULL ) {
                    $this->countGap( 'Ziel nicht gefunden: ' . $include->getPath() );
                }

            }
        }

        arsort( $this->gapReasons );
    }

    private function countGap( string $reason ): void
    {
        $this->gapReasons[ $reason ] = ( $this->gapReasons[ $reason ] ?? 0 ) + 1;
    }

    ####################################
    # Getter
    ####################################

    public function mode(): string
    {
        return $this->mode;
    }

    public function recorded(): int
    {
        return count( $this->recordedFiles );
    }

    public function graphFiles(): int
    {
        return count( $this->graphFiles );
    }

    /** @return string[] Aufgezeichnet und im Graphen. */
    public function found(): array
    {
        return array_values( array_intersect( $this->recordedFiles, $this->graphFiles ) );
    }

    public function foundSafe(): int
    {
        return count( array_filter( $this->found(), fn( string $f ) => isset( $this->safeFiles[ $f ] ) ) );
    }

    /** Gefunden, aber nur über unsichere Auflösungen erreicht. */
    public function foundUnsafe(): int
    {
        return count( $this->found() ) - $this->foundSafe();
    }

    /** @return string[] Aufgezeichnet, aber nicht im Graphen. */
    public function missing(): array
    {
        return array_values( array_diff( $this->recordedFiles, $this->graphFiles ) );
    }

    /** @return string[] Im Graphen, aber nicht aufgezeichnet. */
    public function extra(): array
    {
        return array_values( array_diff( $this->graphFiles, $this->recordedFiles ) );
    }

    public function ratio(): float
    {
        return $this->recordedFiles === [] ? 0.0 : count( $this->found() ) / count( $this->recordedFiles );
    }

    /** @return array<string, int> URI => Anzahl der Requests. */
    public function entryPoints(): array
    {
        return $this->entryPoints;
    }

    /** @return array<string, int> Grund => Zahl der Include-Stellen, häufigste zuerst. */
    public function gapReasons(): array
    {
        return $this->gapReasons;
    }

    /**
     * Fehlende Dateien nach Bereich: die ersten drei Ordner unterhalb der Wurzel.
     *
     * @return array<string, int>
     */
    public function missingByArea(): array
    {
        $areas = [];

        foreach ( $this->missing() as $file ) {

            $relative = str_starts_with( $file, $this->root . '/' ) ? substr( $file, strlen( $this->root ) + 1 ) : $file;
            $parts    = explode( '/', dirname( $relative ) );
            $area     = implode( '/', array_slice( $parts, 0, 3 ) );

            $areas[ $area ] = ( $areas[ $area ] ?? 0 ) + 1;

        }

        arsort( $areas );

        return $areas;
    }

    /** @return string[] */
    public function assumptions(): array
    {
        return self::ASSUMPTIONS;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'mode'            => $this->mode,
            'recorded'        => $this->recorded(),
            'graph_files'     => $this->graphFiles(),
            'found'           => count( $this->found() ),
            'found_safe'      => $this->foundSafe(),
            'found_unsafe'    => $this->foundUnsafe(),
            'missing'         => count( $this->missing() ),
            'extra'           => count( $this->extra() ),
            'ratio'           => round( $this->ratio(), 4 ),
            'entry_points'    => $this->entryPoints,
            'gap_reasons'     => $this->gapReasons,
            'missing_by_area' => $this->missingByArea(),
            'assumptions'     => self::ASSUMPTIONS,
            'files'           => [
                'found'   => $this->found(),
                'missing' => $this->missing(),
                'extra'   => $this->extra(),
            ],
        ];
    }
}
