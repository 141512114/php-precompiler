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
foreach ( [
    'A' => [ 'a.php' => '<?php $x = 1; include __DIR__ . "/b.php";', 'b.php' => '<?php echo $x;' ],
    'B' => [ 'a.php' => '<?php include __DIR__ . "/b.php"; echo $x;', 'b.php' => '<?php $x = 1;' ],
    'C' => [ 'a.php' => '<?php $x = 1; include __DIR__ . "/b.php";', 'b.php' => '<?php global $x; echo $x;' ],
] as $case => $files ) {
    $root = fragFixture( "wp-cross-$case", $files );
    check( "Mit Eingaben: in anderer Datei beschriebene Variable bleibt dynamisch ($case)", !( new FragmentAnalyzer( ( new IncludeGraph() )->build( $root ), [], TRUE ) )->analyzeFile( $root )->isFragment() );
}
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

echo "\n\033[1mFragment-Analyse WordPress – Korpus-Skript\033[0m\n";

require_once __DIR__ . '/../corpus/wordpress/fragments.php';

$guard1 = "<?php\ndefined( 'ABSPATH' ) || exit;\n?><p>x</p>";
$guard2 = "<?php // Schutz\nif ( ! defined( \"ABSPATH\" ) ) { die(); }\necho 1;";
$guard3 = "<?php\ndefined( 'ABSPATH' ) or exit();\n?><p>x</p>";
$guard4 = "<?php\nif ( ! defined( 'ABSPATH' ) ) exit;\necho 1;";

foreach ( [ $guard1, $guard2, $guard3, $guard4 ] as $n => $code ) {
    $stripped = \Corpus\WordPress\stripGuard( $code );
    check( 'Schutz Form ' . ( $n + 1 ) . ' entfernt, Länge gleich', !str_contains( $stripped, 'ABSPATH' ) && strlen( $stripped ) === strlen( $code ), $stripped );
}

$late = "<?php echo 1; defined( 'ABSPATH' ) || exit; ?><p>x</p>";
check( 'Schutz nach anderem Code bleibt', \Corpus\WordPress\stripGuard( $late ) === $late );
$closeTag = "<?php defined( 'ABSPATH' ) || exit ?><p>x</p>";
$withElse = "<?php if ( ! defined( 'ABSPATH' ) ) { exit; } else { echo 1; }";
check( 'Schutz mit else bleibt', \Corpus\WordPress\stripGuard( $withElse ) === $withElse );
check( 'Schutz mit ?> statt ; bleibt', \Corpus\WordPress\stripGuard( $closeTag ) === $closeTag );

$guarded = fragFixture( 'wp-guard', [ 'a.php' => "<?php defined( 'ABSPATH' ) || exit; ?><p>x</p>" ] );
check( 'Mit Schutz: Hindernis exit', (string) FragmentPeeler::peel( ( new IncludeGraph() )->build( $guarded ), $guarded )[ 'obstacle' ] === 'konstrukt: exit' );
check( 'Schutz entfernt: Datei besteht', FragmentPeeler::peel( ( new IncludeGraph( new \Corpus\WordPress\GuardStrippingRepository() ) )->build( $guarded ), $guarded )[ 'passed' ] );
$guardedLate = fragFixture( 'wp-guard-late', [ 'a.php' => $late ] );
check( 'Schutz in der Mitte: auch entfernt Hindernis exit', (string) FragmentPeeler::peel( ( new IncludeGraph( new \Corpus\WordPress\GuardStrippingRepository() ) )->build( $guardedLate ), $guardedLate )[ 'obstacle' ] === 'konstrukt: exit' );

check( 'Klasse mit echo gibt aus und deklariert', \Corpus\WordPress\isOutputFile( '<?php class A {} echo 1;' ) === FALSE );
check( 'Reines HTML ist ausgebend', \Corpus\WordPress\isOutputFile( '<p>x</p>' ) === TRUE );
check( 'Closure ist keine Deklaration', \Corpus\WordPress\isOutputFile( '<?php $f = function () {}; echo 1;' ) === TRUE );
check( 'Anonyme Klasse ist keine Deklaration', \Corpus\WordPress\isOutputFile( '<?php $o = new class {}; echo 1;' ) === TRUE );
check( 'Funktion mit Referenz ist eine Deklaration', \Corpus\WordPress\isOutputFile( '<?php function &f() {} echo 1;' ) === FALSE );
check( 'Ohne Ausgabe: NULL', \Corpus\WordPress\isOutputFile( '<?php define( "X", 1 );' ) === NULL );

check( 'Gruppe php', \Corpus\WordPress\groupOf( 'sprintf' ) === 'php' );
check( 'Gruppe escaping', \Corpus\WordPress\groupOf( 'esc_html' ) === 'escaping' );
check( 'Gruppe sonstige', \Corpus\WordPress\groupOf( 'foo_bar' ) === 'sonstige' );

check( 'Bereich Plugin', \Corpus\WordPress\areaOf( '/s/wp-content/plugins/woocommerce/templates/a.php', '/s' ) === 'woocommerce' );
check( 'Bereich Ein-Datei-Plugin', \Corpus\WordPress\areaOf( '/s/wp-content/plugins/hello.php', '/s' ) === 'hello' );
check( 'Bereich Theme', \Corpus\WordPress\areaOf( '/s/wp-content/themes/storefront/a.php', '/s' ) === 'storefront' );
check( 'Bereich Kern', \Corpus\WordPress\areaOf( '/s/wp-includes/a.php', '/s' ) === 'kern' );

$mini = dirname( fragFixture( 'wp-mini', [
    'site/index.php' => "<?php define( 'ABSPATH', __DIR__ . '/' ); require ABSPATH . 'x.php';",
    'site/x.php'     => "<?php defined( 'ABSPATH' ) || exit; ?><p><?php do_action( 'x' ); ?></p>",
    'site/c.php'     => '<?php class C {} echo 1;',
    'out.php'        => '<?php echo 1;',
] ), 2 );
mkdir( $mini . '/rec' );
file_put_contents( $mini . '/rec/a.ndjson', json_encode( [
    'uri' => '/', 'method' => 'GET', 'status' => 200,
    'files' => [ $mini . '/site/index.php', $mini . '/site/x.php', $mini . '/site/c.php', $mini . '/out.php' ],
] ) . "\n" );

$report = \Corpus\WordPress\buildReport( $mini . '/site', $mini . '/rec' );
$expect = [
    'recorded'                         => 4,
    'skipped'                          => 1,
    'output_files'                     => 1,
    'output_with_declarations'         => 1,
    'includes.total'                   => 1,
    'includes.fragments'               => 0,
    'includes.reasons.pfad'            => 1,
    'includes.constant_paths_resolvable' => 1,
    'files.S0.passed'                  => 0,
    'files.S1.passed'                  => 1,
    'files.S1.groups.hooks.alone'      => 1,
];

foreach ( $expect as $key => $value ) {

    $actual = $report;

    foreach ( explode( '.', $key ) as $part ) $actual = is_array( $actual ) ? ( $actual[ $part ] ?? NULL ) : NULL;

    check( "Bericht $key = $value", $actual === $value, var_export( $actual, TRUE ) );

}

// Temporäre Projekte wieder entfernen
exec( 'rm -rf ' . escapeshellarg( $wpBase ) );
