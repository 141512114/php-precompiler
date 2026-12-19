<?php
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
