<?php

namespace General\Compile;

use General\Analysis\IncludeGraph;
use General\Analysis\InlineSafetyChecker;
use General\Analysis\TokenScanner;

/**
 * Setzt eine Datei mitsamt ihrer sicher einbettbaren Includes zusammen.
 *
 * Zwei Unterschiede zum bisherigen Vorgehen:
 *
 *  1. Es wird nur eingebettet, was der InlineSafetyChecker freigibt. Alles andere
 *     bleibt als include/require stehen und funktioniert wie zuvor.
 *
 *  2. PHP-Tags werden nicht mehr entfernt, sondern der umgebende PHP-Block wird
 *     sauber geschlossen und danach wieder geöffnet. Damit sind Dateien, die HTML
 *     und PHP mischen, kein Sonderfall mehr — genau daran ist die frühere Version
 *     gescheitert.
 */
class Compiler
{
    private TokenScanner $scanner;

    public function __construct( ?TokenScanner $scanner = NULL )
    {
        $this->scanner = $scanner ?? new TokenScanner();
    }

    /**
     * Kompiliert eine Einstiegsdatei.
     */
    public function compile( string $rootPath ): CompileResult
    {
        $graph   = ( new IncludeGraph( $this->scanner ) )->build( $rootPath );
        $checker = new InlineSafetyChecker( $graph );

        $result = new CompileResult( $graph->getRootPath() );

        $content = $this->render( $graph->getRootPath(), $graph, $checker, $result );

        $result->setContent( $content );

        return $result;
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

        $source = file_get_contents( $path );

        if ( $source === FALSE ) return '';

        $result->addDependency( $path );

        $facts = $graph->getFacts( $path );

        if ( $facts === NULL ) return $source;

        $includes = $facts->getIncludes();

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
