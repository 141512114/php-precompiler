<?php
/*
 * Seite 4 des Korpus - Liste mit Seitenzahl aus $_GET (Fragment-Cache).
 * list-table.php haengt nur von $_GET['page'] und ROW_COUNT ab, list-request.php
 * liest $_SERVER und bleibt dynamisch. Gemessen wird list.php?page=3, getrennt
 * von den drei alten Seiten.
 */
/* >>> eingebettet: constants.php */ ?><?php
/*
 * Statische Konfiguration. Wird von jeder Seite des Korpus eingebunden und ist
 * einbettbar: Top-Level, statischer Pfad, kein return.
 */
define( 'APP_NAME', 'Benchmark-Korpus' );
define( 'APP_ENV', 'prod' );
const ROW_COUNT = 60;

?><?php /* <<< constants.php */
?>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '4a1bf2cd23bebfddb9b3dcd69f617336dbad766da36e8f6e0f871da0873ebb7d', [], ['APP_NAME'], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/header.php'; } ); } ?>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '920d0375e9887dff38e75c471da788e230fa2305f923ed9e4b82076e4d2dc223', [], [], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/nav.php'; } ); } ?>
<main>
    <h2>Liste</h2>
    <?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '3a9d7fbf4092c9e91f0c7d3429fd3f27f6198bfb78185c39ff125ca4db3c96aa', ['page'], ['ROW_COUNT'], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/list-table.php'; } ); } ?>
    <?php /* >>> eingebettet: list-request.php */ ?><p>Methode: <?= htmlspecialchars( $_SERVER['REQUEST_METHOD'] ?? '' ); ?></p>
<?php /* <<< list-request.php */ ?>
</main>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '1231090a725089cfe662ea803a841c5817629873922960564b88ec34a53b68fe', [], ['APP_ENV'], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/footer.php'; } ); } ?>
