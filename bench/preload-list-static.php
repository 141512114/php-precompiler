<?php

/* Erzeugt von bench/build.sh - nicht von Hand aendern. */

foreach ( [
    '/var/www/html/bench/app-static/list.php',
] as $file ) {

    if ( is_file( $file ) ) {
        opcache_compile_file( $file );
    }

}
