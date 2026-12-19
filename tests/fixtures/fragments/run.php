<?php

// Führt eine Datei mit vorgegebenem $_GET aus. Die Differential-Tests des
// Fragment-Caches starten damit Quelle und Kompilat je in einem eigenen Prozess.
//
// Aufruf: php run.php <datei> <get-json>

$_GET                        = json_decode( $argv[ 2 ], TRUE );
$_SERVER[ 'REQUEST_METHOD' ] = 'GET';

require $argv[ 1 ];
