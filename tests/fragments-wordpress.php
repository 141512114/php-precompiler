<?php

/**
 * Tests zur Fragment-Analyse am WordPress-Korpus (Spec und Plan vom 20.12.2026).
 *
 * Wird von tests/run.php nach tests/fragments.php eingebunden und nutzt
 * dessen fragFixture() und reasonOf(). Fixture-Namen beginnen mit "wp-".
 */

use General\Analysis\SourceRepository;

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

// Temporäre Projekte wieder entfernen
exec( 'rm -rf ' . escapeshellarg( $wpBase ) );
