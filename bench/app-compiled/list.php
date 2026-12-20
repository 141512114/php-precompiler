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
<?php /* >>> eingebettet: header.php */ ?><!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <title><?= APP_NAME; ?></title>
</head>
<body>
<header>
    <h1><?= APP_NAME; ?></h1>
</header>
<?php /* <<< header.php */ ?>
<?php /* >>> eingebettet: nav.php */ ?><nav>
    <ul>
        <?php foreach ( [ 'Start', 'Berichte', 'Einstellungen' ] as $item ): ?>
            <li><a href="#<?= strtolower( $item ); ?>"><?= $item; ?></a></li>
        <?php endforeach; ?>
    </ul>
</nav>
<?php /* <<< nav.php */ ?>
<main>
    <h2>Liste</h2>
    <?php /* >>> eingebettet: list-table.php */ ?><?php
/*
 * Zehn Zeilen je Seite, berechnet aus ROW_COUNT und $_GET['page'].
 * Fragment mit dem Schluessel page.
 */
$listPage = max( 1, (int) ( $_GET['page'] ?? 1 ) );
?>
<table>
    <tr><th>Nr.</th><th>Wert</th></tr>
    <?php foreach ( range( ( $listPage - 1 ) * 10 + 1, min( ROW_COUNT, $listPage * 10 ) ) as $listId ): ?>
    <tr><td><?= $listId; ?></td><td><?= number_format( $listId * 1234.5, 2, ',', '.' ); ?></td></tr>
    <?php endforeach; ?>
</table>
<?php /* <<< list-table.php */ ?>
    <?php /* >>> eingebettet: list-request.php */ ?><p>Methode: <?= htmlspecialchars( $_SERVER['REQUEST_METHOD'] ?? '' ); ?></p>
<?php /* <<< list-request.php */ ?>
</main>
<?php /* >>> eingebettet: footer.php */ ?><footer>
    <p>Erzeugt in <?= APP_ENV; ?>.</p>
</footer>
</body>
</html>
<?php /* <<< footer.php */ ?>
