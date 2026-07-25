#!/bin/sh
set -eu

APP_DIR=/var/www/html

php "$APP_DIR/bin/migrate.php"

mkdir -p "$APP_DIR/var/sessions"

for level in debug info warning error exception critical; do
	touch "$APP_DIR/log/$level.log"
done

chown -R www-data:www-data "$APP_DIR/var" "$APP_DIR/temp" "$APP_DIR/log"

exec supervisord -c /etc/supervisor/conf.d/kamto.conf
