<?php

namespace General\Compile;

use General\Analysis\IncludeGraph;
use General\Analysis\InlineSafetyChecker;
use General\Analysis\SourceRepository;
use General\Analysis\TokenScanner;
use General\File\Include\FileInclude;
use General\Fragment\FragmentAnalyzer;
use General\Fragment\FragmentCache;
use General\Fragment\FragmentVerdict;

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

    /** Cache-Verzeichnis des Fragment-Caches, NULL ohne Fragmente. */
    private ?string $fragmentDir = NULL;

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
     * Variante, die cachebare Includes durch Aufrufe des Fragment-Caches ersetzt.
     *
     * @param string $cacheDir Absolutes Verzeichnis, in dem die Fragmente zur Laufzeit liegen.
     */
    public function withFragments( string $cacheDir ): self
    {
        $copy = clone $this;

        $copy->fragmentDir = $cacheDir;

        return $copy;
    }

    /**
     * Kompiliert eine Einstiegsdatei.
     */
    public function compile( string $rootPath ): CompileResult
    {
        $graph    = ( new IncludeGraph( $this->sources ) )->build( $rootPath );
        $checker  = new InlineSafetyChecker( $graph );
        $analyzer = $this->fragmentDir === NULL ? NULL : new FragmentAnalyzer( $graph );

        $result = new CompileResult( $graph->getRootPath() );

        $result->setBoundToPath( $this->sources->resolvesMagicConstants() );

        $content = $this->render( $graph->getRootPath(), $graph, $checker, $analyzer, $result );

        $result->setContent( $content );

        // Ob eingebettet werden darf, hängt an jeder Datei des Graphen (etwa an einem
        // späteren require_once), nicht nur an den eingebetteten.
        foreach ( $graph->getFiles() as $file ) {
            $hash = $graph->getSource( $file )?->getRawHash();
            if ( $hash !== NULL ) $result->addDependency( $file, $hash );
        }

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
        ?FragmentAnalyzer   $analyzer,
        CompileResult       $result
    ): string {

        $prepared = $graph->getSource( $path );

        if ( $prepared === NULL ) return '';

        // Der aufbereitete Quelltext, nicht der Dateiinhalt: Nur auf ihn passen
        // die Byte-Offsets der Includes. Hier liegt auch der Grund, warum die
        // Wurzeldatei mitbehandelt wird — das Kompilat landet an einem anderen
        // Ort, ihr __DIR__ wäre dort sonst genauso falsch.
        $source = $prepared->getSource();

        $result->addDependency( $path, $prepared->getRawHash() );

        $includes = $prepared->getFacts()->getIncludes();

        // Von hinten nach vorne ersetzen, damit die Byte-Offsets der noch
        // ausstehenden Includes gültig bleiben.
        usort( $includes, static fn( $a, $b ) => $b->getStart() <=> $a->getStart() );

        foreach ( $includes as $include ) {

            // Ein Fragment geht vor dem Einbetten: Es spart auch die Ausführung.
            $verdict = $analyzer?->analyze( $include );

            if ( $verdict !== NULL && $verdict->isFragment() && $this->fragmentDir !== NULL ) {

                $source = substr_replace(
                    $source,
                    $this->fragmentCall( $source, $include, $verdict, $this->fragmentDir ),
                    $include->getStart(),
                    $include->getEnd() - $include->getStart()
                );

                $result->addFragment( $path, $include, $verdict );

                foreach ( $verdict->getFiles() as $file ) {
                    $hash = $graph->getSource( $file )?->getRawHash() ?? @md5_file( $file );
                    if ( $hash !== FALSE ) $result->addDependency( $file, $hash );
                }

                continue;

            }

            $report = $checker->check( $include );

            if ( !$report->isSafe() ) {

                $result->addSkipped( $path, $include, $report );
                continue;

            }

            $target = $report->getResolvedTarget();

            if ( $target === NULL ) continue;

            $compiledTarget = $this->render( $target, $graph, $checker, $analyzer, $result );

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

    /**
     * Ersatztext für einen Include, der zum Fragment wird.
     *
     * Die Laufzeitklasse wird an jeder Stelle bei Bedarf geladen, statt in
     * einer Kopfzeile. Das hält bei declare(), namespace und führendem HTML
     * ohne Sonderfälle. Die Zeilenzahl des ersetzten Texts bleibt erhalten,
     * damit Meldungen der Wurzeldatei dieselben Zeilen nennen. include bleibt
     * include: Fehlt die Datei nach dem Build, warnt es nur, wie im Original.
     */
    private function fragmentCall( string $source, FileInclude $include, FragmentVerdict $verdict, string $dir ): string
    {
        $original = substr( $source, $include->getStart(), $include->getEnd() - $include->getStart() );

        // Endet der Include mit dem Close-Tag statt mit einem Semikolon, gehört
        // das Close-Tag (samt verschlucktem Zeilenumbruch) wieder hinter den Aufruf.
        $closeTag = '';

        if ( !str_ends_with( $original, ';' ) ) {

            $position = strrpos( $original, '?>' );

            if ( $position !== FALSE ) {
                $closeTag = substr( $original, $position );
                $original = substr( $original, 0, $position );
            }

        }

        $class = ( new \ReflectionClass( FragmentCache::class ) )->getFileName();
        $list  = static fn( array $values ): string => '[' . implode( ', ', array_map( static fn( string $v ) => var_export( $v, TRUE ), $values ) ) . ']';

        // In geschweiften Klammern, damit der Ersatz auch hinter einem if,
        // else oder einer Schleife ohne Klammern eine einzige Anweisung bleibt.
        return '{ \class_exists( ' . var_export( FragmentCache::class, TRUE ) . ', FALSE ) || require ' . var_export( (string) $class, TRUE ) . '; '
            . '\\' . FragmentCache::class . '::render( '
            . var_export( $verdict->getId(), TRUE ) . ', '
            . $list( $verdict->getGetKeys() ) . ', '
            . $list( $verdict->getConstants() ) . ', '
            . var_export( $dir, TRUE ) . ', '
            . 'static function () { ' . $include->getIncludeType()->value . ' ' . var_export( (string) $verdict->getTarget(), TRUE ) . '; } ); }'
            . str_repeat( "\n", substr_count( $original, "\n" ) )
            . $closeTag;
    }
}
