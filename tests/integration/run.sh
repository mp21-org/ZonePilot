#!/usr/bin/env bash
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
# Use an actual standalone PHPUnit PHAR; do not install test dependencies in the production image.
phpunit_phar=${PHPUNIT_PHAR:-$(command -v phpunit || true)}
if [[ -z "$phpunit_phar" || ! -f "$phpunit_phar" ]]; then
  echo 'Set PHPUNIT_PHAR to the PHPUnit 13.5 PHAR or install it as phpunit on PATH.' >&2
  exit 1
fi
phpunit_phar=$(realpath "$phpunit_phar")
export COMPOSE_PROJECT_NAME=zonepilot-ci
dc() { docker compose -f tests/integration/compose.yaml "$@"; }
cleanup() {
  result=$?
  if (( result != 0 )); then dc logs --no-color --tail=100 || true; fi
  dc down -v --remove-orphans || true
  exit "$result"
}
trap cleanup EXIT
mkdir -p tests/integration/tls
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost,DNS:app,IP:127.0.0.1' \
  -keyout tests/integration/tls/server.key -out tests/integration/tls/server.crt 2>/dev/null
dc up -d --build
for service in primary pull catalog; do
  for i in {1..45}; do
    if dc exec -T "$service" curl -fsS -H 'X-API-Key: ci-powerdns-only' http://127.0.0.1:8081/api/v1/servers/localhost/zones >/dev/null 2>&1; then break; fi
    sleep 2
  done
  dc exec -T "$service" curl -fsS -H 'X-API-Key: ci-powerdns-only' http://127.0.0.1:8081/api/v1/servers/localhost/zones >/dev/null
done
dc exec -T app php bin/manage.php migrate
dc exec -T app php bin/manage.php migrate
dc cp "$phpunit_phar" app:/tmp/zonepilot-phpunit.phar
dc exec -T app php /tmp/zonepilot-phpunit.phar --no-configuration --do-not-record-test-run-history --fail-on-all-issues --testdox tests/integration/DatabaseTest.php

# Feed service over actual HTTPS: trust only the generated certificate.
token=$(printf 'a%.0s' {1..64})
feed_url=https://localhost:18443/feed.php
cert=tests/integration/tls/server.crt
test "$(curl --cacert "$cert" -s -o /dev/null -w '%{http_code}' "$feed_url")" = 401
curl --cacert "$cert" -fsS -H "Authorization: Bearer $token" "$feed_url" | python -c \
  'import json,sys; j=json.load(sys.stdin); assert j["complete"] is True and j["zones"]==["pull.example.test."]'
echo "PASS: authenticated feed and anonymous rejection"
sync() {
  dc exec -T -e FEED_URL=https://localhost/feed.php -e FEED_NODE=ci-node -e FEED_TOKEN="$token" \
    -e PRIMARY_IPS=172.29.244.10 -e PDNS_URL=http://pull:8081 app \
    php -d curl.cainfo=/tls/server.crt bin/secondary-sync.php "$@"
}
sync | tee /tmp/zonepilot-plan
grep -F 'PLAN CREATE pull.example.test.' /tmp/zonepilot-plan
sync --apply | tee /tmp/zonepilot-apply
grep -F 'CREATE pull.example.test.' /tmp/zonepilot-apply
grep -F 'STALE stale.example.test.' /tmp/zonepilot-apply
sync --apply | tee /tmp/zonepilot-repeat
if grep -E '^CREATE |^UPDATE ' /tmp/zonepilot-repeat; then exit 1; fi
dc exec -T pull curl -fsS -H 'X-API-Key: ci-powerdns-only' http://127.0.0.1:8081/api/v1/servers/localhost/zones/stale.example.test. >/dev/null
echo "PASS: pull dry run, apply, idempotency and stale preservation"

# Actual DNS queries and transfers from two distinct PowerDNS servers.
wait_record() {
  local port=$1 zone=$2 type=$3 value=$4
  for i in {1..60}; do
    if dig @127.0.0.1 -p "$port" "$zone" "$type" +short +time=1 +tries=1 | grep -Fx "$value"; then
      echo "PASS: DNS $zone $type via $port"; return
    fi
    sleep 2
  done
  echo "Timed out: $zone $type via $port" >&2
  return 1
}
wait_record 15310 pull.example.test A 192.0.2.10
wait_record 15311 pull.example.test A 192.0.2.10
wait_record 15311 pull.example.test AAAA 2001:db8::10
# Force initial catalog retrieval once; subsequent member provisioning belongs to PowerDNS.
dc exec -T catalog pdns_control --config-dir=/tmp/pdns-ci retrieve catalog.example.test || true
wait_record 15312 member.example.test A 192.0.2.12
dc exec -T pull dig @172.29.244.10 pull.example.test AXFR +time=2 +tries=1 | grep -F '192.0.2.10'
if dig @127.0.0.1 -p 15310 pull.example.test AXFR +time=2 +tries=1 | grep -F '192.0.2.10'; then
  echo 'Unauthorized AXFR unexpectedly succeeded' >&2; exit 1
fi
echo "PASS: authorized and unauthorized AXFR"

# Browser tests also change an RRset; confirm it propagates from primary to pull.
python tests/integration/browser.py
wait_record 15311 pull.example.test A 192.0.2.99
echo "Integration suite passed."
