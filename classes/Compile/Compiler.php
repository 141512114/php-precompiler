<?php

namespace General\Compile;

use General\Analysis\IncludeGraph;
use General\Analysis\InlineSafetyChecker;
use General\Analysis\SourceRepository;
use General\Analysis\TokenScanner;

/**
 * Setzt eine Datei mitsamt ihrer sicher einbettbaren Includes zusammen.
 *
 * Drei Unterschiede zum ursprünglichen Vorgehen:
 *
 *  1. Es wird nur eingebettet, was der InlineSafetyChecker freigibt. Alles andere
 *     bleibt als include/require stehen und funktioniert wie zuvor.
 *
 *  2. PHP-Tags werden nicht mehr entfernt, sondern der umgebende PHP-Block wird
 *     sauber geschlossen und danach wieder geöffnet. Damit sind Dateien, die HTML
 *     und PHP mischen, kein Sonderfall mehr.
 *
 *  3. __DIR__, __FILE__ und __LINE__ werden vorab zu Literalen aufgelöst, statt
 *     eine Einbettung zu verhindern. Das geschieht im SourceRepository, bevor
 *     überhaupt analysiert wird — Analyse und Ausgabe sehen deshalb denselben Text.
 */
class Compiler
{
    private SourceRepository $sources;

    private TokenScanner $scanner;

    public function __construct( ?SourceRepository $sources = NULL )
    {
        $this->sources = $sources ?? new SourceRepository();
        $this->scanner = $this->sources->getScanner();
    }

    /**
     * Variante, die keine absoluten Pfade in das Ergebnis einbackt.
     *
     * Dateien mit magischen Konstanten bleiben dann uneingebettet — dafür ist
     * das Kompilat an einen anderen Ort verschiebbar.
     */
    public static function withoutMagicConstantResolution(): self
    {
        return new self( SourceRepository::withoutMagicConstantResolution() );
    }

    /**
     * Kompiliert eine Einstiegsdatei.
     */
    public function compile( string $rootPath ): CompileResult
    {
        $graph   = ( new IncludeGraph( $this->sources ) )->build( $rootPath );
        $checker = new InlineSafetyChecker( $graph );

        $result = new CompileResult( $graph->getRootPath() );

        $result->setBoundToPath( $this->sources->resolvesMagicConstants() );

        $content = $this->render( $graph->getRootPath(), $graph, $checker, $result );

        $result->setContent( $content );

        $this->ensureUsableResult( $result, $graph );

        return $result;
    }

    /**
     * Stellt sicher, dass am Ende etwas Brauchbares herauskommt.
     *
     * Ein nicht eingebettetes Include ist eine Entscheidung, kein Fehler — der
     * Lauf geht darüber ohne Aufhebens hinweg. Wirklich schiefgehen kann nur
     * eines: dass das zusammengesetzte Ergebnis nicht mehr parsebar ist. Das
     * wäre ein Fehler im Precompiler.
     *
     * Auch dann wird nicht abgebrochen. Stattdessen fällt der Lauf auf die
     * unveränderte Quelle zurück. Der Precompiler ist damit im schlimmsten Fall
     * wirkungslos — aber nie schädlich. Und das Ergebnis bleibt cachebar, denn
     * ein nicht gecachter Fehlschlag würde bei *jedem* Request erneut versucht
     * und die Seite dauerhaft verlangsamen.
     */
    private function ensureUsableResult( CompileResult $result, IncludeGraph $graph ): void
    {
        if ( $result->isSyntacticallyValid() ) return;

        $reason = $result->getParseError() ?? 'unbekannter Parse-Fehler';

        $original = $graph->getSource( $graph->getRootPath() )?->getSource();

        // Sollte selbst die aufbereitete Quelle nicht verfügbar sein, bleibt
        // nur der rohe Dateiinhalt.
        if ( $original === NULL ) {

            $raw      = @file_get_contents( $graph->getRootPath() );
            $original = $raw === FALSE ? '' : $raw;

        }

        $result->fallBackToSource( $original, $reason );
    }

    /**
     * Rendert eine Datei und ersetzt darin alle freigegebenen Includes.
     */
    private function render(
        string              $path,
        IncludeGraph        $graph,
        InlineSafetyChecker $checker,
        CompileResult       $result
    ): string {

        $prepared = $graph->getSource( $path );

        if ( $prepared === NULL ) return '';

        // Der aufbereitete Quelltext, nicht der Dateiinhalt: Nur auf ihn passen
        // die Byte-Offsets der Includes. Hier liegt auch der Grund, warum die
        // Wurzeldatei mitbehandelt wird — das Kompilat landet an einem anderen
        // Ort, ihr __DIR__ wäre dort sonst genauso falsch.
        $source = $prepared->getSource();

        $result->addDependency( $path );

        $includes = $prepared->getFacts()->getIncludes();

        // Von hinten nach vorne ersetzen, damit die Byte-Offsets der noch
        // ausstehenden Includes gültig bleiben.
        usort( $includes, static fn( $a, $b ) => $b->getStart() <=> $a->getStart() );

        foreach ( $includes as $include ) {

            $report = $checker->check( $include );

            if ( !$report->isSafe() ) {

                $result->addSkipped( $path, $include, $report );
                continue;

            }

            $target = $report->getResolvedTarget();

            if ( $target === NULL ) continue;

            $compiledTarget = $this->render( $target, $graph, $checker, $result );

            $source = substr_replace(
                $source,
                $this->wrap( $compiledTarget, $target ),
                $include->getStart(),
                $include->getEnd() - $include->getStart()
            );

            $result->addInlined( $path, $include, $report );

        }

        return $source;
    }

    /**
     * Bettet fremden Dateiinhalt in einen laufenden PHP-Block ein.
     *
     * Ausgangslage: Wir stehen im PHP-Modus, an der Stelle des include-Statements.
     * Der einzufügende Inhalt beginnt aber — wie jede PHP-Datei — im HTML-Modus.
     *
     * Also: PHP-Block schließen, Inhalt unverändert einsetzen, PHP-Block wieder
     * öffnen. Endet der Inhalt selbst im PHP-Modus, muss er zuvor geschlossen werden.
     */
    private function wrap( string $content, string $targetPath ): string
    {
        $facts = $this->scanner->scanSource( $content, $targetPath );

        $label = basename( $targetPath );

        $prefix = "/* >>> eingebettet: $label */ ?>";
        $suffix = $facts->endsInsidePhp() ? "\n?><?php /* <<< $label */" : "<?php /* <<< $label */";

        return $prefix . $content . $suffix;
    }
}
