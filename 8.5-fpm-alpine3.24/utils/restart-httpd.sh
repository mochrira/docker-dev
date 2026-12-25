#!/bin/sh
set -e

sudo httpd -t
sudo supervisorctl -c /etc/supervisord.conf restart httpd
