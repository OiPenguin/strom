# Strøm E12b – prosjektdokumentasjon

**Del av Lars Kvisle / Lars Arnesen Termonuklære Industrier**
Dashboard-URL: `https://lak.kvisle.no/strom/`

---

## Maskinoversikt

| Maskin | Rolle | Adresse / tilkobling |
|---|---|---|
| **lars@lars-Swift** | Lokal utviklingsmaskin | — |
| **e12b (Raspberry Pi)** | Lytter på Tibber Pulse HAN-port, kjører tibber_til_portal.py | `ssh lars@192.168.1.11` |
| **kuffokex (server)** | Plesk-webserver, MariaDB, PHP 8.3 | `ssh kuffokex@91.189.182.5` |

**Hjemmappe på server:** `/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/`
**Strom-sti på server:** `~/lak.kvisle.no/strom/` (én sti – både web og CLI, se CageFS-notat)

---

## e12b – filplassering og oppsett

Skriptet og tjenesten kjøres som **systemd user-service** på e12b (192.168.1.11):

| Fil | Sti på e12b |
|---|---|
| Avsenderskript | `~/tibber/tibber_til_portal.py` |
| Python-venv | `~/tibber/venv/bin/python3` |
| Konfig | `~/.config/strom/env` (chmod 600) |
| SSH-nøkkel | `~/.ssh/strom_server` |
| Tilstandsfil | `~/.config/strom/sist_sendt_ts` |
| Servicefil | `~/.config/systemd/user/strom-avsender.service` |
| Pulse-database | `~/tibber/pulse.sqlite` |

Konfig-filen (`~/.config/strom/env`) inneholder:
```
SSH_HOST=kuffokex@91.189.182.5
SSH_KEY=/home/lars/.ssh/strom_server
SSH_SCRIPT=/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/cli_ingest.php
PULSE_DB=/home/lars/tibber/pulse.sqlite
TILSTAND_FIL=/home/lars/.config/strom/sist_sendt_ts
```

### Gjenopprette tjenesten (fra lars-Swift)

```bash
# Oppdater skript og installer servicefil
scp ~/programmering/strom/e12b/tibber_til_portal.py lars@192.168.1.11:~/tibber/tibber_til_portal.py
scp ~/programmering/strom/e12b/strom-avsender.service lars@192.168.1.11:~/.config/systemd/user/strom-avsender.service

# Aktiver linger + start tjenesten på e12b
ssh lars@192.168.1.11 "loginctl enable-linger lars && systemctl --user daemon-reload && systemctl --user enable --now strom-avsender && systemctl --user status strom-avsender --no-pager"
```

Linger må være aktivert (`loginctl enable-linger lars`) for at tjenesten kjører uten aktiv innloggingssesjon.

### Feilsøking på e12b

```bash
journalctl --user -u strom-avsender -f
sqlite3 ~/tibber/pulse.sqlite "SELECT ts, power FROM maling ORDER BY ts DESC LIMIT 5;"
cat ~/.config/strom/sist_sendt_ts
# Nullstill og send all historikk på nytt:
echo 0 > ~/.config/strom/sist_sendt_ts
```

Fullstendig installasjonsveiledning (førstegangoppsett): `e12b/VEILEDNING-E12B.md`

---

## Pipeline

```
Tibber Pulse (HAN/AMS)
  → pulse.sqlite på e12b (192.168.1.11)
  → e12b/tibber_til_portal.py  (SSH-er til server hvert minutt)
  → server: scripts/cli_ingest.php  (CLI-PHP, stdin JSON)
  → MariaDB strom-database (host: localhost:3306, db: strom)
  → scripts/cron_export.php  (CLI-PHP hvert minutt)
  → HTTP POST → api/update_sqlite.php  (web-PHP inne i CageFS)
  → data/strom.sqlite  (SQLite-speil, leses av dashboardet)
```

**Merk:** Web-PHP kan ikke nå MariaDB direkte pga. CageFS MySQL-proxy. SQLite er broen.

---

## Deploy

**Metode:** automatisk ved `git push` til `main` (GitHub og serveren samtidig), se «Utlegging» i rotmappens `CLAUDE.md` (fra 18.12.2026). Kontroller at push skriver `remote: Lagt ut: strom …`.

**GitHub-repo:** https://github.com/OiPenguin/strom (`OiPenguin/strom`, kun `main`-branch)
**Webhook-URL:** `https://lak.kvisle.no/strom/deploy/webhook.php` (inaktiv)

**Filer som IKKE overskrives ved utlegging** (i .gitignore):
- `includes/config.php` – database-credentials og secrets
- `.env` – DEPLOY_SECRET
- `data/*.sqlite`, `data/*.tmp`
- `logs/*.log`

---

## CageFS – viktig å forstå

CloudLinux CageFS isolerer web-PHP i en "jail". Konsekvenser:
- Web-PHP kan **ikke** nå MariaDB direkte (blokkert av CageFS MySQL-proxy)
- Noen filer opprinnelig skrevet av web-PHP (bootstrap) kan ha CageFS-shadow-kopier
- SSH-sti og web-PHP-sti peker på **samme fysiske filplassering** for brukerdata
- Men: filer skrevet av web-PHP (f.eks. `config.php` via bootstrap) kan ha CageFS-synlige versjoner som avviker fra det SSH ser pga. opcache eller shadow

**«CageFS-saken» (30.11.2026)** skyldtes trolig at `lak.kvisle.no` da ble servert fra en annen server (plesk2) enn den SSH gikk til. Fra 17.12.2026 kjører alt på plesk6. `STROM_EXPORT_SECRET` ble byttet 17.12.2026, fordi den gamle verdien lekket via `api/patch_config.php` i git-historikken. Skriptet er slettet. Ny verdi står bare i `includes/config.php` på serveren. Bytt den med SSH ved behov, aldri med et skript i repoet.

**OPcache og multi-prosess:** `opcache_reset()` nullstiller kun gjeldende PHP-worker. For å tvinge oppdatering av en fil: bruk `opcache_invalidate($sti, true)` rett før `require`.

---

## Databaser

### MariaDB (CLI-PHP, e12b-pipeline, cron_export)
```
Host: localhost:3306
Database: strom
Bruker: kuffokex
Passord: se includes/config.php på server
```

### SQLite (web-PHP dashboard)
```
data/strom.sqlite    – speil av MariaDB, oppdateres hvert minutt av cron_export
data/kurstest.sqlite – kurstest-data (uavhengig av strom.sqlite)
```

---

## Cron-jobber

Settes opp i Plesk → Scheduled Tasks med PHP-binær `/opt/plesk/php/8.3/bin/php`.

| Script | Frekvens | Faktisk sti (Plesk-kommando) | Status (14.12.2026) |
|---|---|---|---|
| `cron_export.php` | Hvert minutt | `/var/www/.../strom/scripts/cron_export.php` | Kjører ✅ |
| `cron_pris.php` | Hvert 30. min | `/var/www/.../strom/scripts/cron_pris.php` | Kjører ✅ |
| `cron_temp.php` | Hver time | `/var/www/.../strom/scripts/cron_temp.php` | Kjører ✅ |
| `cron_sjekk.php` | Hvert 5. min | `/var/www/.../strom/scripts/cron_sjekk.php` | Kjører ✅ |
| `cron_nettleie.php` | Daglig | `/var/www/.../strom/scripts/cron_nettleie.php` | Kjører ✅ |

`cron_nettleie.php` henter Elvia-tariff fra fri-nettleie/github (YAML), beregner dag/natt-priser og kapasitetstrinn, og POSTer resultatet til `api/update_nettleie.php` som skriver `data/nettleie_cache.json` inn i CageFS-laget (samme mønster som cron_export → update_sqlite). `includes/nettleie.php` leses av web-PHP og faller tilbake på `config.php`-konstanter om cache mangler.

Full sti-prefix: `/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/`

---

## Konfig-filer (ikke i git)

**`includes/config.php`** – PHP-konstanter for databasetilgang og secrets:
- `STROM_DB_HOST`, `STROM_DB_PORT`, `STROM_DB_NAME`, `STROM_DB_USER`, `STROM_DB_PASS`
- `STROM_INGEST_NOKKEL` – autentiseringstoken for cli_ingest.php
- `STROM_EXPORT_SECRET` – HMAC-secret for cron_export → update_sqlite
- `STROM_VARSLING_EPOST` – epost for varsler (lars@kvisle.no)
- `STROM_LAT` / `STROM_LON` – posisjon for værdata, `STROM_ADRESSE` – vises i API-svaret (valgfri). Skal bare stå i serverens `config.php`, aldri i git
- `TIBBER_TOKEN` – Tibber API-token
- `FUSE_AMP_PER_FASE` – sikringsstørrelse per fase (25 A)

**`.env`** – leses av engangsscript og webhook:
- `DEPLOY_SECRET` – se minnet (`project_strom_credentials.md`)

---

## Engangsscript-mønster

Når web-PHP trenger å skrive til sin CageFS-synlige filsystem (f.eks. patche config.php eller re-seede SQLite):
1. Lag `api/navn.php` med autentisering via `DEPLOY_SECRET` fra `.env`
2. Commit → push (legges ut automatisk)
3. Kall `https://lak.kvisle.no/strom/api/navn.php?key=<DEPLOY_SECRET>`
4. Slett scriptet, commit, push. Da slettes det også på serveren.

**Aldri skriv hemmeligheter (nøkler, passord) i skriptet eller i denne filen.** Repoet er offentlig. Les dem fra `.env` eller `config.php` på serveren.

Gamle engangsscript (`patch_config.php`, `reset_kurs.php`, `chart_debug.php`, `migrate_energy_kr.php`, `opcache_clear.php`, `cli_fix.php`, `chart_test.php`, `_sjekk_*.php`) ble ryddet bort 17.12.2026. Kopier ligger utenfor nettmappen i `~/sikring-17des-feilsokingsskript/` på plesk6.

---

## Kurser (kurstest.sqlite)

**Kilde:** `includes/kurs_config.php` – 21 kurser fra kursfortegnelse (14.04.2024).
Seedes automatisk til `data/kurstest.sqlite` ved første tilgang til `kurs.php`.
For å re-seede etter endringer i `kurs_config.php`: bruk engangsscript-mønsteret over. `reset_kurs.php` ligger i `~/sikring-17des-feilsokingsskript/strom_api_reset_kurs.php` på plesk6 og kan legges tilbake midlertidig.

---

## Viktige lokale filer

- `includes/kurs_config.php` – 21 kurser fra kursfortegnelse (i git)
- `includes/db.php` – kobler til MariaDB (CLI) eller SQLite (web)
- `scripts/cli_ingest.php` – mottar JSON fra tibber_til_portal.py
- `scripts/cron_export.php` – eksporterer MariaDB → SQLite via HTTP
- `api/update_sqlite.php` – web-PHP endpoint som mottar og skriver SQLite
- `e12b/tibber_til_portal.py` – kjøres på e12b (192.168.1.11)
- `_setup/strom.sql` – databaseskjema (kjøres én gang mot MariaDB)

**`data/` er sperret på nettet** fra 18.12.2026 (portalens `.htaccess`). Fram til da kunne `strom_auth.sqlite` og `strom.sqlite` lastes ned av alle.
