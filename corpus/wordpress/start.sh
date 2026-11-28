#!/bin/bash
# FPM als Daemon (nicht PID 1, Reload per kill -USR2 $(cat /run/php-fpm.pid)), nginx im Vordergrund
set -e
mkdir -p /var/www/project/corpus/wordpress/build
touch /var/www/project/corpus/wordpress/build/php-error.log
chmod 666 /var/www/project/corpus/wordpress/build/php-error.log
php-fpm -D
exec nginx -g 'daemon off;'
