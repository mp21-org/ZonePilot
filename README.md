# ZonePilot 0.1.0-alpha — Independent DNS management panel

Development status: initial prototype, **not production-ready**. Built with native PHP 8.6 (strict types), MariaDB for application metadata, Apache, and the PowerDNS Authoritative API. There is no direct connection to the PowerDNS database schema. The application requires an existing PowerDNS Authoritative primary server and optionally one or more secondary servers. The automated test environment does not modify production systems.

## Interface screenshots

**Desktop — administrator zone overview**

![ZonePilot desktop zone overview with three synthetic DNS zones](docs/screenshots/zones-desktop.png)

**Mobile — customer zone overview and expanded navigation**

| Zone overview | Navigation |
| --- | --- |
| <img src="docs/screenshots/zones-mobile.png" width="280" alt="ZonePilot mobile zone overview for a customer"> | <img src="docs/screenshots/navigation-mobile.png" width="280" alt="ZonePilot mobile navigation expanded for a customer"> |

These are unmodified Playwright screenshots from [CI run 52372072342](https://github.com/mp21-org/ZonePilot/actions/runs/52372072342) on 28 December 2026, using the German interface and disposable fixtures. The mobile zone table can be scrolled horizontally to reach additional columns.

The existing integration suite captures desktop and mobile views against an isolated MariaDB and PowerDNS stack, using synthetic `example.test` accounts and zones. On a successful GitHub Actions run, download the **zonepilot-ui-screenshots** artifact (available for 14 days). No production data is used. To reproduce locally, use the existing integration-suite instructions below; screenshots are saved to `tests/integration/screenshots/`. Selected, reviewed screenshots are versioned in `docs/screenshots/` so they remain available after the artifact expires.

## License and origins

The project name is provisional. The historical ISPdns source code, layouts, trademarks, and assets are not incorporated into this project. The license in the recovered `ispdns-1.06.tar.gz` archive (orangebit Software GmbH, D 000-132 / version 1.0.0, October 18, 2005, particularly § 5) restricts the reuse of uncompiled source code. Permission to port the original software has not been established, so this is an independent implementation. No claim is made about the potentially different license of version 1.11. The independently developed ZonePilot code is licensed under the MIT License (see [LICENSE](LICENSE)). Historical ISPdns files are not included in this project and are not offered under that license. PHP, PowerDNS, and MariaDB retain their respective licenses.

## Architecture

```
Browser ─HTTPS─ Apache/PHP ── REST ── PowerDNS Primary ── DNS ── Internet
                    │                    │
              MariaDB (Panel)            ├── NOTIFY + AXFR/IXFR ── Catalog Secondary
                    │                    │
                    └── HTTPS Feed ── PHP Pull ── REST ── Pull Secondary
                                         Primary ── AXFR/IXFR ──┘
```

MariaDB stores user accounts, roles, zone ownership and state, feed token hashes, audit entries, and login rate limits for the panel. PowerDNS is the source of truth for DNS records, SOA records, and DNSSEC. The panel's database user has **no** access to the PowerDNS schema. DNS zone transfers take place directly between DNS servers, not through the GUI. The PHP pull client only creates secondary zones and updates their primary server addresses. Both secondary mechanisms are available in the same system; for now, each zone uses exactly one mode (`none`, `pull`, or `catalog`). Supporting both mechanisms for the same zone and individually configured secondary groups is planned for a future release.

## Implemented features

- Browser-based login, CSRF protection, prepared SQL statements, password hashing, basic IP-based login rate limiting, session cookies, and administrator/reseller/customer roles. Resellers can see their own zones and those of their direct customers. Accounts are created through the CLI.
- Zone creation through the PowerDNS API, using default SOA/NS values, with per-owner zone quotas and pending/active/error states to prevent unnoticed partial failures.
- View, replace, and delete complete RRsets of types A, AAAA, CNAME, MX, TXT, PTR, SRV, CAA, TLSA, SSHFP, NAPTR, HTTPS, SVCB, and DS. Strict IPv4/IPv6 validation for A/AAAA records. Editing SOA/NS records is deliberately not yet supported. Reverse zones can be created manually; there is no CIDR wizard. Enter internationalized domain names (IDNs) in Punycode.
- Administrators can enable DNSSEC, but DS record and key management are not yet available. Test signing and the chain of trust before enabling DNSSEC in production.
- Per-zone transfer ACLs and NOTIFY destinations configured from application settings, catalog assignment through the API, and a pull feed protected by individually revocable tokens stored as SHA-256 hashes.
- Pull client: defaults to a dry run. The `--apply` option creates missing zones through the local PowerDNS API and requests a transfer. The client updates primary server addresses only for zones it manages, never adopts unmanaged zones, and never automatically deletes zones missing from the feed.
- Responsive, custom CSS interface without external CDN dependencies. The interface is currently in German, with some error messages in English.

## Requirements

PHP 8.6 with CLI, an Apache module or FPM, and `PDO`, `pdo_mysql`, `curl`, `session`, and JSON support. MariaDB 11.4 is recommended. PowerDNS Authoritative 5.0 or later is recommended (catalog zones are available from 4.7; the CLI commands below use the 5.x syntax). The PowerDNS backend must support catalog zones, such as gmysql. Use separate API keys, a dedicated network, VPN or HTTPS, and appropriate firewall rules. Make DNS port 53 over both TCP **and** UDP available as needed for the server role, permit AXFR only for authorized peers, and do not expose PowerDNS API port 8081 publicly. Replace the documentation-only IP addresses and domain names used in these examples. Do not commit keys to Git.

## 1. Prepare PowerDNS (for both installation methods)

Add or adapt the following settings in the primary server's existing `pdns.conf` (configure the password and backend separately):

```ini
primary=yes
api=yes
api-key=REPLACE_SECRET
webserver=yes
webserver-address=127.0.0.1
webserver-allow-from=127.0.0.1,::1
allow-axfr-ips=
```

For remote API access, adjust the bind address and `webserver-allow-from` specifically for the application's private IP address; use a protected TLS proxy or VPN. Never send unencrypted HTTP API traffic over public networks. On secondary servers, set `secondary=yes` and enable the API locally for the pull client. Do not enable uncontrolled auto-provisioning. `ALLOW-AXFR-FROM` is set per zone; the global AXFR allowlist remains empty. Firewall rules and negative authorization tests are also required. The IP list in this MVP applies to all replicated zones, not individual secondary groups. Configure TSIG manually, especially for catalogs; TSIG management in the panel is planned. Use only a loopback connection when accessing a secondary API over HTTP.

### Catalog zone (one-time setup per primary/secondary)

Create a zone file on the primary:

```zone
$ORIGIN catalog.example.net.
$TTL 3600
@ IN SOA invalid. hostmaster.invalid. 1 3600 600 604800 1800
@ IN NS invalid.
```

```sh
pdnsutil zone load catalog.example.net /path/to/catalog.zone
pdnsutil zone set-kind catalog.example.net producer
pdnsutil metadata set catalog.example.net ALLOW-AXFR-FROM 192.0.2.20
pdnsutil metadata set catalog.example.net ALSO-NOTIFY 192.0.2.20
```

On the catalog secondary:

```sh
pdnsutil zone create-secondary catalog.example.net 192.0.2.10
pdnsutil zone set-kind catalog.example.net consumer
pdns_control retrieve catalog.example.net
```

Configure TSIG for the catalog and test transfers before enabling real zones. Set `PDNS_CATALOG=catalog.example.net.` in the application. When a zone in `catalog` mode is created, the application assigns catalog membership; PowerDNS manages the consumer's member zones itself. Removing members from a catalog may delete zones on the consumer, so do not edit the catalog manually without checking the consequences. See the official documentation for more information:

- https://doc.powerdns.com/authoritative/catalog.html
- https://doc.powerdns.com/authoritative/http-api/zone.html
- https://doc.powerdns.com/authoritative/domainmetadata.html
- https://doc.powerdns.com/authoritative/tsig.html

## 2a. Docker Compose (panel and dedicated MariaDB)

An existing or separately installed PowerDNS primary is required. The application's Compose stack intentionally does not include a PowerDNS server, allowing existing DNS infrastructure to be used. `PDNS_URL` must be reachable from within the container (the host's `127.0.0.1` is not reachable as the container's own loopback address). Configure TLS or a VPN for the DNS API. The application listens only on the host's loopback interface: configure an Apache/Nginx TLS reverse proxy in front of `127.0.0.1:8080` and keep `COOKIE_SECURE=1`.

```sh
cp .env.example .env
chmod 600 .env
# Edit .env: strong unique passwords, PDNS key, nameservers
 docker compose up -d --build
 docker compose exec app php bin/manage.php migrate
 read -rsp 'Admin password (min. 14): ' PW; echo
 printf '%s\n' "$PW" | docker compose exec -T app php bin/manage.php user admin@example.net admin 1000
 unset PW
```

The Dockerfile targets the official `php:8.6-apache` image. The CI integration suite builds and tests this image. Set `COOKIE_SECURE=0` only for isolated local testing, never for production.

## 2b. Traditional installation (Apache and MariaDB)

1. Install PHP 8.6 and the listed extensions from a trusted package source appropriate for your operating system. PHP CLI and Apache must use the same PHP version. Enable Apache TLS and either mod_php or a dedicated PHP-FPM pool.
2. Copy the project directory to `/opt/zonepilot`. The code should be owned by root and read-only for Apache. Set the DocumentRoot **exclusively** to `/opt/zonepilot/public`. Adapt `install/apache-classic.conf`, provide TLS certificates, create a protected `/etc/zonepilot/apache-env.conf` from the example (mode 0600, owned by root), and enable the virtual host. If using FPM, pass the environment variables to the dedicated pool and configure the Apache FPM handler. Run `apachectl configtest`.
3. Create a separate MariaDB database and user:

```sql
CREATE DATABASE zonepilot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'zonepilot'@'localhost' IDENTIFIED BY 'REPLACE_STRONG_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON zonepilot.* TO 'zonepilot'@'localhost';
```

4. Load and export the CLI configuration (`DB_DSN`, `DB_USER`, `DB_PASSWORD`) outside the web root, for example through a protected shell environment file. Use the same database credentials as Apache. Then run:

```sh
cd /opt/zonepilot
php bin/manage.php migrate
read -rsp 'Admin password (min. 14): ' PW; echo
printf '%s\n' "$PW" | php bin/manage.php user admin@example.net admin 1000
unset PW
```

Where possible, revoke DDL privileges from the runtime user after setup and use separate migration credentials. There are no default login credentials. Protect database backups and the session directory.

## 2c. Standalone Docker Compose staging (panel + three PowerDNS servers)

For local or private staging, use the separate [compose.staging.yaml](compose.staging.yaml). It runs ZonePilot on Apache/PHP 8.6, a dedicated MariaDB, and three persistent PowerDNS Authoritative servers (one primary, one pull secondary, one catalog secondary). PowerDNS uses its own SQLite backend in staging, with DNSSEC support; ZonePilot still uses the PowerDNS REST API exclusively. This is a separate Compose project and does **not** require or modify an existing DNS installation.

| Service | Host access (default) |
| --- | --- |
| ZonePilot HTTPS | `https://localhost:18444/` |
| Primary DNS | `127.0.0.1:15353` TCP/UDP |
| Pull secondary DNS | `127.0.0.1:15354` TCP/UDP |
| Catalog secondary DNS | `127.0.0.1:15355` TCP/UDP |
| MariaDB and PowerDNS REST APIs | Container networks only; no published ports |

The staging bindings are loopback-only. For a remote staging machine, use an SSH tunnel (`ssh -L 18444:127.0.0.1:18444 user@staging-host`), not a public port. The staging network reserves `172.30.245.0/24`; if it conflicts with another network, adjust the subnet and all fixed staging IPs in the Compose file, PowerDNS configuration, catalog initializer, smoke test and examples together. The global AXFR allowlist is empty. The REST API allows only the staging app IP and loopback; all three DNS APIs have independent keys. This stack is not intended for public DNS authority or production domains. Use only synthetic `.test` zones.

### Start and initialize

Follow this quick start on a local development machine or a private staging host. Run the commands in Bash from the repository root.

**1. Check prerequisites and obtain ZonePilot.** Install Git, Docker Engine with Compose v2 (including `--wait`), Bash and OpenSSL. Install `dig` for the optional DNS checks below. PHP, Apache, MariaDB and PowerDNS do not need to be installed on the host.

```sh
docker info
docker compose version
git clone https://github.com/mp21-org/ZonePilot.git
cd ZonePilot
```

If you already have a checkout, switch to your staging checkout of `main` and update it instead:

```sh
git switch main
git pull --ff-only
```

**2. Generate local credentials and the HTTPS certificate.**

```sh
bash staging/setup.sh
```

The script generates five independent random secrets in `.env.staging` and a local TLS pair in `staging/tls/`. Existing secrets and certificates are never overwritten. Review `.env.staging` locally if you need to change the default host ports; keep the file private and retain it across restarts.

**3. Start the five services and wait for their health checks.**

```sh
dc() { docker compose --env-file .env.staging -f compose.staging.yaml "$@"; }
dc config --quiet
dc up -d --build --wait
dc ps
```

The `dc` function is only a shortcut for `docker compose --env-file .env.staging -f compose.staging.yaml`; define it again in each new Bash session, or use the full command. All subsequent staging commands use this shortcut to avoid accidentally targeting the regular application Compose project.

**4. Initialize the application database and create the first administrator.**

```sh
dc exec app php bin/manage.php migrate
read -rsp 'Staging admin password (min. 14): ' PW; echo
printf '%s\n' "$PW" | dc exec -T app php bin/manage.php user admin@staging.test admin 100
unset PW
```

Migration should report `Schema ready.` and successful account creation should report `Created user #...`. Create the administrator only once; the initial account has a zone limit of 100. Do not rerun account creation on every restart.

**5. Sign in to ZonePilot.** Open [https://localhost:18444/](https://localhost:18444/) and log in as `admin@staging.test` with the password you just chose. The locally generated certificate is self-signed, valid for 90 days and includes localhost, app and 127.0.0.1. Trust the certificate explicitly in your local test environment (or replace it with a certificate valid for the staging address); do not disable certificate validation or turn off secure cookies. The TLS pair and secrets are excluded from Git and Docker build contexts. Docker administrators can inspect container environment variables, so restrict Docker access. No default administrator password is provided. If you prefer a manual setup, copy `.env.staging.example` and set a distinct strong value for every secret; create the TLS pair before starting.

### Enable the catalog and pull secondaries

Initialize the catalog once (safe to repeat for the expected Producer/Consumer; refuses conflicts). The initializer explicitly creates the producer with an initial SOA serial of 1 because [PowerDNS catalog member updates use epoch serials](https://doc.powerdns.com/authoritative/catalog.html):
```sh
# Load only your trusted, locally generated .env.staging (not an untrusted shell file).
set -a; source .env.staging; set +a
CATALOG_API_KEY="$STAGING_CATALOG_KEY" dc exec -T -e CATALOG_API_KEY app php staging/init-catalog.php
```

Create zones in the GUI choosing `catalog` or `pull`. PowerDNS automatically manages catalog members after the catalog has been initialized. To simulate the pull client's manual run from inside the isolated staging network, create a node once and save the token:
```sh
dc exec app php bin/manage.php node staging-pull
read -rsp 'Feed token: ' FEED_TOKEN; echo; export FEED_TOKEN
export PDNS_KEY="$STAGING_PULL_KEY"
sync_pull() {
  dc exec -T -e PDNS_KEY -e FEED_TOKEN -e FEED_NODE=staging-pull \
    -e FEED_URL=https://localhost/feed.php -e PRIMARY_IPS=172.30.245.10 \
    -e PDNS_URL=http://pull:8081 app php -d curl.cainfo=/tls/server.crt bin/secondary-sync.php "$@"
}
sync_pull          # dry run
sync_pull --apply  # explicit provisioning
unset FEED_TOKEN PDNS_KEY
unset STAGING_DB_PASSWORD STAGING_DB_ROOT_PASSWORD STAGING_PRIMARY_KEY STAGING_PULL_KEY STAGING_CATALOG_KEY
```

Unlike production, the pull command is run manually from the app container to the pull server's private API; there is no automatic timer in this staging stack. The PowerDNS catalog mechanism is automatic. This setup uses private, unauthenticated DNS transfers with IP ACLs; configure TSIG and the other production security requirements separately.

### Check, stop and retain data

For an end-to-end manual check, initialize the catalog as above, create `pull.staging.test` in pull mode and `member.staging.test` in catalog mode, and add an apex (`@`) A record with the synthetic address `192.0.2.42` to each. Run `sync_pull --apply` after creating the pull zone. Allow time for NOTIFY and zone transfers, then check the default ports:

```sh
dc ps
curl --cacert staging/tls/server.crt -fsS https://localhost:18444/ -o /dev/null
dig @127.0.0.1 -p 15353 pull.staging.test A +short
dig @127.0.0.1 -p 15353 member.staging.test A +short
dig @127.0.0.1 -p 15354 pull.staging.test A +short
dig @127.0.0.1 -p 15355 member.staging.test A +short
```

Each DNS query should return `192.0.2.42`. If a service is not healthy or a transfer does not arrive, inspect the appropriate container logs with `dc logs --tail=100 app db primary pull catalog`. If you changed the host ports in `.env.staging`, update the URLs and DNS queries accordingly.

To stop, resume or rebuild the staging environment (without erasing the data):

```sh
dc down                  # preserves the four named volumes
dc up -d --wait          # reuses them
# After updating the repository, rebuild the application image and run migrations:
dc up -d --build --wait
dc exec app php bin/manage.php migrate
```

Do not use `down -v` unless you intentionally want to permanently erase all staging panel and DNS data. Back up or export the staging volumes before reset. Production Compose and the isolated integration stack remain independent. GitHub CI also boots this exact file using disposable credentials, validates private port bindings, tests real primary/pull/catalog transfers and recreates containers while verifying retained database and DNS data. It removes only its uniquely named smoke-test project and temporary volumes.

## 3. Set up a pull secondary (optional, in addition to catalogs)

Create a feed token for this secondary using the panel's CLI (Compose: `docker compose exec app php bin/manage.php node ns2`; traditional installation: `php bin/manage.php node ns2`). Store the token securely; it is displayed only once. In this MVP, the feed returns all active `pull` zones to each active node. The pull client requires only PHP CLI with curl, the local API, and access to the HTTPS feed. It requires **no** access to the panel database.

On the secondary, install `src/bootstrap.php`, `src/PowerDns.php`, `src/SecondaryFeed.php`, and `bin/secondary-sync.php`, preserving the directory structure. Create a service account named `zonepilot-sync` without interactive login. Copy `install/secondary.env.example` to `/etc/zonepilot/secondary.env`, set permissions to 0600, and configure the node name, token, primary IP address, and local PowerDNS API key. Before enabling the service, run the following as the service account, using a protected environment and a lock path writable by that account:

```sh
php /opt/zonepilot/bin/secondary-sync.php         # Dry run
php /opt/zonepilot/bin/secondary-sync.php --apply # Apply changes
```

Once testing succeeds, copy the service and timer files from `install/` to `/etc/systemd/system/` and run `systemctl daemon-reload; systemctl enable --now zonepilot-secondary.timer`. The service uses `RuntimeDirectory=zonepilot` for the lock file. Revoke a feed token with `php bin/manage.php revoke-node ns2`. Never transmit tokens as URL parameters.

## 4. Functional testing in an isolated staging environment

- Lint all PHP files: `find src public bin tests -name '*.php' -exec php -l {} \;`; run PHPUnit as described in [Automated tests and CI](#automated-tests-and-ci).
- Install the schema and create administrator, reseller, and customer accounts. The reseller's ID is displayed when created. CLI: `php bin/manage.php user customer@example.net customer 10 RESELLER_ID` (password via stdin). Other customers must not be able to read or edit each other's zones. Test quotas and CSRF protection. Public registration is not supported.
- Create a test domain, change A/AAAA/MX/TXT and multi-value RRsets, and verify the SOA serial and actual DNS responses. Use `dig @PRIMARY test.example.net SOA` and `dig @SECONDARY test.example.net A`. Test authorized and unauthorized AXFR, NOTIFY, and replication delays. Test DNSSEC RRSIG, DNSKEY, DS, and validation separately.
- Create a catalog zone and a pull zone. Run the pull client twice to check idempotency. Test an unmanaged zone with the same name (conflict), HTTP 401/503 responses and invalid feed JSON (no changes), and a zone missing from the feed (only STALE). Do not manage the same zone through both catalog and pull mechanisms on the same secondary.
- Simulate a PowerDNS outage during zone creation: the panel's zone remains in the `error` state. An administrator should correct the status in the **panel database** only after manually verifying that the zone exists in PowerDNS, its ownership tag, ACL, and catalog membership. Never adopt a zone without verification. The database and DNS API do not share a distributed transaction. Automated repair or an outbox pattern has not yet been implemented.

## Frontend assets

ZonePilot serves Bootstrap 5 and Bootstrap Icons locally, under `public/assets/vendor/`. No CDN, npm, Node.js or frontend build step is required on a production server; the files are checked into Git and are included automatically by the existing Docker and classic Apache deployments. The document root remains `public/` and the existing Content Security Policy is unchanged. The Bootstrap CSS loads before ZonePilot's own stylesheet; the shared native PHP views live in `src/views/`.

| Asset | Version | Source | License |
| --- | --- | --- | --- |
| Bootstrap (CSS and bundled JS) | 5.3.9 | [Official v5.3.9 release](https://github.com/twbs/bootstrap/releases/tag/v5.3.9) | MIT |
| Popper (included in Bootstrap's JS bundle) | 2.11.8 | [Official npm package](https://www.npmjs.com/package/@popperjs/core/v/2.11.8) | MIT |
| Bootstrap Icons (CSS, WOFF2 and WOFF) | 1.13.2 | [Official v1.13.2 release](https://github.com/twbs/icons/releases/tag/v1.13.2) | MIT |

Upstream license notices are retained next to their respective distribution files, including Popper's notice. These components remain under their respective upstream copyright notices; ZonePilot's own MIT license is unchanged. The minified distribution files are unmodified. Source maps are intentionally not shipped; use the corresponding upstream release for debugging.

### Updating frontend dependencies

1. Review upstream releases, security advisories and license changes. Select and pin exact versions; do not use floating version ranges or CDN URLs.
2. On a development workstation, obtain the release distributions from the official tagged repositories (or exact-version npm packages with their published integrity verified). From Bootstrap, copy `dist/css/bootstrap.min.css`, `dist/js/bootstrap.bundle.min.js` and `LICENSE` into a new version directory, preserving the `css/` and `js/` subdirectories. Check the tagged upstream lockfile for the bundled Popper version and include its original `LICENSE.md` as `POPPER-LICENSE.md`.
3. From Bootstrap Icons, copy `font/bootstrap-icons.min.css`, both files in `font/fonts/` (`.woff2` and `.woff`), and the upstream `LICENSE` into a new version directory, preserving relative font paths. Verify the copied files against upstream. Do not edit the minified files.
4. Update versioned URLs in `src/views/layout.php`, the integration test in `tests/integration/browser.py` and the table above in the same PR. Remove obsolete version directories when no longer referenced.
5. Run the existing PHPUnit and isolated MariaDB/PowerDNS/browser integration suite. The browser test blocks all external network requests, checks the local CSS, JS and font loads and keeps the existing authentication, tenant isolation and escaped DNS text checks.

## Roadmap

See [ROADMAP.md](ROADMAP.md) for the planned release sequence and [the 0.2.0-alpha milestone](https://github.com/mp21-org/ZonePilot/milestone/1) for the current GUI work. The roadmap supplements the production prerequisites and limitations below.

## Backlog and limitations

Priority 1 before production: extend the existing PHP 8.6, MariaDB/PowerDNS, and browser tests with staging validation; a full security review; DNSSEC/TSIG lifecycle management; session timeouts and 2FA; backup/restore; broader CSRF and tenant-isolation testing; and verification of ports, networking, and TLS. Improve error handling and reconciliation between the API and the panel, protect against simultaneous edits by external clients, implement a version-aware RRset editor, preserve disabled records and comments, confirm destructive operations, and provide a safe zone deletion workflow. RRset replacement enables all submitted records; managing comments and disabled states is not yet supported. The pull script does not automatically delete zones, and the GUI does not yet support deleting entire zones. CLI-based account provisioning is provisional.

Priority 2: reseller/customer management in the UI, granular permissions and shared reseller quotas, multiple primary servers and secondary groups (catalog and pull modes per zone and group), targeted feed scopes, transfer monitoring, zone templates, bulk zone and bulk IP operations, a reverse DNS network wizard, import/export, an external REST API with role-scoped API keys, DynDNS, a full audit log viewer, and audit retention.

## Automated tests and CI

[![PHP CI](https://github.com/mp21-org/ZonePilot/actions/workflows/php-ci.yml/badge.svg?branch=main)](https://github.com/mp21-org/ZonePilot/actions/workflows/php-ci.yml)

The workflow tests every pull request targeting `main` and every push to `main` with PHP 8.5 and 8.6. It performs syntax checks on every PHP file and runs the PHPUnit unit tests on Ubuntu 26.04 LTS. A failure causes the corresponding CI job to fail. The unit tests require neither production credentials nor a database.

Run locally using PHP 8.5 or 8.6 with the PHPUnit 13.5.0 [standalone PHAR](https://phar.phpunit.de/phpunit-13.5.0.phar) installed as `phpunit` on your PATH (or replace `phpunit` with `php /path/to/phpunit.phar`). PHPUnit is a development-only tool; it is not required for production or included in the application image. See the [PHPUnit installation documentation](https://docs.phpunit.de/en/13.5/installation.html) for required extensions and PHAR verification.

```sh
git ls-files -z '*.php' | xargs -0 -n 1 php -l
phpunit --testdox
```

The `phpunit.xml` configuration discovers only unit tests. The tests cover DNS name handling, record validation, REST payloads, error responses, and validation of complete secondary feed snapshots, among other cases. HTTP communication is simulated in the unit tests. A separate CI job also runs integration tests in an isolated Docker network. CI is not a substitute for a full security audit.

### Integration tests

The **MariaDB, PowerDNS and browser integration** job starts a temporary MariaDB instance, three real PowerDNS Authoritative instances (primary, pull secondary, and catalog consumer) with separate SQLite backends, and the PHP 8.6 Apache panel. The test database contains only synthetic tenants, zones, and credentials. The temporary TLS certificates, containers, and volumes are for testing only and must not be used in production.

The PHPUnit database/API scenario runs in a test-only Docker build target that adds the required `mbstring` extension to the application image. The default production build remains unchanged. Shell-based DNS and feed checks and the Playwright browser tests remain separate end-to-end checks. The suite covers schema migration, roles and quotas, RRset writes and auditing, feed authentication, pull synchronization (dry run, creation, and repeat execution), real AXFR and catalog replication, DNS queries, and browser security regressions (session cookie flags, CSRF, tenant isolation, XSS output escaping, rate limiting, and logout).

To run locally, install Docker Compose, OpenSSL, dig, Python, Playwright/Chromium, and the standalone PHPUnit PHAR, then execute `bash tests/integration/run.sh`. If PHPUnit is not on your PATH, set `PHPUNIT_PHAR=/absolute/path/to/phpunit.phar` before running the script. This script is intended exclusively for a fresh, isolated test environment. It removes its test containers and volumes after the run. **Branch protection** is configured outside the Git repository. The required checks are `PHP 8.5 - lint and unit tests`, `PHP 8.6 - lint and unit tests`, and `MariaDB, PowerDNS and browser integration`. Pull requests are required for changes to `main`, and direct pushes are blocked.

## Testing status

The original alpha delivery included source code and installation templates, with PowerDNS API and catalog options checked against the official documentation. The initial development environment lacked PHP, Docker, MariaDB, and PowerDNS, and package installation was blocked by permissions; runtime and end-to-end testing had therefore not been completed at that time.

Subsequent GitHub Actions runs have successfully completed PHP linting and unit tests on PHP 8.5 and 8.6, and the real MariaDB, PowerDNS, and Chromium integration suite. These results validate the tested scenarios, not complete compatibility with every deployment. In particular, the CI PowerDNS instances use SQLite backends rather than the production gmysql backend. Complete staging validation and a security review before exposing the application to customers or public networks.
