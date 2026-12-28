#!/usr/bin/env bash
# Exercise the exact staging Compose file with temporary credentials and volumes.
set -Eeuo pipefail
cd "$(dirname "$0")/../.."
umask 077
scratch=$(mktemp -d)
project="zonepilot-staging-smoke-$$"
envfile="$scratch/staging.env"
dc() { docker compose --env-file "$envfile" -p "$project" -f compose.staging.yaml "$@"; }
cleanup() {
  result=$?
  if (( result != 0 )); then dc logs --no-color --tail=80 || true; fi
  # Only this disposable, uniquely named smoke-test stack is removed.
  dc down -v --remove-orphans || true
  rm -rf "$scratch"
  exit "$result"
}
trap cleanup EXIT
mkdir "$scratch/tls"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=localhost' \
  -addext 'subjectAltName=DNS:localhost,DNS:app,IP:127.0.0.1' \
  -keyout "$scratch/tls/server.key" -out "$scratch/tls/server.crt" 2>/dev/null
{
  for key in STAGING_DB_PASSWORD STAGING_DB_ROOT_PASSWORD STAGING_PRIMARY_KEY STAGING_PULL_KEY STAGING_CATALOG_KEY; do
    printf '%s=%s\n' "$key" "$(openssl rand -hex 32)"
  done
  printf 'STAGING_TLS_DIR=%s\n' "$scratch/tls"
  cat <<'EOF'
STAGING_HTTPS_PORT=19444
STAGING_PRIMARY_PORT=15453
STAGING_PULL_PORT=15454
STAGING_CATALOG_PORT=15455
EOF
} > "$envfile"
set -a
# shellcheck source=/dev/null
source "$envfile"
set +a
dc config --quiet
# The database and all API ports must remain unpublished; all published ports are loopback-only.
dc config --format json | python -c '
import json, sys
services = json.load(sys.stdin)["services"]
assert not services["db"].get("ports")
for service in services.values():
    for port in service.get("ports", []):
        assert port["host_ip"] == "127.0.0.1" and int(port["target"]) in (53,443)
for name in ("primary","pull","catalog"):
    assert {p["protocol"] for p in services[name]["ports"]} == {"tcp","udp"}
assert services["app"]["environment"]["COOKIE_SECURE"] == "1"
'
dc up -d --build --wait --wait-timeout 180
dc exec -T app php bin/manage.php migrate
printf '%s\n' "$(openssl rand -hex 24)" | dc exec -T app php bin/manage.php user admin@staging.test admin 100
# Catalog bootstrap must be repeatable without recreating the catalog.
export CATALOG_API_KEY="$STAGING_CATALOG_KEY"
dc exec -T -e CATALOG_API_KEY app php staging/init-catalog.php
dc exec -T -e CATALOG_API_KEY app php staging/init-catalog.php
unset CATALOG_API_KEY

dc exec -T app php -r '
require "src/bootstrap.php"; require "src/Zones.php";
$u=query("SELECT * FROM users WHERE email=?",["admin@staging.test"])->fetch();
foreach (["pull.staging.test"=>"pull","member.staging.test"=>"catalog"] as $zone=>$mode) {
    provision($u,$zone,$mode,(int)$u["id"]);
    changeRecord($u,$zone,"@","A",60,["192.0.2.42"]);
}
'
export FEED_TOKEN
FEED_TOKEN=$(dc exec -T app php bin/manage.php node staging-smoke | sed -n 's/^Save token now: //p')
[[ "$FEED_TOKEN" =~ ^[a-f0-9]{64}$ ]]
export PDNS_KEY="$STAGING_PULL_KEY"
dc exec -T -e PDNS_KEY -e FEED_TOKEN -e FEED_URL=https://localhost/feed.php \
   -e FEED_NODE=staging-smoke -e PRIMARY_IPS=172.30.245.10 -e PDNS_URL=http://pull:8081 \
   app php -d curl.cainfo=/tls/server.crt bin/secondary-sync.php --apply
unset FEED_TOKEN PDNS_KEY

wait_record() {
  local port=$1 zone=$2
  for i in {1..45}; do
    if dig @127.0.0.1 -p "$port" "$zone" A +short +time=1 +tries=1 | grep -Fxq '192.0.2.42'; then
      echo "PASS: $zone on DNS port $port"
      return
    fi
    sleep 2
  done
  echo "Timed out: $zone on DNS port $port" >&2
  return 1
}
wait_record "$STAGING_PRIMARY_PORT" pull.staging.test
wait_record "$STAGING_PULL_PORT" pull.staging.test
wait_record "$STAGING_CATALOG_PORT" member.staging.test
if dig @127.0.0.1 -p "$STAGING_PRIMARY_PORT" pull.staging.test AXFR +time=2 +tries=1 | grep -F '192.0.2.42'; then
  echo 'Unauthorized AXFR unexpectedly succeeded' >&2
  exit 1
fi
# Recreate the containers WITHOUT deleting volumes; DNS and panel data must survive.
dc down
dc up -d --wait --wait-timeout 180
dc exec -T app php -r 'require "src/bootstrap.php"; if ((int)query("SELECT COUNT(*) FROM zones WHERE state=?",["active"])->fetchColumn() !== 2) exit(1);'
wait_record "$STAGING_PRIMARY_PORT" pull.staging.test
wait_record "$STAGING_PULL_PORT" pull.staging.test
wait_record "$STAGING_CATALOG_PORT" member.staging.test
curl --cacert "$scratch/tls/server.crt" -fsS "https://localhost:$STAGING_HTTPS_PORT/" | grep -Fq 'ZonePilot'
echo 'PASS: staging HTTPS, private API, primary/pull/catalog DNS and persistent volumes'
