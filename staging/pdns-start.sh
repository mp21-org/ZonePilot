#!/bin/sh
set -eu

case "${PDNS_ROLE:-}" in
  primary|secondary) ;;
  *) echo 'Invalid or missing PDNS_ROLE' >&2; exit 1 ;;
esac
# Reject whitespace/control characters and config-file injection. Generate keys with openssl rand -hex 32.
case "${PDNS_API_KEY:-}" in
  *[!a-zA-Z0-9._-]*|'') echo 'Invalid or missing PDNS_API_KEY' >&2; exit 1 ;;
esac
if [ "${#PDNS_API_KEY}" -lt 32 ]; then
  echo 'PDNS_API_KEY must contain at least 32 characters' >&2
  exit 1
fi

umask 077
data=/var/lib/pdns-staging
config=/run/pdns-staging
mkdir -p "$data" "$config"
# Create the schema only on a fresh volume; never recreate a live database on restart.
if [ ! -e "$data/dns.sqlite3" ]; then
  temporary=$(mktemp "$data/dns.XXXXXX")
  trap 'rm -f "$temporary"' EXIT HUP INT TERM
  sqlite3 -bail "$temporary" < /usr/share/pdns-backend-sqlite3/schema/schema.sqlite3.sql
  mv "$temporary" "$data/dns.sqlite3"
  trap - EXIT HUP INT TERM
fi
test -s "$data/dns.sqlite3"
chown -R pdns:pdns "$data" "$config"
chmod 0700 "$data" "$config"
chmod 0600 "$data/dns.sqlite3"

cat > "$config/pdns.conf" <<EOF
launch=gsqlite3
gsqlite3-database=$data/dns.sqlite3
gsqlite3-dnssec=yes
local-address=0.0.0.0
local-port=53
api=yes
api-key=$PDNS_API_KEY
webserver=yes
webserver-address=0.0.0.0
webserver-port=8081
webserver-allow-from=127.0.0.1,172.30.245.20
$PDNS_ROLE=yes
allow-axfr-ips=
allow-notify-from=172.30.245.10
xfr-cycle-interval=2
default-soa-content=ns1.staging.test. hostmaster.@ 1 5 5 604800 60
default-ttl=60
socket-dir=$config
setuid=pdns
setgid=pdns
EOF
chown pdns:pdns "$config/pdns.conf"
exec pdns_server --config-dir="$config" --daemon=no --guardian=no --disable-syslog=yes
