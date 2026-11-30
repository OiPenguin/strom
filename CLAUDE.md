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

**Metode:** SSH + git (GitHub webhook er satt opp men har aldri kjørt).

Første gangs deploy til server:
```bash
# Fra lokal maskin (lars@lars-Swift):
ssh kuffokex@91.189.182.5 "cd ~/lak.kvisle.no/strom && git init && git remote add origin https://github.com/OiPenguin/strom.git && git fetch --depth=1 origin main && git checkout origin/main -- ."
```

Oppdatering etter nye commits:
```bash
# Fra lokal maskin:
git push origin main
ssh kuffokex@91.189.182.5 "cd ~/lak.kvisle.no/strom && git fetch origin main -q && git checkout origin/main -- ."
```

**GitHub-repo:** https://github.com/OiPenguin/strom (`OiPenguin/strom`, kun `main`-branch)
**Webhook-URL:** `https://lak.kvisle.no/strom/deploy/webhook.php` (inaktiv)

**Filer som IKKE overskrives av git checkout** (i .gitignore):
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

**Kjent CageFS-sak (løst 30.11.2026):** `includes/config.php` hadde ikke `STROM_EXPORT_SECRET` for web-PHP pga. opcache/shadow-mismatch. Løst med `api/patch_config.php` (engangsscript).
**Fremtidig re-bootstrap:** Kjør `api/patch_config.php` på nytt om `STROM_EXPORT_SECRET` mangler igjen (se DEPLOY_SECRET i `.env`).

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

| Script | Frekvens | Faktisk sti (Plesk-kommando) | Status (30.11.2026) |
|---|---|---|---|
| `cron_export.php` | Hvert minutt | `/var/www/.../strom/scripts/cron_export.php` | Kjører ✅ |
| `cron_pris.php` | Hvert 30. min | `/var/www/.../strom/scripts/cron_pris.php` | Kjører ✅ |
| `cron_temp.php` | Hver time | `/var/www/.../strom/scripts/cron_temp.php` | Kjører ✅ |
| `cron_sjekk.php` | Hvert 5. min | `/var/www/.../strom/scripts/cron_sjekk.php` | Kjører ✅ |

Full sti-prefix: `/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/`

---

## Konfig-filer (ikke i git)

**`includes/config.php`** – PHP-konstanter for databasetilgang og secrets:
- `STROM_DB_HOST`, `STROM_DB_PORT`, `STROM_DB_NAME`, `STROM_DB_USER`, `STROM_DB_PASS`
- `STROM_INGEST_NOKKEL` – autentiseringstoken for cli_ingest.php
- `STROM_EXPORT_SECRET` – HMAC-secret for cron_export → update_sqlite
- `STROM_VARSLING_EPOST` – epost for varsler (lars@kvisle.no)
- `STROM_LAT` / `STROM_LON` – 59.93 / 10.96
- `TIBBER_TOKEN` – Tibber API-token
- `FUSE_AMP_PER_FASE` – sikringsstørrelse per fase (25 A)

**`.env`** – leses av `api/patch_config.php` og webhook:
- `DEPLOY_SECRET` – se minnet (`project_strom_credentials.md`)

---

## Engangsscript-mønster

Når web-PHP trenger å skrive til sin CageFS-synlige filsystem (f.eks. patche config.php eller re-seede SQLite):
1. Lag `api/navn.php` med autentisering via `DEPLOY_SECRET` fra `.env`
2. Commit → push → SSH-deploy
3. Kall `https://lak.kvisle.no/strom/api/navn.php?key=<DEPLOY_SECRET>`
4. Slett scriptet, commit, push, SSH-deploy

Eksempler: `patch_config.php` (løst 30.11.2026), `reset_kurs.php` (løst 30.11.2026)

---

## Kurser (kurstest.sqlite)

**Kilde:** `includes/kurs_config.php` – 21 kurser fra kursfortegnelse (Eikeveien 12b, 14.04.2024).
Seedes automatisk til `data/kurstest.sqlite` ved første tilgang til `kurs.php`.
For å re-seede etter endringer i `kurs_config.php`: bruk engangsscript-mønsteret over (`api/reset_kurs.php`).

---

## Viktige lokale filer

- `includes/kurs_config.php` – 21 kurser fra kursfortegnelse (i git)
- `includes/db.php` – kobler til MariaDB (CLI) eller SQLite (web)
- `scripts/cli_ingest.php` – mottar JSON fra tibber_til_portal.py
- `scripts/cron_export.php` – eksporterer MariaDB → SQLite via HTTP
- `api/update_sqlite.php` – web-PHP endpoint som mottar og skriver SQLite
- `e12b/tibber_til_portal.py` – kjøres på e12b (192.168.1.11)
- `_setup/strom.sql` – databaseskjema (kjøres én gang mot MariaDB)
