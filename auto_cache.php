<?php

/**
 * Caching auf Abruf: als erste Anweisung ins Einstiegsskript einbinden.
 *
 *   require_once __DIR__ . '/php-precompiler/auto_cache.php';
 *
 * oder ohne Änderung am Projekt per php.ini:
 *
 *   auto_prepend_file = /pfad/zu/php-precompiler/auto_cache.php
 *
 * Optional vorher definieren:
 *   PHPPC_CACHE_DIR  Cache-Verzeichnis (Standard: cache/ neben dieser Datei)
 *   PHPPC_DISABLE    TRUE schaltet das Caching ab
 *
 * Diese Datei endet mit einem return auf oberster Ebene. Der Compiler bettet sie
 * deshalb nie ein; im Kompilat bleibt das require_once stehen und ist dort ein
 * No-op, weil die Datei im Request schon geladen ist.
 */

if ( !class_exists( \General\Cache\AutoCache::class ) ) {

    // Eigener Loader statt vendor/autoload.php: das Zielprojekt hat womöglich
    // einen eigenen Composer-Autoloader, und der darf nicht kollidieren.
    spl_autoload_register( static function ( string $class ): void {

        if ( !str_starts_with( $class, 'General\\' ) ) return;

        $file = __DIR__ . '/classes/' . str_replace( '\\', '/', substr( $class, strlen( 'General\\' ) ) ) . '.php';

        if ( is_file( $file ) ) require $file;

    } );

}

if ( defined( 'PHPPC_DISABLE' ) && PHPPC_DISABLE ) return;

// Das Einstiegsskript steht immer an erster Stelle, auch als auto_prepend_file.
if ( get_included_files()[ 0 ] === __FILE__ ) return;

if ( \General\Cache\AutoCache::boot(
    get_included_files()[ 0 ],
    defined( 'PHPPC_CACHE_DIR' ) ? (string) PHPPC_CACHE_DIR : __DIR__ . '/cache'
) ) {

    include \General\Cache\AutoCache::target();

    exit;

}

return;
