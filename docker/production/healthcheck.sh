#!/usr/bin/env bash
set -euo pipefail

case "${CONTAINER_ROLE:-web}" in
    web)
        curl -fsS http://127.0.0.1:8080/up > /dev/null
        ;;
    queue)
        pgrep -f 'artisan queue:work' > /dev/null
        ;;
    scheduler)
        pgrep -f 'artisan schedule:work' > /dev/null
        ;;
    *)
        exit 0
        ;;
esac
