#!/usr/bin/env bash
set -euo pipefail

cd /app

# Any command after the image name runs as given (`docker run image php artisan tinker`).
if [[ $# -gt 0 ]]; then
    exec "$@"
fi

role="${CONTAINER_ROLE:-web}"

if [[ -z "${APP_KEY:-}" ]]; then
    echo "FATAL: APP_KEY is required (php artisan key:generate --show)." >&2
    exit 1
fi

# Config, routes, views and events are cached at boot, not at build: the cache must hold the runtime environment.
warm_caches() {
    php artisan config:cache --no-interaction
    php artisan route:cache --no-interaction
    php artisan view:cache --no-interaction
    php artisan event:cache --no-interaction
}

case "$role" in
    web)
        warm_caches
        exec frankenphp run --config /etc/frankenphp/Caddyfile --adapter caddyfile
        ;;

    queue)
        warm_caches
        # retry_after (180 s, config/queue.php) must stay above --timeout (120 s), which stays above the
        # extractor's own timeout (100 s): see config/invoices.php.
        exec php artisan queue:work --sleep=3 --tries=3 --timeout=120 --no-interaction --verbose
        ;;

    scheduler)
        warm_caches
        exec php artisan schedule:work --no-interaction
        ;;

    migrate)
        # One run per deploy, before the web and queue roles start. --isolated takes a database lock, so a second run
        # waits instead of racing the migrations table.
        php artisan migrate --force --isolated --no-interaction
        exit 0
        ;;

    *)
        echo "Unknown CONTAINER_ROLE: $role (web, queue, scheduler or migrate)" >&2
        exit 1
        ;;
esac
