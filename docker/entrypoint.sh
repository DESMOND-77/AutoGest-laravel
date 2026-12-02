#!/bin/sh
set -e
cd /var/www/html

# Render's generateValue yields a bare base64 string; Laravel expects the "base64:" prefix.
case "$APP_KEY" in
    base64:* | "") ;;
    *) [ "${#APP_KEY}" -ne 32 ] && export APP_KEY="base64:$APP_KEY" ;;
esac

envsubst '${PORT}' < /etc/nginx/templates/default.conf.template > /etc/nginx/conf.d/default.conf

php artisan migrate --force
php artisan db:seed --class=RoleSeeder --force
# Jeu de données de démo : une seule fois, sur une base sans école (build avec WITH_DEV=true).
if [ "$SEED_DEMO" = "true" ] && [ "$(php artisan tinker --execute='echo App\Domain\Tenancy\Models\Structure::count();')" = "0" ]; then
    php artisan db:seed --class=DemoSeeder --force
fi

php artisan storage:link --force || true
php artisan config:cache
php artisan route:cache
php artisan view:cache
php artisan event:cache

chown -R www-data:www-data storage bootstrap/cache

exec supervisord -c /etc/supervisord.conf
