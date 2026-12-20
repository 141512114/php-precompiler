<?php
/*
 * Seite 3 des Korpus - gemischt. Enthaelt bewusst die Faelle, die der
 * Whitelist-Pruefung nicht genuegen: einen bedingten Include und einen
 * Include innerhalb einer Funktion. Beide muessen stehen bleiben.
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

$rows = require '/var/www/html/bench/app' . '/lib/data.php';

function renderBadge( array $rows ): void
{
    /* Include im Funktions-Scope - nicht einbettbar (Kriterium 2). */
    require '/var/www/html/bench/app' . '/partials/badge.php';
}
?>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '4a1bf2cd23bebfddb9b3dcd69f617336dbad766da36e8f6e0f871da0873ebb7d', [], ['APP_NAME'], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/header.php'; } ); } ?>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '920d0375e9887dff38e75c471da788e230fa2305f923ed9e4b82076e4d2dc223', [], [], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/nav.php'; } ); } ?>
<main>
    <h2>Gemischte Seite</h2>
    <?php /* >>> eingebettet: sidebar.php */ ?><aside>
    <h2>Zusammenfassung</h2>
    <?php /* >>> eingebettet: summary.php */ ?><?php
$sum = 0;
foreach ( $rows as $row ) { $sum += $row['value']; }
?>
<p>Summe: <?= number_format( $sum, 2, ',', '.' ); ?></p>
<p>Zeilen: <?= count( $rows ); ?></p>
<?php /* <<< summary.php */ ?>
</aside>
<?php /* <<< sidebar.php */ ?>

    <?php
    /* Bedingter Include - nicht einbettbar (Kriterium 3). */
    if ( APP_ENV === 'prod' ) {
        require '/var/www/html/bench/app' . '/partials/widget.php';
    }

    renderBadge( $rows );
    ?>

    <?php /* >>> eingebettet: table.php */ ?><table>
    <thead>
    <tr><th>ID</th><th>Name</th><th>Wert</th><th>Markiert</th></tr>
    </thead>
    <tbody>
    <?php foreach ( $rows as $row ): ?>
        <tr>
            <td><?= $row['id']; ?></td>
            <td><?= htmlspecialchars( $row['name'] ); ?></td>
            <td><?= number_format( $row['value'], 2, ',', '.' ); ?></td>
            <td><?= $row['flag'] ? 'ja' : 'nein'; ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<?php /* <<< table.php */ ?>
</main>
<?php { \class_exists( 'General\\Fragment\\FragmentCache', FALSE ) || require '/var/www/html/classes/Fragment/FragmentCache.php'; \General\Fragment\FragmentCache::render( '1231090a725089cfe662ea803a841c5817629873922960564b88ec34a53b68fe', [], ['APP_ENV'], '/tmp/phppc-fragment-cache', static function () { require '/var/www/html/bench/app/partials/footer.php'; } ); } ?>
