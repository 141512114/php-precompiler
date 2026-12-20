<?php

/**
 * Tests zur Fragment-Analyse am WordPress-Korpus (Spec und Plan vom 20.12.2026).
 *
 * Wird von tests/run.php nach tests/fragments.php eingebunden und nutzt
 * dessen fragFixture() und reasonOf(). Fixture-Namen beginnen mit "wp-".
 */

use General\Analysis\IncludeGraph;
use General\Analysis\SourceRepository;
use General\Fragment\FragmentAnalyzer;
use General\Fragment\FragmentPeeler;
use General\Fragment\FragmentReason;
use General\Fragment\FragmentVerdict;

echo "\n\033[1mFragment-Analyse WordPress – Quelltext umformen\033[0m\n";

$wpFile = fragFixture( 'wp-transform', [ 'a.php' => '<?php echo 1;' ] );
$wpBase = dirname( $wpFile, 2 );   // derselbe Ordner wie $ffBase in tests/fragments.php

$wpRepo = new class extends SourceRepository {
    protected function transform( string $raw, string $path ): string
    {
        return str_replace( 'echo 1', 'echo 2', $raw );
    }
};

check( 'transform() ändert den analysierten Quelltext', str_contains( must( $wpRepo->get( $wpFile ), 'Quelle' )->getSource(), 'echo 2' ) );
check( 'Ohne Unterklasse bleibt der Originaltext', str_contains( must( ( new SourceRepository() )->get( $wpFile ), 'Quelle' )->getSource(), 'echo 1' ) );

echo "\n\033[1mFragment-Analyse WordPress – Annahmen im Analyzer\033[0m\n";

/**
 * Einstufung einer einzelnen Datei (nur Regel C) mit den gegebenen Annahmen.
 *
 * @param list<string> $pure
 */
function wpFile( string $name, string $code, array $pure = [], bool $inputs = FALSE ): FragmentVerdict
{
    $file = fragFixture( $name, [ 'a.php' => $code ] );

    return ( new FragmentAnalyzer( ( new IncludeGraph() )->build( $file ), $pure, $inputs ) )->analyzeFile( $file );
}

$sprintf = '<?php echo sprintf( "%d", 1 );';
check( 'Ohne Annahme: sprintf ist ein Verstoß', reasonOf( wpFile( 'wp-sprintf-a', $sprintf ) ) === 'funktion: sprintf' );
check( 'Mit assumedPure: sprintf erlaubt', wpFile( 'wp-sprintf-b', $sprintf, [ 'sprintf' ] )->isFragment() );

foreach ( [ 'extract', 'parse_str', 'SETLOCALE' ] as $forbidden ) {

    $thrown = FALSE;

    try {
        new FragmentAnalyzer( new IncludeGraph(), [ $forbidden ] );
    } catch ( \InvalidArgumentException ) {
        $thrown = TRUE;
    }

    check( "Konstruktor lehnt $forbidden als rein ab", $thrown );

}

$global = '<?php global $product; echo $product;';
check( 'Ohne Eingaben: global ist ein Verstoß', reasonOf( wpFile( 'wp-global-a', $global ) ) === 'konstrukt: global' );
check( 'Mit Eingaben: global mit gelesener Variable erlaubt', wpFile( 'wp-global-b', $global, [], TRUE )->isFragment(), reasonOf( wpFile( 'wp-global-c', $global, [], TRUE ) ) );

$args = '<?php echo $args;';
check( 'Ohne Eingaben: fremde Variable ist ein Verstoß', reasonOf( wpFile( 'wp-args-a', $args ) ) === 'variable: $args' );
check( 'Mit Eingaben: fremde Variable erlaubt', wpFile( 'wp-args-b', $args, [], TRUE )->isFragment() );
check( 'Mit Eingaben: Lesen mit Index erlaubt', wpFile( 'wp-args-c', '<?php echo $args["title"];', [], TRUE )->isFragment() );
check( 'Mit Eingaben: beschriebene global-Variable bleibt dynamisch', !wpFile( 'wp-write-a', '<?php global $product; $product[] = 1; echo 1;', [], TRUE )->isFragment() );
check( 'Mit Eingaben: später zugewiesene Variable bleibt dynamisch', !wpFile( 'wp-write-b', '<?php echo $args; $args = 2;', [], TRUE )->isFragment() );
check( 'Mit Eingaben: $this bleibt ein Verstoß', !wpFile( 'wp-this', '<?php echo $this;', [], TRUE )->isFragment() );

$pageFile = fragFixture( 'wp-page-a', [ 'a.php' => "<?php extract( [] );\n" ] );
check( 'pageReason meldet extract', (string) ( new FragmentAnalyzer( ( new IncludeGraph() )->build( $pageFile ) ) )->pageReason() === 'seite-scope: extract' );
$pageFile = fragFixture( 'wp-page-b', [ 'a.php' => "<?php echo 1;\n" ] );
check( 'pageReason ohne Befund ist NULL', ( new FragmentAnalyzer( ( new IncludeGraph() )->build( $pageFile ) ) )->pageReason() === NULL );

echo "\n\033[1mFragment-Analyse WordPress – Schälen\033[0m\n";

/**
 * Schälergebnis für eine Fixture, Wurzel ist die erste Datei.
 *
 * @param array<string, string> $files
 *
 * @return array{passed: bool, functions: list<string>, obstacle: ?FragmentReason}
 */
function wpPeel( string $name, array $files, bool $inputs = FALSE ): array
{
    $root = fragFixture( $name, $files );

    return FragmentPeeler::peel( ( new IncludeGraph() )->build( $root ), $root, $inputs );
}

$peeled = wpPeel( 'wp-peel-two', [ 'a.php' => '<?php echo foo( bar() );' ] );
check( 'Schälen findet zwei Funktionen und besteht', $peeled[ 'passed' ] && $peeled[ 'functions' ] === [ 'foo', 'bar' ], json_encode( $peeled[ 'functions' ] ) ?: '' );

$peeled = wpPeel( 'wp-peel-cuf', [ 'a.php' => '<?php echo foo(); call_user_func( "x" );' ] );
check( 'Schälen endet an call_user_func ohne Ausnahme', !$peeled[ 'passed' ] && $peeled[ 'functions' ] === [ 'foo' ] && (string) $peeled[ 'obstacle' ] === 'seite-scope: call_user_func' );
check( 'Schälen endet an compact', (string) wpPeel( 'wp-peel-compact', [ 'a.php' => '<?php compact( "a" );' ] )[ 'obstacle' ] === 'seite-scope: compact' );
check( 'Schälen endet an parse_str mit zwei Argumenten', (string) wpPeel( 'wp-peel-parse', [ 'a.php' => '<?php parse_str( "a", $b );' ] )[ 'obstacle' ] === 'seite-scope: parse_str' );

$globalCode = [ 'a.php' => '<?php foo(); global $x; echo $x;' ];
check( 'Schälen ohne Eingaben endet an global', (string) wpPeel( 'wp-peel-global-a', $globalCode )[ 'obstacle' ] === 'konstrukt: global' );
check( 'Schälen mit Eingaben besteht', wpPeel( 'wp-peel-global-b', $globalCode, TRUE )[ 'passed' ] );

$peeled = wpPeel( 'wp-peel-cycle', [
    'a.php' => "<?php foo(); include __DIR__ . '/b.php';",
    'b.php' => "<?php foo(); include __DIR__ . '/a.php';",
] );
check( 'Schälen im Zyklus endet am Include', $peeled[ 'functions' ] === [ 'foo' ] && (string) $peeled[ 'obstacle' ] === 'include: ' . realpath( dirname( $wpBase . '/wp-peel-cycle/a.php' ) . '/b.php' ), (string) $peeled[ 'obstacle' ] );

// Temporäre Projekte wieder entfernen
exec( 'rm -rf ' . escapeshellarg( $wpBase ) );
