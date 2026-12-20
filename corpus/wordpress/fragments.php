<?php
/*
 * Fragment-Analyse am WordPress-Korpus (Spec vom 20.12.2026).
 *
 *   php fragments.php <site-dir> <aufzeichnungen> <bericht.json>
 *
 * Berichtet die Einstufung auf zwei Ebenen: Includes im Graphen von index.php
 * mit den heutigen Regeln, und ausgebende Dateien mit Schälen unter den
 * Annahmen S0 bis S2. Läuft im Container wp-app unter denselben Pfaden wie die
 * Aufzeichnung (coverage.sh, Schritt 4). Reine Auswertung, keine Messung.
 */

namespace Corpus\WordPress;

use General\Analysis\IncludeGraph;
use General\Analysis\SourceRepository;
use General\Fragment\FragmentAnalyzer;
use General\Fragment\FragmentPeeler;
use General\Fragment\FragmentReason;
use General\Preload\RecordingSet;

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';

/** Gruppen von WordPress-Funktionen, nur exakte Namen (Spec 5.3). PHP-Funktionen erkennt groupOf() selbst. */
const GROUPS = [
    'escaping'     => [
        'esc_attr', 'esc_html', 'esc_url', 'esc_textarea', 'esc_js', 'wp_kses_post', 'wp_kses', 'absint',
        'sanitize_text_field', 'sanitize_title', 'wp_json_encode', 'wp_unslash',
    ],
    'uebersetzung' => [
        '__', '_e', '_x', '_n', '_ex', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e', 'esc_html_x', 'esc_attr_x',
    ],
    'hooks'        => [ 'do_action', 'apply_filters', 'has_action', 'has_filter' ],
    'template'     => [
        'get_header', 'get_footer', 'get_sidebar', 'get_template_part', 'get_search_form', 'language_attributes',
        'body_class', 'post_class', 'wp_head', 'wp_footer', 'wp_body_open', 'the_widget', 'is_active_sidebar',
    ],
    'abfrage'      => [
        'have_posts', 'the_post', 'the_id', 'the_title', 'the_content', 'the_archive_title', 'the_archive_description',
        'get_search_query', 'get_option', 'bloginfo', 'get_bloginfo', 'home_url', 'wc_get_loop_prop',
        'woocommerce_page_title', 'wp_unique_id',
    ],
];

/** Reihenfolge der Gruppen im Bericht. */
const GROUP_KEYS = [ 'php', 'escaping', 'uebersetzung', 'hooks', 'template', 'abfrage', 'sonstige' ];

/** Annahmen und Grenzen, wie sie im Bericht stehen (Spec 5.3 und 5.7). */
const ASSUMPTIONS = [
    'S1'     => 'Schutz defined( \'ABSPATH\' ) … exit am Dateianfang entfernt. Bräuchte den Nachweis, dass die Datei nie direkt aufgerufen wird.',
    'S2'     => 'Wie S1, dazu gelten Variablen, die keine Datei des Fragments beschreibt, und global als Eingabe. Bräuchte Variablen der einbindenden Datei im Schlüssel, also Datenfluss über Dateigrenzen.',
    'limits' => [
        'Alle Funktionen gelten beim Schälen als rein. Das ist ein Gedankenexperiment, keine erreichbare Stufe.',
        'Datei-Ebene ohne Regel B und D: WordPress bindet Templates über load_template() mit variablem Pfad und extract() ein, das sperrt jede Seite.',
        'Funktionen hinter dem Hindernis: Bei Dateien, die nicht bestehen, fehlen sie in der Funktionsmenge. Gruppen rechnen deshalb nur über bestehende Dateien.',
        'Verschachtelte Includes, die scheitern, erscheinen als include: <ziel>, auch wenn darin nur eine Funktion fehlt.',
        'Aufrufe mit qualifiziertem Namen (Foo\\bar()) erscheinen als konstrukt, nicht als funktion.',
        'Nenner: Dateien, die nur über Funktionsaufrufe ausgeben, zählen nicht als ausgebend.',
        'recorded zählt die vorhandenen aufgezeichneten Dateien, skipped davon die außerhalb von site plus die fehlenden. unassigned zählt über alle ausgebenden Dateien des Laufs, needed und alone nur über bestandene.',
    ],
];

/**
 * Entfernt den Schutz für S1 vor der Analyse.
 */
final class GuardStrippingRepository extends SourceRepository
{
    protected function transform( string $raw, string $path ): string
    {
        return stripGuard( $raw );
    }
}

/**
 * Ersetzt den Schutz als erste Anweisung nach dem ersten <?php durch Leerzeichen
 * gleicher Länge (Zeilenumbrüche bleiben). Genau zwei Formen, jeweils mit exit,
 * exit(), die oder die():
 *   defined( 'ABSPATH' ) || exit;      (auch "or")
 *   if ( ! defined( 'ABSPATH' ) ) { exit; }   bzw. ohne Klammern
 */
function stripGuard( string $source ): string
{
    $all  = \PhpToken::tokenize( $source );
    $sig  = [];
    $open = FALSE;

    foreach ( $all as $token ) {

        if ( !$open ) { $open = $token->is( T_OPEN_TAG ); continue; }
        if ( $token->is( [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ] ) ) continue;

        $sig[] = $token;

        if ( count( $sig ) >= 16 ) break;

    }

    $i    = 0;
    $at   = static fn( int $k ): ?\PhpToken => $sig[ $k ] ?? NULL;
    $is   = static fn( int $k, string $text ): bool => strtolower( $at( $k )->text ?? '' ) === $text;
    $str  = static fn( int $k ): bool => $at( $k )?->is( T_CONSTANT_ENCAPSED_STRING ) === TRUE && in_array( $at( $k )->text ?? '', [ "'ABSPATH'", '"ABSPATH"' ], TRUE );
    $defd = static fn( int $k ): bool => $is( $k, 'defined' ) && $is( $k + 1, '(' ) && $str( $k + 2 ) && $is( $k + 3, ')' );
    // exit-Form ab $k: Länge oder NULL
    $exit = static function ( int $k ) use ( $at, $is ): ?int {
        if ( $at( $k )?->is( T_EXIT ) !== TRUE ) return NULL;
        return $is( $k + 1, '(' ) && $is( $k + 2, ')' ) ? 3 : 1;
    };

    $end = NULL;

    if ( $defd( $i ) && ( $at( $i + 4 )?->is( [ T_BOOLEAN_OR, T_LOGICAL_OR ] ) === TRUE ) ) {

        $len = $exit( $i + 5 );

        if ( $len !== NULL && $is( $i + 5 + $len, ';' ) ) $end = $i + 5 + $len;

    } elseif ( $at( $i )?->is( T_IF ) === TRUE && $is( $i + 1, '(' ) && $is( $i + 2, '!' ) && $defd( $i + 3 ) && $is( $i + 7, ')' ) ) {

        $k = $i + 8;

        if ( $is( $k, '{' ) ) {

            $len = $exit( $k + 1 );

            if ( $len !== NULL && $is( $k + 1 + $len, ';' ) && $is( $k + 2 + $len, '}' ) ) $end = $k + 2 + $len;

        } else {

            $len = $exit( $k );

            if ( $len !== NULL && $is( $k + $len, ';' ) ) $end = $k + $len;

        }

    }

    // Folgt ein else, gehört der Schutz zu einer größeren Anweisung.
    if ( $end === NULL || $at( $end + 1 )?->is( [ T_ELSE, T_ELSEIF ] ) === TRUE ) return $source;

    $from = $sig[ $i ]->pos;
    $to   = $sig[ $end ]->pos + strlen( $sig[ $end ]->text );
    $span = (string) preg_replace( '/[^\n]/', ' ', substr( $source, $from, $to - $from ) );

    return substr( $source, 0, $from ) . $span . substr( $source, $to );
}

/**
 * TRUE: gibt aus, ohne Deklaration. FALSE: gibt aus und deklariert. NULL: gibt nicht aus.
 */
function isOutputFile( string $source ): ?bool
{
    $tokens = array_values( array_filter(
        \PhpToken::tokenize( $source ),
        static fn( \PhpToken $t ) => !$t->is( [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ] )
    ) );

    $output      = FALSE;
    $declaration = FALSE;

    foreach ( $tokens as $k => $token ) {

        if ( ( $token->is( T_INLINE_HTML ) && trim( $token->text ) !== '' ) || $token->is( [ T_ECHO, T_PRINT, T_OPEN_TAG_WITH_ECHO ] ) ) {
            $output = TRUE;
        }

        $previous = $tokens[ $k - 1 ] ?? NULL;
        $next     = $tokens[ $k + 1 ] ?? NULL;

        if ( $token->is( T_CLASS ) && $previous?->is( [ T_DOUBLE_COLON, T_NEW ] ) !== TRUE ) $declaration = TRUE;

        if ( $token->is( T_FUNCTION ) && $previous?->is( T_USE ) !== TRUE ) {
            $name = $next?->text === '&' ? ( $tokens[ $k + 2 ] ?? NULL ) : $next;
            if ( $name?->is( T_STRING ) === TRUE ) $declaration = TRUE;
        }

        if ( $token->is( [ T_INTERFACE, T_TRAIT, T_ENUM ] ) ) $declaration = TRUE;

    }

    if ( !$output ) return NULL;

    return !$declaration;
}

/**
 * Bereich einer Datei: Plugin- oder Theme-Ordner, sonst „kern“.
 */
function areaOf( string $path, string $site ): string
{
    $relative = ltrim( substr( $path, strlen( rtrim( $site, '/' ) ) ), '/' );

    if ( preg_match( '#^wp-content/(?:plugins|themes)/([^/]+)#', $relative, $match ) === 1 ) {
        return (string) preg_replace( '/\.php$/', '', $match[ 1 ] );
    }

    return 'kern';
}

/**
 * Gruppe einer Funktion: „php“ für eingebaute, sonst aus GROUPS, sonst „sonstige“.
 */
function groupOf( string $function ): string
{
    if ( function_exists( $function ) && ( new \ReflectionFunction( $function ) )->isInternal() ) return 'php';

    foreach ( GROUPS as $group => $names ) {
        if ( in_array( $function, $names, TRUE ) ) return $group;
    }

    return 'sonstige';
}

/**
 * @return array<string, mixed>
 */
function buildReport( string $site, string $recordings ): array
{
    $siteReal = realpath( $site );

    if ( $siteReal === FALSE ) throw new \RuntimeException( "Korpus nicht gefunden: $site" );

    $set     = RecordingSet::fromDirectory( $recordings, dirname( __DIR__, 2 ) . '/bin/preload-recorder.php' );
    $files   = $set->files();
    $outside = 0;
    $output  = [];
    $withDecl = 0;

    foreach ( $files as $file ) {

        if ( !str_starts_with( $file, $siteReal . '/' ) ) { $outside++; continue; }

        $source = file_get_contents( $file );
        $kind   = $source === FALSE ? NULL : isOutputFile( $source );

        if ( $kind === TRUE ) $output[] = $file;
        if ( $kind === FALSE ) $withDecl++;

    }

    $runs = [];

    foreach ( [ 'S0' => [ FALSE, FALSE ], 'S1' => [ TRUE, FALSE ], 'S2' => [ TRUE, TRUE ] ] as $run => [ $strip, $inputs ] ) {
        $runs[ $run ] = fileRun( $output, $siteReal, $strip ? new GuardStrippingRepository() : new SourceRepository(), $inputs );
    }

    return [
        'recorded'                 => count( $files ),
        'skipped'                  => $outside + count( $set->missing() ),
        'output_files'             => count( $output ),
        'output_with_declarations' => $withDecl,
        'includes'                 => includeLevel( $siteReal . '/index.php' ),
        'files'                    => $runs,
        'group_table'              => GROUPS,
        'assumptions'              => ASSUMPTIONS,
    ];
}

/**
 * Include-Ebene (Spec 5.2): Graph von index.php, Gründe wie in phppc analyze.
 *
 * @return array<string, mixed>
 */
function includeLevel( string $root ): array
{
    $graph    = ( new IncludeGraph() )->build( $root );
    $analyzer = new FragmentAnalyzer( $graph );
    $total    = 0;
    $fragments = 0;
    $pageBlocked = 0;
    $resolvable = 0;
    $reasons  = [];

    foreach ( $graph->getAllIncludes() as $includes ) {

        foreach ( $includes as $include ) {

            $total++;

            if ( $include->getPathExpression()?->hasConstants() === TRUE ) {
                foreach ( $graph->getResolutions( $include ) as $resolution ) {
                    if ( $resolution->safe() ) { $resolvable++; break; }
                }
            }

            $reason = $analyzer->analyze( $include )->getReason();

            if ( $reason === NULL ) { $fragments++; continue; }

            $category = $reason->getCategory();

            if ( in_array( $category, [ FragmentReason::SEITE_SCOPE, FragmentReason::SEITE_UMGEBUNG ], TRUE ) ) { $pageBlocked++; continue; }

            $reasons[ $category ] = ( $reasons[ $category ] ?? 0 ) + 1;

        }

    }

    arsort( $reasons );
    $page = $analyzer->pageReason();

    return [
        'total'                     => $total,
        'fragments'                 => $fragments,
        'reasons'                   => $reasons,
        'page_blocked'              => $pageBlocked,
        'page'                      => $page === NULL ? NULL : (string) $page,
        'constant_paths_resolvable' => $resolvable,
    ];
}

/**
 * Datei-Ebene (Spec 5.3) für einen Lauf: je ausgebender Datei ein Graph, Schälen.
 *
 * @param list<string> $files
 *
 * @return array<string, mixed>
 */
function fileRun( array $files, string $site, SourceRepository $repository, bool $inputs ): array
{
    $passed     = 0;
    $byArea     = [];
    $obstacles  = [];
    $unassigned = [];
    $needed     = array_fill_keys( GROUP_KEYS, 0 );
    $alone      = array_fill_keys( GROUP_KEYS, 0 );

    foreach ( $files as $file ) {

        $result = FragmentPeeler::peel( ( new IncludeGraph( $repository ) )->build( $file ), $file, $inputs );
        $area   = areaOf( $file, $site );

        $byArea[ $area ] ??= [ 'files' => 0, 'passed' => 0 ];
        $byArea[ $area ][ 'files' ]++;

        $used = [];

        foreach ( $result[ 'functions' ] as $function ) {

            $group          = groupOf( $function );
            $used[ $group ] = TRUE;

            if ( $group === 'sonstige' ) $unassigned[ $function ] = ( $unassigned[ $function ] ?? 0 ) + 1;

        }

        if ( !$result[ 'passed' ] ) {
            $key               = (string) $result[ 'obstacle' ];
            $obstacles[ $key ] = ( $obstacles[ $key ] ?? 0 ) + 1;
            continue;
        }

        $passed++;
        $byArea[ $area ][ 'passed' ]++;

        foreach ( array_keys( $used ) as $group ) {

            $needed[ $group ]++;

            if ( array_diff( array_keys( $used ), [ $group, 'php' ] ) === [] ) $alone[ $group ]++;

        }

    }

    arsort( $obstacles );
    arsort( $unassigned );
    ksort( $byArea );

    $groups = [];

    foreach ( GROUP_KEYS as $group ) $groups[ $group ] = [ 'needed' => $needed[ $group ], 'alone' => $alone[ $group ] ];

    return [
        'passed'     => $passed,
        'by_area'    => $byArea,
        'obstacles'  => $obstacles,
        'groups'     => $groups,
        'unassigned' => $unassigned,
    ];
}

/**
 * @param list<string> $argv
 */
function main( array $argv ): int
{
    if ( count( $argv ) !== 4 ) {
        fwrite( STDERR, "Aufruf: php fragments.php <site-dir> <aufzeichnungen> <bericht.json>\n" );
        return 1;
    }

    try {
        $report = buildReport( $argv[ 1 ], $argv[ 2 ] );
    } catch ( \RuntimeException $e ) {
        fwrite( STDERR, $e->getMessage() . "\n" );
        return 1;
    }

    $json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

    if ( $json === FALSE || file_put_contents( $argv[ 3 ], $json . "\n" ) === FALSE ) {
        fwrite( STDERR, "Bericht nicht geschrieben: {$argv[ 3 ]}\n" );
        return 1;
    }

    $includes = $report[ 'includes' ];
    printf( "Includes: %d, Fragmente: %d, Seite: %s\n", $includes[ 'total' ], $includes[ 'fragments' ], $includes[ 'page' ] ?? '–' );
    printf( "Aufgezeichnet: %d, übersprungen: %d, ausgebend: %d, ausgebend mit Deklaration: %d\n\n",
        $report[ 'recorded' ], $report[ 'skipped' ], $report[ 'output_files' ], $report[ 'output_with_declarations' ] );
    printf( "%-5s %-10s %-9s %s\n", 'Lauf', 'ausgebend', 'bestehen', 'häufigstes Hindernis' );

    foreach ( $report[ 'files' ] as $run => $data ) {
        printf( "%-5s %-10d %-9d %s\n", $run, $report[ 'output_files' ], $data[ 'passed' ], (string) ( array_key_first( $data[ 'obstacles' ] ) ?? '–' ) );
    }

    echo "\nBericht: {$argv[ 3 ]}\n";

    return 0;
}

if ( realpath( $_SERVER[ 'argv' ][ 0 ] ?? '' ) === __FILE__ ) exit( main( array_values( $_SERVER[ 'argv' ] ) ) );
