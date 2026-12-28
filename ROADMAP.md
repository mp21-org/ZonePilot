# ZonePilot roadmap

ZonePilot is an independent, MIT-licensed DNS management panel. This roadmap is a proposed sequence of releases, not a calendar or a promise of production readiness. GitHub milestones and issues track actual progress.

## Technical principles

- Keep application code in native PHP 8.6, without Laravel or another application framework. Use straightforward, reusable PHP classes, functions and templates.
- Use Bootstrap 5 and Bootstrap Icons for the GUI, with locally hosted, version-pinned assets and appropriate upstream license notices. No external CDN or Node.js runtime is required in production.
- Maintain Apache and MariaDB support, classic and Docker installation, and PowerDNS Authoritative API access. Never write directly to the PowerDNS database schema.
- Support both pull-based secondary provisioning and PowerDNS catalog zones. DNS transfer remains between DNS servers.
- Preserve role-based tenant isolation, least privilege, secure defaults, and strict input/output handling.
- Keep PHP 8.5/8.6 CI on Ubuntu 26.04, PHPUnit, isolated MariaDB/PowerDNS tests and Playwright. Changes are developed through pull requests with the existing required checks.
- Review licensing before incorporating third-party assets or code. Do not reuse the historical proprietary ISPdns implementation.

## Release plan

| Version | Focus | Status |
| --- | --- | --- |
| 0.1.0-alpha | Native PHP foundation, PowerDNS API integration, pull/catalog secondary support, CI and PHPUnit | Prototype foundation |
| 0.2.0-alpha | Bootstrap GUI, dashboard, zone and user management | [Current milestone](https://github.com/mp21-org/ZonePilot/milestone/1) |
| 0.3.0-alpha | Multiple primary servers, individually configured secondary groups, combined replication modes, targeted feed scopes and transfer monitoring | Planned |
| 0.4.0-alpha | DNSSEC and TSIG lifecycle management, including DNSSEC key/DS management and secure transfer authentication | Planned |
| 0.5.0-alpha | Zone templates, import/export, reverse-DNS wizard | Planned |
| 0.6.0-alpha | Role-scoped REST API, DynDNS and bulk operations | Planned |
| 0.9.0-beta | Security review, 2FA, session timeouts, backup/restore, monitoring, audit retention, reconciliation and broader staging tests | Planned |
| 1.0.0 | First production-ready release after all production prerequisites and security gates have been met | Planned |

Version numbers and scope may be adjusted as implementation and testing reveal dependencies. Security problems are addressed when discovered rather than deferred to a particular release. All alpha releases are development prototypes, not production deployments.

## 0.2.0-alpha: Modern GUI

The goal is a responsive, accessible, modern ZonePilot interface built on the existing native PHP architecture, with no change to the authoritative DNS storage model.

| Order | Work item | Tracking issue |
| --- | --- | --- |
| 1 | Bootstrap 5 and Bootstrap Icons, locally hosted | [#6](https://github.com/mp21-org/ZonePilot/issues/6) |
| 2 | Shared native PHP layouts, navigation and view components | [#7](https://github.com/mp21-org/ZonePilot/issues/7) |
| 3 | English and German localization foundation | [#11](https://github.com/mp21-org/ZonePilot/issues/11) |
| 4 | Modern login and authentication views | [#9](https://github.com/mp21-org/ZonePilot/issues/9) |
| 5 | Light, dark and system themes | [#10](https://github.com/mp21-org/ZonePilot/issues/10) |
| 6 | Role-aware dashboard | [#8](https://github.com/mp21-org/ZonePilot/issues/8) |
| 7 | Zone search, filters, sorting and pagination | [#12](https://github.com/mp21-org/ZonePilot/issues/12) |
| 8 | DNS RRset editor | [#13](https://github.com/mp21-org/ZonePilot/issues/13) |
| 9 | Administrator/reseller/customer account management | [#14](https://github.com/mp21-org/ZonePilot/issues/14) |
| 10 | Role-scoped audit log viewer | [#15](https://github.com/mp21-org/ZonePilot/issues/15) |
| Throughout | Expanded PHPUnit and Playwright tests | [#16](https://github.com/mp21-org/ZonePilot/issues/16) |

This order is a recommendation, not a dependency lock. Localization and testing should be introduced early to avoid retrofitting them.

### Release acceptance criteria

- All milestone issues are complete or explicitly re-scoped by the maintainers.
- The GUI works on desktop and mobile, supports English and German, and supports light/dark color modes.
- All existing DNS operations, authorization boundaries, login/session protections and secondary replication checks remain functional.
- Sensitive credentials are never rendered in the browser or exposed in audit logs.
- All required CI checks pass, and new functionality has appropriate unit and integration test coverage.
- README and both installation methods remain current; third-party license notices are preserved.
- Any known security or deployment limitations are documented. Passing CI does not replace a production security review.

## Tracking

- [Current milestone: 0.2.0-alpha](https://github.com/mp21-org/ZonePilot/milestone/1)
- [Open issues](https://github.com/mp21-org/ZonePilot/issues)
- [Pull requests](https://github.com/mp21-org/ZonePilot/pulls)

Future milestones and their implementation issues will be opened when their scope is agreed. No fixed release dates are assigned.
