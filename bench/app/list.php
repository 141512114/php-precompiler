<?php
/*
 * Seite 4 des Korpus - Liste mit Seitenzahl aus $_GET (Fragment-Cache).
 * list-table.php haengt nur von $_GET['page'] und ROW_COUNT ab, list-request.php
 * liest $_SERVER und bleibt dynamisch. Gemessen wird list.php?page=3, getrennt
 * von den drei alten Seiten.
 */
require __DIR__ . '/config/constants.php';
?>
<?php require __DIR__ . '/partials/header.php'; ?>
<?php require __DIR__ . '/partials/nav.php'; ?>
<main>
    <h2>Liste</h2>
    <?php require __DIR__ . '/partials/list-table.php'; ?>
    <?php require __DIR__ . '/partials/list-request.php'; ?>
</main>
<?php require __DIR__ . '/partials/footer.php'; ?>
