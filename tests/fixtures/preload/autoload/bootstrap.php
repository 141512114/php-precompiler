<?php
// Autoloader-Bootstrap der Fixture: lädt nur Base aus Base.php.
echo "Bootstrap-Ausgabe, die das Ergebnis nicht stören darf\n";
spl_autoload_register( static function ( string $class ): void {
    if ( $class === 'PhppcAutoBase' ) require __DIR__ . '/Base.php';
} );
