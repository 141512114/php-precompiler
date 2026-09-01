<?php
/*
 * Seite 3 des Korpus - gemischt. Enthaelt bewusst die Faelle, die der
 * Whitelist-Pruefung nicht genuegen: einen bedingten Include und einen
 * Include innerhalb einer Funktion. Beide muessen stehen bleiben.
 */
require __DIR__ . '/config/constants.php';

$rows = require __DIR__ . '/lib/data.php';

function renderBadge( array $rows ): void
{
    /* Include im Funktions-Scope - nicht einbettbar (Kriterium 2). */
    require __DIR__ . '/partials/badge.php';
}
?>
<?php require __DIR__ . '/partials/header.php'; ?>
<?php require __DIR__ . '/partials/nav.php'; ?>
<main>
    <h2>Gemischte Seite</h2>
    <?php require __DIR__ . '/partials/sidebar.php'; ?>

    <?php
    /* Bedingter Include - nicht einbettbar (Kriterium 3). */
    if ( APP_ENV === 'prod' ) {
        require __DIR__ . '/partials/widget.php';
    }

    renderBadge( $rows );
    ?>

    <?php require __DIR__ . '/partials/table.php'; ?>
</main>
<?php require __DIR__ . '/partials/footer.php'; ?>
