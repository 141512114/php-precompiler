<?php

/**
 * Tests zum Fragment-Cache (Spec und Plan vom 18.12.2026).
 *
 * Wird von tests/run.php eingebunden und nutzt dessen check() und must().
 * Die kleinen Projekte entstehen in einem temporären Ordner.
 */

use General\Analysis\IncludeGraph;
use General\File\Include\FileInclude;
use General\Fragment\FragmentAnalyzer;
use General\Fragment\FragmentReason;
use General\Fragment\FragmentVerdict;

$ffBase = realpath( sys_get_temp_dir() ) . '/phppc-frag-' . getmypid();

/**
 * Legt ein kleines Projekt an und liefert den Pfad der ersten Datei (Wurzel).
 *
 * @param array<string, string> $files Relativer Pfad => Inhalt.
 */
function fragFixture( string $name, array $files ): string
{
    global $ffBase;

    $dir = $ffBase . '/' . $name;

    foreach ( $files as $path => $content ) {

        $full = $dir . '/' . $path;

        if ( !is_dir( dirname( $full ) ) ) mkdir( dirname( $full ), 0777, TRUE );

        file_put_contents( $full, $content );

    }

    return must( realpath( $dir . '/' . array_key_first( $files ) ), "Fixture $name" );
}

/**
 * Einstufung des n-ten Includes einer Datei (Standard: Wurzel) im Graphen der Wurzel.
 */
function verdictAt( string $root, int $n = 0, ?string $file = NULL ): FragmentVerdict
{
    $graph    = ( new IncludeGraph() )->build( $root );
    $analyzer = new FragmentAnalyzer( $graph );
    $path     = must( realpath( $file ?? $root ), 'Datei' );
    $includes = must( $graph->getFacts( $path ), "Fakten $path" )->getIncludes();

    usort( $includes, static fn( FileInclude $a, FileInclude $b ) => $a->getStart() <=> $b->getStart() );

    return $analyzer->analyze( must( $includes[ $n ] ?? NULL, "Include $n in $path" ) );
}

/**
 * Grund einer Einstufung als Text, leer bei einem Fragment.
 */
function reasonOf( FragmentVerdict $verdict ): string
{
    return (string) ( $verdict->getReason() ?? '' );
}

echo "\n\033[1mFragment – Include-Stelle\033[0m\n";

$p = "<p>x</p>\n";

$v = verdictAt( fragFixture( 'aPlain', [ 'root.php' => "<?php require __DIR__ . '/p.php';\n", 'p.php' => $p ] ) );
check( 'Statisches Partial ist ein Fragment', $v->isFragment(), reasonOf( $v ) );
check( 'Fragment ohne Schlüssel und Konstanten', $v->getGetKeys() === [] && $v->getConstants() === [] );
check( 'Fragment-ID ist ein sha256', strlen( $v->getId() ) === 64 );
check( 'Fragment nennt seine Dateien', count( $v->getFiles() ) === 1 );

$v = verdictAt( fragFixture( 'aConstPath', [ 'root.php' => "<?php define( 'D', __DIR__ ); require D . '/p.php';\n", 'p.php' => $p ] ) );
check( 'Pfad mit Benutzerkonstante bleibt dynamisch (pfad)', reasonOf( $v ) === 'pfad', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'aValue', [ 'root.php' => "<?php \$x = include __DIR__ . '/p.php';\n", 'p.php' => $p ] ) );
check( 'Include als Wert bleibt dynamisch (wert)', $v->getReason()?->getCategory() === 'wert', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'aOnce', [ 'root.php' => "<?php require __DIR__ . '/p.php'; require_once __DIR__ . '/p.php';\n", 'p.php' => $p ] ) );
check( 'Datei mit *_once im Graphen bleibt dynamisch (once)', reasonOf( $v ) === 'once', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'aCond', [ 'root.php' => "<?php if ( TRUE ) { require __DIR__ . '/p.php'; }\n", 'p.php' => $p ] ) );
check( 'Include im if ist ein Fragment', $v->isFragment(), reasonOf( $v ) );

$v = verdictAt( fragFixture( 'aFunc', [ 'root.php' => "<?php function f() { require __DIR__ . '/p.php'; } f();\n", 'p.php' => $p ] ) );
check( 'Include in einer Funktion ist ein Fragment', $v->isFragment(), reasonOf( $v ) );

check( 'Grund mit Detail', (string) new FragmentReason( 'variable', '$rows' ) === 'variable: $rows' );
check( 'Grund ohne Detail', (string) new FragmentReason( 'wert' ) === 'wert' );
