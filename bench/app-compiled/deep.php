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
<?php /* >>> eingebettet: footer.php */ ?><footer>
    <p>Erzeugt in <?= APP_ENV; ?>.</p>
</footer>
</body>
</html>
<?php /* <<< footer.php */ ?>
