<?php
$sum = 0;
foreach ( $rows as $row ) { $sum += $row['value']; }
?>
<p>Summe: <?= number_format( $sum, 2, ',', '.' ); ?></p>
<p>Zeilen: <?= count( $rows ); ?></p>
