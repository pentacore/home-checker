#!/usr/bin/env bash
# Starts the production image against a throwaway PostgreSQL and Valkey and checks that its roles come up and the app
# answers: used by CI and runnable by hand after a build.
#   docker/production/smoke-test.sh home-checker:local
set -euo pipefail

image="${1:?usage: smoke-test.sh IMAGE}"
id="hc-smoke-$$"
net="$id"

containers=("$id-web" "$id-queue" "$id-scheduler" "$id-pg" "$id-valkey")

cleanup() {
    docker rm -f "${containers[@]}" > /dev/null 2>&1 || true
    docker network rm "$net" > /dev/null 2>&1 || true
}
trap cleanup EXIT

fail() {
    echo "FAIL: $*" >&2
    for name in "$id-web" "$id-queue" "$id-scheduler"; do
        echo "--- logs of $name" >&2
        docker logs "$name" 2>&1 | tail -40 >&2 || true
    done
    exit 1
}

# Prints the HTTP status of a path, asked from inside the web container.
status() {
    docker exec "$id-web" curl -s -o /dev/null -w '%{http_code}' "http://127.0.0.1:8080$1"
}

docker network create "$net" > /dev/null

docker run -d --name "$id-pg" --network "$net" \
    -e POSTGRES_DB=home_checker -e POSTGRES_USER=app -e POSTGRES_PASSWORD=secret \
    postgres:18-alpine > /dev/null
docker run -d --name "$id-valkey" --network "$net" valkey/valkey:alpine > /dev/null

# Over TCP (-h): while it initialises, the image runs a temporary server that listens on its socket only and then restarts,
# so a socket check can pass just before the real server goes down.
for _ in $(seq 1 60); do
    docker exec "$id-pg" pg_isready -q -h 127.0.0.1 -d home_checker -U app && break
    sleep 1
done
docker exec "$id-pg" pg_isready -q -h 127.0.0.1 -d home_checker -U app || fail "PostgreSQL did not become ready"

env_args=(
    -e "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)"
    -e APP_URL=http://localhost -e TRUSTED_HOSTS=second.example -e 'TRUSTED_PROXIES=*'
    -e DB_CONNECTION=pgsql -e "DB_HOST=$id-pg" -e DB_DATABASE=home_checker -e DB_USERNAME=app -e DB_PASSWORD=secret
    -e "REDIS_HOST=$id-valkey" -e REDIS_CLIENT=phpredis
    -e SESSION_DRIVER=redis -e CACHE_STORE=redis -e QUEUE_CONNECTION=redis
)

echo "== PHP extensions"
docker run --rm "$image" php -r '
    foreach (["bcmath", "intl", "mbstring", "openssl", "pcntl", "pdo_pgsql", "redis", "sockets", "sodium", "zip", "xmlreader", "xmlwriter", "Zend OPcache"] as $extension) {
        if (! extension_loaded($extension)) {
            fwrite(STDERR, "missing PHP extension: $extension\n");
            exit(1);
        }
    }' || fail "a required PHP extension is missing"

echo "== migrate role"
docker run --rm --network "$net" "${env_args[@]}" -e CONTAINER_ROLE=migrate "$image" || fail "the migrate role failed"

echo "== web role"
docker run -d --name "$id-web" --network "$net" "${env_args[@]}" -e CONTAINER_ROLE=web "$image" > /dev/null
for _ in $(seq 1 60); do
    [[ "$(status /up 2> /dev/null || true)" == "200" ]] && break
    sleep 1
done
[[ "$(status /up)" == "200" ]] || fail "/up did not answer 200"
[[ "$(status /login)" == "200" ]] || fail "/login did not answer 200"
[[ "$(status /register)" == "404" ]] || fail "/register must answer 404 (registration is closed)"
[[ "$(status /storage/anything)" == "404" ]] || fail "/storage must answer 404"
[[ "$(status /api/v1/me)" == "401" ]] || fail "/api/v1/me without a token must answer 401"
docker exec "$id-web" curl -sI http://127.0.0.1:8080/login | grep -qi '^x-content-type-options: nosniff' \
    || fail "the security headers are missing"
docker exec "$id-web" curl -sI -H 'X-Forwarded-Proto: https' http://127.0.0.1:8080/login | grep -qi '^strict-transport-security:' \
    || fail "TRUSTED_PROXIES is not honoured: no HSTS behind a proxy that says https"
# The proxy may say which scheme a request had, and nothing else: a forwarded host must not reach a redirect or a mailed link.
docker exec "$id-web" curl -sI -H 'X-Forwarded-Host: evil.example' http://127.0.0.1:8080/dashboard | grep -qi 'evil.example' \
    && fail "an X-Forwarded-Host from a trusted proxy was believed"
# Only the hosts of APP_URL and TRUSTED_HOSTS (and the container's own address) are answered.
[[ "$(docker exec "$id-web" curl -s -o /dev/null -w '%{http_code}' -H 'Host: evil.example' http://127.0.0.1:8080/login)" == "400" ]] \
    || fail "a request for a Host that is in neither APP_URL nor TRUSTED_HOSTS must answer 400"
[[ "$(docker exec "$id-web" curl -s -o /dev/null -w '%{http_code}' -H 'Host: localhost' http://127.0.0.1:8080/login)" == "200" ]] \
    || fail "a request for APP_URL's host must answer 200"
[[ "$(docker exec "$id-web" curl -s -o /dev/null -w '%{http_code}' -H 'Host: second.example:8080' http://127.0.0.1:8080/login)" == "200" ]] \
    || fail "a request for a host in TRUSTED_HOSTS must answer 200"
docker exec "$id-web" /usr/local/bin/healthcheck || fail "the web healthcheck failed"

echo "== queue and scheduler roles"
docker run -d --name "$id-queue" --network "$net" "${env_args[@]}" -e CONTAINER_ROLE=queue "$image" > /dev/null
docker run -d --name "$id-scheduler" --network "$net" "${env_args[@]}" -e CONTAINER_ROLE=scheduler "$image" > /dev/null
sleep 10
for name in "$id-queue" "$id-scheduler"; do
    [[ "$(docker inspect -f '{{.State.Running}}' "$name")" == "true" ]] || fail "$name is not running"
    docker exec "$name" /usr/local/bin/healthcheck || fail "the healthcheck of $name failed"
done

if docker logs "$id-web" "$id-queue" "$id-scheduler" 2>&1 | grep -E 'PHP (Fatal|Parse)|Uncaught|SQLSTATE'; then
    fail "the logs hold a PHP error"
fi

echo "OK: every role came up and the app answers"
