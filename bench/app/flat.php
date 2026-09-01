<?php
/*
 * Seite 1 des Korpus - flach. Vier Includes, alle auf oberster Ebene,
 * bis auf lib/data.php samtlich einbettbar.
 */
require __DIR__ . '/config/constants.php';

$rows = require __DIR__ . '/lib/data.php';
?>
<?php require __DIR__ . '/partials/header.php'; ?>
<?php require __DIR__ . '/partials/nav.php'; ?>
<main>
    <h2>Flache Seite</h2>
    <?php require __DIR__ . '/partials/table.php'; ?>
</main>
<?php require __DIR__ . '/partials/footer.php'; ?>
