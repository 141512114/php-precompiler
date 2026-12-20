<?php

namespace General\Analysis;

use General\File\Include\FileInclude;

/**
 * Der statisch ermittelte Include-Graph eines Einstiegspunkts.
 *
 * Wird von einer Wurzeldatei aus aufgebaut und folgt allen Includes, deren Pfad
 * zur Compile-Zeit bekannt ist. Dynamische Includes werden erfasst, aber nicht
 * verfolgt — ihr Ziel ist unbekannt.
 *
 * Der Graph beantwortet die Fragen, die ein einzelnes Include allein nicht
 * beantworten kann:
 *   - Wie oft wird eine Datei im gesamten Graphen erreicht? (relevant für *_once)
 *   - Gibt es Zyklen?
 *   - Welche Dateien gehören überhaupt zum Ergebnis? (relevant für den Cache)
 */
class IncludeGraph
{
    private SourceRepository $sources;

    private string $rootPath;

    /** @var array<string, FileFacts> Pfad => Analyse-Ergebnis. */
    private array $nodes = [];

    /** @var array<string, string[]> Pfad => Pfade der statisch erreichbaren Ziele. */
    private array $edges = [];

    /** @var array<string, int> Pfad => Anzahl der Stellen, die darauf verweisen. */
    private array $referenceCounts = [];

    /** @var array<string, string> Ziel-Pfad => Pfad, über den ein Zyklus entsteht. */
    private array $cycles = [];

    /** @var string[] Dateien, die referenziert wurden, aber nicht lesbar sind. */
    private array $missing = [];

    ####################################
    # Konstanten (Durchlauf in Ausführungsreihenfolge)
    ####################################

    /** Größte Zahl gespeicherter Durchläufe je Datei, danach wird nicht mehr abgestiegen. */
    public const MAX_WALKS_PER_FILE = 64;

    private const REASON_IN_FUNCTION = 'Include in Funktion, Zeitpunkt unbekannt';

    private ConstantTable $initial;

    private ConstantTable $table;

    /**
     * Gespeicherte Durchläufe je Datei: was sie (samt Includes) gelesen und
     * welche Dateien sie berührt hat.
     *
     * @var array<string, list<array{log: array<string, string>, touched: array<string, true>}>>
     */
    private array $executionMemo = [];

    /**
     * Auflösungen je Include-Stelle, roh während des Durchlaufs.
     *
     * @var array<string, list<array{target: ?string, path: ?string, refs: string[], namespace: ?string, reasons: string[]}>>
     */
    private array $records = [];

    /** @var array<string, list<ResolvedInclude>> Include-Stelle => Auflösungen. */
    private array $resolutions = [];

    /** @var array<string, true> In Ausführungsreihenfolge durchlaufene Dateien. */
    private array $executedFiles = [];

    /** @var array<string, array{refs: array<string, int>, touched: array<string, true>, hit: bool}> */
    private array $structureMemo = [];

    private int $walkCount = 0;

    /**
     * @param SourceRepository|null $sources Ohne Angabe wird eine Instanz mit
     *                                       Auflösung magischer Konstanten erzeugt.
     * @param ConstantTable|null    $initial Konstanten, die vor der Wurzel schon gelten,
     *                                       etwa die echten Werte nach dem Booten (Ansatz 3).
     *                                       Standard: leer (rein statisch, Ansatz 2).
     */
    public function __construct( ?SourceRepository $sources = NULL, ?ConstantTable $initial = NULL )
    {
        $this->sources = $sources ?? new SourceRepository();
        $this->initial = $initial ?? new ConstantTable();
        $this->table   = $this->initial->copy();
    }

    /**
     * Baut den Graphen ausgehend von einer Wurzeldatei auf.
     *
     * Zwei Durchläufe:
     *   1. In Ausführungsreihenfolge mit Konstantentabelle. Er bestimmt, wohin
     *      Includes mit Benutzerkonstanten zeigen.
     *   2. Der bisherige strukturelle Durchlauf über alle Include-Stellen. Er
     *      liefert Knoten, Kanten, Referenzzähler und Zyklen, für Includes mit
     *      Konstanten mit den Zielen aus dem ersten Durchlauf.
     */
    public function build( string $rootPath ): self
    {
        $real = realpath( $rootPath );

        $this->rootPath = $real !== FALSE ? $real : $rootPath;
        $this->table    = $this->initial->copy();

        $executed = [];
        $hit      = FALSE;
        $touched  = [];

        $this->execute( $this->rootPath, [], $this->table, $executed, $hit, $touched );
        $this->executeFunctionIncludes( $executed );
        $this->finalizeResolutions();

        $this->walk( $this->rootPath, [] );

        return $this;
    }

    ####################################
    # Durchlauf 1: Ausführungsreihenfolge
    ####################################

    /**
     * Arbeitet die Ereignisse einer Datei in Reihenfolge ab.
     *
     * @param list<string>         $ancestry Offene Dateien (Zyklenerkennung).
     * @param array<string, true>  $executed Schon ausgeführte Dateien (für *_once).
     * @param bool                 $hit      Wird TRUE, wenn ein Zyklus abgebrochen wurde.
     * @param array<string, true>  $touched  Sammelt alle berührten Dateien.
     */
    private function execute( string $path, array $ancestry, ConstantTable $table, array &$executed, bool &$hit, array &$touched ): void
    {
        $this->walkCount++;

        $executed[ $path ] = TRUE;
        $touched[ $path ]  = TRUE;

        $prepared = $this->sources->get( $path );

        if ( $prepared === NULL ) return;

        $this->executedFiles[ $path ] = TRUE;

        $ancestry[] = $path;

        foreach ( $prepared->getFacts()->getEvents() as $event ) {

            if ( $event instanceof ConstantDefinition ) {
                $this->applyDefinition( $event, $path, $table, $event->kind() );
                continue;
            }

            $this->executeInclude( $event, $ancestry, $table, $executed, $hit, $touched, FALSE );

        }
    }

    /**
     * Wertet eine Definition aus und trägt sie in die Tabelle ein.
     */
    private function applyDefinition( ConstantDefinition $definition, string $path, ConstantTable $table, string $kind ): void
    {
        $expression = $definition->value();
        $namespace  = $definition->namespace();
        $value      = NULL;
        $deps       = [];

        if ( $expression !== NULL ) {

            $value = $expression->resolveWith( $path, fn( string $name ) => $table->lookup( $name, $namespace ) );

            foreach ( $expression->getConstantReferences() as $reference ) {
                $deps[] = [ $reference, $namespace ];
            }

        }

        $table->define( $definition->name(), $value, $kind, "$path:{$definition->line()}", $deps );

        // Polyfills (etwa sodium_compat) definieren Konstanten, die PHP oder eine
        // Erweiterung schon mitbringt, in einem Zweig, der dann gar nicht läuft.
        // Der eingebaute Wert ist deshalb immer eine Kandidatin.
        $name = ltrim( $definition->name(), '\\' );

        if ( PathExpression::isBuiltinConstant( $name ) ) {

            $builtin = constant( $name );

            if ( is_scalar( $builtin ) ) {
                $table->addCandidate( $name, is_bool( $builtin ) ? ( $builtin ? '1' : '' ) : (string) $builtin, 'eingebaute Konstante dieser PHP-Umgebung' );
            }

        }
    }

    /**
     * Löst einen Include auf und steigt in das Ziel ab.
     *
     * @param list<string>        $ancestry
     * @param array<string, true> $executed
     * @param array<string, true> $touched
     */
    private function executeInclude(
        FileInclude   $include,
        array         $ancestry,
        ConstantTable $table,
        array         &$executed,
        bool          &$hit,
        array         &$touched,
        bool          $inFunction
    ): void {

        $expression = $include->getPathExpression();
        $site       = NULL;

        if ( $expression !== NULL && $expression->hasConstants() ) {

            $site   = $this->siteKey( $include );
            $target = $this->resolveWithTable( $include, $expression, $table, $site, $inFunction );

        } else {

            $target = $this->resolveTarget( $include );

        }

        if ( $target === NULL ) return;

        // *_once: Ein schon ausgeführtes Ziel läuft nicht noch einmal
        if ( $include->isOnce() && isset( $executed[ $target ] ) ) return;

        if ( in_array( $target, $ancestry, TRUE ) ) {
            $hit = TRUE;
            return;
        }

        // Überspringen, wenn ein früherer Durchlauf dieselben Konstanten im selben
        // Zustand gelesen hat: Er käme zum selben Ergebnis.
        foreach ( $this->executionMemo[ $target ] ?? [] as $entry ) {

            if ( array_intersect_key( $entry[ 'touched' ], array_flip( $ancestry ) ) !== [] ) continue;

            if ( !$table->matchesLog( $entry[ 'log' ] ) ) continue;

            $table->mergeIntoLog( $entry[ 'log' ] );

            $executed += $entry[ 'touched' ];
            $touched  += $entry[ 'touched' ];

            return;

        }

        if ( count( $this->executionMemo[ $target ] ?? [] ) >= self::MAX_WALKS_PER_FILE ) {

            if ( $site !== NULL ) {
                $last = count( $this->records[ $site ] ) - 1;
                $this->records[ $site ][ $last ][ 'reasons' ][] = 'Durchlauf-Grenze erreicht';
            }

            return;

        }

        $subHit     = FALSE;
        $subTouched = [];

        $table->beginReadLog();
        $this->execute( $target, $ancestry, $table, $executed, $subHit, $subTouched );
        $log = $table->endReadLog();

        $touched += $subTouched;

        if ( $subHit ) {
            $hit = TRUE;
            return;
        }

        $this->executionMemo[ $target ][] = [ 'log' => $log, 'touched' => $subTouched ];
    }

    /**
     * Setzt die Konstanten eines Include-Pfads ein und merkt sich die Auflösung.
     */
    private function resolveWithTable( FileInclude $include, PathExpression $expression, ConstantTable $table, string $site, bool $inFunction ): ?string
    {
        $owner     = $include->getOwnerPath() ?? '';
        $namespace = $include->getContext()?->getNamespace();
        $refs      = $expression->getConstantReferences();
        $reasons   = [];

        foreach ( $refs as $reference ) {

            $name = ltrim( $reference, '\\' );

            if ( !$table->isDefined( $reference, $namespace ) ) {
                $reasons[] = "Konstante $name unbekannt";
            } elseif ( $table->lookup( $reference, $namespace ) === NULL ) {
                $reasons[] = "Wert von $name unbekannt";
            }

        }

        $path   = $expression->resolveWith( $owner, fn( string $name ) => $table->lookup( $name, $namespace ) );
        $target = $path === NULL ? NULL : $this->resolvePath( $path, $owner );

        if ( $path !== NULL && $target === NULL ) {
            $reasons[] = "Ziel nicht gefunden: $path";
        }

        if ( $inFunction ) {
            $reasons[] = self::REASON_IN_FUNCTION;
        }

        $this->records[ $site ][] = [
            'target'    => $target,
            'path'      => $path,
            'refs'      => $refs,
            'namespace' => $namespace,
            'reasons'   => $reasons,
        ];

        return $target;
    }

    /**
     * Includes und Definitionen in Funktionsrümpfen: Der Aufrufzeitpunkt ist
     * unbekannt. Definitionen werden nur Kandidatinnen, Includes werden mit der
     * End-Tabelle aufgelöst und immer als unsicher verfolgt. Das wiederholt
     * sich, bis keine neue Datei mehr dazukommt.
     *
     * @param array<string, true> $executed
     */
    private function executeFunctionIncludes( array $executed ): void
    {
        $processed = [];

        while ( TRUE ) {

            $new = array_diff_key( $this->executedFiles, $processed );

            if ( $new === [] ) return;

            $processed += $new;

            // Erst alle Kandidatinnen, damit die Mehrdeutigkeit vollständig ist
            foreach ( array_keys( $new ) as $path ) {

                foreach ( $this->functionEventsOf( $path ) as $event ) {

                    if ( $event instanceof ConstantDefinition ) {
                        $this->applyDefinition( $event, $path, $this->table, ConstantTable::KIND_FUNCTION );
                    }

                }
            }

            foreach ( array_keys( $new ) as $path ) {

                foreach ( $this->functionEventsOf( $path ) as $event ) {

                    if ( !$event instanceof FileInclude ) continue;

                    $copy     = $this->table->copy();
                    $done     = $executed;
                    $hit      = FALSE;
                    $touched  = [];

                    $this->executeInclude( $event, [], $copy, $done, $hit, $touched, TRUE );

                }
            }
        }
    }

    /**
     * @return list<FileInclude|ConstantDefinition>
     */
    private function functionEventsOf( string $path ): array
    {
        return $this->sources->get( $path )?->getFacts()->getAllFunctionEvents() ?? [];
    }

    /**
     * Fasst die rohen Auflösungen je Stelle zusammen. Mehrdeutigkeit wird mit
     * der End-Tabelle bewertet, damit auch Kandidatinnen zählen, die erst nach
     * der Benutzung gesehen wurden.
     */
    private function finalizeResolutions(): void
    {
        foreach ( $this->records as $site => $records ) {

            $unique = [];

            foreach ( $records as $record ) {
                $unique[ serialize( [ $record[ 'target' ], $record[ 'path' ], $record[ 'reasons' ] ] ) ] = $record;
            }

            $targets = array_unique( array_map( static fn( array $r ) => $r[ 'path' ] ?? '', $unique ) );
            $list    = [];

            foreach ( $unique as $record ) {

                $reasons = $record[ 'reasons' ];

                foreach ( $record[ 'refs' ] as $reference ) {
                    array_push( $reasons, ...$this->table->reasons( $reference, $record[ 'namespace' ] ) );
                }

                if ( count( $targets ) > 1 ) {
                    $reasons[] = 'mehrdeutig aufgelöst';
                }

                $list[] = new ResolvedInclude(
                    $record[ 'target' ],
                    array_values( array_unique( $reasons ) ),
                    array_values( array_unique( array_map( static fn( string $r ) => ltrim( $r, '\\' ), $record[ 'refs' ] ) ) ),
                    $record[ 'path' ]
                );

            }

            $this->resolutions[ $site ] = $list;

        }
    }

    private function siteKey( FileInclude $include ): string
    {
        return ( $include->getOwnerPath() ?? '' ) . '@' . $include->getStart();
    }

    ####################################
    # Durchlauf 2: Struktur
    ####################################

    /**
     * Der bisherige Durchlauf: folgt jeder Include-Stelle, zählt Referenzen und
     * erkennt Zyklen. Eine Datei, die schon einmal ohne Zyklus nach außen
     * durchlaufen wurde, wird nicht erneut durchlaufen; ihre Referenzen werden
     * nur nachgezählt. Das Ergebnis ist dasselbe, aber nicht exponentiell.
     *
     * @param list<string> $ancestry Pfade der aktuell offenen Aufrufkette (Zyklenerkennung).
     *
     * @return array{refs: array<string, int>, touched: array<string, true>, minHit: int}
     */
    private function walk( string $path, array $ancestry ): array
    {
        $none = [ 'refs' => [], 'touched' => [], 'minHit' => PHP_INT_MAX ];

        $revisitedAt = array_search( $path, $ancestry, TRUE );

        if ( $revisitedAt !== FALSE ) {

            // Nicht nur den Wiedereinstiegspunkt markieren, sondern jede Datei
            // des Rings — sonst gilt ein Include mitten im Zyklus als unbedenklich.
            foreach ( array_slice( $ancestry, $revisitedAt ) as $member ) {
                $this->cycles[ $member ] = $path;
            }

            return [ 'refs' => [], 'touched' => [], 'minHit' => $revisitedAt ];

        }

        $alreadyScanned = isset( $this->nodes[ $path ] );

        if ( !$alreadyScanned ) {

            $prepared = $this->sources->get( $path );

            if ( $prepared === NULL ) {
                $this->missing[] = $path;
                return $none;
            }

            $this->nodes[ $path ] = $prepared->getFacts();
            $this->edges[ $path ] = [];

        }

        $depth = count( $ancestry );
        $memo  = $this->structureMemo[ $path ] ?? NULL;

        if ( $memo !== NULL && array_intersect_key( $memo[ 'touched' ], array_flip( $ancestry ) ) === [] ) {

            foreach ( $memo[ 'refs' ] as $target => $count ) {
                $this->referenceCounts[ $target ] = ( $this->referenceCounts[ $target ] ?? 0 ) + $count;
            }

            return [ 'refs' => $memo[ 'refs' ], 'touched' => $memo[ 'touched' ], 'minHit' => $memo[ 'hit' ] ? $depth : PHP_INT_MAX ];

        }

        $this->walkCount++;

        $ancestry[] = $path;
        $refs       = [];
        $touched    = [ $path => TRUE ];
        $minHit     = PHP_INT_MAX;

        foreach ( $this->nodes[ $path ]->getIncludes() as $include ) {

            foreach ( $this->targetsOf( $include ) as $target ) {

                $this->referenceCounts[ $target ] = ( $this->referenceCounts[ $target ] ?? 0 ) + 1;
                $refs[ $target ]                  = ( $refs[ $target ] ?? 0 ) + 1;

                if ( !in_array( $target, $this->edges[ $path ], TRUE ) ) {
                    $this->edges[ $path ][] = $target;
                }

                $result = $this->walk( $target, $ancestry );

                foreach ( $result[ 'refs' ] as $sub => $count ) {
                    $refs[ $sub ] = ( $refs[ $sub ] ?? 0 ) + $count;
                }

                $touched += $result[ 'touched' ];
                $minHit   = min( $minHit, $result[ 'minHit' ] );

            }
        }

        // Nur speichern, wenn kein Zyklus über diese Datei hinaus nach oben reichte:
        // Dann hängt das Ergebnis nicht davon ab, woher die Datei erreicht wurde.
        if ( $minHit >= $depth ) {
            $this->structureMemo[ $path ] = [ 'refs' => $refs, 'touched' => $touched, 'hit' => $minHit !== PHP_INT_MAX ];
        }

        return [ 'refs' => $refs, 'touched' => $touched, 'minHit' => $minHit ];
    }

    /**
     * Ziele einer Include-Stelle für den strukturellen Durchlauf.
     *
     * @return string[]
     */
    private function targetsOf( FileInclude $include ): array
    {
        if ( $include->getPathExpression()?->hasConstants() ) {

            $targets = [];

            foreach ( $this->getResolutions( $include ) as $resolution ) {

                if ( $resolution->target() !== NULL ) $targets[] = $resolution->target();

            }

            return array_values( array_unique( $targets ) );

        }

        $target = $this->resolveTarget( $include );

        return $target === NULL ? [] : [ $target ];
    }

    /**
     * Löst das Ziel eines Includes zu einem absoluten Pfad auf.
     *
     * Für Includes mit Benutzerkonstanten: das Ziel der ersten Auflösung im
     * Durchlauf, NULL wenn es keine gab.
     */
    public function resolveTarget( FileInclude $include ): ?string
    {
        if ( $include->getPathExpression()?->hasConstants() ) {

            foreach ( $this->getResolutions( $include ) as $resolution ) {

                if ( $resolution->target() !== NULL ) return $resolution->target();

            }

            return NULL;

        }

        if ( !$include->hasStaticPath() ) return NULL;

        $raw = $include->getPath();

        if ( $raw === NULL || $raw === '' ) return NULL;

        return $this->resolvePath( $raw, $include->getOwnerPath() );
    }

    /**
     * Sucht die Datei zu einem zusammengesetzten Pfad.
     *
     * Annahme (siehe Spec vom 29.11.2026): erst relativ zum Arbeitsverzeichnis der
     * Analyse, dann zum Ordner der einbindenden Datei. PHP selbst sucht relative
     * Pfade über den include_path; das ist nicht modelliert.
     */
    private function resolvePath( string $raw, ?string $ownerPath ): ?string
    {
        if ( $raw === '' ) return NULL;

        $candidates = [ $raw ];

        // Relative Pfade gegen das Verzeichnis der Ursprungsdatei auflösen
        if ( !self::isAbsolute( $raw ) && $ownerPath !== NULL ) {
            $candidates[] = dirname( $ownerPath ) . DIRECTORY_SEPARATOR . $raw;
        }

        foreach ( $candidates as $candidate ) {

            $real = realpath( $candidate );

            if ( $real !== FALSE && is_file( $real ) ) return $real;

        }

        $this->missing[] = $raw;

        return NULL;
    }

    public static function isAbsolute( string $path ): bool
    {
        return str_starts_with( $path, '/' ) || preg_match( '/^[A-Za-z]:[\\\\\/]/', $path ) === 1;
    }

    ####################################
    # Abfragen
    ####################################

    /**
     * Alle Auflösungen einer Include-Stelle mit Benutzerkonstanten. Mehr als
     * eine, wenn dieselbe Stelle unterschiedlich aufgelöst wurde.
     *
     * @return list<ResolvedInclude>
     */
    public function getResolutions( FileInclude $include ): array
    {
        return $this->resolutions[ $this->siteKey( $include ) ] ?? [];
    }

    /**
     * Die Tabelle am Ende des Durchlaufs, mit allen Kandidatinnen.
     */
    public function getConstantTable(): ConstantTable
    {
        return $this->table;
    }

    /**
     * Wie viele Dateidurchläufe der Aufbau gebraucht hat (beide Durchläufe).
     * Für den Nachweis, dass der Aufbau nicht exponentiell wird.
     */
    public function getWalkCount(): int
    {
        return $this->walkCount;
    }

    public function getRootPath(): string
    {
        return $this->rootPath;
    }

    /** @return array<string, FileFacts> */
    public function getNodes(): array
    {
        return $this->nodes;
    }

    public function getFacts( string $path ): ?FileFacts
    {
        return $this->nodes[ $path ] ?? NULL;
    }

    /**
     * Die aufbereitete Fassung einer Datei — derselbe Text, auf den sich die
     * Offsets in getFacts() beziehen.
     */
    public function getSource( string $path ): ?PreparedSource
    {
        return $this->sources->get( $path );
    }

    public function getSourceRepository(): SourceRepository
    {
        return $this->sources;
    }

    /** @return string[] */
    public function getFiles(): array
    {
        return array_keys( $this->nodes );
    }

    /**
     * Wie oft wird eine Datei im gesamten Graphen referenziert?
     */
    public function getReferenceCount( string $path ): int
    {
        return $this->referenceCounts[ $path ] ?? 0;
    }

    public function hasCycle( string $path ): bool
    {
        return isset( $this->cycles[ $path ] );
    }

    /** @return array<string, string> */
    public function getCycles(): array
    {
        return $this->cycles;
    }

    /** @return string[] */
    public function getMissing(): array
    {
        return array_values( array_unique( $this->missing ) );
    }

    /**
     * Alle Includes des Graphen, gebündelt nach Ursprungsdatei.
     *
     * @return array<string, FileInclude[]>
     */
    public function getAllIncludes(): array
    {
        return array_map( function ( $facts ) {
            return $facts->getIncludes();
        }, $this->nodes );
    }
}
