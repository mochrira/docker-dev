#!/bin/sh
set -e

sudo php-fpm -t
sudo supervisorctl -c /etc/supervisord.conf restart php-fpm
