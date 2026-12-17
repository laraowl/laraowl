#!/bin/sh
set -eu
: "${APP_KEY:?Set APP_KEY in .env before starting LaraOwl}"
if [ "${IS_WORKER:-false}" != true ]; then
    php artisan migrate --force --no-interaction
    php artisan config:cache
fi
exec "$@"
