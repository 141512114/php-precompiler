<?php
// __DIR__ im Kommentar darf nicht angefasst werden
echo "Teil: ", basename( __FILE__ ), "\n";
echo "Verzeichnis: ", basename( __DIR__ ), "\n";
echo "Zeile: ", __LINE__, "\n";
echo "String: __DIR__ und __FILE__\n";
echo "Existiert: ", is_file( __DIR__ . '/part.php' ) ? 'ja' : 'nein', "\n";
