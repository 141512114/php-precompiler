<?php
$config = include 'config.php';
require_once $_SERVER['DOCUMENT_ROOT'] . '/dynamisch.php';
echo count( $config ), "\n";
