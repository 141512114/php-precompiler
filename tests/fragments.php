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

echo "\n\033[1mFragment – Inhalt\033[0m\n";

/**
 * Einstufung eines Partials, eingebunden von einer Wurzel mit define( 'N', 3 ).
 */
function partialVerdict( string $name, string $partial ): FragmentVerdict
{
    return verdictAt( fragFixture( $name, [
        'root.php' => "<?php define( 'N', 3 ); require __DIR__ . '/p.php';\n",
        'p.php'    => $partial,
    ] ), 0 );
}

$v = partialVerdict( 'cPure', "<?= htmlspecialchars( strtolower( 'A' ) ); ?>\n" );
check( 'Reine Funktionen sind erlaubt', $v->isFragment(), reasonOf( $v ) );

$v = partialVerdict( 'cConst', "<?= N; ?>\n" );
check( 'Benutzerkonstante kommt in die Konstantenliste', $v->isFragment() && $v->getConstants() === [ 'N' ], reasonOf( $v ) );

$v = partialVerdict( 'cGet', "<?php \$p = max( 1, (int) ( \$_GET['page'] ?? 1 ) ); ?><?= \$p; ?>\n" );
check( '$_GET mit festem Schlüssel ergibt die Schlüsselmenge', $v->isFragment() && $v->getGetKeys() === [ 'page' ], reasonOf( $v ) );

$v = partialVerdict( 'cForeach', "<?php foreach ( range( 1, N ) as \$k => \$w ): ?><?= \$k . \$w; ?><?php endforeach; ?>\n" );
check( 'foreach-Variablen im eigenen Körper sind erlaubt', $v->isFragment(), reasonOf( $v ) );

$v = partialVerdict( 'cBranch', "<?php if ( N > 1 ) { \$a = 1; } echo \$a;\n" );
check( 'Zuweisung nur im Zweig bleibt dynamisch', reasonOf( $v ) === 'variable: $a', reasonOf( $v ) );

$root = fragFixture( 'cTwice', [
    'root.php' => "<?php require __DIR__ . '/p.php'; require __DIR__ . '/p.php';\n",
    'p.php'    => "<?php \$n = ( \$n ?? 0 ) + 1; echo \$n;\n",
] );
check( 'Selbstbezügliche Zuweisung, zweimal eingebunden, bleibt dynamisch',
    reasonOf( verdictAt( $root, 0 ) ) === 'variable: $n' && reasonOf( verdictAt( $root, 1 ) ) === 'variable: $n',
    reasonOf( verdictAt( $root, 0 ) ) );

$v = partialVerdict( 'cConcat', "<?php \$s = ''; \$s .= 'x'; echo \$s;\n" );
check( '.= bleibt dynamisch (konstrukt)', reasonOf( $v ) === 'konstrukt: .=', reasonOf( $v ) );

$v = partialVerdict( 'cOuter', "<?= \$rows; ?>\n" );
check( 'Variable von außen bleibt dynamisch', reasonOf( $v ) === 'variable: $rows', reasonOf( $v ) );

$v = partialVerdict( 'cServer', "<?= \$_SERVER['REQUEST_METHOD']; ?>\n" );
check( 'Andere Superglobals bleiben dynamisch', reasonOf( $v ) === 'superglobal: $_SERVER', reasonOf( $v ) );

$v = partialVerdict( 'cGetWrite', "<?php \$_GET['x'] = 1;\n" );
check( 'Schreiben in $_GET bleibt dynamisch', reasonOf( $v ) === 'superglobal: $_GET', reasonOf( $v ) );

$v = partialVerdict( 'cGetDyn', "<?php \$k = 'a'; echo \$_GET[ \$k ];\n" );
check( '$_GET mit variablem Schlüssel bleibt dynamisch', reasonOf( $v ) === 'superglobal: $_GET', reasonOf( $v ) );

$v = partialVerdict( 'cGetInterp', "<?= \"\$_GET[page]\"; ?>\n" );
check( '$_GET im String bleibt dynamisch', reasonOf( $v ) === 'superglobal: $_GET', reasonOf( $v ) );

$v = partialVerdict( 'cDate', "<?= date( 'Y' ); ?>\n" );
check( 'date() bleibt dynamisch', reasonOf( $v ) === 'funktion: date', reasonOf( $v ) );

$v = partialVerdict( 'cSprintf', "<?= sprintf( '%d', 1 ); ?>\n" );
check( 'sprintf() bleibt dynamisch', reasonOf( $v ) === 'funktion: sprintf', reasonOf( $v ) );

$v = partialVerdict( 'cFor', "<?php for ( \$i = 0; \$i < 2; \$i++ ) echo \$i;\n" );
check( 'for bleibt dynamisch', reasonOf( $v ) === 'konstrukt: for', reasonOf( $v ) );

$v = partialVerdict( 'cFunction', "<?php function f() {}\n" );
check( 'Deklaration bleibt dynamisch', reasonOf( $v ) === 'konstrukt: function', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'cNested', [
    'root.php' => "<?php require __DIR__ . '/p.php';\n",
    'p.php'    => "<?php echo \$_GET['b'] ?? ''; require __DIR__ . '/q.php';\n",
    'q.php'    => "<?= \$_GET['a'] ?? ''; ?>\n",
] ) );
check( 'Verschachtelte Fragmente vereinigen ihre Schlüssel', $v->isFragment() && $v->getGetKeys() === [ 'a', 'b' ] && count( $v->getFiles() ) === 2, reasonOf( $v ) );

$nestedRoot = fragFixture( 'cNestedDyn', [
    'root.php' => "<?php require __DIR__ . '/p.php';\n",
    'p.php'    => "<?php require __DIR__ . '/q.php';\n",
    'q.php'    => "<?= \$rows; ?>\n",
] );
$v = verdictAt( $nestedRoot );
check( 'Bindet Dynamisches ein → include', $v->getReason()?->getCategory() === 'include' && str_ends_with( $v->getReason()->getDetail(), 'q.php' ), reasonOf( $v ) );

echo "\n\033[1mFragment – Seite und Außenwirkung\033[0m\n";

$v = verdictAt( fragFixture( 'bExtract', [ 'root.php' => "<?php extract( [] ); require __DIR__ . '/p.php';\n", 'p.php' => $p ] ), 0 );
check( 'extract() auf der Seite sperrt Fragmente', reasonOf( $v ) === 'seite-scope: extract', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'bDynInclude', [ 'root.php' => "<?php require __DIR__ . '/p.php'; require \$x;\n", 'p.php' => $p ] ), 0 );
check( 'Nicht aufgelöster Include sperrt Fragmente', reasonOf( $v ) === 'seite-scope: include', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'bVarVar', [ 'root.php' => "<?php require __DIR__ . '/p.php'; require __DIR__ . '/o.php';\n", 'p.php' => $p, 'o.php' => "<?php \$n = 'a'; echo \$\$n;\n" ] ), 0 );
check( 'Variable Variable sperrt Fragmente', reasonOf( $v ) === 'seite-scope: $$', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'bVarFunc', [ 'root.php' => "<?php require __DIR__ . '/p.php'; \$f = 'trim'; \$f( 'x' );\n", 'p.php' => $p ] ), 0 );
check( 'Variabler Funktionsaufruf sperrt Fragmente', reasonOf( $v ) === 'seite-scope: $f()', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'bLocale', [ 'root.php' => "<?php setlocale( LC_ALL, 'de_DE' ); require __DIR__ . '/p.php';\n", 'p.php' => $p ] ), 0 );
check( 'setlocale() sperrt Fragmente', reasonOf( $v ) === 'seite-umgebung: setlocale', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'dLeak', [
    'root.php' => "<?php require __DIR__ . '/p.php'; echo \$item;\n",
    'p.php'    => "<?php foreach ( [ 1 ] as \$item ): ?><?= \$item; ?><?php endforeach; ?>\n",
] ), 0 );
check( 'Variable des Fragments wird außen gelesen', reasonOf( $v ) === 'aussenwirkung: $item', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'dInner', [
    'root.php' => "<?php require __DIR__ . '/p.php';\n",
    'p.php'    => "<?php \$v = 1; echo \$v; require __DIR__ . '/q.php';\n",
    'q.php'    => "<?php \$v = 2; echo \$v;\n",
] ), 0 );
check( 'Gleiche Variable innerhalb desselben Fragments ist keine Außenwirkung', $v->isFragment(), reasonOf( $v ) );

$v = verdictAt( fragFixture( 'dOrder', [
    'root.php' => "<?php require __DIR__ . '/p.php'; require __DIR__ . '/o.php';\n",
    'p.php'    => "<?php foreach ( \$rows as \$row ) echo 1;\n",
    'o.php'    => "<?php \$row = 1;\n",
] ), 0 );
check( 'Regel C vor Regel D', reasonOf( $v ) === 'variable: $rows', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'abOrder', [ 'root.php' => "<?php define( 'D', __DIR__ ); extract( [] ); require D . '/p.php';\n", 'p.php' => $p ] ), 0 );
check( 'Regel A vor Regel B', reasonOf( $v ) === 'pfad', reasonOf( $v ) );
