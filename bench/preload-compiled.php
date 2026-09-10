<?php

/* Erzeugt von bench/build.sh - nicht von Hand aendern. */

foreach ( [
    '/var/www/html/bench/app-compiled/deep.php',
    '/var/www/html/bench/app-compiled/flat.php',
    '/var/www/html/bench/app-compiled/nested.php',
    '/var/www/html/bench/app/config/constants.php',
    '/var/www/html/bench/app/lib/data.php',
    '/var/www/html/bench/app/partials/badge.php',
    '/var/www/html/bench/app/partials/footer.php',
    '/var/www/html/bench/app/partials/header.php',
    '/var/www/html/bench/app/partials/nav.php',
    '/var/www/html/bench/app/partials/sidebar.php',
    '/var/www/html/bench/app/partials/summary.php',
    '/var/www/html/bench/app/partials/table.php',
    '/var/www/html/bench/app/partials/widget.php',
] as $file ) {

    if ( is_file( $file ) ) {
        opcache_compile_file( $file );
    }

}
