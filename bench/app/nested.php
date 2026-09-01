<?php
/*
 * Seite 2 des Korpus - verschachtelt. sidebar.php bindet summary.php ein,
 * widget.php bindet badge.php ein: Include-Tiefe 3.
 */
require __DIR__ . '/config/constants.php';

$rows = require __DIR__ . '/lib/data.php';
?>
<?php require __DIR__ . '/partials/header.php'; ?>
<?php require __DIR__ . '/partials/nav.php'; ?>
<main>
    <h2>Verschachtelte Seite</h2>
    <?php require __DIR__ . '/partials/sidebar.php'; ?>
    <?php require __DIR__ . '/partials/widget.php'; ?>
    <?php require __DIR__ . '/partials/table.php'; ?>
</main>
<?php require __DIR__ . '/partials/footer.php'; ?>
