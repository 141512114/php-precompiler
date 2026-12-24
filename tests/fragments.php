<?php

/**
 * Tests zum Fragment-Cache (Spec und Plan vom 18.12.2026).
 *
 * Wird von tests/run.php eingebunden und nutzt dessen check() und must().
 * Die kleinen Projekte entstehen in einem temporären Ordner.
 */

use General\Analysis\IncludeGraph;
use General\File\Include\FileInclude;
use General\Compile\Compiler;
use General\Compile\CompileResult;
use General\Compile\CompileStatus;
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

$v = verdictAt( fragFixture( 'bConstInclude', [
    'root.php' => "<?php define( 'D', __DIR__ ); require __DIR__ . '/p.php'; require D . '/o.php';\n",
    'p.php'    => $p,
    'o.php'    => $p,
] ), 0 );
check( 'Benutzerkonstante im Pfad eines anderen Includes sperrt Fragmente', reasonOf( $v ) === 'seite-scope: include', reasonOf( $v ) );

echo "\n\033[1mFragmentCache\033[0m\n";

/**
 * Führt PHP-Code in einem frischen Prozess aus, mit geladener Klasse FragmentCache.
 *
 * @return array{out: string, err: string}
 */
function fcRun( string $code ): array
{
    global $ffBase;

    if ( !is_dir( $ffBase ) ) mkdir( $ffBase, 0777, TRUE );

    $script = $ffBase . '/fc-' . md5( $code ) . '.php';
    $class  = var_export( dirname( __DIR__ ) . '/classes/Fragment/FragmentCache.php', TRUE );

    file_put_contents( $script, "<?php\nrequire $class;\nuse General\\Fragment\\FragmentCache;\n" . $code );

    $process = proc_open( [ PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting=-1', $script ], [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );

    if ( !is_resource( $process ) ) return [ 'out' => '', 'err' => 'proc_open' ];

    $out = (string) stream_get_contents( $pipes[ 1 ] );
    $err = (string) stream_get_contents( $pipes[ 2 ] );

    fclose( $pipes[ 1 ] );
    fclose( $pipes[ 2 ] );
    proc_close( $process );

    return [ 'out' => $out, 'err' => $err ];
}

/**
 * Leeres Cache-Verzeichnis für einen Fall.
 */
function fcDir( string $name ): string
{
    global $ffBase;

    $dir = $ffBase . '/fc-cache-' . $name;

    if ( !is_dir( $dir ) ) mkdir( $dir, 0777, TRUE );

    return $dir;
}

/**
 * Dateien im Cache-Verzeichnis.
 *
 * @return list<string>
 */
function fcFiles( string $dir ): array
{
    return array_values( array_diff( scandir( $dir ) ?: [], [ '.', '..' ] ) );
}

$dir = fcDir( 'keys' );
foreach ( [ '[]', "[ 'page' => '' ]", "[ 'page' => '1' ]", "[ 'page' => [ '1' ] ]" ] as $get ) {
    fcRun( "\$_GET = $get;\nFragmentCache::render( 'id', [ 'page' ], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'x'; } );\n" );
}
check( 'Fehlend, leer, Wert und Array ergeben vier Schlüssel', count( fcFiles( $dir ) ) === 4, implode( ',', fcFiles( $dir ) ) );

$dir = fcDir( 'undef' );
$r   = fcRun( "FragmentCache::render( 'id', [], [ 'NICHT_DA' ], " . var_export( $dir, TRUE ) . ", static function () { echo 'lief'; } );\n" );
check( 'Undefinierte Konstante: Closure läuft, nichts gespeichert', $r[ 'out' ] === 'lief' && fcFiles( $dir ) === [], (string) json_encode( $r ) . implode( ',', fcFiles( $dir ) ) );

$dir = fcDir( 'twice' );
$r   = fcRun( "define( 'K', 'k' );\n\$n = 0;\n\$f = static function () use ( &\$n ) { \$n++; echo 'a<b>'; };\nFragmentCache::render( 'id', [], [ 'K' ], " . var_export( $dir, TRUE ) . ", \$f );\nFragmentCache::render( 'id', [], [ 'K' ], " . var_export( $dir, TRUE ) . ", \$f );\necho \"|\$n\";\n" );
check( 'Zweiter Aufruf trifft den Cache', $r[ 'out' ] === 'a<b>a<b>|1' && count( fcFiles( $dir ) ) === 1, (string) json_encode( $r ) );

$dir = fcDir( 'throw' );
$r   = fcRun( "try { FragmentCache::render( 'id', [], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'vor'; throw new RuntimeException( 'weg' ); } ); } catch ( RuntimeException \$e ) { echo '|' . \$e->getMessage(); }\n" );
check( 'Ausnahme: Ausgabe bis zum Wurf, Ausnahme kommt an, nichts gespeichert', $r[ 'out' ] === 'vor|weg' && fcFiles( $dir ) === [], (string) json_encode( $r ) );

$dir = fcDir( 'warn' );
$r   = fcRun( "FragmentCache::render( 'id', [], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'a'; echo \$undefiniert; echo 'b'; } );\n" );
check( 'Warnung: Ausgabe samt Warnung, nichts gespeichert', $r[ 'out' ] === 'ab' && str_contains( $r[ 'err' ], 'undefiniert' ) && fcFiles( $dir ) === [], (string) json_encode( $r ) );

$r = fcRun( "FragmentCache::render( 'id', [], [], '/gibt/es/nicht', static function () { echo 'ok'; } );\n" );
check( 'Fehlendes Verzeichnis: Ausgabe ohne Warnung', $r === [ 'out' => 'ok', 'err' => '' ], (string) json_encode( $r ) );

$dir = fcDir( 'readonly' );
chmod( $dir, 0555 );
$r = fcRun( "FragmentCache::render( 'id', [], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'ok'; } );\n" );
// Als root greift der Schreibschutz nicht (Cloud), dort zählt nur die Ausgabe.
$root = function_exists( 'posix_getuid' ) && posix_getuid() === 0;
check( 'Schreibgeschütztes Verzeichnis: Ausgabe ohne Warnung, nichts gespeichert', $r === [ 'out' => 'ok', 'err' => '' ] && ( $root || fcFiles( $dir ) === [] ), (string) json_encode( $r ) );
chmod( $dir, 0777 );

$dir = fcDir( 'tmp' );
fcRun( "FragmentCache::render( 'id', [], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'alt'; } );\n" );
$files = fcFiles( $dir );
foreach ( $files as $file ) rename( "$dir/$file", "$dir/$file.tmp123" );
$r = fcRun( "FragmentCache::render( 'id', [], [], " . var_export( $dir, TRUE ) . ", static function () { echo 'neu'; } );\n" );
check( 'Liegen gebliebene temp-Datei ist kein Treffer', count( $files ) === 1 && $r[ 'out' ] === 'neu', (string) json_encode( $r ) );

echo "\n\033[1mFragment – Compiler\033[0m\n";

/**
 * Kompiliert eine Wurzel mit Fragment-Cache und schreibt das Kompilat daneben.
 */
function fcCompile( string $root, string $cacheDir ): string
{
    $result = ( new Compiler() )->withFragments( $cacheDir )->compile( $root );
    $target = dirname( $root ) . '/' . basename( $root, '.php' ) . '.compiled.php';

    file_put_contents( $target, $result->getContent() );

    return $target;
}

/**
 * Führt eine Datei mit $_GET in einem eigenen Prozess aus, stdout und stderr zusammen.
 *
 * @param array<string, mixed> $get
 */
function fcExec( string $file, array $get ): string
{
    $process = proc_open(
        [ PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'error_reporting=-1', __DIR__ . '/fixtures/fragments/run.php', $file, (string) json_encode( (object) $get ) ],
        [ 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ],
        $pipes
    );

    if ( !is_resource( $process ) ) return 'proc_open';

    $out = (string) stream_get_contents( $pipes[ 1 ] );
    $err = (string) stream_get_contents( $pipes[ 2 ] );

    fclose( $pipes[ 1 ] );
    fclose( $pipes[ 2 ] );
    proc_close( $process );

    // Pfad des Kompilats an den der Quelle angleichen, Ausnahmen nur bis zum Stack trace
    $text = str_replace( '.compiled.php', '.php', $out . "\n--stderr--\n" . $err );
    $cut  = strpos( $text, 'Stack trace:' );

    return $cut === FALSE ? $text : substr( $text, 0, $cut );
}

/**
 * Vergleicht Quelle und Kompilat (kalt und warm) für eine Reihe von $_GET-Werten.
 *
 * @param list<array<string, mixed>> $gets
 */
function fcDifferential( string $name, string $root, string $compiled, array $gets ): void
{
    foreach ( $gets as $get ) {

        $label    = (string) json_encode( $get );
        $source   = fcExec( $root, $get );
        $cold     = fcExec( $compiled, $get );
        $warm     = fcExec( $compiled, $get );

        check( "$name $label kalt identisch", $source === $cold, "\n      quelle: " . var_export( $source, TRUE ) . "\n      kompilat: " . var_export( $cold, TRUE ) );
        check( "$name $label warm identisch", $source === $warm, "\n      quelle: " . var_export( $source, TRUE ) . "\n      kompilat: " . var_export( $warm, TRUE ) );

    }
}

$root = fragFixture( 'cDiff', [
    'root.php'    => "<?php define( 'TITLE', 'Liste' );\nrequire __DIR__ . '/header.php';\nrequire __DIR__ . '/table.php';\nrequire __DIR__ . '/dynamic.php';\nrequire __DIR__ . '/badge.php';\nrequire __DIR__ . '/badge.php';\nrequire __DIR__ . '/outer.php';\necho \"ende\\n\";\n",
    'header.php'  => "<h1><?= TITLE ?></h1>\n",
    'table.php'   => "<?php foreach ( [ 1, 2 ] as \$i ): ?><td><?= \$i ?>/<?= \$_GET['page'] ?></td><?php endforeach; ?>\n",
    'dynamic.php' => "<p><?= \$_SERVER['REQUEST_METHOD'] ?></p>\n",
    'badge.php'   => "<b>*</b>\n",
    'outer.php'   => "<div><?php require __DIR__ . '/inner.php'; ?></div>\n",
    'inner.php'   => "<i><?= \$_GET['q'] ?></i>\n",
] );

$dir    = fcDir( 'cDiff' );
$result = ( new Compiler() )->withFragments( $dir )->compile( $root );
check( 'Header, Tabelle, Badge (zweimal) und äußeres Fragment ersetzt', count( $result->getFragments() ) === 5, (string) count( $result->getFragments() ) );
check( 'Fragmente setzen den Status auf kompiliert', $result->getStatus() === CompileStatus::COMPILED );
check( 'Kompilat mit Fragmenten ist an den Pfad gebunden', $result->isBoundToPath() );
check( 'Fragment-Dateien stehen im Manifest', isset( $result->buildManifest()[ dirname( $root ) . '/inner.php' ] ) );

$compiled = fcCompile( $root, $dir );
fcDifferential( 'Differential', $root, $compiled, [ [], [ 'page' => '' ], [ 'page' => '2' ] ] );

$before = fcFiles( $dir );
fcDifferential( 'Differential', $root, $compiled, [ [ 'page' => [ '1' ] ] ] );
check( 'Array in $_GET mit Warnung: keine neue Datei für die Tabelle', count( fcFiles( $dir ) ) === count( $before ), implode( ',', fcFiles( $dir ) ) );

$root = fragFixture( 'cClose', [ 'root.php' => "<?php require __DIR__ . '/p.php' ?>\nnach\n", 'p.php' => "<b>p</b>\n" ] );
$compiled = fcCompile( $root, fcDir( 'cClose' ) );
check( 'Include mit ?> statt ; parst', CompileResult::parses( (string) file_get_contents( $compiled ) ) );
fcDifferential( 'Close-Tag', $root, $compiled, [ [] ] );

$root = fragFixture( 'cUndef', [
    'root.php' => "<?php if ( isset( \$_GET['n'] ) ) define( 'N', 'n' );\nrequire __DIR__ . '/p.php';\n",
    'p.php'    => "<b><?= N ?></b>\n",
] );
$compiled = fcCompile( $root, fcDir( 'cUndef' ) );
fcDifferential( 'Undefinierte Konstante', $root, $compiled, [ [], [ 'n' => '1' ] ] );

// b/x.php liest $n aus p.php, die Analyse kennt aber nur a/x.php als erstes Ziel
$targets = [ 'p.php' => "<?php \$n = 5; ?><p>p</p>\n", 'a/x.php' => "<p>a</p>\n", 'b/x.php' => "<p><?= \$n ?></p>\n" ];

$root = fragFixture( 'cAmbiguousPath', [
    'root.php' => "<?php if ( isset( \$_GET['q'] ) ) { define( 'DIRX', __DIR__ . '/a' ); } else { define( 'DIRX', __DIR__ . '/b' ); }\nrequire __DIR__ . '/p.php';\nrequire DIRX . '/x.php';\n",
] + $targets );
fcDifferential( 'Mehrdeutiger Include-Pfad', $root, fcCompile( $root, fcDir( 'cAmbiguousPath' ) ), [ [], [ 'q' => '1' ] ] );

// Dynamischer Name in define(): Die Auflösung gilt als sicher und ist trotzdem falsch
$root = fragFixture( 'cWrongPath', [
    'root.php' => "<?php foreach ( [ 'DIRX' ] as \$k ) define( \$k, __DIR__ . '/b' );\nif ( !defined( 'DIRX' ) ) define( 'DIRX', __DIR__ . '/a' );\nrequire __DIR__ . '/p.php';\nrequire DIRX . '/x.php';\n",
] + $targets );
fcDifferential( 'Falsch aufgelöster Include-Pfad', $root, fcCompile( $root, fcDir( 'cWrongPath' ) ), [ [] ] );

$root = fragFixture( 'cChange', [ 'root.php' => "<?php require __DIR__ . '/p.php';\n", 'p.php' => "alt\n" ] );
$dir  = fcDir( 'cChange' );
fcExec( fcCompile( $root, $dir ), [] );
file_put_contents( dirname( $root ) . '/p.php', "neu\n" );
check( 'Geändertes Fragment: neue Ausgabe trotz warmem Cache', str_starts_with( fcExec( fcCompile( $root, $dir ), [] ), "neu\n" ) );

$root = fragFixture( 'cNested', [
    'root.php' => "<?php require __DIR__ . '/a.php';\necho \$title;\n",
    'a.php'    => "<?php \$title = 'A';\nrequire __DIR__ . '/p.php';\n",
    'p.php'    => "<b>p</b>\n",
] );
$result = ( new Compiler() )->withFragments( fcDir( 'cNested' ) )->compile( $root );
check( 'Fragment in eingebetteter Datei wird ersetzt', count( $result->getInlined() ) === 1 && count( $result->getFragments() ) === 1 && $result->getFragments()[ 0 ][ 'file' ] === dirname( $root ) . '/a.php' );
fcDifferential( 'Eingebettet', $root, fcCompile( $root, fcDir( 'cNested' ) ), [ [] ] );

foreach ( [ 'cStrict' => '<?php declare( strict_types=1 );', 'cNamespace' => '<?php namespace App;' ] as $name => $head ) {
    $root = fragFixture( $name, [ 'root.php' => "$head\nrequire __DIR__ . '/p.php';\necho 'x';\n", 'p.php' => "<b>p</b>\n" ] );
    $compiled = fcCompile( $root, fcDir( $name ) );
    check( "$name: Kompilat parst", CompileResult::parses( (string) file_get_contents( $compiled ) ) );
    fcDifferential( $name, $root, $compiled, [ [] ] );
}

$phppc = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/bin/phppc' );
$root  = fragFixture( 'cCli', [ 'root.php' => "<?php require __DIR__ . '/p.php';\n", 'p.php' => "<b>p</b>\n" ] );

exec( "$phppc compile --fragments=relativ " . escapeshellarg( $root ) . ' 2>&1', $out, $code );
check( 'compile --fragments mit relativem Verzeichnis bricht ab', $code === 1 && str_contains( implode( "\n", $out ), 'absolut' ), implode( "\n", $out ) );

$out = [];
exec( "$phppc compile --fragments=" . escapeshellarg( fcDir( 'cCli' ) ) . ' ' . escapeshellarg( $root ) . ' ' . escapeshellarg( dirname( $root ) . '/out.php' ) . ' 2>&1', $out, $code );
check( 'compile --fragments meldet die Zahl der Fragmente', $code === 0 && str_contains( implode( "\n", $out ), '0 eingebettet, 0 belassen, 1 Fragmente' ), implode( "\n", $out ) );
check( 'compile --fragments schreibt den Aufruf des Fragment-Caches', str_contains( (string) @file_get_contents( dirname( $root ) . '/out.php' ), 'FragmentCache::render(' ) );

echo "\n\033[1mFragment – analyze\033[0m\n";

/**
 * Fragment-Zeilen aus `phppc analyze`, je eingebundener Datei (Basisname).
 *
 * @return array<string, string>
 */
function fcAnalyze( string $file ): array
{
    global $phppc;

    exec( "$phppc analyze " . escapeshellarg( $file ) . ' 2>&1', $lines );

    $result  = [];
    $current = NULL;

    foreach ( $lines as $line ) {

        $line = (string) preg_replace( '/\033\[[0-9;]*m/', '', $line );

        if ( preg_match( "~Zeile\s+\d+\s+\S+\s.*/([\w.-]+\.php)'?\s*$~", $line, $m ) === 1 ) $current = $m[ 1 ];

        if ( $current !== NULL && preg_match( '/^\s+Fragment: (.*)$/', $line, $m ) === 1 ) {
            $result[ $current ] = trim( $m[ 1 ] );
            $current            = NULL;
        }

    }

    return $result;
}

$lines = fcAnalyze( dirname( __DIR__ ) . '/bench/app/nested.php' );
foreach ( [ 'header.php', 'nav.php', 'footer.php' ] as $name ) {
    check( "analyze: $name ist ein Fragment", str_starts_with( $lines[ $name ] ?? '', 'fragment' ), $lines[ $name ] ?? 'fehlt' );
}
foreach ( [ 'table.php', 'summary.php', 'badge.php' ] as $name ) {
    check( "analyze: $name ist dynamisch wegen \$rows", ( $lines[ $name ] ?? '' ) === 'dynamisch (variable: $rows)', $lines[ $name ] ?? 'fehlt' );
}
foreach ( [ 'sidebar.php', 'widget.php' ] as $name ) {
    check( "analyze: $name ist dynamisch wegen eines Includes", str_starts_with( $lines[ $name ] ?? '', 'dynamisch (include: ' ), $lines[ $name ] ?? 'fehlt' );
}

$lines = fcAnalyze( dirname( __DIR__ ) . '/bench/app/list.php' );
foreach ( [ 'header.php' => 'fragment {APP_NAME}', 'nav.php' => 'fragment', 'footer.php' => 'fragment {APP_ENV}', 'list-table.php' => 'fragment [page] {ROW_COUNT}', 'list-request.php' => 'dynamisch (superglobal: $_SERVER)' ] as $name => $expected ) {
    check( "analyze list.php: $name → $expected", ( $lines[ $name ] ?? '' ) === $expected, $lines[ $name ] ?? 'fehlt' );
}

$listRoot = dirname( __DIR__ ) . '/bench/app/list.php';
$listOut  = fcDir( 'list' ) . '/list.compiled.php';
file_put_contents( $listOut, ( new Compiler() )->withFragments( fcDir( 'list-cache' ) )->compile( $listRoot )->getContent() );
foreach ( [ [], [ 'page' => '3' ], [ 'page' => '7' ], [ 'page' => [ '1' ] ] ] as $get ) {
    $label = (string) json_encode( $get );
    check( "list.php $label: Kompilat wie Quelle (kalt, warm)", fcExec( $listRoot, $get ) === fcExec( $listOut, $get ) && fcExec( $listRoot, $get ) === fcExec( $listOut, $get ) );
}

echo "\n\033[1mFragment – Befunde der Branch-Prüfung\033[0m\n";

$root = fragFixture( 'rBraceless', [
    'root.php' => "<?php \$show = isset( \$_GET['s'] );\nif ( \$show ) include __DIR__ . '/p.php';\nelse include __DIR__ . '/q.php';\nforeach ( [ 1, 2, 3 ] as \$n ) include __DIR__ . '/p.php';\n\$w = 0;\nwhile ( \$w++ < 2 ) include __DIR__ . '/q.php';\necho \"ende\\n\";\n",
    'p.php'    => "<b>p</b>\n",
    'q.php'    => "<i>q</i>\n",
] );
$result = ( new Compiler() )->withFragments( fcDir( 'rBraceless' ) )->compile( $root );
check( 'Include ohne Klammern: alle vier ersetzt, kein Rückfall', count( $result->getFragments() ) === 4 && $result->getStatus() === CompileStatus::COMPILED, $result->getStatus()->name . ' ' . count( $result->getFragments() ) );
$compiled = fcCompile( $root, fcDir( 'rBraceless' ) );
fcDifferential( 'Include ohne Klammern', $root, $compiled, [ [], [ 's' => '1' ] ] );

$v = verdictAt( fragFixture( 'rBackslash', [ 'root.php' => "<?php require __DIR__ . '/p.php';\n", 'p.php' => "<?= \$_GET['a\\nb'] ?? 'x' ?>\n" ] ), 0 );
check( '$_GET-Schlüssel mit Backslash bleibt dynamisch', reasonOf( $v ) === 'superglobal: $_GET', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'rDollarBrace', [
    'root.php' => "<?php require __DIR__ . '/p.php'; echo \"x ist \${x}\\n\";\n",
    'p.php'    => "<?php \$x = 'gesetzt'; echo 1;\n",
] ), 0 );
check( '"${x}" außen zählt als Außenwirkung', reasonOf( $v ) === 'aussenwirkung: $x', reasonOf( $v ) );

$v = verdictAt( fragFixture( 'rDollarVarVar', [ 'root.php' => "<?php \$n = 'a'; echo \"\${\$n}\"; require __DIR__ . '/p.php';\n", 'p.php' => $p ] ), 0 );
check( '"${$n}" sperrt Fragmente', reasonOf( $v ) === 'seite-scope: $$', reasonOf( $v ) );

echo "\n\033[1mFragment – offene Punkte aus dem Review\033[0m\n";

/*
 * 1) report.php: Fehlen v6- oder list-Rohdaten, ist der Fragment-Cache nicht
 *    geprüft. Die Zeile zeigt dann „—“ statt „NEIN“.
 */
$resultsDir = $ffBase . '/report-results';
foreach ( [ 'v3', 'v4', 'v5' ] as $v ) {
    if ( !is_dir( "$resultsDir/raw/run1/$v" ) ) mkdir( "$resultsDir/raw/run1/$v", 0777, TRUE );
    foreach ( [ 'flat', 'nested', 'deep' ] as $page ) file_put_contents( "$resultsDir/raw/run1/$v/$page.body", "<p>$page</p>" );
}

/**
 * Führt bench/report.php auf einem eigenen Ergebnisordner aus und liefert die Ausgabe.
 */
function reportOutput( string $resultsDir ): string
{
    $command = 'BENCH_RESULTS_DIR=' . escapeshellarg( $resultsDir ) . ' ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( dirname( __DIR__ ) . '/bench/report.php' ) . ' 2>&1';

    exec( $command, $lines );

    return implode( "\n", $lines );
}

$report = reportOutput( $resultsDir );
check( 'report.php: ohne v6- und list-Rohdaten steht beim Fragment-Cache „—“', preg_match( '/Fragment-Cache \(v6, list\):\s+—$/m', $report ) === 1, $report );
check( 'report.php: alte Seiten bleiben byte-identisch', preg_match( '/Output byte-identisch:\s+ja$/m', $report ) === 1, $report );
check( 'report.php: Ergebnis landet im verlegten Ordner', is_file( "$resultsDir/results.json" ) );

mkdir( "$resultsDir/raw/run1/v6", 0777, TRUE );
foreach ( [ 'flat', 'nested', 'deep' ] as $page ) file_put_contents( "$resultsDir/raw/run1/v6/$page.body", "<p>anders</p>" );
check( 'report.php: abweichende v6-Ausgabe bleibt „NEIN“', preg_match( '/Fragment-Cache \(v6, list\):\s+NEIN$/m', reportOutput( $resultsDir ) ) === 1 );

/*
 * 2) Das Kompilat behält include bzw. require des Originals. Fehlt die Datei
 *    nach dem Build, warnt include und die Seite läuft weiter.
 */
$root = fragFixture( 'oInclude', [ 'root.php' => "<?php include __DIR__ . '/p.php';\necho \"nach\\n\";\n", 'p.php' => "<b>p</b>\n" ] );
$compiled = fcCompile( $root, fcDir( 'oInclude' ) );
check( 'Kompilat ruft das Fragment mit include auf', str_contains( (string) file_get_contents( $compiled ), 'static function () { include ' ) );
unlink( dirname( $root ) . '/p.php' );
fcDifferential( 'Fehlendes include-Fragment', $root, $compiled, [ [] ] );

$root = fragFixture( 'oRequire', [ 'root.php' => "<?php require __DIR__ . '/p.php';\n", 'p.php' => "<b>p</b>\n" ] );
check( 'Kompilat ruft ein require-Fragment weiter mit require auf', str_contains( (string) file_get_contents( fcCompile( $root, fcDir( 'oRequire' ) ) ), 'static function () { require ' ) );

/*
 * 3) Regel B erkennt Umgebungs- und Scope-Funktionen auch als String, etwa als
 *    Callback oder beim Aufruf über den Namen.
 */
foreach ( [
    'oMapSetlocale'  => [ "array_map( 'setlocale', [ LC_ALL ], [ 'C' ] );", 'seite-umgebung: setlocale' ],
    'oStringCall'    => [ "'ini_set'( 'precision', '10' );", 'seite-umgebung: ini_set' ],
    'oDoubleQuoted'  => [ "\$f = \"\\\\INI_SET\"; \$f( 'precision', '10' );", 'seite-umgebung: ini_set' ],
    'oMapExtract'    => [ "array_map( 'extract', [ [ 'a' => 1 ] ] );", 'seite-scope: extract' ],
] as $name => [ $code, $expected ] ) {
    $v = verdictAt( fragFixture( $name, [ 'root.php' => "<?php $code require __DIR__ . '/p.php';\n", 'p.php' => $p ] ), 0 );
    check( "Regel B als String: $code", reasonOf( $v ) === $expected, reasonOf( $v ) );
}

$v = verdictAt( fragFixture( 'oHarmless', [ 'root.php' => "<?php \$css = 'setlocale-hint'; echo \$css; require __DIR__ . '/p.php';\n", 'p.php' => $p ] ), 0 );
check( 'Regel B: String, der nur so ähnlich heißt, bleibt harmlos', $v->isFragment(), reasonOf( $v ) );

/*
 * 4) Die temp-Datei hängt nicht nur an der PID. Threads eines Prozesses teilen
 *    sich die PID; eine Datei mit dem PID-Namen darf das Schreiben nicht verhindern.
 */
$dir    = fcDir( 'oTemp' );
$target = $dir . '/fragment';
mkdir( $target . '.tmp' . getmypid() );
( new ReflectionMethod( \General\Fragment\FragmentCache::class, 'writeAtomic' ) )->invoke( NULL, $target, 'inhalt' );
check( 'Atomares Schreiben klappt trotz belegtem PID-Namen', @file_get_contents( $target ) === 'inhalt', implode( ',', fcFiles( $dir ) ) );
check( 'Atomares Schreiben lässt keine temp-Datei liegen', count( fcFiles( $dir ) ) === 2, implode( ',', fcFiles( $dir ) ) );

// Temporäre Projekte wieder entfernen
exec( 'rm -rf ' . escapeshellarg( $ffBase ) );
