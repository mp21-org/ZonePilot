#!/usr/bin/env bash
# Generate local staging credentials and a self-signed localhost certificate once.
set -Eeuo pipefail
cd "$(dirname "$0")/.."
umask 077
if [[ ! -e .env.staging ]]; then
  (
    set -o noclobber
    {
      for key in STAGING_DB_PASSWORD STAGING_DB_ROOT_PASSWORD STAGING_PRIMARY_KEY STAGING_PULL_KEY STAGING_CATALOG_KEY; do
        printf '%s=%s\n' "$key" "$(openssl rand -hex 32)"
      done
      cat <<'EOF'
STAGING_HTTPS_PORT=18444
STAGING_PRIMARY_PORT=15353
STAGING_PULL_PORT=15354
STAGING_CATALOG_PORT=15355
EOF
    } > .env.staging
  )
  echo 'Created .env.staging (mode 0600).'
else
  echo 'Keeping existing .env.staging; check its values and permissions.'
fi
mkdir -p staging/tls
if [[ -e staging/tls/server.crt || -e staging/tls/server.key ]]; then
  [[ -s staging/tls/server.crt && -s staging/tls/server.key ]] || { echo 'Incomplete existing TLS pair; repair manually.' >&2; exit 1; }
  echo 'Keeping existing TLS certificate and private key.'
else
  openssl req -x509 -newkey rsa:2048 -nodes -days 90 -subj '/CN=localhost' \
    -addext 'subjectAltName=DNS:localhost,DNS:app,IP:127.0.0.1' \
    -keyout staging/tls/server.key -out staging/tls/server.crt
  chmod 600 staging/tls/server.key
  chmod 644 staging/tls/server.crt
  echo 'Created local TLS pair (valid for 90 days).'
fi
