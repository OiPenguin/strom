# Strøm – prosjektdokumentasjon

**Del av Lars Kvisle / Lars Arnesen Termonuklære Industrier**
Deploy: GitHub → `https://lak.kvisle.no/strom/` via webhook

## Arkitektur

```
Tibber Pulse → pulse.sqlite på e12b (192.168.1.11)
  → tibber_til_portal.py (SSH til server)
  → cli_ingest.php (leser JSON fra stdin)
  → MariaDB strom-database
```

Web-dashboardet bruker den cage-visible strom/ (opprettet via bootstrap).
Pipelinen bruker SSH-deployed strom/ (eldre kopi, utenfor CageFS).

## Databasetilkobling

| Parameter | Verdi |
|---|---|
| Host | localhost |
| Port | 3306 |
| Database | strom |
| Bruker | se config.php |
| Passord | se `includes/config.php` på serveren (ikke i git) |

Passordet ble endret 28.11.2026 (fjernet `^`-tegn som forstyrret CageFS MySQL-proxy-autentisering).
Faktisk verdi ligger i `includes/config.php` som er ekskludert fra git via `.gitignore`.

Passordet brukes i to steder på serveren:
- `httpdocs/strom/includes/config.php` (cage-visible, web-dashboard)
- `/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/includes/config.php` (SSH-deployed, cli_ingest.php)

## Kjente CageFS-begrensninger

- strom/ ble opprinnelig SSH-deployet etter servermigrasjonen → usynlig for PHP/web
- Bootstrap (`lak.kvisle.no/_setup/strom-bootstrap-offline.php`) skriver filer via PHP → cage-visible
- CageFS MySQL-proxy blokkerer web-PHP-tilkoblinger med `^` i passord
- SSH PHP CLI kobler direkte til MySQL (omgår CageFS-proxyen) → fungerer alltid

## Deploy-nøkler

- DEPLOY_SECRET (siste): se minnet (`project_strom_credentials.md`)
- Webhook-URL: `https://lak.kvisle.no/strom/deploy/webhook.php`
- GitHub-webhook: `github.com/OiPenguin/strom/settings/hooks`

## Bootstrap

Kjøres fra: `https://lak.kvisle.no/_setup/strom-bootstrap-offline.php`
Steg 1: Skriver alle strom-filer
Steg 2: Skriver `config.php` og `.env`

## Cron-jobber (må settes opp i Plesk Task Scheduler)

Se `strom/status.php` for sti og frekvens. Faktisk disk-sti:
`/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/`

## Viktige filer

- `includes/config.php` – genereres av bootstrap, ikke i git
- `.env` – genereres av bootstrap med DEPLOY_SECRET, ikke i git
- `scripts/cli_ingest.php` – SSH-side ingest
- `e12b/tibber_til_portal.py` – kjøres på e12b, SSH-er til server
- `_setup/strom.sql` – databaseskjema (kjøres én gang)
