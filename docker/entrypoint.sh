#!/bin/sh
# Prepares the app on every start, then runs the command (the web server by default).
set -e

# Write the container settings into .env: "php artisan serve" drops the environment variables
# that .env also defines, so the web server would otherwise read the host values (127.0.0.1).
for name in APP_URL MONGO_HOST BENCH_MONGO_HOST BENCH_MYSQL_HOST; do
    value=$(printenv "$name" || true)
    if [ -n "$value" ]; then
        sed -i "s|^$name=.*|$name=$value|" .env
    fi
done

# one key per container
if ! grep -q '^APP_KEY=base64:' .env; then
    php artisan key:generate --force --no-interaction
fi

php artisan package:discover --ansi
php artisan blog:install --no-interaction

exec "$@"
