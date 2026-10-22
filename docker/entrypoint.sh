#!/usr/bin/env sh
set -eu

cd /var/www/html

mkdir -p storage/app/public storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs bootstrap/cache /run/nginx /run/supervisor
chown -R www-data:www-data storage bootstrap/cache /run/nginx /run/supervisor /var/lib/nginx
chmod -R u+rwX storage bootstrap/cache
# Docker's log pipes must remain writable after dropping root privileges.
chown www-data:www-data /proc/self/fd/1 /proc/self/fd/2

envsubst '${PORT}' < /etc/nginx/nginx.conf.template > /etc/nginx/nginx.conf

if [ "${APP_ENV:-production}" = "production" ]; then
    # Individual commands propagate failures; optimize can report failed tasks with exit code 0.
    for command in config:cache event:cache route:cache view:cache filament:cache-components icons:cache; do
        gosu www-data php artisan "$command" --no-interaction
    done
fi

exec gosu www-data "$@"
