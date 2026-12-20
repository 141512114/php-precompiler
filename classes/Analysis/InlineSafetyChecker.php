<?php

namespace General\Analysis;

use General\File\Include\FileInclude;

/**
 * Entscheidet, ob ein include/require eingebettet werden darf.
 *
 * Arbeitet nach dem Whitelist-Prinzip: Ein Include gilt als unsicher, solange
 * nicht *jede* Bedingung nachweislich erfüllt ist. Ein falsch-negatives Ergebnis
 * (wir betten etwas nicht ein, obwohl wir könnten) kostet Performance.
 * Ein falsch-positives Ergebnis macht die Seite kaputt. Die Asymmetrie ist der
 * ganze Grund für diese Klasse.
 *
 * Die Kriterien sind im Konzept vom 25.08.2026, Abschnitt 3, dokumentiert.
 */
class InlineSafetyChecker
{
    private IncludeGraph $graph;

    private ?bool $unknownOnce = NULL;

    /** @var array<string, true> Ziele, die mindestens ein *_once lädt. */
    private array $onceTargets = [];

    public function __construct( IncludeGraph $graph )
    {
        $this->graph = $graph;
    }

    /**
     * Prüft ein einzelnes Include gegen alle Sicherheitskriterien.
     */
    public function check( FileInclude $include ): SafetyReport
    {
        $blockers = [];
        $warnings = [];
        $problems = [];

        // ---- 0. Benutzerkonstanten im Pfad: nie einbetten ----
        // Die Konstantenauflösung dient nur der Analyse (Spec vom 29.11.2026).
        // Ein Wert, der statisch eindeutig aussieht, kann zur Laufzeit trotzdem
        // ein anderer sein — beim Einbetten wäre das ein stiller Fehler.

        $constants = $include->getPathExpression()?->getConstantNames() ?? [];

        if ( $constants !== [] ) {
            return new SafetyReport( [ 'Pfad hängt von Konstante ' . implode( ', ', $constants ) . ' ab – wird nicht eingebettet.' ] );
        }

        // ---- 1. Pfad muss statisch auswertbar sein ----

        if ( !$include->hasStaticPath() ) {

            $reason = $include->getPathExpression()?->getReason() ?? 'Pfad nicht auswertbar.';

            return new SafetyReport( [ "Pfad ist zur Compile-Zeit nicht bekannt: $reason" ] );

        }

        // ---- 2.–4. Syntaktischer Kontext ----

        $context = $include->getContext();

        if ( $context !== NULL ) {
            $blockers = array_merge( $blockers, $context->getBlockingReasons() );
        }

        // ---- Ziel muss auflösbar und lesbar sein ----

        $target = $this->graph->resolveTarget( $include );

        if ( $target === NULL ) {

            // Ein echtes Problem: Diese Datei fehlt auch zur Laufzeit, das
            // include wird dann fatal — unabhaengig vom Precompiler.
            $problems[] = "Zieldatei nicht auffindbar: {$include->getPath()}";

            return new SafetyReport( $blockers, $warnings, NULL, $problems );

        }

        $facts = $this->graph->getFacts( $target );

        if ( $facts === NULL ) {

            $problems[] = "Zieldatei konnte nicht analysiert werden: $target";

            return new SafetyReport( $blockers, $warnings, $target, $problems );

        }

        // ---- 5. Kein return auf oberster Ebene der Zieldatei ----

        if ( $facts->hasTopLevelReturn() ) {
            $blockers[] = 'Zieldatei enthält ein return auf oberster Ebene — ihr Rückgabewert ginge beim Einbetten verloren.';
        }

        // ---- 6. *_once darf nur einmal erreicht werden ----

        // Auch ein schlichtes require zählt, wenn dieselbe Datei woanders per *_once
        // geladen wird: Eingebettet fehlt sie in get_included_files() und liefe doppelt.
        if ( ( $include->isOnce() || $this->isOnceTarget( $target ) ) && $this->graph->getReferenceCount( $target ) > 1 ) {
            $blockers[] = 'Zieldatei wird mehrfach eingebunden (' . $this->graph->getReferenceCount( $target ) . 'x); die *_once-Semantik ginge beim Einbetten verloren.';
        }

        // Ein eingebettetes Ziel steht nicht in get_included_files(). Ein *_once,
        // dessen Ziel der Graph nicht kennt, lüde es deshalb ein zweites Mal.
        if ( $this->hasUnknownOnceInclude() ) {
            $blockers[] = 'Der Graph enthält ein *_once-Include mit unbekanntem Ziel — es könnte diese Datei nach dem Einbetten ein zweites Mal laden.';
        }

        // ---- Keine Deklarationen ----
        // PHP legt Funktionen und Klassen beim Kompilieren einer Datei an. Eingebettet
        // gäbe es sie schon vor dem Include, function_exists() und class_exists()
        // antworteten dort anders.
        if ( $facts->getDeclaredSymbols() !== [] ) {
            $blockers[] = 'Zieldatei deklariert Funktionen oder Klassen ('
                          . implode( ', ', array_slice( $facts->getDeclaredSymbols(), 0, 3 ) )
                          . ') — eingebettet gäbe es sie schon ab der ersten Zeile der einbettenden Datei.';
        }

        // ---- Keine relativen Includes im Ziel ----
        // PHP sucht relative Pfade auch im Ordner der laufenden Datei. Nach dem
        // Einbetten ist das der Ordner des Kompilats, nicht mehr der des Ziels.
        foreach ( $facts->getIncludes() as $inner ) {

            $path = $inner->hasStaticPath() ? $inner->getPath() : NULL;

            if ( $path === NULL || !IncludeGraph::isAbsolute( $path ) ) {
                $blockers[] = 'Zieldatei enthält ein relatives oder dynamisches Include (Zeile ' . $inner->getLineNumber() . ') — nach dem Einbetten suchte PHP es im Ordner des Kompilats.';
                break;
            }

        }

        // ---- 7. Magische Pfad-Konstanten ----

        // Wenn die Auflösung aktiv ist, sind __DIR__/__FILE__/__LINE__ zu diesem
        // Zeitpunkt bereits durch Literale ersetzt und tauchen hier gar nicht
        // mehr auf. usesMagicPathConstants() ist dann nur noch für den Fall
        // wahr, dass die Auflösung bewusst abgeschaltet wurde.
        if ( $facts->usesMagicPathConstants() ) {
            $blockers[] = 'Zieldatei verwendet __DIR__, __FILE__ oder __LINE__ und die Auflösung ist deaktiviert — sie würden nach dem Einbetten auf die falsche Datei zeigen.';
        }

        // ---- 8. __halt_compiler ----

        if ( $facts->hasHaltCompiler() ) {
            $blockers[] = '__halt_compiler() in der Zieldatei — es würde beim Einbetten alles abschneiden, was in der einbettenden Datei danach folgt.';
        }

        // ---- 9. Namespace und declare ----

        if ( $facts->hasDeclare() ) {
            $blockers[] = 'Zieldatei enthält ein declare() — das gilt pro Datei und muss die erste Anweisung sein.';
        }

        $ownerFacts = $this->graph->getFacts( $include->getOwnerPath() ?? '' );

        if ( $this->namespacesConflict( $ownerFacts, $facts ) ) {
            $blockers[] = 'Zieldatei deklariert einen anderen Namespace als die einbettende Datei.';
        }

        // use gilt pro Datei: Eingebettet sähe die Zieldatei die Importe der
        // einbettenden Datei, und zwei gleiche Kurznamen wären ein Compile-Fehler.
        if ( $facts->hasUseImports() || $ownerFacts?->hasUseImports() ) {
            $blockers[] = 'Zieldatei oder einbettende Datei importiert Namen per use — eingebettet gälten die Importe der anderen Datei mit.';
        }

        // Zwei gleiche Sprungmarken in einer Datei sind ein Compile-Fehler, den
        // die Parse-Prüfung des Kompilats nicht sieht.
        if ( $facts->hasLabels() ) {
            $blockers[] = 'Zieldatei enthält eine Sprungmarke — eingebettet könnte sie mit einer der einbettenden Datei kollidieren.';
        }

        // PHP überspringt eine Shebang-Zeile in jeder eingebundenen Datei.
        // Eingebettet wäre sie normaler Text und erschiene in der Ausgabe.
        if ( str_starts_with( $this->graph->getSource( $target )?->getSource() ?? '', '#!' ) ) {
            $blockers[] = 'Zieldatei beginnt mit einer Shebang-Zeile — eingebettet würde sie ausgegeben.';
        }

        // ---- 10. Zyklenfreiheit ----

        if ( $this->graph->hasCycle( $target ) ) {
            // Ebenfalls ein echtes Problem: ein Include-Zyklus ist auch ohne
            // Precompiler ein Konstruktionsfehler.
            $problems[] = 'Zieldatei ist Teil eines Include-Zyklus.';
        }

        // ---- Hinweise ohne Blockade ----

        $prepared = $this->graph->getSource( $target );

        if ( $prepared !== NULL && $prepared->hasResolvedConstants() ) {
            $warnings[] = $prepared->getResolvedConstants()
                          . ' magische Konstante(n) wurden zu Literalen aufgelöst — das Kompilat '
                          . 'enthält dadurch absolute Pfade und gilt nur an diesem Ort.';
        }

        if ( $facts->hasInlineHtml() ) {
            $warnings[] = 'Zieldatei mischt HTML und PHP — beim Einbetten müssen die PHP-Tags erhalten bleiben, statt entfernt zu werden.';
        }

        return new SafetyReport( $blockers, $warnings, $target, $problems );
    }

    /**
     * Prüft alle Includes des Graphen auf einmal.
     *
     * @return array<string, array<int, array{include: FileInclude, report: SafetyReport}>>
     */
    public function checkGraph(): array
    {
        $result = [];

        foreach ( $this->graph->getAllIncludes() as $path => $includes ) {

            $result[ $path ] = [];

            foreach ( $includes as $include ) {

                $result[ $path ][] = [
                    'include' => $include,
                    'report'  => $this->check( $include ),
                ];

            }
        }

        return $result;
    }

    /**
     * Gibt es im Graph ein *_once, dessen Ziel sich nicht statisch bestimmen lässt?
     */
    private function hasUnknownOnceInclude(): bool
    {
        if ( $this->unknownOnce !== NULL ) return $this->unknownOnce;

        $this->unknownOnce = FALSE;

        foreach ( $this->graph->getAllIncludes() as $includes ) {

            foreach ( $includes as $include ) {

                if ( !$include->isOnce() ) continue;

                $target = $this->graph->resolveTarget( $include );

                if ( $target === NULL ) $this->unknownOnce = TRUE;
                else $this->onceTargets[ $target ] = TRUE;

            }

        }

        return $this->unknownOnce;
    }

    private function isOnceTarget( string $target ): bool
    {
        $this->hasUnknownOnceInclude();

        return isset( $this->onceTargets[ $target ] );
    }

    /**
     * Kollidieren die Namespaces von einbettender und eingebetteter Datei?
     */
    private function namespacesConflict( ?FileFacts $owner, FileFacts $target ): bool
    {
        $targetNamespaces = $target->getNamespaces();

        // Kein Namespace in der Zieldatei: sie erbt den der einbettenden Datei.
        // Das ist eine Änderung der Bedeutung, sobald die Ursprungsdatei einen hat.
        if ( $targetNamespaces === [] ) {
            return $owner !== NULL && $owner->getNamespaces() !== [];
        }

        // Mehr als ein Namespace pro Datei: nie einbetten.
        if ( count( $targetNamespaces ) > 1 ) return TRUE;

        $ownerNamespaces = $owner?->getNamespaces() ?? [];

        if ( $ownerNamespaces === [] ) return TRUE;

        return $ownerNamespaces !== $targetNamespaces;
    }
}
