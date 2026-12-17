<?php

namespace General\Analysis;

/**
 * Die Benutzerkonstanten, die der Graph-Durchlauf bis zu einem Punkt kennt.
 *
 * Sie wird in Ausführungsreihenfolge befüllt, so wie PHP selbst die Konstanten
 * beim Abarbeiten der Dateien anlegt. Dazu merkt sie sich, wo ein Wert nicht
 * eindeutig ist: eine zweite, abweichende Definition oder eine Kandidatin aus
 * einem Funktionsrumpf, deren Zeitpunkt unbekannt ist. Eine solche Konstante
 * ist „mehrdeutig“ — der Graph verfolgt Pfade damit trotzdem, markiert sie aber
 * als unsicher.
 *
 * Für das Überspringen schon durchlaufener Dateien protokolliert die Tabelle
 * jeden Lesezugriff (siehe beginReadLog()). Ein Durchlauf, der dieselben
 * Konstanten im selben Zustand liest, kommt zum selben Ergebnis.
 *
 * Werte sind Strings, so wie eine Konstante beim Verketten in einen Pfad
 * eingeht. NULL heißt „definiert, aber Wert unbekannt“.
 */
final class ConstantTable
{
    public const KIND_TOP         = 'top';
    public const KIND_GUARDED     = 'guarded';
    public const KIND_CONDITIONAL = 'conditional';
    public const KIND_FUNCTION    = 'function';

    /** Platzhalter für „Wert unbekannt“ in Wertemengen. */
    private const UNKNOWN = "\0?";

    /**
     * Gesetzte Konstanten.
     *
     * @var array<string, array{value: ?string, origin: string, deps: list<array{0: string, 1: ?string}>}>
     */
    private array $defined = [];

    /**
     * Alle gesehenen Werte je Name, gesetzt oder nur Kandidatin, mit Herkunft.
     *
     * @var array<string, array<string, string>> Name => ( Wert => Herkunft )
     */
    private array $values = [];

    /** @var list<array<string, string>> Offene Lese-Protokolle, innerstes zuletzt. */
    private array $readLogs = [];

    ####################################
    # Schreiben
    ####################################

    /**
     * Wendet eine Definition an.
     *
     * Regeln (Spec vom 29.11.2026):
     *   - noch nicht definiert: setzen
     *   - schon definiert: der erste Wert bleibt, ein abweichender macht die
     *     Konstante mehrdeutig (top, guarded und conditional gleich)
     *   - KIND_FUNCTION: nur Kandidatin, der Zeitpunkt ist unbekannt
     *
     * @param string|null                        $value  NULL = Wert nicht auswertbar.
     * @param string                             $origin datei:zeile, für Gründe.
     * @param list<array{0: string, 1: ?string}> $deps   Konstanten, aus denen der Wert gebildet
     *                                                   wurde (Name wie im Code, Namensraum).
     *                                                   Ist eine davon mehrdeutig, ist es diese auch.
     */
    public function define( string $name, ?string $value, string $kind, string $origin, array $deps = [] ): void
    {
        $name = ltrim( $name, '\\' );

        if ( $kind === self::KIND_FUNCTION ) {
            $this->addCandidate( $name, $value, $origin );
            return;
        }

        // Ob der Name belegt ist, entscheidet über das Ergebnis: also ein Lesezugriff.
        $this->logRead( $name, NULL );

        $this->values[ $name ][ $value ?? self::UNKNOWN ] ??= $origin;

        if ( isset( $this->defined[ $name ] ) ) return;

        $this->defined[ $name ] = [ 'value' => $value, 'origin' => $origin, 'deps' => $deps ];
    }

    /**
     * Vermerkt einen möglichen Wert, ohne ihn zu setzen (Definition in einer
     * Funktion, deren Aufrufzeitpunkt unbekannt ist).
     */
    public function addCandidate( string $name, ?string $value, string $origin ): void
    {
        $name = ltrim( $name, '\\' );

        $this->values[ $name ][ $value ?? self::UNKNOWN ] ??= $origin;
    }

    /**
     * Setzt Werte vorab, etwa die echten Konstanten nach dem Booten (Ansatz 3).
     *
     * @param array<string, string> $values
     */
    public function seed( array $values, string $origin ): void
    {
        foreach ( $values as $name => $value ) {
            $this->define( $name, $value, self::KIND_TOP, $origin );
        }
    }

    ####################################
    # Lesen
    ####################################

    /**
     * Wert einer Konstante nach der Namensraum-Regel von PHP, oder NULL, wenn sie
     * nicht definiert ist oder ihr Wert unbekannt ist.
     *
     * @param string      $name      Name wie im Code (führender Backslash = vollqualifiziert).
     * @param string|null $namespace Namensraum der Stelle, an der die Konstante benutzt wird.
     */
    public function lookup( string $name, ?string $namespace ): ?string
    {
        $key = $this->resolveKey( $name, $namespace );

        return $key === NULL ? NULL : $this->defined[ $key ][ 'value' ];
    }

    public function isDefined( string $name, ?string $namespace ): bool
    {
        return $this->resolveKey( $name, $namespace ) !== NULL;
    }

    /**
     * Gibt es mehr als einen Wert (gesetzt oder Kandidatin), auch über die
     * Konstanten, aus denen der Wert gebildet wurde?
     */
    public function isAmbiguous( string $name, ?string $namespace ): bool
    {
        return $this->reasons( $name, $namespace ) !== [];
    }

    /**
     * Gründe für die Mehrdeutigkeit, leer bei eindeutigem Wert.
     *
     * @param array<string, true> $seen Schutz gegen Zyklen in den Abhängigkeiten.
     *
     * @return string[]
     */
    public function reasons( string $name, ?string $namespace, array $seen = [] ): array
    {
        $key = $this->resolveKey( $name, $namespace ) ?? $this->candidateKey( $name, $namespace );

        if ( $key === NULL || isset( $seen[ $key ] ) ) return [];

        $seen[ $key ] = TRUE;
        $reasons      = [];
        $values       = $this->values[ $key ] ?? [];

        if ( count( $values ) > 1 ) {

            $parts = [];

            foreach ( $values as $value => $origin ) {
                $parts[] = ( $value === self::UNKNOWN ? '(unbekannt)' : "'$value'" ) . " in $origin";
            }

            $reasons[] = "$key mehrdeutig: " . implode( ', ', $parts );

        }

        foreach ( $this->defined[ $key ][ 'deps' ] ?? [] as [ $depName, $depNamespace ] ) {

            foreach ( $this->reasons( $depName, $depNamespace, $seen ) as $reason ) {
                $reasons[] = "$key abgeleitet von $reason";
            }

        }

        return $reasons;
    }

    /**
     * Stabiler Hash über Wert, Definiert-Status und Mehrdeutigkeit der genannten
     * Konstanten.
     *
     * @param string[] $names
     */
    public function fingerprint( array $names, ?string $namespace ): string
    {
        $state = [];

        foreach ( $names as $name ) {
            $state[ $name ] = [ $this->state( $name, $namespace ), $this->isAmbiguous( $name, $namespace ) ];
        }

        ksort( $state );

        return md5( serialize( $state ) );
    }

    /**
     * Zustand einer Konstante, wie ihn ein Durchlauf sieht: welcher Name greift
     * und mit welchem Wert. Grundlage des Lese-Protokolls.
     */
    public function state( string $name, ?string $namespace ): string
    {
        $key = $this->resolveKey( $name, $namespace, FALSE );

        return $key === NULL ? '-' : $key . '=' . ( $this->defined[ $key ][ 'value' ] ?? self::UNKNOWN );
    }

    public function copy(): self
    {
        $copy           = clone $this;
        $copy->readLogs = [];

        return $copy;
    }

    ####################################
    # Lese-Protokoll
    ####################################

    /**
     * Öffnet ein Protokoll. Bis zum passenden endReadLog() wird jeder Lesezugriff
     * mit dem Zustand vermerkt, den er gesehen hat.
     */
    public function beginReadLog(): void
    {
        $this->readLogs[] = [];
    }

    /**
     * Schließt das innerste Protokoll. Seine Einträge gehen auch in das
     * umgebende ein: Was eine eingebundene Datei liest, liest die einbindende mit.
     *
     * @return array<string, string> Gelesener Name (mit Namensraum) => gesehener Zustand.
     */
    public function endReadLog(): array
    {
        $log = array_pop( $this->readLogs ) ?? [];

        $parent = count( $this->readLogs ) - 1;

        if ( $parent >= 0 ) {
            $this->readLogs[ $parent ] += $log;
        }

        return $log;
    }

    /**
     * Sieht jeder protokollierte Zugriff heute denselben Zustand wie damals?
     *
     * @param array<string, string> $log
     */
    public function matchesLog( array $log ): bool
    {
        foreach ( $log as $query => $state ) {

            [ $namespace, $name ] = explode( '|', $query, 2 );

            if ( $this->state( $name, $namespace === '' ? NULL : $namespace ) !== $state ) return FALSE;

        }

        return TRUE;
    }

    /**
     * Übernimmt ein gespeichertes Protokoll in das offene, wenn ein Durchlauf
     * übersprungen wird: Die einbindende Datei hat diese Zugriffe mittelbar
     * trotzdem getan.
     *
     * @param array<string, string> $log
     */
    public function mergeIntoLog( array $log ): void
    {
        $last = count( $this->readLogs ) - 1;

        if ( $last >= 0 ) $this->readLogs[ $last ] += $log;
    }

    /**
     * Alle Namen, die gesetzt sind.
     *
     * @return string[]
     */
    public function names(): array
    {
        return array_keys( $this->defined );
    }

    ####################################
    # Intern
    ####################################

    /**
     * Welche gesetzte Konstante meint ein Name an dieser Stelle?
     *
     *   \Foo\X   vollqualifiziert: genau Foo\X
     *   Foo\X    qualifiziert:     Ns\Foo\X (im Namensraum Ns), sonst Foo\X
     *   X        unqualifiziert:   erst Ns\X, dann X
     */
    private function resolveKey( string $name, ?string $namespace, bool $log = TRUE ): ?string
    {
        if ( $log ) $this->logRead( $name, $namespace );

        foreach ( $this->candidatesFor( $name, $namespace ) as $key ) {

            if ( isset( $this->defined[ $key ] ) ) return $key;

        }

        return NULL;
    }

    /**
     * Wie resolveKey(), aber auch für Namen, die nur als Kandidatin bekannt sind.
     */
    private function candidateKey( string $name, ?string $namespace ): ?string
    {
        foreach ( $this->candidatesFor( $name, $namespace ) as $key ) {

            if ( isset( $this->values[ $key ] ) ) return $key;

        }

        return NULL;
    }

    /**
     * @return string[]
     */
    private function candidatesFor( string $name, ?string $namespace ): array
    {
        if ( str_starts_with( $name, '\\' ) ) return [ substr( $name, 1 ) ];

        if ( $namespace === NULL || $namespace === '' ) return [ $name ];

        if ( str_contains( $name, '\\' ) ) return [ "$namespace\\$name" ];

        return [ "$namespace\\$name", $name ];
    }

    private function logRead( string $name, ?string $namespace ): void
    {
        $last = count( $this->readLogs ) - 1;

        if ( $last < 0 ) return;

        $query = ( $namespace ?? '' ) . '|' . $name;

        if ( isset( $this->readLogs[ $last ][ $query ] ) ) return;

        $this->readLogs[ $last ][ $query ] = $this->state( $name, $namespace );
    }
}
