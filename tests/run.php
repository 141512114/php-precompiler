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

use General\Analysis\FileFacts;
use General\Analysis\IncludeGraph;
use General\Analysis\InlineSafetyChecker;
use General\Analysis\SafetyReport;
use General\Analysis\TokenScanner;
use General\Cache\FileCache;
use General\Compile\Compiler;
use General\Compile\CompileResult;
use General\Compile\CompileStatus;
use General\File\Include\FileInclude;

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
 * Bricht ab, wenn eine Vorbedingung fehlt (Datei, Pfad, Fakten).
 *
 * Ohne diese Prüfung würde false/NULL stillschweigend als '' weitergereicht
 * und der eigentliche Fehler erst später und unverständlich auffallen.
 *
 * @template T
 *
 * @param T|false|null $value
 *
 * @return T
 */
function must( mixed $value, string $what ): mixed
{
    if ( $value === FALSE || $value === NULL ) {
        throw new RuntimeException( "Testvoraussetzung fehlt: $what" );
    }

    return $value;
}

/**
 * Fakten einer Datei aus dem Graphen; der Pfad wird wie beim Aufbau normalisiert.
 */
function factsOf( IncludeGraph $graph, string $path ): FileFacts
{
    return must( $graph->getFacts( must( realpath( $path ), $path ) ), "Fakten für $path" );
}

/**
 * glob() ohne false: Ein Fehler zählt wie keine Treffer.
 *
 * @return list<string>
 */
function globList( string $pattern ): array
{
    return glob( $pattern ) ?: [];
}

/**
 * Baut Graph und Prüfer für eine Fixture-Wurzeldatei.
 *
 * @return array{0: IncludeGraph, 1: InlineSafetyChecker}
 */
function analyse( string $root ): array
{
    $graph   = ( new IncludeGraph() )->build( $root );
    $checker = new InlineSafetyChecker( $graph );

    return [ $graph, $checker ];
}

/**
 * Liefert das erste Include der Wurzeldatei samt Prüfbericht.
 *
 * @return array{0: ?FileInclude, 1: ?SafetyReport, 2: IncludeGraph}
 */
function firstIncludeReport( string $root ): array
{
    [ $graph, $checker ] = analyse( $root );

    $includes = factsOf( $graph, $root )->getIncludes();

    if ( $includes === [] ) return [ NULL, NULL, $graph ];

    return [ $includes[ 0 ], $checker->check( $includes[ 0 ] ), $graph ];
}

/**
 * Prüft, ob einer der Blocker den gesuchten Text enthält.
 */
function blockerMatches( ?SafetyReport $report, string $needle ): bool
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
echo "\n\033[1mMagische Konstanten — werden aufgelöst statt zu blockieren\033[0m\n";
####################################################################

[ $include, $report, $graph ] = firstIncludeReport( "$fixtures/magicConstants/root.php" );

check(
    '__DIR__ in der Zieldatei → einbettbar',
    $report?->isSafe() === TRUE,
    $report === NULL ? 'kein Include gefunden' : implode( ' | ', $report->getBlockers() )
);
check(
    '__DIR__ in der Zieldatei → Hinweis auf aufgelöste Konstante',
    $report !== NULL && array_filter( $report->getWarnings(), static fn( $w ) => stripos( $w, 'aufgelöst' ) !== FALSE ) !== []
);

$loggerPath = must( realpath( "$fixtures/magicConstants/logger.php" ), 'logger.php' );
$prepared   = $graph->getSource( $loggerPath );

check( 'Genau eine Konstante wurde aufgelöst', $prepared?->getResolvedConstants() === 1 );
check(
    'Aufbereitete Quelle enthält den Verzeichnispfad als Literal',
    $prepared !== NULL && str_contains( $prepared->getSource(), "'" . dirname( $loggerPath ) . "'" )
);
check(
    'Aufbereitete Quelle enthält kein __DIR__ mehr',
    $prepared !== NULL && stripos( $prepared->getSource(), '__DIR__' ) === FALSE
);

$resolver = new \General\Analysis\MagicConstantResolver();
$mcSource = "<?php\n// __DIR__ im Kommentar\n\$a = '__FILE__';\n\$b = __LINE__;\n\$c = __DIR__;\n\$d = __FILE__;\n";
$mcOut    = $resolver->resolve( $mcSource, '/x/y/z.php', $mcCount );

check( 'Resolver ersetzt nur echte Konstanten (3 von 5 Vorkommen)', $mcCount === 3, "ersetzt: $mcCount" );
check( 'Resolver lässt Kommentar und String unangetastet', str_contains( $mcOut, '// __DIR__ im Kommentar' ) && str_contains( $mcOut, "'__FILE__'" ) );
check( 'Resolver setzt Zeile, Verzeichnis und Datei ein', str_contains( $mcOut, '$b = 4;' ) && str_contains( $mcOut, "\$c = '/x/y';" ) && str_contains( $mcOut, "\$d = '/x/y/z.php';" ) );
check( 'Resolver erhält die Zeilenanzahl', substr_count( $mcOut, "\n" ) === substr_count( $mcSource, "\n" ) );
check( 'Resolver.count() zählt ohne zu verändern', $resolver->count( $mcSource ) === 3 );

$resolved = ( new Compiler() )->compile( "$fixtures/magicConstants/root.php" );

check( 'Compiler bettet die Datei mit __DIR__ ein', count( $resolved->getInlined() ) === 1 && $resolved->getStatus() === CompileStatus::COMPILED );
check( 'Kompilat ist an den Pfad gebunden', $resolved->isBoundToPath() === TRUE );
check( 'Kompilat enthält absoluten Pfad statt __DIR__', !str_contains( $resolved->getContent(), '__DIR__' ) && str_contains( $resolved->getContent(), dirname( $loggerPath ) ) );

$unresolved = Compiler::withoutMagicConstantResolution()->compile( "$fixtures/magicConstants/root.php" );

check( 'Ohne Auflösung: Datei mit __DIR__ wird nicht eingebettet', $unresolved->getInlined() === [] && count( $unresolved->getSkipped() ) === 1 );
check(
    'Ohne Auflösung: korrekt begründet',
    blockerMatches( $unresolved->getSkipped()[ 0 ][ 'report' ] ?? NULL, '__DIR__' )
);
check( 'Ohne Auflösung: Kompilat ist nicht pfadgebunden', $unresolved->isBoundToPath() === FALSE );

####################################################################
echo "\n\033[1mNegativfälle — dürfen NICHT eingebettet werden\033[0m\n";
####################################################################

$negativeCases = [
    'top-level return in der Zieldatei' => [ 'topLevelReturn/root.php', 'return' ],
    'require_once mehrfach erreicht'    => [ 'onceMultiple/root.php',   'mehrfach' ],
    'bedingtes Include'                 => [ 'conditional/root.php',    'bedingten' ],
    'Include in Wert-Position'          => [ 'valuePosition/root.php',  'Wert' ],
    'Include innerhalb einer Funktion'  => [ 'inFunction/root.php',     'Funktion' ],
    'declare() in der Zieldatei'        => [ 'declareStmt/root.php',    'declare' ],
    '__halt_compiler() in der Zieldatei' => [ 'haltCompiler/root.php',  '__halt_compiler' ],
    'abweichender Namespace'            => [ 'namespaceMismatch/root.php', 'Namespace' ],
    '*_once mit unbekanntem Ziel im Graph' => [ 'dynamicOnce/root.php', 'unbekanntem Ziel' ],
    'Zieldatei deklariert eine Funktion' => [ 'hoisting/root.php',      'ersten Zeile' ],
    'relatives Include in der Zieldatei' => [ 'relativeNested/root.php', 'relativ' ],
    'require, danach require_once derselben Datei' => [ 'requireThenOnce/root.php', 'mehrfach' ],
    'use-Import in der einbettenden Datei' => [ 'useOwner/root.php',  'use' ],
    'use-Import in der Zieldatei'         => [ 'useTarget/root.php', 'use' ],
    'Sprungmarke in der Zieldatei'        => [ 'labels/root.php',    'Sprungmarke' ],
    'Shebang-Zeile in der Zieldatei'      => [ 'shebang/root.php',   'Shebang' ],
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

$dynamicIncludes = factsOf( $graph, "$fixtures/dynamicPath/root.php" )->getIncludes();

check( 'Beide dynamischen Includes werden erfasst', count( $dynamicIncludes ) === 2, 'gefunden: ' . count( $dynamicIncludes ) );
check( 'Verkettung mit Variable ist nicht statisch', $dynamicIncludes[ 0 ]->hasStaticPath() === FALSE );
check( 'String-Interpolation ist nicht statisch', ( $dynamicIncludes[ 1 ] ?? NULL )?->hasStaticPath() === FALSE );

####################################################################
echo "\n\033[1mScheinbare Includes in Kommentaren und Strings\033[0m\n";
####################################################################

$scanner = new TokenScanner();
$facts   = must( $scanner->scanFile( "$fixtures/disguised/root.php" ), 'disguised/root.php' );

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

$cycleInclude = factsOf( $graph, "$fixtures/cycle/a.php" )->getIncludes()[ 0 ];

check( 'Analyse terminiert trotz Zyklus', TRUE );
check( 'Zyklisches Include wird blockiert', !$checker->check( $cycleInclude )->isSafe() );

####################################################################
echo "\n\033[1mGemischte HTML/PHP-Zieldateien\033[0m\n";
####################################################################

[ , $report, $graph ] = firstIncludeReport( "$fixtures/mixedHtml/root.php" );

$viewFacts = factsOf( $graph, "$fixtures/mixedHtml/view.php" );

check( 'Inline-HTML in der Zieldatei wird erkannt', $viewFacts->hasInlineHtml() === TRUE );
check( 'Es wird ein Hinweis dazu ausgegeben', $report !== NULL && $report->getWarnings() !== [] );

####################################################################
echo "\n\033[1mDatei-Fakten\033[0m\n";
####################################################################

$factsReturn = must( $scanner->scanFile( "$fixtures/topLevelReturn/config.php" ), 'topLevelReturn/config.php' );
check( 'top-level return wird erkannt', $factsReturn->hasTopLevelReturn() === TRUE );

$factsFn = must( $scanner->scanFile( "$fixtures/onceMultiple/helper.php" ), 'onceMultiple/helper.php' );
check( 'return in einer Funktion zählt nicht als top-level', $factsFn->hasTopLevelReturn() === FALSE );
check( 'Funktionsdeklaration wird erfasst', in_array( 'helper', $factsFn->getDeclaredSymbols(), TRUE ) );

$factsNoImports = $scanner->scanSource( "<?php\n\$f = function () use ( \$x ) {};\nclass A { use T; }\n" );
check( 'Closure-use und Trait-use zählen nicht als Import', $factsNoImports->hasUseImports() === FALSE );
check( 'use auf oberster Ebene zählt als Import', $scanner->scanSource( "<?php\nuse function A\\b;\n" )->hasUseImports() === TRUE );

$factsNoLabels = $scanner->scanSource( "<?php\n\$a = \$b ? FOO : BAR;\nswitch ( \$a ) { case FOO: break; }\nf( name: 1 );\nfunction g(): int { return 1; }\n" );
check( 'Ternär, case, benannte Argumente und Rückgabetyp sind keine Sprungmarken', $factsNoLabels->hasLabels() === FALSE );
check( 'Sprungmarke nach einem Block wird erkannt', $scanner->scanSource( "<?php\nif ( \$a ) { }\nende:\necho 1;\n" )->hasLabels() === TRUE );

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
echo "\n\033[1m__halt_compiler — Kompilat bleibt unverändert\033[0m\n";
####################################################################

$haltFacts = must( $scanner->scanFile( "$fixtures/haltCompiler/data.php" ), 'haltCompiler/data.php' );
check( '__halt_compiler() wird erkannt', $haltFacts->hasHaltCompiler() === TRUE );

$haltPath   = "$fixtures/haltCompiler/root.php";
$haltResult = ( new Compiler() )->compile( $haltPath );

check( 'Nichts wird eingebettet', $haltResult->getInlined() === [] && count( $haltResult->getSkipped() ) === 1 );
check( 'Status ist UNCHANGED', $haltResult->getStatus() === CompileStatus::UNCHANGED );
check( 'Kompilat entspricht der Quelle', $haltResult->getContent() === file_get_contents( $haltPath ) );
check( 'Include bleibt als Statement stehen', str_contains( $haltResult->getContent(), "include 'data.php';" ) );

####################################################################
echo "\n\033[1mDefekte Quelldateien — robust statt abstürzend\033[0m\n";
####################################################################

// Die Analyse arbeitet mit dem Tokenizer ohne Parse; ein Syntaxfehler in der
// Zieldatei fällt deshalb erst bei der Prüfung des Kompilats auf.
$brokenPath   = "$fixtures/brokenSource/root.php";
$brokenResult = ( new Compiler() )->compile( $brokenPath );

check( 'Analyse einer Zieldatei mit Syntaxfehler wirft nicht', TRUE );
check( 'Kompilat mit defekter Zieldatei wird erkannt → FALLBACK', $brokenResult->getStatus() === CompileStatus::FALLBACK, $brokenResult->getStatus()->value );
check( 'Rückfall liefert die unveränderte Quelle', $brokenResult->getContent() === file_get_contents( $brokenPath ) );
check( 'Rückfall nennt eine Fehlerursache', ( $brokenResult->getFailureReason() ?? '' ) !== '' );
check( 'Eingebettetes gilt nach Rückfall als belassen', $brokenResult->getInlined() === [] && count( $brokenResult->getSkipped() ) === 1 );
check( 'Rückfall-Ergebnis ist gültiges PHP', $brokenResult->isSyntacticallyValid() );
check( 'Rückfall verlangt Aufmerksamkeit', $brokenResult->getStatus()->needsAttention() === TRUE );

$brokenRootPath   = "$fixtures/brokenSource/brokenRoot.php";
$brokenRootResult = ( new Compiler() )->compile( $brokenRootPath );

check( 'Defekte Wurzeldatei → SOURCE_INVALID', $brokenRootResult->getStatus() === CompileStatus::SOURCE_INVALID, $brokenRootResult->getStatus()->value );
check( 'Defekte Wurzeldatei bleibt unverändert', $brokenRootResult->getContent() === file_get_contents( $brokenRootPath ) );
check( 'CompileResult::parses() meldet Fehler samt Zeile', !CompileResult::parses( must( file_get_contents( $brokenRootPath ), 'brokenRoot.php' ), $parseMsg ) && str_contains( (string) $parseMsg, 'Zeile' ) );
check( 'CompileResult::parses() akzeptiert gültigen Code', CompileResult::parses( "<?php echo 1;" ) === TRUE );

####################################################################
echo "\n\033[1mNichts einbettbar — Status UNCHANGED\033[0m\n";
####################################################################

$nothingPath   = "$fixtures/nothingInlinable/root.php";
$nothingResult = ( new Compiler() )->compile( $nothingPath );

check( 'Status ist UNCHANGED', $nothingResult->getStatus() === CompileStatus::UNCHANGED, $nothingResult->getStatus()->value );
check( 'Nichts wurde eingebettet', $nothingResult->getInlined() === [] );
check( 'Beide Includes wurden bewusst übergangen', count( $nothingResult->getSkipped() ) === 2, 'übergangen: ' . count( $nothingResult->getSkipped() ) );
check( 'Quelle bleibt byte-identisch', $nothingResult->getContent() === file_get_contents( $nothingPath ) );
check( 'Kein Fehlergrund, keine Aufmerksamkeit nötig', $nothingResult->getFailureReason() === NULL && !$nothingResult->getStatus()->needsAttention() );

####################################################################
echo "\n\033[1mDifferential-Test mit magischen Konstanten\033[0m\n";
####################################################################

$magicRoot   = "$fixtures/magicDifferential/root.php";
$magicResult = ( new Compiler() )->compile( $magicRoot );

check( 'Etwas wurde tatsächlich eingebettet', $magicResult->getInlined() !== [] );
check( 'Ergebnis ist syntaktisch gültiges PHP', $magicResult->isSyntacticallyValid() );
check( 'Kompilat enthält kein echtes __FILE__/__DIR__/__LINE__ mehr', ( new \General\Analysis\MagicConstantResolver() )->count( $magicResult->getContent() ) === 0 );

// Das Kompilat muss am selben Ort liegen, an dem es erzeugt wurde (pfadgebunden);
// deshalb im selben Ordner ablegen, genau wie beim ersten Differential-Test.
$magicCompiled = "$fixtures/magicDifferential/root.compiled.php";
file_put_contents( $magicCompiled, $magicResult->getContent() );

$magicOriginalOutput = shell_exec( escapeshellcmd( PHP_BINARY ) . ' ' . escapeshellarg( $magicRoot ) . ' 2>&1' );
$magicCompiledOutput = shell_exec( escapeshellcmd( PHP_BINARY ) . ' ' . escapeshellarg( $magicCompiled ) . ' 2>&1' );

check( 'Original liefert Ausgabe', is_string( $magicOriginalOutput ) && str_contains( $magicOriginalOutput, 'Teil: part.php' ) );
check(
    'Ausgabe ist byte-identisch (inkl. __FILE__, __DIR__, __LINE__)',
    $magicOriginalOutput === $magicCompiledOutput,
    $magicOriginalOutput === $magicCompiledOutput
        ? ''
        : "\n      original: " . var_export( $magicOriginalOutput, TRUE )
          . "\n      kompiliert: " . var_export( $magicCompiledOutput, TRUE )
);

@unlink( $magicCompiled );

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

// Ändert sich ein Include zwischen Kompilieren und Manifest, muss das Manifest
// den kompilierten Stand nennen, nicht den neuen.
$racy = ( new Compiler() )->compile( $diffRoot );
file_put_contents( $partial, $partialOriginal . "\n<!-- während des Kompilierens -->\n" );
$cache->set( $diffRoot, $racy->getContent(), $racy->buildManifest() );
clearstatcache();

check( 'Manifest hält den gelesenen Stand fest, nicht den späteren', $cache->has( $diffRoot ) === FALSE );

file_put_contents( $partial, $partialOriginal );
clearstatcache();

exec( 'rm -rf ' . escapeshellarg( $cacheDir ) );

####################################################################
echo "\n\033[1mCache-Prüfung über mtime und Größe\033[0m\n";
####################################################################

$fpDir  = sys_get_temp_dir() . '/phppc_fp_test_' . getmypid();
$fpFile = $fpDir . '/dep.php';
$fpKey  = $fpDir . '/entry.php';
mkdir( $fpDir, 0777, TRUE );
file_put_contents( $fpKey, '<?php' );
$fpCache = new FileCache( $fpDir . '/cache', 3600 );

// Alter Stand: mtime und Größe gelten, ohne dass der Inhalt gelesen wird.
file_put_contents( $fpFile, 'aaaa' );
touch( $fpFile, time() - 60 );
$fpCache->set( $fpKey, 'x', [ $fpFile => md5( 'aaaa' ) ] );
file_put_contents( $fpFile, 'bbbb' );
touch( $fpFile, time() - 60 );
clearstatcache();
check( 'Gleiche mtime und Größe: Inhalt wird nicht gehasht', $fpCache->has( $fpKey ) === TRUE );

file_put_contents( $fpFile, 'bbbbb' );
touch( $fpFile, time() - 60 );
clearstatcache();
check( 'Andere Größe: Eintrag verfällt', $fpCache->has( $fpKey ) === FALSE );

// Frisch geänderte Datei: eine Änderung in derselben Sekunde ließe die mtime gleich,
// deshalb zählt dann nur der Hash.
file_put_contents( $fpFile, 'cccc' );
$fpCache->set( $fpKey, 'x', [ $fpFile => md5( 'cccc' ) ] );
$fpMtime = (int) filemtime( $fpFile );
file_put_contents( $fpFile, 'dddd' );
touch( $fpFile, $fpMtime );
clearstatcache();
check( 'mtime der laufenden Sekunde: Hash entscheidet', $fpCache->has( $fpKey ) === FALSE );

// Inhalt passt nicht zum Hash aus dem Kompilieren: kein Vertrauen in mtime und Größe.
file_put_contents( $fpFile, 'eeee' );
touch( $fpFile, time() - 60 );
$fpCache->set( $fpKey, 'x', [ $fpFile => md5( 'ffff' ) ] );
check( 'Später geänderte Datei wird trotz alter mtime erkannt', $fpCache->has( $fpKey ) === FALSE );

// Manifest im alten Format (nur Hash) bleibt lesbar.
file_put_contents( $fpDir . '/cache/' . md5( (string) realpath( $fpKey ) ) . '.manifest.json', json_encode( [ $fpFile => md5( 'eeee' ) ] ) );
check( 'Altes Manifest-Format gilt weiter', $fpCache->has( $fpKey ) === TRUE );

exec( 'rm -rf ' . escapeshellarg( $fpDir ) );

####################################################################

echo "\n\033[1mPreload – Aufzeichnung\033[0m\n";

$recorder  = dirname( __DIR__ ) . '/bin/preload-recorder.php';
$recFixDir = __DIR__ . '/fixtures/preload/record';
$recDir    = sys_get_temp_dir() . '/phppc-record-' . getmypid();
@mkdir( $recDir );

$recRun = static function ( string $script, bool $withEnv ) use ( $recorder, $recDir ): void {
    $env = $withEnv ? 'PHPPC_RECORD_DIR=' . escapeshellarg( $recDir ) . ' ' : '';
    exec( 'env -u PHPPC_RECORD_DIR ' . $env . escapeshellarg( PHP_BINARY ) . ' -d auto_prepend_file=' . escapeshellarg( $recorder ) . ' ' . escapeshellarg( $script ) . ' 2>&1' );
};

$recLines = static function () use ( $recDir ): array {
    $lines = [];
    foreach ( globList( $recDir . '/*.ndjson' ) as $f ) {
        foreach ( must( file( $f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ), $f ) as $l ) $lines[] = $l;
    }
    return $lines;
};

$recClean = static function () use ( $recDir ): void {
    foreach ( globList( $recDir . '/*.ndjson' ) as $f ) unlink( $f );
};

$recRun( $recFixDir . '/page.php', FALSE );
check( 'Ohne PHPPC_RECORD_DIR keine Datei', glob( $recDir . '/*.ndjson' ) === [] );

$recRun( $recFixDir . '/page.php', TRUE );
$recEntries = $recLines();
$recFiles   = $recEntries !== [] ? ( json_decode( $recEntries[ 0 ], TRUE )[ 'files' ] ?? [] ) : [];
check( 'Sonde schreibt genau eine Zeile', count( $recEntries ) === 1 );
check( 'Aufzeichnung enthält Seite und Teil', in_array( realpath( $recFixDir . '/page.php' ), $recFiles, TRUE ) && in_array( realpath( $recFixDir . '/part.php' ), $recFiles, TRUE ) );
check( 'Sonde zeichnet sich nicht selbst auf', !in_array( realpath( $recorder ), $recFiles, TRUE ) );

$recClean();
$recRun( $recFixDir . '/dies.php', TRUE );
check( 'Sonde schreibt auch nach exit()', count( $recLines() ) === 1 );

$recClean();
@rmdir( $recDir );

####################################################################

echo "\n\033[1mPreload – Aufzeichnungen einlesen\033[0m\n";

// Platzhalter @FIXTURES@ wird zur Laufzeit ersetzt, damit keine absoluten Pfade im Repo stehen.
$setFixDir = must( realpath( __DIR__ . '/fixtures/preload/recordings' ), 'preload/recordings' );
$setTmp    = sys_get_temp_dir() . '/recset-' . getmypid();
@mkdir( $setTmp );
foreach ( [ 'a.ndjson', 'b.ndjson' ] as $setName ) {
    file_put_contents( $setTmp . '/' . $setName, str_replace( '@FIXTURES@', $setFixDir, must( file_get_contents( $setFixDir . '/' . $setName ), $setName ) ) );
}

$setRecorder = $setFixDir . '/files/recorder.php';
$set         = \General\Preload\RecordingSet::fromDirectory( $setTmp, $setRecorder );
check( 'Drei gültige Requests gezählt', $set->requestCount() === 3 );
check( 'Abgeschnittene Zeile gezählt, nicht gelesen', $set->brokenLines() === 1 );
check( 'Vereinigung ohne Duplikate und sortiert', $set->files() === [ $setFixDir . '/files/x.php', $setFixDir . '/files/y.php', $setFixDir . '/files/z.php' ] );
check( 'Fehlende Datei aussortiert und gemeldet', $set->missing() === [ $setFixDir . '/files/gone.php' ] );

$setEmpty = $setTmp . '/leer';
mkdir( $setEmpty );
$setThrows = FALSE;
try { \General\Preload\RecordingSet::fromDirectory( $setEmpty, $setRecorder ); } catch ( \RuntimeException ) { $setThrows = TRUE; }
check( 'Leeres Verzeichnis wirft', $setThrows );

$setThrows = FALSE;
try { \General\Preload\RecordingSet::fromDirectory( $setTmp . '/gibtsnicht', $setRecorder ); } catch ( \RuntimeException ) { $setThrows = TRUE; }
check( 'Fehlendes Verzeichnis wirft', $setThrows );

// Sonderzeichen im Verzeichnisnamen (glob() würde sie als Muster lesen)
$setOdd = $setTmp . '/odd[1]*dir';
mkdir( $setOdd );
copy( $setTmp . '/a.ndjson', $setOdd . '/a.ndjson' );
$setOddSet = \General\Preload\RecordingSet::fromDirectory( $setOdd, $setRecorder );
check( 'Verzeichnis mit [ ] * im Namen wird gelesen', $setOddSet->requestCount() >= 1 );
unlink( $setOdd . '/a.ndjson' );
rmdir( $setOdd );

array_map( 'unlink', globList( $setTmp . '/*.ndjson' ) );
@rmdir( $setEmpty );
@rmdir( $setTmp );

####################################################################

echo "\n\033[1mPreload – Datei schreiben\033[0m\n";

$writer = new \General\Preload\PreloadWriter();
$src    = $writer->render( [ '/tmp/x.php', "/tmp/a b/it's.php", '/tmp/y.php' ] );

check( 'Erzeugte Preload-Datei ist gültiges PHP', CompileResult::parses( $src ) );
check( 'Pfad mit Leerzeichen und Apostroph korrekt gequotet', str_contains( $src, var_export( "/tmp/a b/it's.php", TRUE ) ) );
check( 'Reihenfolge bleibt erhalten', strpos( $src, 'x.php' ) < strpos( $src, 'y.php' ) );
check( 'Leere Liste ergibt gültige, wirkungslose Datei', CompileResult::parses( $writer->render( [] ) ) );

$wDir    = sys_get_temp_dir() . '/phppc-writer-' . getmypid();
mkdir( $wDir );
$wTarget = $wDir . '/preload.php';
$writer->write( [ '/tmp/x.php' ], $wTarget );
check( 'write() schreibt die gerenderte Datei', @file_get_contents( $wTarget ) === $writer->render( [ '/tmp/x.php' ] ) );
check( 'write() hinterlässt keine Temp-Datei', glob( $wDir . '/*.tmp*' ) === [] );

$wThrows = FALSE;
try { @$writer->write( [], $wDir . '/gibtsnicht/preload.php' ); } catch ( \RuntimeException ) { $wThrows = TRUE; }
check( 'write() wirft bei nicht schreibbarem Ziel', $wThrows );

@unlink( $wTarget );
@rmdir( $wDir );

echo "\n\033[1mPreload – Probestart\033[0m\n";

$probeDir = sys_get_temp_dir() . '/phppc-probe-' . getmypid();
mkdir( $probeDir );
$probe    = new \General\Preload\PreloadProbe();
$probeRun = function ( array $files ) use ( $writer, $probe, $probeDir ) {
    $target = $probeDir . '/preload-' . count( globList( $probeDir . '/preload-*' ) ) . '.php';
    $writer->write( $files, $target );
    return $probe->run( $target );
};
$pf = $fixtures . '/preload';

$r = $probeRun( [ $pf . '/redeclare/a.php', $pf . '/redeclare/b.php' ] );
check( 'Redeclare scheitert', !$r->ok() );
check( 'Schuldige Datei ist die zweite', $r->culprit() !== NULL && realpath( $r->culprit() ) === realpath( $pf . '/redeclare/b.php' ), (string) $r->culprit() );

$r = $probeRun( [ $pf . '/linkOrder/child.php', $pf . '/linkOrder/parent.php' ] );
check( 'Reihenfolge Kind vor Eltern startet sauber', $r->ok() && $r->unlinked() === [], $r->output() );

$r = $probeRun( [ $pf . '/orphan/orphan.php' ] );
check( 'Fehlende Elternklasse ist nur Warnung', $r->ok(), $r->output() );
check( 'Unlinked-Klasse mit Grund gemeldet', $r->unlinked() === [ 'PhppcOrphan' => 'Unknown parent PhppcMissing' ], $r->output() );

$r = $probeRun( [ $pf . '/pluggable/pluggable.php' ] );
check( 'Bedingte Funktion startet sauber', $r->ok(), $r->output() );

file_put_contents( $probeDir . '/kaputt.php', "<?php\nfunction (\n" );
$r = $probeRun( [ $probeDir . '/kaputt.php' ] );
check( 'Fataler Fehler ohne Redeclare hat keinen Schuldigen', !$r->ok() && $r->culprit() === NULL, $r->output() );

// Preload nicht aktiv (OPcache aus): darf nicht als Erfolg zählen
$r = ( new \General\Preload\PreloadProbe( PHP_BINARY, [ 'opcache.enable' => '0', 'opcache.enable_cli' => '0' ] ) )->run( $pf . '/pluggable/pluggable.php' );
check( 'Preload nicht aktiv ist kein Erfolg', !$r->ok() && $r->culprit() === NULL && str_contains( (string) $r->fatalMessage(), 'nicht aktiv' ), (string) $r->fatalMessage() . ' | ' . $r->output() );

// Zeitüberschreitung
file_put_contents( $probeDir . '/langsam.php', "<?php\nsleep( 30 );\n" );
$t = microtime( TRUE );
$r = ( new \General\Preload\PreloadProbe( PHP_BINARY, [], 1 ) )->run( $probeDir . '/langsam.php' );
check( 'Probe bricht nach der Frist ab', !$r->ok() && $r->culprit() === NULL && str_contains( (string) $r->fatalMessage(), 'Zeitüberschreitung' ) && microtime( TRUE ) - $t < 10, (string) $r->fatalMessage() );

file_put_contents( $probeDir . '/slow-bootstrap.php', "<?php\nsleep( 30 );\n" );
$t = microtime( TRUE );
$slowLoc = new \General\Preload\DependencyLocator( $probeDir . '/slow-bootstrap.php', PHP_BINARY, 1 );
check( 'Locator bricht nach der Frist ab und liefert NULL', $slowLoc->locate( 'Egal' ) === NULL && microtime( TRUE ) - $t < 10 );

array_map( 'unlink', globList( $probeDir . '/*' ) );
@rmdir( $probeDir );

####################################################################

echo "\n\033[1mPreload – Generator\033[0m\n";

// Platzhalter @FIXTURES@ wird zur Laufzeit ersetzt (siehe oben).
$genDir  = realpath( sys_get_temp_dir() ) . '/phppc-gen-' . getmypid();
mkdir( $genDir );
file_put_contents( $genDir . '/all.ndjson', str_replace( '@FIXTURES@', $pf, must( file_get_contents( $pf . '/generator/all.ndjson' ), 'generator/all.ndjson' ) ) );

file_put_contents( $genDir . '/recorder.php', "<?php\n" );
$genSet    = \General\Preload\RecordingSet::fromDirectory( $genDir, $genDir . '/recorder.php' );
$generator = new \General\Preload\PreloadGenerator( $writer, $probe );
$genTarget = $genDir . '/preload.php';
$report    = $generator->generate( $genSet, $genTarget );

check( 'Generator endet mit sauberem Start', $probe->run( $genTarget )->ok() );
check( 'Genau die zweite Redeclare-Datei ausgeschlossen', array_keys( $report->excluded() ) === [ realpath( $pf . '/redeclare/b.php' ) ] );
check( 'Ausschlussgrund ist die Fatal-Meldung', str_contains( (string) ( $report->excluded()[ realpath( $pf . '/redeclare/b.php' ) ] ?? '' ), 'Cannot redeclare' ) );
check( 'Alles andere bleibt vorgeladen', count( $report->preloaded() ) === 5 );
check( 'Ausgeschlossene Datei nicht in der Preload-Datei', !str_contains( (string) file_get_contents( $genTarget ), 'b.php' ) );
check( 'Unlinked-Klasse im Bericht', isset( $report->unlinked()['PhppcOrphan'] ) );
check( 'Quote stimmt', abs( $report->ratio() - 5 / 6 ) < 1e-9 );
check( 'Zähler im Bericht', $report->recorded() === 6 && $report->requests() === 2 && $report->probeRuns() === 2 && $report->missing() === [] && $report->brokenLines() === 0 );
check( 'toArray enthält Quote und Felder', ( $report->toArray()['ratio'] ?? NULL ) === $report->ratio() && isset( $report->toArray()['excluded'], $report->toArray()['preloaded'] ) );

// Fataler Fehler ohne Schuldigen in der Liste: Abbruch statt Raten.
$genBad = $genDir . '/bad';
mkdir( $genBad );
file_put_contents( $genBad . '/kaputt.php', "<?php\nfunction (\n" );
file_put_contents( $genBad . '/r.ndjson', json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ $genBad . '/kaputt.php' ] ] ) . "\n" );
$genThrows = FALSE;
$genMsg    = '';
try {
    $generator->generate( \General\Preload\RecordingSet::fromDirectory( $genBad, $genDir . '/recorder.php' ), $genBad . '/preload.php' );
} catch ( \RuntimeException $e ) {
    $genThrows = TRUE;
    $genMsg    = $e->getMessage();
}
check( 'Unbekannter Fatal bricht ab statt zu raten', $genThrows );
check( 'Meldung nennt die Preload-Datei', str_contains( $genMsg, $genBad . '/preload.php' ), $genMsg );

// Nur eine ausgeschlossene Datei übrig: Liste wird leer, kein leeres Preload.
$genOnly = $genDir . '/only';
mkdir( $genOnly );
file_put_contents( $genOnly . '/r.ndjson', json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ $pf . '/redeclare/a.php' ] ] ) . "\n" );
$genEmpty = FALSE;
$genEmptySet = \General\Preload\RecordingSet::fromDirectory( $genOnly, $genDir . '/recorder.php' );
check( 'Einzelne Datei startet sauber', $generator->generate( $genEmptySet, $genOnly . '/preload.php' )->ratio() === 1.0 );

$genEmptyDir = $genDir . '/empty';
mkdir( $genEmptyDir );
file_put_contents( $genEmptyDir . '/r.ndjson', json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ $genDir . '/recorder.php' ] ] ) . "\n" );
try {
    $generator->generate( \General\Preload\RecordingSet::fromDirectory( $genEmptyDir, $genDir . '/recorder.php' ), $genEmptyDir . '/preload.php' );
} catch ( \RuntimeException ) { $genEmpty = TRUE; }
check( 'Leere Dateiliste wirft statt leeres Preload zu schreiben', $genEmpty && !file_exists( $genEmptyDir . '/preload.php' ) );

echo "\n\033[1mPreload – Abhängigkeiten über Bootstrap\033[0m\n";

$alDir     = $pf . '/autoload';
$alBase    = realpath( $alDir . '/Base.php' );
$locator   = new \General\Preload\DependencyLocator( $alDir . '/bootstrap.php' );
check( 'Fehlende Elternklasse über Bootstrap gefunden', $locator->locate( 'PhppcAutoBase' ) === $alBase );
check( 'Unbekannte Klasse liefert NULL', $locator->locate( 'Nope' ) === NULL );
check( 'Ausgabe des Bootstraps stört das Ergebnis nicht', $locator->locate( 'PhppcAutoBase' ) === $alBase );
check( 'Klassenname wird nicht in Code eingesetzt', $locator->locate( "X'; echo 1; //" ) === NULL );

$alRec = $genDir . '/autoload';
mkdir( $alRec );
file_put_contents( $alRec . '/r.ndjson', json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ $alDir . '/Child.php' ] ] ) . "\n" );
$alSet = fn () => \General\Preload\RecordingSet::fromDirectory( $alRec, $genDir . '/recorder.php' );

$without = $generator->generate( $alSet(), $alRec . '/preload.php' );
check( 'Ohne Locator bleibt die Klasse unlinked', $without->added() === [] && isset( $without->unlinked()['PhppcAutoChild'] ) );

$with = $generator->generate( $alSet(), $alRec . '/preload.php', $locator );
check( 'Abhängigkeit nachgetragen', ( $with->added()[ $alBase ] ?? NULL ) === 'PhppcAutoBase' );
check( 'Danach keine Unlinked-Klasse', $with->unlinked() === [] );
check( 'Nachgetragene Datei ist vorgeladen', in_array( $alBase, array_map( 'realpath', $with->preloaded() ), TRUE ) && $with->probeRuns() === 2 );
check( 'Quote zählt nur aufgezeichnete Dateien', $with->ratio() <= 1.0 && abs( $with->ratio() - 1.0 ) < 1e-9 && count( $with->preloaded() ) === 2 );
check( 'added in toArray', ( $with->toArray()['added'] ?? NULL ) === $with->added() );

// Ist die gefundene Datei schon in der Liste, wird nichts nachgetragen und nicht geschleift.
file_put_contents( $alRec . '/r.ndjson', json_encode( [ 'uri' => '/', 'method' => 'GET', 'status' => 200, 'files' => [ $alDir . '/Child.php', $alBase ] ] ) . "\n" );
$both = $generator->generate( $alSet(), $alRec . '/preload.php', $locator );
check( 'Schon vorhandene Datei wird nicht erneut ergänzt', $both->added() === [] && $both->probeRuns() === 1 );

exec( 'rm -rf ' . escapeshellarg( $genDir ) );

####################################################################

echo "\n\033[1mPreload – CLI\033[0m\n";

$cliDir = realpath( sys_get_temp_dir() ) . '/phppc-cli-' . getmypid();
mkdir( $cliDir . '/rec', 0777, TRUE );
mkdir( $cliDir . '/leer' );
file_put_contents( $cliDir . '/rec/all.ndjson', str_replace( '@FIXTURES@', $pf, must( file_get_contents( $pf . '/generator/all.ndjson' ), 'generator/all.ndjson' ) ) );

$cliTarget = $cliDir . '/preload.php';
$cliReport = $cliDir . '/report.json';
$root      = dirname( __DIR__ );
$cliPhppc  = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/bin/phppc' );

exec( $cliPhppc . ' preload ' . escapeshellarg( $cliDir . '/rec' ) . ' ' . escapeshellarg( $cliTarget ) . ' --report=' . escapeshellarg( $cliReport ) . ' 2>&1', $cliOut, $cliExit );
check( 'CLI erzeugt Preload und Bericht', $cliExit === 0 && is_file( $cliTarget ) && is_array( json_decode( (string) @file_get_contents( $cliReport ), TRUE ) ), implode( "\n", $cliOut ) );

exec( $cliPhppc . ' preload ' . escapeshellarg( $cliDir . '/leer' ) . ' ' . escapeshellarg( $cliDir . '/x.php' ) . ' 2>&1', $o, $exitEmpty );
check( 'CLI meldet leeres Verzeichnis mit Exit 1', $exitEmpty === 1 );

exec( $cliPhppc . ' preload ' . escapeshellarg( $cliDir . '/rec' ) . ' ' . escapeshellarg( $cliDir . '/y.php' ) . ' --unbekannt 2>&1', $o, $exitOpt );
check( 'CLI lehnt unbekannte Option ab', $exitOpt === 1 && !is_file( $cliDir . '/y.php' ) );

exec( $cliPhppc . ' preload 2>&1', $o, $exitArgs );
check( 'CLI ohne Argumente: Exit 1', $exitArgs === 1 );

exec( $cliPhppc . ' analyze ' . escapeshellarg( $root . '/tests/fixtures/safe/root.php' ) . ' 2>&1', $o, $exitAnalyze );
check( 'analyze funktioniert weiterhin', $exitAnalyze === 0 );

exec( 'rm -rf ' . escapeshellarg( $cliDir ) );

####################################################################
echo "\n\033[1mauto_cache.php\033[0m\n";
####################################################################

$acDir   = realpath( sys_get_temp_dir() ) . '/phppc-auto-' . getmypid();
$acCache = $acDir . '/cache';
$acBoot  = dirname( __DIR__ ) . '/auto_cache.php';
mkdir( $acDir, 0777, TRUE );

// Code vor dem Einbinden ist beim Ausführen des Kompilats schon gelaufen und darf
// dort nicht noch einmal stehen (sonst: Konstante/Funktion doppelt).
$acRoot = $acDir . '/root.php';
file_put_contents( $acRoot, "<?php\ndeclare(strict_types=1);\ndefine( 'PHPPC_CACHE_DIR', " . var_export( $acCache, TRUE ) . " );\nfunction acHelper(): string { return 'vorher'; }\necho \"Kopf\\n\";\n"
    . 'require_once ' . var_export( $acBoot, TRUE ) . ";\n"
    . "\$title = 'Hallo';\ninclude __DIR__ . '/partial.php';\necho acHelper(), ' ', basename( __FILE__ ), ' ', __DIR__, \"\\n\";\n" );
file_put_contents( $acDir . '/partial.php', "<?php echo \"Partial: \$title\\n\";\n" );

$acRun = fn( string $script, string $options = '' ): string => (string) shell_exec(
    escapeshellarg( PHP_BINARY ) . ' -d opcache.enable_cli=0 ' . $options . ' ' . escapeshellarg( $script ) . ' 2>&1'
);
$acExpected = "Kopf\nPartial: Hallo\nvorher root.php $acDir\n";
$acEntry    = $acCache . '/' . md5( $acRoot ) . '.txt';

$acFirst = $acRun( $acRoot );
check( 'Erster Aufruf: gleiche Ausgabe wie das Original', $acFirst === $acExpected, $acFirst );
check( 'Erster Aufruf legt Kompilat an', is_file( $acEntry ) && str_contains( (string) file_get_contents( $acEntry ), 'eingebettet: partial.php' ) );

$acCompiled = (string) @file_get_contents( $acEntry );
check( 'Kompilat beginnt nach dem Einbinden, declare bleibt', str_contains( $acCompiled, 'declare(strict_types=1);' ) && !str_contains( $acCompiled, 'auto_cache.php' ) && !str_contains( $acCompiled, 'function acHelper' ) );
check( 'Cache-Verzeichnis ist für HTTP gesperrt', is_file( $acCache . '/.htaccess' ) );
check( 'Zweiter Aufruf: gleiche Ausgabe', $acRun( $acRoot ) === $acExpected );

// Treffer nachweisen: das Kompilat gezielt verfälschen, die Quellen bleiben gleich.
file_put_contents( $acEntry, "<?php echo 'aus dem Cache';" );
check( 'Gültiger Eintrag wird ausgeführt statt neu kompiliert', $acRun( $acRoot ) === "Kopf\naus dem Cache" );

file_put_contents( $acDir . '/partial.php', "<?php echo \"Geändert: \$title\\n\";\n" );
$acChanged = $acRun( $acRoot );
check( 'Geändertes Include führt zu neuer Kompilierung', $acChanged === str_replace( 'Partial', 'Geändert', $acExpected ), $acChanged );

// Nichts einzubetten: leerer Eintrag, das Original läuft weiter.
$acPlain = $acDir . '/plain.php';
file_put_contents( $acPlain, "<?php\ndefine( 'PHPPC_CACHE_DIR', " . var_export( $acCache, TRUE ) . " );\nrequire_once " . var_export( $acBoot, TRUE ) . ";\necho 'schlicht';\n" );
check( 'Ohne Includes: Ausgabe unverändert', $acRun( $acPlain ) === 'schlicht' );
check( 'Ohne Includes: leerer Eintrag heißt „Original ausführen"', ( @filesize( $acCache . '/' . md5( $acPlain ) . '.txt' ) ) === 0 && $acRun( $acPlain ) === 'schlicht' );

// Abschalten
$acOff = $acDir . '/off.php';
file_put_contents( $acOff, "<?php\nconst PHPPC_DISABLE = TRUE;\ndefine( 'PHPPC_CACHE_DIR', " . var_export( $acCache, TRUE ) . " );\nrequire_once " . var_export( $acBoot, TRUE ) . ";\n\$title = 'aus';\ninclude __DIR__ . '/partial.php';\n" );
check( 'PHPPC_DISABLE schaltet ab', $acRun( $acOff ) === "Geändert: aus\n" && !is_file( $acCache . '/' . md5( $acOff ) . '.txt' ) );

// Ohne Änderung am Projekt: als auto_prepend_file. Damit der Test nicht ins cache/ des
// Repos schreibt, setzt eine kleine Prepend-Datei vorher PHPPC_CACHE_DIR.
$acPrependCfg = $acDir . '/cfg.php';
file_put_contents( $acPrependCfg, "<?php define( 'PHPPC_CACHE_DIR', " . var_export( $acCache, TRUE ) . " ); require " . var_export( $acBoot, TRUE ) . ";\n" );
$acPre = $acDir . '/prepend.php';
file_put_contents( $acPre, "<?php\n\$title = 'vorgeschaltet';\ninclude __DIR__ . '/partial.php';\n" );
$acPreOut = $acRun( $acPre, '-d auto_prepend_file=' . escapeshellarg( $acPrependCfg ) );
check( 'Als auto_prepend_file: gleiche Ausgabe', $acPreOut === "Geändert: vorgeschaltet\n", $acPreOut );
check( 'Als auto_prepend_file: Kompilat angelegt', str_contains( (string) @file_get_contents( $acCache . '/' . md5( $acPre ) . '.txt' ), 'eingebettet: partial.php' ) );

// Ob eingebettet werden darf, hängt auch an Dateien, die nicht eingebettet werden.
// Ändert sich eine davon, muss der Eintrag verfallen.
$acGraph = $acDir . '/graph.php';
file_put_contents( $acGraph, "<?php\ndefine( 'PHPPC_CACHE_DIR', " . var_export( $acCache, TRUE ) . " );\nrequire_once " . var_export( $acBoot, TRUE ) . ";\nrequire __DIR__ . '/once.php';\nrequire __DIR__ . '/lib.php';\n" );
file_put_contents( $acDir . '/once.php', "<?php\necho \"einmal\\n\";\n" );
file_put_contents( $acDir . '/lib.php', "<?php\nfunction acLib() {}\n" );
check( 'Graph-Datei: erster Aufruf bettet ein', $acRun( $acGraph ) === "einmal\n" && str_contains( (string) @file_get_contents( $acCache . '/' . md5( $acGraph ) . '.txt' ), 'eingebettet: once.php' ) );
file_put_contents( $acDir . '/lib.php', "<?php\nrequire_once __DIR__ . '/once.php';\nfunction acLib() {}\n" );
$acGraphOut = $acRun( $acGraph );
check( 'Geänderte, nicht eingebettete Datei des Graphen führt zu neuer Kompilierung', $acGraphOut === "einmal\n", $acGraphOut );

check( 'skipBootstrap lässt Inhalt ohne Einbinden unverändert', \General\Cache\AutoCache::skipBootstrap( "<?php\necho 1;\n" ) === "<?php\necho 1;\n" );
check( 'skipBootstrap gibt bei namespace mit Klammern auf', \General\Cache\AutoCache::skipBootstrap( "<?php\nnamespace A { }\nrequire '/x/auto_cache.php';\necho 1;" ) === "<?php\nnamespace A { }\nrequire '/x/auto_cache.php';\necho 1;" );
check( 'skipBootstrap erkennt nur auto_cache.php als ganzen Dateinamen', \General\Cache\AutoCache::skipBootstrap( "<?php\nrequire '/x/my_auto_cache.php';\necho 1;" ) === "<?php\nrequire '/x/my_auto_cache.php';\necho 1;" );

exec( 'rm -rf ' . escapeshellarg( $acDir ) );

require __DIR__ . '/constants.php';
require __DIR__ . '/fragments.php';
require __DIR__ . '/fragments-wordpress.php';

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
