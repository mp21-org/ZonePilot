#!/bin/sh
set -eu
mkdir -p /run/pdns /tmp/pdns-ci
sqlite3 /tmp/pdns-ci/dns.sqlite3 < /usr/share/pdns-backend-sqlite3/schema/schema.sqlite3.sql
cat > /tmp/pdns-ci/pdns.conf <<EOF
launch=gsqlite3
gsqlite3-database=/tmp/pdns-ci/dns.sqlite3
gsqlite3-dnssec=yes
local-address=0.0.0.0
local-port=53
api=yes
api-key=ci-powerdns-only
webserver=yes
webserver-address=0.0.0.0
webserver-allow-from=172.29.244.0/24,127.0.0.1
webserver-port=8081
${ROLE}=yes
allow-axfr-ips=
allow-notify-from=172.29.244.10
xfr-cycle-interval=2
default-soa-content=ns1.example.test. hostmaster.@ 1 5 5 604800 60
default-ttl=60
socket-dir=/run/pdns
EOF
exec pdns_server --config-dir=/tmp/pdns-ci --daemon=no --guardian=no --disable-syslog=yes
