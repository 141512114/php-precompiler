<?php
/*
 * Liefert die Datenbasis als Rueckgabewert. Ein Top-Level-return macht diese
 * Datei bewusst NICHT einbettbar - der Korpus soll beide Faelle enthalten.
 */
$rows = [];

for ( $i = 1; $i <= ROW_COUNT; $i++ ) {
    $rows[] = [
        'id'    => $i,
        'name'  => 'Datensatz ' . $i,
        'value' => ( $i * 37 ) % 991,
        'flag'  => ( $i % 3 === 0 ),
    ];
}

return $rows;
