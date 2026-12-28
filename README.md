# ZonePilot 0.1.0-alpha — eigenständiges DNS-Panel

Entwicklungsstand: erster Prototyp, **nicht produktionsreif**. PHP 8.6 (native, strict types), MariaDB für Anwendungsmetadaten, Apache, PowerDNS Authoritative API. Keine direkte Verbindung zum PowerDNS-Schema. Die Anwendung benötigt einen bereits installierten PowerDNS Authoritative Primary und optional einen oder mehrere Secondary-Server. Es werden keine Produktionssysteme verändert.

## Lizenz / Herkunft

Projektname vorläufig. Der historische ISPdns-Code, seine Layouts, Marken und Assets werden nicht in dieses Projekt übernommen. Die Lizenz im gefundenen Archiv `ispdns-1.06.tar.gz` (orangebit Software GmbH, D 000-132 / Version 1.0.0, 18.10.2005, insbesondere §5) schränkt die Übernahme unkompilierten Quellcodes ein. Eine Berechtigung für eine Portierung wurde nicht nachgewiesen; daher unabhängige Neuimplementierung. Keine Aussage über die möglicherweise abweichende Lizenz von Version 1.11. Der eigenständig entwickelte ZonePilot-Code steht unter der MIT-Lizenz (siehe [LICENSE](LICENSE)). Historische ISPdns-Dateien sind nicht Bestandteil dieses Projekts und werden nicht unter dieser Lizenz angeboten. PHP, PowerDNS und MariaDB behalten ihre eigenen Lizenzen.

## Architektur

```
Browser ─HTTPS─ Apache/PHP ── REST ── PowerDNS Primary ── DNS ── Internet
                    │                    │
              MariaDB (Panel)            ├── NOTIFY + AXFR/IXFR ── Catalog Secondary
                    │                    │
                    └── HTTPS Feed ── PHP Pull ── REST ── Pull Secondary
                                         Primary ── AXFR/IXFR ──┘
```

MariaDB im Panel: Benutzer, Rollen, Zone/Eigentümer/Zustand, Feed-Token-Hashes, Audit, Login-Rate-Limit. PowerDNS ist die Autorität für Records, SOA, DNSSEC. Der Panel-Datenbankbenutzer erhält **keinen** Zugriff auf das PowerDNS-Schema. DNS-Transfers erfolgen direkt zwischen DNS-Servern, nicht über die GUI. PHP-Pull legt nur Secondary-Zonen an und korrigiert Primaries. Beide Verfahren sind im selben System verfügbar; jede Zone verwendet zunächst genau einen Modus (`none`, `pull`, `catalog`). Mischbetrieb auf derselben Zone und individuell definierte Secondary-Gruppen sind spätere Erweiterungen.

## Fertig angelegt

- Browser-Login, CSRF, vorbereitete SQL-Abfragen, Passwort-Hash, einfache IP-basierte Login-Sperre, Session-Cookie, Rollen Admin/Reseller/Kunde; Reseller sehen eigene Zonen sowie Zonen ihrer direkten Kunden; Anlage von Konten per CLI.
- Zone anlegen (PowerDNS API, SOA/NS über Standardwerte), pro Eigentümer eine Anzahlbegrenzung, Status pending/active/error als Schutz vor unbemerkten Teilfehlern.
- A, AAAA, CNAME, MX, TXT, PTR, SRV, CAA, TLSA, SSHFP, NAPTR, HTTPS, SVCB, DS als vollständige RRsets anzeigen und ersetzen/löschen; stricte IPv4/IPv6-Kontrolle für A/AAAA. SOA/NS absichtlich noch nicht editierbar. Reverse-Zonennamen manuell anlegbar; kein CIDR-Assistent. IDN als Punycode eingeben.
- DNSSEC-Aktivierung für Admins, ohne DS-/Key-Management; vor Nutzung unbedingt Signierung und Kette testen.
- Pro Zone Transfer-ACL und NOTIFY-Ziele aus Konfiguration, Catalog-Zuweisung über API, Pull-Feed mit individuell widerrufbarem Token und SHA-256-Hash.
- Pull-Client: standardmäßig Vorschau, `--apply` legt fehlende Zonen via lokaler PowerDNS-API an und fordert Transfer an; aktualisiert Primaries nur eigener Zonen; fremde Zonen werden niemals übernommen; entfernt fehlende Zonen niemals automatisch.
- Responsive eigene CSS-Oberfläche, keine externen CDN-Abhängigkeiten; deutsche Bedienoberfläche, Fehlermeldungen teilweise Englisch.

## Voraussetzungen

PHP 8.6 mit CLI, Apache-Modul oder FPM, `PDO`, `pdo_mysql`, `curl`, `session` und JSON. MariaDB 11.4 empfohlen. PowerDNS Authoritative ab 5.0 empfohlen (Catalogs existieren ab 4.7; CLI-Kommandos unten sind 5.x). Das PowerDNS-Backend muss Catalog Zones unterstützen, z.B. gmysql. Separate API-Schlüssel, dedizierte Netzverbindung bzw. VPN oder HTTPS, Firewall. DNS-Port 53/TCP **und** UDP entsprechend dem Serverbetrieb verfügbar machen, AXFR nur für autorisierte Gegenstellen; PowerDNS-API-Port 8081 nicht öffentlich öffnen. Die Beispiele verwenden reservierte Dokumentations-IP-Adressen und Domains; ersetzen. Keine Schlüssel in Git.

## 1. PowerDNS vorbereiten (für beide Installationsformen)

Auf dem Primary zur bestehenden `pdns.conf` hinzufügen/anpassen (Passwort und Backend separat konfigurieren):

```ini
primary=yes
api=yes
api-key=REPLACE_SECRET
webserver=yes
webserver-address=127.0.0.1
webserver-allow-from=127.0.0.1,::1
allow-axfr-ips=
```

Bei Remote-API: Bind-Adresse und `webserver-allow-from` gezielt für private App-IP ändern; geschützten TLS-Proxy oder VPN verwenden. Kein unverschlüsseltes API-HTTP über öffentliche Netze. Auf den Secondaries `secondary=yes`, API für den Pull-Client lokal aktivieren, keine unkontrollierte Autoprovisionierung. `ALLOW-AXFR-FROM` ist pro Zone gesetzt; die globale AXFR-Liste bleibt leer. Firewall und Negativtest zusätzlich erforderlich. Die IP-Liste in diesem MVP gilt für alle replizierten Zonen, nicht für individuelle Gruppen. TSIG (besonders bei Catalogs) zusätzlich manuell konfigurieren; TSIG-Verwaltung im Panel folgt. Bei Secondary-API über HTTP nur Loopback verwenden.

### Catalog-Zone (einmalig pro Primary/Secondary)

Auf Primary eine Zonen-Datei anlegen:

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

Auf Catalog-Secondary:

```sh
pdnsutil zone create-secondary catalog.example.net 192.0.2.10
pdnsutil zone set-kind catalog.example.net consumer
pdns_control retrieve catalog.example.net
```

TSIG für den Katalog konfigurieren und Transfers testen, bevor echte Zonen eingeschaltet werden. `PDNS_CATALOG=catalog.example.net.` in der App setzen. Die App fügt beim Anlegen einer Zone des Typs `catalog` die Catalog-Zugehörigkeit hinzu; PowerDNS verwaltet die Consumer-Mitglieder selbst. Löschungen im Katalog können auf dem Consumer Zonen entfernen, daher keine manuellen Katalogänderungen ohne Prüfung. Weitere Informationen in der offiziellen Dokumentation:

- https://doc.powerdns.com/authoritative/catalog.html
- https://doc.powerdns.com/authoritative/http-api/zone.html
- https://doc.powerdns.com/authoritative/domainmetadata.html
- https://doc.powerdns.com/authoritative/tsig.html

## 2a. Docker Compose (Panel + eigene MariaDB)

Ein bestehender oder separat installierter PowerDNS-Primary ist Voraussetzung. Der Compose-Stack enthält absichtlich keinen PowerDNS-Server; dies erlaubt die Nutzung bestehender DNS-Infrastruktur. `PDNS_URL` muss aus dem Container erreichbar sein (nicht `127.0.0.1` des Hosts). Konfiguriere TLS/VPN zur DNS-API. App lauscht nur auf Host-Loopback: TLS-Reverse-Proxy auf Apache/Nginx vor `127.0.0.1:8080` erforderlich, `COOKIE_SECURE=1` beibehalten.

```sh
cp .env.example .env
chmod 600 .env
# .env bearbeiten: starke eindeutige Passwörter, PDNS-Schlüssel, Nameserver
 docker compose up -d --build
 docker compose exec app php bin/manage.php migrate
 read -rsp 'Admin password (min. 14): ' PW; echo
 printf '%s\n' "$PW" | docker compose exec -T app php bin/manage.php user admin@example.net admin 1000
 unset PW
```

Dockerfile verwendet als Ziel das offizielle `php:8.6-apache`-Tag; Verfügbarkeit und Build hier nicht bestätigt. Nur zum isolierten lokalen Test kann `COOKIE_SECURE=0` gesetzt werden. Nicht für produktiven Betrieb.

## 2b. Klassische Installation (Apache + MariaDB)

1. PHP 8.6 und die genannten Extensions aus einer für das Betriebssystem passenden, vertrauenswürdigen Paketquelle installieren. PHP CLI und Apache müssen dieselbe Version verwenden. Apache TLS und entweder mod_php oder einen dedizierten PHP-FPM-Pool aktivieren.
2. Verzeichnis nach `/opt/zonepilot` kopieren. Code root-eigen und für Apache nur lesbar machen. DocumentRoot **ausschließlich** `/opt/zonepilot/public`. `install/apache-classic.conf` anpassen, TLS-Zertifikate bereitstellen, geschützte `/etc/zonepilot/apache-env.conf` aus Beispiel erstellen (Modus 0600, root-eigen), vHost aktivieren. Bei FPM die Variablen in den dedizierten Pool geben und Apache-FPM-Handler konfigurieren. `apachectl configtest` ausführen.
3. In MariaDB eine separate Datenbank und Benutzer anlegen:

```sql
CREATE DATABASE zonepilot CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'zonepilot'@'localhost' IDENTIFIED BY 'REPLACE_STRONG_PASSWORD';
GRANT SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, REFERENCES ON zonepilot.* TO 'zonepilot'@'localhost';
```

4. CLI-Konfiguration (nicht im Webroot) mit `DB_DSN`, `DB_USER`, `DB_PASSWORD` laden/exportieren, z.B. via geschützte Shell-Env-Datei; derselbe Datenbankzugang wie in Apache. Dann:

```sh
cd /opt/zonepilot
php bin/manage.php migrate
read -rsp 'Admin password (min. 14): ' PW; echo
printf '%s\n' "$PW" | php bin/manage.php user admin@example.net admin 1000
unset PW
```

Anschließend nach Möglichkeit für den Laufzeitbenutzer DDL-Rechte entziehen und separate Migrationsberechtigungen benutzen. Keine Standard-Zugangsdaten. DB-Sicherungen und Session-Verzeichnis absichern.

## 3. Pull-Secondary einrichten (optional zusätzlich zu Catalogs)

Im Panel für diesen Secondary einen Feed-Token erstellen (Compose: `docker compose exec app php bin/manage.php node ns2`; klassisch: `php bin/manage.php node ns2`). Den einmalig ausgegebenen Token geheim speichern. Der Feed liefert alle aktiven `pull`-Zonen dieses MVP an jeden aktiven Node. Der Pull-Client benötigt nur PHP CLI mit curl, die lokale API und Zugriff auf den HTTPS-Feed, **keinen** Panel-DB-Zugang.

Auf dem Secondary `src/bootstrap.php`, `src/PowerDns.php`, `src/SecondaryFeed.php`, `bin/secondary-sync.php` in der Projektstruktur installieren. Dienstkonto `zonepilot-sync` ohne Login erstellen. `install/secondary.env.example` nach `/etc/zonepilot/secondary.env` kopieren, Rechte 0600, Node/Token/Primary-IP/Local-PowerDNS-Key setzen. Vor Beginn per geschütztem Env und einem für den Dienst beschreibbaren Lock-Pfad als Dienstkonto ausführen:

```sh
php /opt/zonepilot/bin/secondary-sync.php         # Dry run
php /opt/zonepilot/bin/secondary-sync.php --apply # Änderungen
```

Nach erfolgreichem Test Service und Timer aus `install/` nach `/etc/systemd/system/` kopieren und `systemctl daemon-reload; systemctl enable --now zonepilot-secondary.timer`. Service nutzt `RuntimeDirectory=zonepilot` für den Lock. Feed-Token widerrufen: `php bin/manage.php revoke-node ns2`. Token niemals als URL-Parameter übertragen.

## 4. Funktionstest im isolierten Staging

- Alle PHP-Dateien linten: `find src public bin tests -name '*.php' -exec php -l {} \;`; `php tests/unit.php`.
- Schema installieren, Admin/Reseller/Kunden anlegen. Reseller-ID wird ausgegeben; CLI: `php bin/manage.php user customer@example.net customer 10 RESELLER_ID` (Passwort über stdin). Andere Kunden dürfen weder Zonen lesen noch editieren; Quota und CSRF testen. Keine öffentlichen Registrierungen.
- Testdomain anlegen, A/AAAA/MX/TXT und mehrwertige RRsets ändern; SOA-Serial und tatsächliche DNS-Antworten prüfen. `dig @PRIMARY test.example.net SOA`, `dig @SECONDARY test.example.net A`; autorisierter und unautorisierter AXFR-Test, NOTIFY, Replikationsverzögerung. DNSSEC-RRSIG, DNSKEY, DS und Validierung gesondert testen.
- Catalog-Zone und Pull-Zone anlegen; Pull zweimal ausführen (idempotent), fremde Zone mit gleichem Namen testen (Konflikt), HTTP-401/503 und ungültiges Feed-JSON (keinerlei Änderungen), fehlende Feed-Zone (nur STALE). Catalog- und Pull-Zonen nicht doppelt auf demselben Secondary verwalten.
- PowerDNS-Outage bei Erstellung: Panel-Zone bleibt auf `error`; erst nach manueller Prüfung von PowerDNS-Existenz, Eigentümer-Tag, ACL und Katalog den Status durch den Administrator in der **Panel-Datenbank** korrigieren. Keine ungeprüfte Adoption. DB und DNS-API sind keine verteilte Transaktion. Automatisches Repair/Outbox noch nicht umgesetzt.

## Backlog / Grenzen

Priorität 1 vor Produktion: echte Tests mit PHP 8.6, MariaDB/PowerDNS und Browser; Sicherheitsprüfung, DNSSEC/TSIG-Lifecycle, Session-Timeout/2FA, Backup/Restore, CSRF-/Mandantentests; Ports/Netz/SSL-Abnahme. Fehlerbehandlung und Wiederabgleich zwischen API/Panel, Schutz vor gleichzeitigen Änderungen aus fremden Clients, RRset-Editor mit Versionsprüfung, deaktivierte Records/Kommentare erhalten, Bestätigungen für destruktive Aktionen, sicherer Zone-Löschworkflow. RRset-Ersatz setzt alle übergebenen Werte aktiv; Kommentare/Disabled-Status sind noch nicht pflegbar. Kein automatisches Löschen von Zonen im Pull-Skript, kein Löschen ganzer Zonen in der GUI. Provisionierung per CLI-Konten ist vorläufig.

Priorität 2: Verwaltung von Resellern/Kunden im UI, feinere Rechte und gemeinsame Reseller-Kontingente, mehrere Primary-Server und Secondary-Gruppen (Katalog und Pull auch je Zone je Gruppe), gezielte Feed-Scopes, Transfer-Monitoring, Templates/Bulk-Zone/Bulk-IP, Reverse-DNS-Netzassistent, Import/Export, externe REST-API mit rollenbezogenen API-Keys, DynDNS, vollständige Audit-Ansicht und Aufbewahrung.

## Automatisierte Tests und CI

[![PHP CI](https://github.com/mp21-org/ZonePilot/actions/workflows/php-ci.yml/badge.svg?branch=main)](https://github.com/mp21-org/ZonePilot/actions/workflows/php-ci.yml)

Der Workflow testet jeden Pull Request gegen `main` sowie Pushes auf `main` mit PHP 8.5 und 8.6. Er prüft sämtliche PHP-Dateien syntaktisch und führt die Unit-Tests aus. Ein Fehler lässt den jeweiligen CI-Job fehlschlagen. Keine Produktions-Zugangsdaten oder Datenbank erforderlich.

Lokal:

```sh
git ls-files -z '*.php' | xargs -0 -n 1 php -l
php -d error_reporting=E_ALL tests/unit.php
```

Die Tests decken unter anderem DNS-Namen, Record-Validierung, REST-Payloads, Fehlerantworten sowie die Validierung vollständiger Secondary-Snapshots ab. Die HTTP-Kommunikation wird für Unit-Tests simuliert; Zusätzlich führt ein separater CI-Job Integrationstests in einem isolierten Docker-Netz aus. Die CI ist noch kein vollständiges Sicherheitsaudit.

### Integrationstests

Der Job **MariaDB, PowerDNS and browser integration** startet eine temporäre MariaDB, drei echte PowerDNS-Authoritative-Instanzen (Primary, Pull-Secondary und Catalog-Consumer) mit getrennten SQLite-Backends sowie das PHP-8.6-Apache-Panel. Die Testdatenbank enthält nur synthetische Mandanten, Zonen und Zugangsdaten. Die temporären TLS-Zertifikate und alle Container/Volumes werden nicht für Produktion verwendet.

Getestet werden Schema-Migration, Rollen und Kontingente, RRset-Schreibvorgänge/Audit, Feed-Authentifizierung, Pull-Synchronisation (Vorschau, Anlage und Wiederholung), echte AXFR- und Catalog-Replikation, DNS-Abfragen und Browser-Sicherheitsregressionen (Session-Cookie, CSRF, Mandantentrennung, XSS-Ausgabe, Rate-Limit, Logout).

Lokal mit Docker Compose, OpenSSL, dig, Python und Playwright/Chromium: `bash tests/integration/run.sh`. Das Skript ist ausschließlich für eine frische, isolierte Testumgebung bestimmt. Es entfernt seine Testcontainer und Volumes nach dem Lauf. **Branch protection** wird außerhalb des Git-Repositorys konfiguriert; erforderliche Checks: `PHP 8.5 - lint and unit tests`, `PHP 8.6 - lint and unit tests` und `MariaDB, PowerDNS and browser integration`. Direkte Pushes auf main sollten durch die Pull-Request-Pflicht gesperrt werden.

## Prüfstatus der ursprünglichen Alpha-Lieferung

Quellcode und Installationsvorlagen erstellt; PowerDNS API- und Catalog-Optionen mit offizieller Dokumentation abgeglichen. In der Erstellungsumgebung ist kein PHP, Docker, MariaDB oder PowerDNS installiert; Paketinstallation scheiterte an Berechtigungen. Keine PHP-Lint-/Unit-, Container-, GUI- oder End-to-End-Abnahme ausgeführt. Die Testdatei und Testanleitung sind zur Ausführung im Zielsystem beigelegt. Keine Behauptung vollständiger PHP-8.6- oder PowerDNS-Kompatibilität vor diesen Tests. Nicht öffentlichen Resolvern oder Kunden zur Nutzung bereitstellen, bevor die Abnahme erfolgt ist.
