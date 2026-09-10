<?php

/* Erzeugt von bench/build.sh - nicht von Hand aendern. */

foreach ( [
    '/var/www/html/bench/app-static/deep.php',
    '/var/www/html/bench/app-static/flat.php',
    '/var/www/html/bench/app-static/nested.php',
] as $file ) {

    if ( is_file( $file ) ) {
        opcache_compile_file( $file );
    }

}
