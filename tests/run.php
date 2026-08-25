<?php

/**
 * Minimaler Test-Runner ohne externe Abhängigkeiten.
 *
 * Sobald PHPUnit im Projekt liegt, sollten diese Fälle dorthin wandern.
 * Bis dahin gilt: lieber ein einfacher Runner als gar keine Tests — bei einem
 * Werkzeug, das fremden Code transformiert, ist eine Testsuite kein Extra.
 *
 * Aufruf:  php tests/run.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use General\Analysis\IncludeGraph;
use General\Analysis\InlineSafetyChecker;
use General\Analysis\TokenScanner;
use General\Cache\FileCache;
use General\Compile\Compiler;

$fixtures = __DIR__ . '/fixtures';

$passed = 0;
$failed = 0;
$failures = [];

/**
 * Prüft eine Bedingung und protokolliert das Ergebnis.
 */
function check( string $name, bool $condition, string $detail = '' ): void
{
    global $passed, $failed, $failures;

    if ( $condition ) {

        $passed++;
        printf( "  \033[32m✓\033[0m %s\n", $name );

    } else {

        $failed++;
        $failures[] = $name . ( $detail !== '' ? " — $detail" : '' );
        printf( "  \033[31m✗\033[0m %s%s\n", $name, $detail !== '' ? "  ($detail)" : '' );

    }
}

/**
 * Baut Graph und Prüfer für eine Fixture-Wurzeldatei.
 *
 * @return array{0: IncludeGraph, 1: InlineSafetyChecker}
 */
function analyse( string $root ): array
{
    $graph   = ( new IncludeGraph( new TokenScanner() ) )->build( $root );
    $checker = new InlineSafetyChecker( $graph );

    return [ $graph, $checker ];
}

/**
 * Liefert das erste Include der Wurzeldatei samt Prüfbericht.
 */
function firstIncludeReport( string $root ): array
{
    [ $graph, $checker ] = analyse( $root );

    $facts    = $graph->getFacts( realpath( $root ) );
    $includes = $facts?->getIncludes() ?? [];

    if ( $includes === [] ) return [ NULL, NULL, $graph ];

    return [ $includes[ 0 ], $checker->check( $includes[ 0 ] ), $graph ];
}

/**
 * Prüft, ob einer der Blocker den gesuchten Text enthält.
 */
function blockerMatches( ?object $report, string $needle ): bool
{
    if ( $report === NULL ) return FALSE;

    foreach ( $report->getBlockers() as $blocker ) {

        if ( stripos( $blocker, $needle ) !== FALSE ) return TRUE;

    }

    return FALSE;
}

####################################################################
echo "\n\033[1mPositivfall — darf eingebettet werden\033[0m\n";
####################################################################

[ $include, $report ] = firstIncludeReport( "$fixtures/safe/root.php" );

check( 'Include wird gefunden', $include !== NULL );
check( 'Pfad ist statisch aufgelöst', $include?->hasStaticPath() === TRUE );
check(
    'Als einbettbar eingestuft',
    $report?->isSafe() === TRUE,
    $report === NULL ? 'kein Bericht' : implode( ' | ', $report->getBlockers() )
);

####################################################################
echo "\n\033[1mNegativfälle — dürfen NICHT eingebettet werden\033[0m\n";
####################################################################

$negativeCases = [
    'top-level return in der Zieldatei' => [ 'topLevelReturn/root.php', 'return' ],
    '__DIR__ in der Zieldatei'          => [ 'magicConstants/root.php', '__DIR__' ],
    'require_once mehrfach erreicht'    => [ 'onceMultiple/root.php',   'mehrfach' ],
    'bedingtes Include'                 => [ 'conditional/root.php',    'bedingten' ],
    'Include in Wert-Position'          => [ 'valuePosition/root.php',  'Wert' ],
    'Include innerhalb einer Funktion'  => [ 'inFunction/root.php',     'Funktion' ],
    'declare() in der Zieldatei'        => [ 'declareStmt/root.php',    'declare' ],
    'abweichender Namespace'            => [ 'namespaceMismatch/root.php', 'Namespace' ],
];

foreach ( $negativeCases as $label => [ $file, $needle ] ) {

    [ , $report ] = firstIncludeReport( "$fixtures/$file" );

    check(
        "$label → blockiert",
        $report !== NULL && !$report->isSafe(),
        $report === NULL ? 'kein Include gefunden' : 'wurde fälschlich freigegeben'
    );

    check(
        "$label → korrekt begründet",
        blockerMatches( $report, $needle ),
        $report === NULL ? '-' : implode( ' | ', $report->getBlockers() )
    );

}

####################################################################
echo "\n\033[1mDynamische Pfade\033[0m\n";
####################################################################

[ $graph ] = analyse( "$fixtures/dynamicPath/root.php" );

$dynamicIncludes = $graph->getFacts( realpath( "$fixtures/dynamicPath/root.php" ) )->getIncludes();

check( 'Beide dynamischen Includes werden erfasst', count( $dynamicIncludes ) === 2, 'gefunden: ' . count( $dynamicIncludes ) );
check( 'Verkettung mit Variable ist nicht statisch', $dynamicIncludes[ 0 ]->hasStaticPath() === FALSE );
check( 'String-Interpolation ist nicht statisch', ( $dynamicIncludes[ 1 ] ?? NULL )?->hasStaticPath() === FALSE );

####################################################################
echo "\n\033[1mScheinbare Includes in Kommentaren und Strings\033[0m\n";
####################################################################

$scanner = new TokenScanner();
$facts   = $scanner->scanFile( "$fixtures/disguised/root.php" );

check(
    'Kein Include in Kommentaren, Strings oder Heredoc gefunden',
    count( $facts->getIncludes() ) === 0,
    'fälschlich gefunden: ' . count( $facts->getIncludes() )
);

####################################################################
echo "\n\033[1mZyklen\033[0m\n";
####################################################################

[ $graph, $checker ] = analyse( "$fixtures/cycle/a.php" );

check( 'Zyklus wird erkannt', $graph->getCycles() !== [] );

$cycleInclude = $graph->getFacts( realpath( "$fixtures/cycle/a.php" ) )->getIncludes()[ 0 ];

check( 'Analyse terminiert trotz Zyklus', TRUE );
check( 'Zyklisches Include wird blockiert', !$checker->check( $cycleInclude )->isSafe() );

####################################################################
echo "\n\033[1mGemischte HTML/PHP-Zieldateien\033[0m\n";
####################################################################

[ , $report, $graph ] = firstIncludeReport( "$fixtures/mixedHtml/root.php" );

$viewFacts = $graph->getFacts( realpath( "$fixtures/mixedHtml/view.php" ) );

check( 'Inline-HTML in der Zieldatei wird erkannt', $viewFacts?->hasInlineHtml() === TRUE );
check( 'Es wird ein Hinweis dazu ausgegeben', $report !== NULL && $report->getWarnings() !== [] );

####################################################################
echo "\n\033[1mDatei-Fakten\033[0m\n";
####################################################################

$factsReturn = $scanner->scanFile( "$fixtures/topLevelReturn/config.php" );
check( 'top-level return wird erkannt', $factsReturn->hasTopLevelReturn() === TRUE );

$factsFn = $scanner->scanFile( "$fixtures/onceMultiple/helper.php" );
check( 'return in einer Funktion zählt nicht als top-level', $factsFn->hasTopLevelReturn() === FALSE );
check( 'Funktionsdeklaration wird erfasst', in_array( 'helper', $factsFn->getDeclaredSymbols(), TRUE ) );

####################################################################
echo "\n\033[1mDifferential-Test — kompiliert muss identisch zum Original sein\033[0m\n";
####################################################################

$diffRoot = "$fixtures/differential/root.php";
$result   = ( new Compiler() )->compile( $diffRoot );

check( 'Etwas wurde tatsächlich eingebettet', $result->getInlined() !== [] );
check( 'Ergebnis ist syntaktisch gültiges PHP', $result->isSyntacticallyValid() );

// Beide Varianten ausführen und die Ausgabe byte-genau vergleichen.
// Das ist der einzige Test, der wirklich beweist, dass die Transformation
// die Bedeutung des Programms nicht verändert hat.
$compiledPath = "$fixtures/differential/root.compiled.php";
file_put_contents( $compiledPath, $result->getContent() );

$originalOutput = shell_exec( escapeshellcmd( PHP_BINARY ) . ' ' . escapeshellarg( $diffRoot ) . ' 2>&1' );
$compiledOutput = shell_exec( escapeshellcmd( PHP_BINARY ) . ' ' . escapeshellarg( $compiledPath ) . ' 2>&1' );

check(
    'Ausgabe ist byte-identisch',
    $originalOutput === $compiledOutput,
    $originalOutput === $compiledOutput
        ? ''
        : "\n      original: " . var_export( $originalOutput, TRUE )
          . "\n      kompiliert: " . var_export( $compiledOutput, TRUE )
);

check(
    'Manifest umfasst alle beteiligten Dateien',
    count( $result->buildManifest() ) === 2,
    'gefunden: ' . count( $result->buildManifest() )
);

@unlink( $compiledPath );

####################################################################
echo "\n\033[1mCache-Invalidierung über das Manifest\033[0m\n";
####################################################################

$cacheDir = sys_get_temp_dir() . '/phppc_cache_test_' . getmypid();
$cache    = new FileCache( $cacheDir, 3600 );

$cache->set( $diffRoot, $result->getContent(), $result->buildManifest() );

check( 'Frisch geschriebener Eintrag ist gültig', $cache->has( $diffRoot ) === TRUE );

// Ein Include ändern — nicht die Hauptdatei. Genau dieser Fall blieb bisher unbemerkt.
$partial         = "$fixtures/differential/partial.php";
$partialOriginal = file_get_contents( $partial );

file_put_contents( $partial, $partialOriginal . "\n<!-- geändert -->\n" );
clearstatcache();

check(
    'Änderung an einem Include invalidiert den Cache',
    $cache->has( $diffRoot ) === FALSE,
    'der Cache galt fälschlich weiterhin als gültig'
);

file_put_contents( $partial, $partialOriginal );
clearstatcache();

check( 'Nach Rücknahme der Änderung wieder gültig', $cache->has( $diffRoot ) === TRUE );

$cache->clear();
@rmdir( $cacheDir );

####################################################################

printf(
    "\n\033[1m%d bestanden, %d fehlgeschlagen\033[0m\n",
    $passed,
    $failed
);

if ( $failures !== [] ) {

    echo "\nFehlgeschlagen:\n";
    foreach ( $failures as $failure ) echo "  - $failure\n";

}

exit( $failed === 0 ? 0 : 1 );
