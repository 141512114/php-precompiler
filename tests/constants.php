<?php

/**
 * Tests zur Konstantenauflösung (Spec vom 29.11.2026, Plan korrigiert am 17.12.2026).
 *
 * Wird von tests/run.php eingebunden und nutzt dessen check() und must().
 * Die kleinen Projekte für den Graphen entstehen hier in einem temporären
 * Ordner, damit jeder Fall auf einen Blick lesbar bleibt.
 */

use General\Analysis\ConstantDefinition;
use General\Analysis\ConstantTable;
use General\Analysis\CoverageReport;
use General\Analysis\IncludeGraph;
use General\Analysis\PathExpression;
use General\Analysis\ResolvedInclude;
use General\Analysis\TokenScanner;
use General\Compile\Compiler;
use General\File\Include\FileInclude;
use General\Preload\RecordingSet;

$cfBase = realpath( sys_get_temp_dir() ) . '/phppc-const-' . getmypid();

/**
 * Legt ein kleines Projekt an und liefert den Pfad der ersten Datei (Wurzel).
 *
 * @param array<string, string> $files Relativer Pfad => Inhalt.
 */
function constFixture( string $name, array $files ): string
{
    global $cfBase;

    $dir = $cfBase . '/' . $name;

    foreach ( $files as $path => $content ) {

        $full = $dir . '/' . $path;

        if ( !is_dir( dirname( $full ) ) ) mkdir( dirname( $full ), 0777, TRUE );

        file_put_contents( $full, $content );

    }

    return must( realpath( $dir . '/' . array_key_first( $files ) ), "Fixture $name" );
}

/**
 * Auflösungen des n-ten Includes mit Konstanten in einer Datei des Graphen.
 *
 * @return list<ResolvedInclude>
 */
function resolutionsAt( IncludeGraph $graph, string $file, int $n = 0 ): array
{
    $facts = must( $graph->getSource( must( realpath( $file ), $file ) ), "Quelle $file" )->getFacts();
    $found = array_values( array_filter(
        $facts->getIncludes(),
        static fn( FileInclude $i ) => $i->getPathExpression()?->hasConstants() === TRUE
    ) );

    return isset( $found[ $n ] ) ? $graph->getResolutions( $found[ $n ] ) : [];
}

/**
 * Tokens eines Ausdrucks für PathExpression::fromTokens().
 *
 * @return PhpToken[]
 */
function exprTokens( string $expression ): array
{
    return array_slice( PhpToken::tokenize( "<?php $expression;" ), 1, -1 );
}

/**
 * Enthält einer der Gründe den Text?
 *
 * @param string[] $reasons
 */
function reasonsContain( array $reasons, string $needle ): bool
{
    foreach ( $reasons as $reason ) {
        if ( str_contains( $reason, $needle ) ) return TRUE;
    }

    return FALSE;
}

####################################################################
echo "\n\033[1mKonstanten – Ausdrücke\033[0m\n";
####################################################################

$e = PathExpression::fromTokens( exprTokens( "ABSPATH . WPINC . '/load.php'" ) );
check( 'Konstante bleibt symbolisch', $e->getConstantNames() === [ 'ABSPATH', 'WPINC' ] && $e->isStatic() && $e->resolve( '/x/y.php' ) === NULL );
check( 'resolveWith setzt Werte ein', $e->resolveWith( '/x/y.php', fn( $n ) => [ 'ABSPATH' => '/srv/', 'WPINC' => 'wp-includes' ][ $n ] ?? NULL ) === '/srv/wp-includes/load.php' );
check( 'Unbekannte Konstante ergibt NULL', $e->resolveWith( '/x/y.php', fn( $n ) => NULL ) === NULL );

$e = PathExpression::fromTokens( exprTokens( "'v' . 2 . TRUE . null . 0x10" ) );
check( 'Ganzzahl, true und null verketten wie PHP', $e->resolve( '/x/y.php' ) === 'v2116' );

$f = PathExpression::fromTokens( exprTokens( "__DIR__ . DIRECTORY_SEPARATOR . 'x.php'" ) );
check( 'Eingebaute Konstante bleibt dynamisch', !$f->isStatic() && str_contains( (string) $f->getReason(), 'DIRECTORY_SEPARATOR' ) );

$g = PathExpression::fromTokens( exprTokens( "\\Foo\\BAR . '/x.php'" ) );
check( 'Qualifizierter Name bleibt erhalten', $g->getConstantNames() === [ 'Foo\BAR' ] && $g->getConstantReferences() === [ '\Foo\BAR' ] );

$h = PathExpression::fromTokens( exprTokens( "dirname( '/srv/app/index.php' ) . '/x.php'" ) );
check( 'dirname() eines Literals wird ausgewertet', $h->resolve( '/x/y.php' ) === '/srv/app/x.php' );

$i = PathExpression::fromTokens( exprTokens( "foo() . '/x.php'" ) );
check( 'Funktionsaufruf bleibt dynamisch', !$i->isStatic() );

####################################################################
echo "\n\033[1mKonstanten – Tabelle\033[0m\n";
####################################################################

$t = new ConstantTable();
$t->define( 'A', '1', ConstantTable::KIND_TOP, 'a.php:1' );
$t->define( 'A', '2', ConstantTable::KIND_TOP, 'b.php:3' );
check( 'Erster Wert gewinnt, Abweichung ist mehrdeutig', $t->lookup( 'A', NULL ) === '1' && $t->isAmbiguous( 'A', NULL ) && reasonsContain( $t->reasons( 'A', NULL ), 'b.php:3' ) );

$t->define( 'B', 'x', ConstantTable::KIND_TOP, 'a.php:2' );
$t->define( 'B', 'x', ConstantTable::KIND_GUARDED, 'a.php:4' );
check( 'Gleicher Wert bleibt eindeutig', !$t->isAmbiguous( 'B', NULL ) );

$t->define( 'B2', 'x', ConstantTable::KIND_TOP, 'a.php:5' );
$t->define( 'B2', 'y', ConstantTable::KIND_GUARDED, 'a.php:6' );
check( 'Guarded bei schon definiert behält ersten Wert', $t->lookup( 'B2', NULL ) === 'x' && $t->isAmbiguous( 'B2', NULL ) );

$t->define( 'C', '2', ConstantTable::KIND_FUNCTION, 'f.php:1' );
$notDefined = !$t->isDefined( 'C', NULL );
$t->define( 'C', '1', ConstantTable::KIND_TOP, 'a.php:7' );
check( 'Kandidatin aus Funktion macht mehrdeutig, setzt aber nicht', $notDefined && $t->lookup( 'C', NULL ) === '1' && $t->isAmbiguous( 'C', NULL ) );

$t->define( 'D', 'g', ConstantTable::KIND_TOP, 'a.php:8' );
check( 'Namensraum-Rückfall auf global', $t->lookup( 'D', 'Foo' ) === 'g' );
$t->define( 'Foo\D', 'n', ConstantTable::KIND_TOP, 'a.php:9' );
check( 'Namensraum-Konstante hat Vorrang', $t->lookup( 'D', 'Foo' ) === 'n' && $t->lookup( 'D', NULL ) === 'g' && $t->lookup( '\D', 'Foo' ) === 'g' );

$t->define( 'E', NULL, ConstantTable::KIND_TOP, 'a.php:10' );
check( 'Wert unbekannt ist definiert, aber lookup NULL', $t->isDefined( 'E', NULL ) && $t->lookup( 'E', NULL ) === NULL );

$t->define( 'F', '/x/', ConstantTable::KIND_TOP, 'a.php:11', [ [ 'A', NULL ] ] );
check( 'Abgeleitet von mehrdeutiger Konstante ist mehrdeutig', $t->isAmbiguous( 'F', NULL ) && reasonsContain( $t->reasons( 'F', NULL ), 'abgeleitet' ) );

$t1 = new ConstantTable();
$t2 = new ConstantTable();
$t3 = new ConstantTable();
$t1->define( 'X', 'a', ConstantTable::KIND_TOP, '-' );
$t2->define( 'X', 'b', ConstantTable::KIND_TOP, '-' );
$t3->define( 'X', 'a', ConstantTable::KIND_TOP, '-' );
check( 'Fingerprint ändert sich mit dem Wert', $t1->fingerprint( [ 'X' ], NULL ) !== $t2->fingerprint( [ 'X' ], NULL ) && $t1->fingerprint( [ 'X' ], NULL ) === $t3->fingerprint( [ 'X' ], NULL ) );

$t4 = new ConstantTable();
$t4->beginReadLog();
$t4->lookup( 'Y', NULL );
$t4->beginReadLog();
$t4->lookup( 'Z', NULL );
$inner = $t4->endReadLog();
$outer = $t4->endReadLog();
check( 'Lese-Protokoll erfasst auch die eingebundenen Zugriffe', array_keys( $inner ) === [ '|Z' ] && array_keys( $outer ) === [ '|Y', '|Z' ] );
$t4->define( 'Z', 'z', ConstantTable::KIND_TOP, '-' );
check( 'Protokoll passt nicht mehr, wenn sich ein gelesener Wert ändert', $t4->matchesLog( [ '|Y' => '-' ] ) && !$t4->matchesLog( $outer ) );

$t5 = new ConstantTable();
$t5->seed( [ 'S' => 's' ], 'Laufzeit' );
$copy = $t5->copy();
$copy->define( 'T', 't', ConstantTable::KIND_TOP, '-' );
check( 'seed setzt Werte, copy ist unabhängig', $t5->lookup( 'S', NULL ) === 's' && !$t5->isDefined( 'T', NULL ) && $copy->lookup( 'T', NULL ) === 't' );

####################################################################
echo "\n\033[1mKonstanten – Scanner\033[0m\n";
####################################################################

$scanSrc = <<<'PHP'
<?php
define( 'A', '/srv/' );
require A . 'x.php';
const B = A . 'y', C = 3;
if ( ! defined( 'D' ) ) define( 'D', 'd' );
if ( ! defined( 'E' ) ) { define( 'E', 'e' ); } else { define( 'E', 'e2' ); }
defined( 'F' ) || define( 'F', true );
if ( ! defined( 'Other' ) ) define( 'G', 'g' );
define( $n, 1 );
define( 'H', foo() );
define( 'I', 'i', true );
function wp_initial_constants() { define( 'J', 'j' ); require J . 'a.php'; }
class K { const L = 1; function m() { define( 'M', 1 ); } }
$o->define( 'N', 1 );
use const Bar\BAZ;
PHP;

$facts = ( new TokenScanner() )->scanSource( $scanSrc, '/tmp/x.php' );
$defs  = [];

foreach ( $facts->getEvents() as $event ) {
    // Der erste Treffer je Name und Zeile zählt (if und else stehen auf einer Zeile)
    if ( $event instanceof ConstantDefinition ) $defs[ $event->name() . '@' . $event->line() ] ??= $event;
}

$kinds = array_map( static fn( $ev ) => $ev instanceof ConstantDefinition ? 'def:' . $ev->name() : 'inc', array_slice( $facts->getEvents(), 0, 4 ) );
check( 'define und const in Reihenfolge mit Includes', $kinds === [ 'def:A', 'inc', 'def:B', 'def:C' ], implode( ',', $kinds ) );
check( 'Guarded erkannt mit und ohne Klammern', $defs[ 'D@5' ]->guarded() && $defs[ 'E@6' ]->guarded() && !$defs[ 'E@6' ]->conditional() );
check( 'else eines Guards ist conditional', isset( $defs[ 'E@6' ] ) && count( array_filter( $facts->getEvents(), static fn( $ev ) => $ev instanceof ConstantDefinition && $ev->name() === 'E' && !$ev->guarded() && $ev->conditional() ) ) === 1 );
check( 'defined() || define() ist guarded', $defs[ 'F@7' ]->guarded() );
check( 'Anderer Name im defined() ist nur conditional', !$defs[ 'G@8' ]->guarded() && $defs[ 'G@8' ]->conditional() );
check( 'define in Funktion gehört zum Funktionsrumpf', isset( $facts->getFunctionEvents()[ 'wp_initial_constants' ] ) && count( $facts->getFunctionEvents()[ 'wp_initial_constants' ] ) === 2 && !isset( $defs[ 'J@12' ] ) );
check( 'define in Methode ist verwaist', count( $facts->getOrphanFunctionEvents() ) === 1 );
check( 'Klassenkonstante, Methodenaufruf und use const sind keine Definitionen', !isset( $defs[ 'L@13' ] ) && !isset( $defs[ 'N@14' ] ) && !isset( $defs[ 'BAZ@15' ] ) );
check( 'define mit Variablenname ignoriert', count( array_filter( array_keys( $defs ), static fn( $k ) => str_ends_with( $k, '@9' ) ) ) === 0 );
check( 'define mit Funktionsaufruf im Wert hat value NULL', $defs[ 'H@10' ]->value() === NULL );
check( 'define mit drittem Argument erkannt', $defs[ 'I@11' ]->value()?->resolve( '/x' ) === 'i' );
check( 'Bestehende getIncludes() enthält weiter alle Includes', count( $facts->getIncludes() ) === 2 );

$nsFacts = ( new TokenScanner() )->scanSource( "<?php\nnamespace Foo;\nconst X = 1;\ndefine( 'Y', 2 );\n", '/tmp/n.php' );
$nsDefs  = array_values( array_filter( $nsFacts->getEvents(), static fn( $ev ) => $ev instanceof ConstantDefinition ) );
check( 'const im Namensraum ist qualifiziert, define bleibt global', $nsDefs[ 0 ]->name() === 'Foo\X' && $nsDefs[ 1 ]->name() === 'Y' && $nsDefs[ 1 ]->namespace() === 'Foo' );

####################################################################
echo "\n\033[1mKonstanten – Graph\033[0m\n";
####################################################################

$root = constFixture( 'defThenUse', [
    'root.php'     => "<?php\nrequire __DIR__ . '/conf.php';\nrequire BASE . 'x.php';\n",
    'conf.php'     => "<?php\ndefine( 'BASE', __DIR__ . '/inc/' );\n",
    'inc/x.php'    => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
$r     = resolutionsAt( $graph, $root );
check( 'Definition in A gilt in B nach dem Include', count( $r ) === 1 && $r[ 0 ]->target() === realpath( dirname( $root ) . '/inc/x.php' ) && $r[ 0 ]->safe() && in_array( $r[ 0 ]->target(), $graph->getFiles(), TRUE ) );
check( 'resolveTarget liefert das Ziel der Auflösung', $graph->resolveTarget( must( $graph->getFacts( $root ), 'root' )->getIncludes()[ 1 ] ) === $r[ 0 ]->target() );

$root  = constFixture( 'useBeforeDef', [
    'root.php' => "<?php\nrequire X . '/a.php';\ndefine( 'X', __DIR__ );\n",
    'a.php'    => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
$r     = resolutionsAt( $graph, $root );
check( 'Benutzung vor Definition ist unbekannt', count( $r ) === 1 && $r[ 0 ]->target() === NULL && !$r[ 0 ]->safe() && reasonsContain( $r[ 0 ]->reasons(), 'Konstante X unbekannt' ) && count( $graph->getFiles() ) === 1 );

$root  = constFixture( 'guardedSame', [
    'root.php' => "<?php\ndefine( 'G', __DIR__ . '/' );\nif ( ! defined( 'G' ) ) define( 'G', __DIR__ . '/' );\nrequire G . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( 'Guarded mit gleichem Wert bleibt sicher', count( $r ) === 1 && $r[ 0 ]->safe() );

$root  = constFixture( 'guardedOther', [
    'root.php' => "<?php\ndefine( 'G', __DIR__ . '/' );\nif ( ! defined( 'G' ) ) define( 'G', '/anders/' );\nrequire G . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( 'Guarded mit abweichendem Wert ist unsicher', count( $r ) === 1 && !$r[ 0 ]->safe() && $r[ 0 ]->target() !== NULL && reasonsContain( $r[ 0 ]->reasons(), 'G mehrdeutig' ) );

$root  = constFixture( 'ifElse', [
    'root.php'  => "<?php\nif ( \$x ) {\n    define( 'P', __DIR__ . '/a/' );\n} else {\n    define( 'P', __DIR__ . '/b/' );\n}\nrequire P . 'f.php';\n",
    'a/f.php'   => "<?php\n",
    'b/f.php'   => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( 'if/else mit zwei Werten ist mehrdeutig', count( $r ) === 1 && !$r[ 0 ]->safe() && reasonsContain( $r[ 0 ]->reasons(), 'root.php:3' ) && reasonsContain( $r[ 0 ]->reasons(), 'root.php:5' ) );

$root  = constFixture( 'namespaced', [
    'root.php' => "<?php\nnamespace App;\nconst DIR = __DIR__ . '/';\nrequire DIR . 'a.php';\nrequire \\App\\DIR . 'b.php';\n",
    'a.php'    => "<?php\n",
    'b.php'    => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
check( 'const im Namensraum aufgelöst', ( resolutionsAt( $graph, $root, 0 )[ 0 ] ?? NULL )?->safe() === TRUE && ( resolutionsAt( $graph, $root, 1 )[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/b.php' ) );

$root  = constFixture( 'defineInFunction', [
    'root.php' => "<?php\ndefine( 'Q', __DIR__ . '/' );\nfunction f() { define( 'Q', '/anders/' ); }\nrequire Q . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( 'define in nie aufgerufener Funktion macht mehrdeutig', count( $r ) === 1 && $r[ 0 ]->target() !== NULL && !$r[ 0 ]->safe() );

$root  = constFixture( 'includeInFunction', [
    'root.php' => "<?php\ndefine( 'R', __DIR__ . '/' );\nfunction g() { require R . 'fn.php'; }\n",
    'fn.php'   => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
$r     = resolutionsAt( $graph, $root );
check( 'Include in Funktion wird unsicher verfolgt', count( $r ) === 1 && !$r[ 0 ]->safe() && reasonsContain( $r[ 0 ]->reasons(), 'Include in Funktion' ) && in_array( realpath( dirname( $root ) . '/fn.php' ), $graph->getFiles(), TRUE ) );

$root  = constFixture( 'onceTwice', [
    'root.php'  => "<?php\nrequire_once __DIR__ . '/once.php';\ndefine( 'T', 'x' );\nrequire_once __DIR__ . '/once.php';\n",
    'once.php'  => "<?php\nrequire __DIR__ . '/' . T . '.php';\n",
    'x.php'     => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
$r     = resolutionsAt( $graph, dirname( $root ) . '/once.php' );
check( 'require_once zweimal, Tabelle dazwischen geändert, nur einmal durchlaufen', count( $r ) === 1 && $r[ 0 ]->target() === NULL && reasonsContain( $r[ 0 ]->reasons(), 'T unbekannt' ) );

$root  = constFixture( 'plainTwice', [
    'root.php'  => "<?php\ninclude __DIR__ . '/b.php';\ndefine( 'Y', 'v1' );\ninclude __DIR__ . '/b.php';\n",
    'b.php'     => "<?php\ninclude __DIR__ . '/c.php';\n",
    'c.php'     => "<?php\ninclude __DIR__ . '/' . Y . '.php';\n",
    'v1.php'    => "<?php\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
$r     = resolutionsAt( $graph, dirname( $root ) . '/c.php' );
check( 'Kind mit geändertem Wert wird erneut durchlaufen (Fingerprint transitiv)', count( $r ) === 2 && in_array( realpath( dirname( $root ) . '/v1.php' ), $graph->getFiles(), TRUE ) && reasonsContain( $r[ 1 ]->reasons(), 'mehrdeutig aufgelöst' ) );

$root  = constFixture( 'cycle', [
    'a.php' => "<?php\ndefine( 'C', __DIR__ . '/' );\nrequire C . 'b.php';\n",
    'b.php' => "<?php\nrequire C . 'a.php';\n",
] );
$graph = ( new IncludeGraph() )->build( $root );
check( 'Zyklus mit Konstanten terminiert', count( $graph->getFiles() ) === 2 && $graph->hasCycle( $root ) );

$root  = constFixture( 'constFromConst', [
    'root.php'  => "<?php\ndefine( 'A1', __DIR__ . '/' );\ndefine( 'B1', A1 . 'sub/' );\nrequire B1 . 'x.php';\n",
    'sub/x.php' => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( 'Konstante aus Konstante', ( $r[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/sub/x.php' ) && $r[ 0 ]->safe() );

$root  = constFixture( 'dirOfDefiner', [
    'root.php'   => "<?php\nrequire __DIR__ . '/conf/c.php';\nrequire HOME . 'x.php';\n",
    'conf/c.php' => "<?php\ndefine( 'HOME', __DIR__ . '/../lib/' );\n",
    'lib/x.php'  => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), $root );
check( '__DIR__ im Wert bezieht sich auf die definierende Datei', ( $r[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/lib/x.php' ) );

$root  = constFixture( 'relativeValue', [
    'root.php'       => "<?php\nrequire __DIR__ . '/conf/c.php';\nrequire __DIR__ . '/sub/user.php';\n",
    'conf/c.php'     => "<?php\ndefine( 'INC', 'inc' );\n",
    'conf/inc/x.php' => "<?php\n",
    'sub/user.php'   => "<?php\nrequire INC . '/x.php';\n",
    'sub/inc/x.php'  => "<?php\n",
] );
$r = resolutionsAt( ( new IncludeGraph() )->build( $root ), dirname( $root ) . '/sub/user.php' );
check( 'Relativer Konstantenwert relativ zur einbindenden Datei', ( $r[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/sub/inc/x.php' ) );

// Raute: Jede Ebene hat zwei Dateien, beide binden die zwei der nächsten Ebene ein.
// Ohne Überspringen wären das 2^12 Wege.
$diamond = [ 'root.php' => "<?php\ninclude __DIR__ . '/a1.php';\ninclude __DIR__ . '/b1.php';\n" ];

for ( $level = 1; $level <= 12; $level++ ) {

    $next = $level < 12 ? "include __DIR__ . '/a" . ( $level + 1 ) . ".php';\ninclude __DIR__ . '/b" . ( $level + 1 ) . ".php';\n" : '';

    $diamond[ "a$level.php" ] = "<?php\n$next";
    $diamond[ "b$level.php" ] = "<?php\n$next";

}

$root  = constFixture( 'diamond', $diamond );
$graph = ( new IncludeGraph() )->build( $root );
check( 'Raute über 12 Ebenen bleibt linear', count( $graph->getFiles() ) === 25 && $graph->getWalkCount() <= 4 * 25, 'Durchläufe: ' . $graph->getWalkCount() );
check( 'Raute: Referenzzähler wie beim vollständigen Durchlauf', $graph->getReferenceCount( realpath( dirname( $root ) . '/a3.php' ) ?: '' ) === 4 && $graph->getReferenceCount( realpath( dirname( $root ) . '/b12.php' ) ?: '' ) === 2048 );

// Gegenprobe mit Laufzeitwerten (Ansatz 3, nur hier im Test)
$root = constFixture( 'runtime', [
    'root.php'          => "<?php\nnamespace Site;\nrequire __DIR__ . '/wp-config.php';\nrequire ABSPATH . WPINC . '/load.php';\nconst LOCAL = ABSPATH . 'local';\nif ( ! defined( 'ABSPATH' ) ) define( 'ABSPATH', __DIR__ . '/' );\n",
    'wp-config.php'     => "<?php\ndefine( 'ABSPATH', __DIR__ . '/' );\ndefine( 'WPINC', 'wp-includes' );\ndefined( 'DEBUG' ) || define( 'DEBUG', false );\nconst LIMIT = 64;\n",
    'wp-includes/load.php' => "<?php\ndefine( 'LOADED', ABSPATH . WPINC . '/load.php' );\nrequire_once ABSPATH . WPINC . '/more.php';\n",
    'wp-includes/more.php' => "<?php\ndefine( 'MORE', true );\n",
] );
$graph   = ( new IncludeGraph() )->build( $root );
$table   = $graph->getConstantTable();
$script  = '$c = []; require ' . var_export( $root, TRUE ) . '; foreach ( get_defined_constants( TRUE )["user"] ?? [] as $k => $v ) $c[ $k ] = is_bool( $v ) ? ( $v ? "1" : "" ) : (string) $v; echo json_encode( $c );';
$runtime = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $script ) . ' 2>/dev/null' ), TRUE );
$runtime = is_array( $runtime ) ? $runtime : [];
$compared = 0;
$wrong    = [];

foreach ( $table->names() as $name ) {

    if ( $table->isAmbiguous( $name, NULL ) || $table->lookup( $name, NULL ) === NULL ) continue;

    $compared++;

    if ( ( $runtime[ $name ] ?? NULL ) !== $table->lookup( $name, NULL ) ) $wrong[] = $name;

}

check( 'Gegenprobe: Laufzeitwerte gelesen', count( $runtime ) >= 7, json_encode( $runtime ) ?: '' );
check( 'Jeder sichere Wert stimmt mit der Laufzeit überein', $compared >= 7 && $wrong === [], 'verglichen: ' . $compared . ', abweichend: ' . implode( ', ', $wrong ) );

// Polyfill einer eingebauten Konstante (wie sodium_compat): Zur Laufzeit gilt
// der eingebaute Wert, der Zweig mit dem Polyfill läuft gar nicht.
$root  = constFixture( 'polyfill', [
    'root.php'     => "<?php\nif ( ! extension_loaded( 'x' ) ) require __DIR__ . '/compat.php';\n",
    'compat.php'   => "<?php\nconst E_ALL = 1;\nconst OWN_CONST = 2;\n",
] );
$table = ( new IncludeGraph() )->build( $root )->getConstantTable();
check( 'Polyfill einer eingebauten Konstante ist mehrdeutig', $table->isAmbiguous( 'E_ALL', NULL ) && reasonsContain( $table->reasons( 'E_ALL', NULL ), 'eingebaute Konstante' ) && !$table->isAmbiguous( 'OWN_CONST', NULL ) );

####################################################################
echo "\n\033[1mKonstanten – Laufzeitwerte (Ansatz 3)\033[0m\n";
####################################################################

$root = constFixture( 'seeded', [
    'root.php' => "<?php\nrequire BASE . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
$seed = new ConstantTable();
$seed->seed( [ 'BASE' => dirname( $root ) . '/' ], 'Laufzeit' );
$r = resolutionsAt( ( new IncludeGraph( NULL, $seed ) )->build( $root ), $root );
check( 'Vorab gesetzter Wert löst Pfad auf', ( $r[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/a.php' ) && $r[ 0 ]->safe() );
check( 'Ohne Vorab-Werte bleibt der Pfad unbekannt', ( resolutionsAt( ( new IncludeGraph() )->build( $root ), $root )[ 0 ] ?? NULL )?->target() === NULL );

$root = constFixture( 'seededOther', [
    'root.php' => "<?php\ndefine( 'BASE', '/anders/' );\nrequire BASE . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
$seed = new ConstantTable();
$seed->seed( [ 'BASE' => dirname( $root ) . '/' ], 'Laufzeit' );
$r = resolutionsAt( ( new IncludeGraph( NULL, $seed ) )->build( $root ), $root );
check( 'Abweichende Definition im Code macht vorab gesetzten Wert mehrdeutig', ( $r[ 0 ] ?? NULL )?->target() === realpath( dirname( $root ) . '/a.php' ) && !$r[ 0 ]->safe() );

####################################################################
echo "\n\033[1mKonstanten – Compiler\033[0m\n";
####################################################################

$root = constFixture( 'compile', [
    'root.php'  => "<?php\ndefine( 'PART', __DIR__ . '/' );\ninclude PART . 'part.php';\ninclude __DIR__ . '/plain.php';\n",
    'part.php'  => "<?php\necho 'p';\n",
    'plain.php' => "<?php\necho 'q';\n",
] );
$compiled = ( new Compiler() )->compile( $root );
$blockers = [];

foreach ( $compiled->getSkipped() as $skipped ) {
    array_push( $blockers, ...$skipped[ 'report' ]->getBlockers() );
}

check( 'Konstantenpfad wird nicht eingebettet', in_array( 'Pfad hängt von Konstante PART ab – wird nicht eingebettet.', $blockers, TRUE ), implode( ' | ', $blockers ) );
check( 'Include ohne Konstante wird weiter eingebettet', count( $compiled->getInlined() ) === 1 );

$phppc = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/bin/phppc' );
$root  = constFixture( 'analyzeOut', [
    'root.php' => "<?php\nif ( \$x ) define( 'W', __DIR__ . '/' ); else define( 'W', '/anders/' );\nrequire W . 'a.php';\n",
    'a.php'    => "<?php\n",
] );
exec( $phppc . ' analyze ' . escapeshellarg( $root ) . ' 2>&1', $analyzeOut, $analyzeExit );
$analyzeText = implode( "\n", $analyzeOut );
check( 'analyze zeigt Stufe und Konstanten', $analyzeExit === 0 && str_contains( $analyzeText, 'unsicher' ) && str_contains( $analyzeText, 'W mehrdeutig' ) && str_contains( $analyzeText, 'Konstanten: W' ), $analyzeText );

####################################################################
echo "\n\033[1mCoverage\033[0m\n";
####################################################################

$root = constFixture( 'coverage', [
    'index.php'      => "<?php\nrequire __DIR__ . '/conf.php';\nrequire BASE . 'core.php';\nfunction later() { require BASE . 'late.php'; }\ninclude \$plugin;\n",
    'conf.php'       => "<?php\ndefine( 'BASE', __DIR__ . '/' );\n",
    'core.php'       => "<?php\n",
    'late.php'       => "<?php\n",
    'plugin.php'     => "<?php\n",
    'unused.php'     => "<?php\n",
] );
$dir = dirname( $root );
mkdir( $cfBase . '/coverage-rec' );
file_put_contents( $cfBase . '/coverage-rec/a.ndjson',
    json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ "$dir/index.php", "$dir/conf.php", "$dir/core.php", "$dir/plugin.php" ] ] ) . "\n"
    . json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ "$dir/index.php", "$dir/conf.php", "$dir/core.php", "$dir/late.php" ] ] ) . "\n"
    . json_encode( [ 'uri' => '/shop', 'method' => 'GET', 'status' => 200, 'files' => [ "$dir/index.php" ] ] ) . "\n"
);
$set    = RecordingSet::fromDirectory( $cfBase . '/coverage-rec', dirname( __DIR__ ) . '/bin/preload-recorder.php' );
$report = CoverageReport::build( ( new IncludeGraph() )->build( $root ), $set );
check( 'RecordingSet liefert die Einstiegspunkte', $set->uris() === [ '/' => 2, '/shop' => 1 ] );
check( 'Coverage zählt gefunden, fehlend, zusätzlich', $report->recorded() === 5 && count( $report->found() ) === 4 && $report->missing() === [ "$dir/plugin.php" ] && $report->extra() === [], json_encode( $report->toArray() ) ?: '' );
check( 'Quote stimmt', abs( $report->ratio() - 0.8 ) < 1e-9 );
check( 'Unsicher erreichte Datei zählt als unsafe', $report->foundUnsafe() === 1 && $report->foundSafe() === 3 );
check( 'Lückengründe nennen den dynamischen Pfad', reasonsContain( array_keys( $report->gapReasons() ), 'Variable $plugin' ) );
check( 'Annahmen stehen im Bericht', count( $report->assumptions() ) === 3 && $report->toArray()[ 'mode' ] === 'static' );

$reportFile = $cfBase . '/coverage.json';
exec( $phppc . ' coverage ' . escapeshellarg( $root ) . ' ' . escapeshellarg( $cfBase . '/coverage-rec' ) . ' --report=' . escapeshellarg( $reportFile ) . ' 2>&1', $covOut, $covExit );
$covJson = json_decode( (string) @file_get_contents( $reportFile ), TRUE );
check( 'CLI coverage schreibt JSON', $covExit === 0 && is_array( $covJson ) && isset( $covJson[ 'ratio' ], $covJson[ 'assumptions' ] ), implode( "\n", $covOut ) );

file_put_contents( $cfBase . '/constants.json', json_encode( [ 'constants' => [ 'BASE' => "$dir/" ] ] ) );
$runtimeRoot = constFixture( 'coverageRuntime', [ 'index.php' => "<?php\nrequire BASE . 'core.php';\n" ] );
file_put_contents( $cfBase . '/coverageRuntime/core.php', "<?php\n" );
file_put_contents( $cfBase . '/constants.json', json_encode( [ 'constants' => [ 'BASE' => $cfBase . '/coverageRuntime/' ] ] ) );
exec( $phppc . ' coverage ' . escapeshellarg( $runtimeRoot ) . ' ' . escapeshellarg( $cfBase . '/coverage-rec' ) . ' --constants=' . escapeshellarg( $cfBase . '/constants.json' ) . ' --report=' . escapeshellarg( $reportFile ) . ' 2>&1', $covOut2, $covExit2 );
$covJson2 = json_decode( (string) @file_get_contents( $reportFile ), TRUE );
check( 'CLI coverage mit Laufzeitwerten', $covExit2 === 0 && is_array( $covJson2 ) && ( $covJson2[ 'mode' ] ?? NULL ) === 'runtime' && ( $covJson2[ 'graph_files' ] ?? 0 ) === 2, implode( "\n", $covOut2 ) );

exec( 'rm -rf ' . escapeshellarg( $cfBase ) );
