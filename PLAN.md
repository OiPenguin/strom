# PLAN.md – Strøm-portalen

**Prosjekt:** `lak.kvisle.no/strom`  
**Dato:** 24.11.2026  
**Status:** Fase 0 fullført – venter på godkjenning

---

## 1. Funnoppsummering

### Deploy og git
Alle portal-prosjekter (brewlabel, fact-s-tavle, lak.kvisle.no, rss, sparing) deployes ved push
til `main` via Plesk webhook til GitHub-repoet `OiPenguin/<mappenavn>`. Ingen GitHub Actions
for deploy – bare for cron-trigging (rss). `tph-kursportal` deployes separat til en annen
server via `git archive | ssh tph` og bruker en egen `production`-branch. Det nye `strom`-repoet
følger portal-mønsteret: opprett `OiPenguin/strom` på GitHub, konfigurer Plesk webhook, push
til `main` deployer.

### PHP og delt kode
Prosjektene er PHP 8+, ingen rammeverk. `rss` og `brewlabel` er undermapper av
`lak.kvisle.no/` på serveren og inkluderer felles auth med:
```php
require_once dirname(__DIR__) . '/_auth/funksjoner.php';
```
`strom` gjør det samme. `$pdo` (PDO-kobling til portaldatabasen) er da tilgjengelig globalt.

Felles filer som brukes av undermapper (via relativ sti til `_auth/`):
- `_auth/db.php` – PDO-kobling
- `_auth/config.php` – databas-, SMTP- og site-konfig
- `_auth/funksjoner.php` – session, CSRF, flash, auth-hjelpere
- `_auth/epost.php` – egenutviklet socket-SMTP mot Brevo

### Brevo / SMTP
Alle prosjekter bruker en egenutviklet socket-basert SMTP-klient (ingen PHPMailer, ingen Brevo
SDK) som kobler til `smtp-relay.brevo.com:587` med STARTTLS. Innstillinger i `_auth/config.php`:
```php
define('SMTP_HOST',   'smtp-relay.brevo.com');
define('SMTP_PORT',   587);
define('SMTP_BRUKER', 'DIN_BREVO_EPOST');
define('SMTP_PASS',   'DIN_BREVO_SMTP_NOKKEL');
define('SMTP_FRA',    'noreply@lak.kvisle.no');
define('SMTP_NAVN',   'lak.kvisle.no');
```
Oppskriften krever at OTP-epost sendes fra **`lars@kvisle.no`**. Nåværende avsender er
`noreply@lak.kvisle.no`. **Spørsmål til Lars:** Er `lars@kvisle.no` lagt til som autorisert
avsenderdomene/-adresse i Brevo (SPF, DKIM, DMARC for `kvisle.no`)? Jeg sjekker dette med
sjekksiden (se punkt 7), men du må bekrefte i Brevo-kontoen. Hvis `kvisle.no` allerede er
verifisert i Brevo, endres bare `SMTP_FRA` og `SMTP_NAVN` i `_auth/config.php`.

### Innlogging i dag
- **Tabell:** `lak_brukere` – id, fornavn, etternavn, epost (NOT NULL UNIQUE), passord (bcrypt),
  rolle (0=venter, 1=bruker, 2=superadmin), opprettet
- **Hjelpetabeller:** `lak_tokener` (passord-reset med type ENUM('passord')), `lak_tilgang`
  (mappe-tilgang per bruker)
- **Alle brukere har epost.** Feltet er NOT NULL UNIQUE. OTP kan altså alltid sendes.
- **Session:** Standard PHPSESSID, `path='/'`, Secure, HttpOnly, SameSite=Lax
- **Passord:** bcrypt via `password_hash` / `password_verify`
- **Hvilke prosjekter:** `rss` og `brewlabel` bruker portal-auth. `fact-s-tavle`, `tph-kursportal`
  og `sparing` har egne systemer og rører ikke `lak_brukere`.

### tph-kursportal – isolasjon bekreftet
- Ingen symlinks, ingen includes mot `lak.kvisle.no/_auth/`.
- Bruker `TPH_SID` som session-navn (eksplisitt satt).
- Cookien har `path='/'`, men ulikt session-navn betyr at nettleseren aldri sender feil session.
- Egne tabeller med `tph_`-prefiks. `lak_brukere` og nye `lak_otp*`-tabeller påvirker ikke tph.
- **Konklusjon:** Endringer i portal-auth og nye strom-tabeller påvirker ikke tph-kursportal.

---

## 2. Databaseskjema

### Nye tabeller for OTP (Fase 1) – i portaldatabasen

```sql
-- Engangskoder
CREATE TABLE lak_otp_koder (
  id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  bruker_id   INT(11)         NOT NULL,
  kode_hash   CHAR(60)        NOT NULL,          -- bcrypt
  utloper     DATETIME        NOT NULL,
  forsok      TINYINT         NOT NULL DEFAULT 0,
  ip          VARCHAR(45)     NOT NULL,
  opprettet   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  brukt       TINYINT(1)      NOT NULL DEFAULT 0,
  PRIMARY KEY (id),
  KEY idx_bruker (bruker_id, opprettet),
  CONSTRAINT fk_otp_bruker FOREIGN KEY (bruker_id)
    REFERENCES lak_brukere (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- «Husk denne enheten»-tokens (30 dager)
CREATE TABLE lak_husk_meg (
  id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  bruker_id   INT(11)         NOT NULL,
  token_hash  CHAR(64)        NOT NULL,          -- sha256-hex
  utloper     DATETIME        NOT NULL,
  ip          VARCHAR(45)     NOT NULL,
  brukeragent VARCHAR(255)    NOT NULL DEFAULT '',
  opprettet   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY token_hash (token_hash),
  KEY idx_bruker (bruker_id),
  CONSTRAINT fk_husk_bruker FOREIGN KEY (bruker_id)
    REFERENCES lak_brukere (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Innloggingslogg (rate-limiting og revisjon)
CREATE TABLE lak_innlogg_logg (
  id          INT UNSIGNED    NOT NULL AUTO_INCREMENT,
  bruker_id   INT(11)         NULL,              -- NULL hvis ukjent bruker
  ip          VARCHAR(45)     NOT NULL,
  type        ENUM('passord','otp_send','otp_ok','otp_feil','husk_meg') NOT NULL,
  resultat    ENUM('ok','feil','rate_limit') NOT NULL,
  opprettet   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ip_tid (ip, opprettet),
  KEY idx_bruker_tid (bruker_id, opprettet)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### Nye tabeller for Strøm (Fase 2) – i portaldatabasen

```sql
-- Rådata fra Tibber Pulse (beholdes 14 dager)
CREATE TABLE strom_raa (
  ts        BIGINT       NOT NULL,   -- Unix-tid ms (UTC)
  watt      SMALLINT     NOT NULL,   -- effekt W
  kwh_i_dag FLOAT        NOT NULL,   -- akkumulert kWh siden midnatt (målerverdien)
  i1        FLOAT        NULL,       -- strøm L1 (A)
  i3        FLOAT        NULL,       -- strøm L3 (A, L2 er alltid 0)
  u1        FLOAT        NULL,       -- spenning L1
  u2        FLOAT        NULL,
  u3        FLOAT        NULL,
  PRIMARY KEY (ts),
  KEY idx_ts_dag (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Minuttaggregater
CREATE TABLE strom_minutt (
  ts         INT UNSIGNED  NOT NULL,  -- Unix-tid sekunder, start av minuttet (UTC)
  n          SMALLINT      NOT NULL,  -- antall målinger
  watt_snitt SMALLINT      NOT NULL,
  watt_min   SMALLINT      NOT NULL,
  watt_maks  SMALLINT      NOT NULL,
  i1_snitt   FLOAT         NULL,
  i1_maks    FLOAT         NULL,
  i3_snitt   FLOAT         NULL,
  i3_maks    FLOAT         NULL,
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Timesverdier
CREATE TABLE strom_time (
  ts         INT UNSIGNED  NOT NULL,  -- Unix-tid sekunder, start av timen (UTC)
  kwh        FLOAT         NOT NULL,
  watt_snitt SMALLINT      NOT NULL,
  watt_lav   SMALLINT      NOT NULL,  -- laveste minutt-snitt
  watt_topp  SMALLINT      NOT NULL,  -- høyeste minutt-snitt
  i1_snitt   FLOAT         NULL,
  i3_snitt   FLOAT         NULL,
  n_min      TINYINT       NOT NULL,  -- antall minutter med data
  kilde      ENUM('pulse','nettselskap','tibber') NOT NULL DEFAULT 'pulse',
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Døgnverdier
CREATE TABLE strom_dogn (
  dato       DATE          NOT NULL,  -- lokal dato (Europe/Oslo)
  kwh        FLOAT         NOT NULL,
  grunnlast  SMALLINT      NULL,      -- W (laveste time)
  topp       SMALLINT      NULL,      -- W (høyeste minutt)
  utetemp    FLOAT         NULL,      -- °C (daglig snitt)
  kostnad    FLOAT         NULL,      -- kr inkl. nettleie
  PRIMARY KEY (dato)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Av/på-trinn fra loggeren
CREATE TABLE strom_trinn (
  ts          BIGINT        NOT NULL,  -- Unix-tid ms (UTC)
  endring_w   SMALLINT      NOT NULL,  -- positiv = PÅ, negativ = AV
  watt_for    SMALLINT      NOT NULL,
  watt_etter  SMALLINT      NOT NULL,
  endring_i1  FLOAT         NULL,
  endring_i3  FLOAT         NULL,
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Spot-/Tibber-priser (pr. kvarter)
CREATE TABLE strom_pris (
  ts     INT UNSIGNED  NOT NULL,  -- Unix-tid sekunder, start av kvarteret (UTC)
  kr     FLOAT         NOT NULL,  -- kr/kWh ekskl. nettleie
  nivaa  VARCHAR(20)   NULL,      -- Tibber-nivå (VERY_CHEAP etc.)
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Temperatur fra open-meteo (pr. time)
CREATE TABLE strom_temp (
  ts    INT UNSIGNED  NOT NULL,  -- Unix-tid sekunder, start av timen (UTC)
  temp  FLOAT         NOT NULL,  -- °C
  PRIMARY KEY (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Notater
CREATE TABLE strom_notat (
  id       INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  ts       INT UNSIGNED  NOT NULL,  -- Unix-tid sekunder (UTC)
  tekst    TEXT          NOT NULL,
  opprettet DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_ts (ts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kursregister
CREATE TABLE strom_kurs (
  nr             TINYINT UNSIGNED  NOT NULL,
  navn           VARCHAR(100)      NOT NULL,
  sikring        VARCHAR(20)       NOT NULL,
  type_vern      VARCHAR(50)       NOT NULL DEFAULT '',
  poler          TINYINT           NOT NULL DEFAULT 2,
  spenning       SMALLINT          NOT NULL DEFAULT 230,
  fasemonster    ENUM('I1','I3','I1+I3','ukjent') NOT NULL DEFAULT 'ukjent',
  merknad        TEXT              NULL,
  prioritet      TINYINT           NOT NULL DEFAULT 3,
  type_last      ENUM('fast','termostat','automatikk','sjelden') NOT NULL DEFAULT 'fast',
  test_ikke      TINYINT(1)        NOT NULL DEFAULT 0,
  PRIMARY KEY (nr)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Kurstester (en rad per test)
CREATE TABLE strom_kurstest (
  id             INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  kurs_nr        TINYINT UNSIGNED NOT NULL,
  ts_av          INT UNSIGNED  NULL,       -- Unix-tid sekunder: registrert AV-tid
  ts_paa         INT UNSIGNED  NULL,       -- registrert PÅ-tid
  ts_av_funnet   INT UNSIGNED  NULL,       -- funnet sprang AV
  ts_paa_funnet  INT UNSIGNED  NULL,       -- funnet sprang PÅ
  fall_w         SMALLINT      NULL,       -- AV-fall estimat W
  stigning_w     SMALLINT      NULL,       -- PÅ-stigning estimat W
  estimat_w      SMALLINT      NULL,       -- (fall + stigning) / 2
  fasemonster    ENUM('I1','I3','I1+I3','ukjent') NULL,
  kvalitet       ENUM('god','usikker','feilet') NOT NULL DEFAULT 'usikker',
  flagg          SET('oppstartstopp','energitest','utdrag_mangler') NOT NULL DEFAULT '',
  utetemp        FLOAT         NULL,
  kommentar      TEXT          NULL,
  ignorert       TINYINT(1)    NOT NULL DEFAULT 0,
  registrert     DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_kurs (kurs_nr),
  KEY idx_tid (ts_av),
  CONSTRAINT fk_kurstest_kurs FOREIGN KEY (kurs_nr)
    REFERENCES strom_kurs (nr) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Rådata-utdrag rundt kursteser (3 min før AV til 3 min etter PÅ)
CREATE TABLE strom_kurstest_utdrag (
  kurstest_id  INT UNSIGNED  NOT NULL,
  ts           BIGINT        NOT NULL,  -- Unix-tid ms (UTC)
  watt         SMALLINT      NOT NULL,
  i1           FLOAT         NULL,
  i3           FLOAT         NULL,
  PRIMARY KEY (kurstest_id, ts),
  CONSTRAINT fk_utdrag_test FOREIGN KEY (kurstest_id)
    REFERENCES strom_kurstest (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Status for bakgrunnsjobber
CREATE TABLE strom_status (
  nokkel   VARCHAR(50)   NOT NULL,
  verdi    TEXT          NOT NULL,
  oppdatert DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (nokkel)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

---

## 3. Filstruktur

### Repo: `lak.kvisle.no` (endres i Fase 1)

| Fil | Hva | Ny/Endret |
|---|---|---|
| `_auth/funksjoner.php` | Legg til `husk_meg_sjekk()`, `husk_meg_sett()` | Endret |
| `_auth/epost.php` | Ingen endring (støtter allerede vilkårlig Fra-adresse) | – |
| `_setup/database.sql` | Legg til de tre nye OTP-tabellene | Endret |
| `logg-inn.php` | Legg til OTP-flyt, «Husk denne enheten» | Endret |
| `send-kode.php` | Ny: generer og send OTP | Ny |
| `verifiser-kode.php` | Ny: valider OTP og logg inn | Ny |
| `mine-enheter.php` | Ny: vis og tilbakekall husk-meg-tokens | Ny |

Ingen endring av cookienavn eller `session_set_cookie_params` – session-scopet er allerede
riktig for portalen. `tph-kursportal` bruker `TPH_SID` og påvirkes ikke.

### Repo: `strom` (nytt, Fase 2–5)

```
strom/
├── index.php                   ← Nå-fanen (live-data)
├── graf.php                    ← Graf-fanen
├── sammenlign.php              ← Sammenlign-fanen
├── laster.php                  ← Laster-fanen
├── kurstest.php                ← Kurstest-fanen (Fase 4)
├── notater.php                 ← Notater-fanen
├── status.php                  ← Status-fanen
├── mine-enheter.php            ← lenke fra portalen til lak.kvisle.no/mine-enheter.php
├── meta.json                   ← portalintegrasjon
├── manifest.json               ← PWA-manifest
├── icon-192.png, icon-512.png  ← PWA-ikoner
├── .gitignore                  ← includes/config.php
├── api/
│   ├── ingest.php              ← POST – ingen auth (Bearer-nøkkel)
│   ├── live.php                ← GET – siste rådata (krever innlogging)
│   ├── data.php                ← GET – aggregerte data
│   └── kurs.php                ← GET/POST – kurstest-API
├── includes/
│   ├── config.example.php      ← mal, commites
│   ├── db.php                  ← inkluderer ../../_auth/db.php + evt. egne PDO-innst.
│   ├── aggreger.php            ← oppdaterer minutt/time/dogn
│   ├── tibber_api.php          ← Tibber GraphQL (priser + forbruk)
│   ├── temp_api.php            ← open-meteo
│   ├── kurstest_algo.php       ← port av kurstest.py
│   └── header.php              ← felles header + strom-navigasjon
├── static/
│   ├── app.js                  ← port av referansens app.js
│   ├── strom.css               ← stiler
│   ├── uPlot.iife.min.js       ← kopiert fra referansen (MIT)
│   └── uPlot.min.css           ← kopiert fra referansen (MIT)
├── scripts/
│   ├── importer_historikk.php  ← CLI: les historikk.json inn i strom_time
│   ├── cron_pris.php           ← Plesk-cron: hent Tibber-priser
│   ├── cron_temp.php           ← Plesk-cron: hent temperatur
│   └── cron_sjekk.php          ← Plesk-cron: varsle ved stans
├── tests/
│   └── kurstest_test.php       ← enhetstester for algoritmen (port av sim_kurstest.py)
├── e12b/
│   ├── tibber_til_portal.py    ← sender måledata til /strom/api/ingest
│   ├── strom-avsender.service  ← systemd-brukertjeneste
│   └── VEILEDNING-E12B.md      ← installasjonsguide med én kommando per blokk
└── PLAN.md                     ← (denne filen)
```

### `strom/includes/config.example.php` – innhold (utfylles til `config.php` på serveren):
```php
<?php
// Kopier til includes/config.php og fyll inn. Commites ikke.

// Delt database-konfig hentes fra _auth/config.php (ovenfor i mappehierarkiet).
// Legg til ekstra innstillinger her:

define('STROM_INGEST_NOKKEL', 'TILFELDIG_LANG_STRENG');  // samme som på e12b
define('TIBBER_TOKEN',        'TIBBER_API_TOKEN');
define('STROM_LAT',           '59.93');                   // Lørenskog sentrum
define('STROM_LON',           '10.96');
define('VARSLING_EPOST',      'lars@kvisle.no');

// Nettleie (Elvia). Oppdater ved tarifffendring.
define('NETTLEIE_ENERGILEDD',    0.4625);  // kr/kWh (inkl. mva)
define('KAPASITETSLEDD_TRINN',   [         // kr/mnd per trinn (inkl. mva)
    ['fra_kw' =>  0, 'til_kw' =>  2,  'kr' =>  153.75],
    ['fra_kw' =>  2, 'til_kw' =>  5,  'kr' =>  306.25],
    ['fra_kw' =>  5, 'til_kw' => 10,  'kr' =>  459.25],
    ['fra_kw' => 10, 'til_kw' => 15,  'kr' =>  612.00],
    ['fra_kw' => 15, 'til_kw' => 20,  'kr' =>  765.00],
    ['fra_kw' => 20, 'til_kw' => 25,  'kr' => 1072.00],
]);
// Kvartersmåling: false = time (nåværende for private hjem), true = kvarter
define('KAPASITET_KVARTERSMALING', false);
```

---

## 4. Konfig-endring: avsenderadresse

`_auth/config.php` på serveren må oppdateres fra `noreply@lak.kvisle.no` til `lars@kvisle.no`:
```php
define('SMTP_FRA',  'lars@kvisle.no');
define('SMTP_NAVN', 'Lars Kvisle');
```
Dette gjelder OTP-epost og glemt-passord. All eksisterende epost (fact-s-tavle, tph) har egne
avsenderoppsett og påvirkes ikke. **Forutsetning:** `kvisle.no` er verifisert i Brevo med SPF og
DKIM. Sjekk-siden bekrefter dette (se punkt 7). Jeg gir beskjed hvis noe mangler.

---

## 5. Hva Lars må gjøre i Plesk

### For Fase 0 (nå – sjekkside)
1. Opprett GitHub-repo `OiPenguin/strom` (tomt)
2. Legg inn Plesk webhook for `strom`: same oppsett som rss/brewlabel
3. Hent nøkkelen fra sjekksiden nedenfor (punkt 7) og bekreft miljøet

### For Fase 1 (OTP)
4. Kjør SQL-migrasjoner for de tre nye lak-tabellene i portaldatabasen
5. Oppdater `_auth/config.php` på serveren: endre `SMTP_FRA` til `lars@kvisle.no`
6. Bekreft at `kvisle.no` er verifisert i Brevo (avsenderdomene)

### For Fase 2 (data inn)
7. Opprett `strom/includes/config.php` på serveren (fra `config.example.php`)
8. Kjør SQL-migrasjon for alle `strom_*`-tabeller i portaldatabasen
9. Last opp `historikk.json` til serveren og kjør `scripts/importer_historikk.php`
10. Plesk-cron (Planlagte oppgaver) – **spørsmål: finnes cron i ditt Plesk-abonnement?**
    - Hvert 10. min: `php /var/www/vhosts/lak.kvisle.no/httpdocs/strom/scripts/cron_sjekk.php`
    - Hvert 30. min: `php .../cron_pris.php`
    - Hver time:     `php .../cron_temp.php`

### For Fase 4 (kurstest)
11. Kjør `scripts/importer_historikk.php` på ny for å fylle strom_kurs fra kurser.csv
    (gjøres én gang automatisk av importer-scriptet)

---

## 6. Hva Lars må gjøre på e12b

(Detaljer i `e12b/VEILEDNING-E12B.md`)

1. Erstatt `~/tibber/tibber_logg.py` med oppdatert versjon (WAL + commit hvert 5. måling)
2. Kopier `e12b/tibber_til_portal.py` til `~/tibber/`
3. Lag `~/.config/strom/env` (chmod 600) med `STROM_INGEST_NOKKEL` og portal-URL
4. Installer og start `strom-avsender.service` som bruker-systemd-enhet

---

## 7. Midlertidig sjekkside

**URL:** `https://lak.kvisle.no/strom/_sjekk_9f4a2c8e.php`  
Nøkkelen `9f4a2c8e` er hardkodet i filen. Slett filen etter gjennomgang.

Filen sjekker og viser:
- PHP-versjon og sysinfo
- Utvidelser: pdo_mysql, curl, openssl, mbstring, intl, json
- `memory_limit`, `max_execution_time`, `upload_max_filesize`, `post_max_size`
- MySQL/MariaDB-versjon via PDO
- Tidssone (PHP og MySQL)
- Utgående HTTPS: `api.tibber.com`, `api.open-meteo.com`, `api.brevo.com`
- Om `mail()` / SMTP er tilgjengelig

Jeg lager denne filen som første byggeoppgave etter godkjenning.

---

## 8. Åpne spørsmål

| # | Spørsmål | Status |
|---|---|---|
| 1 | Plesk-cron tilgjengelig? | ✅ Ja |
| 2 | `kvisle.no` verifisert i Brevo? | ✅ Nesten sikkert (tph-kursportal bruker Brevo) – sjekksiden bekrefter |
| 3 | Separat strom-database? | ✅ Ja – Lars oppretter i Plesk |
| 4 | Databasenavn/bruker/passord for strom-databasen? | ✅ DB: `strom`, host: `localhost:3306` (MariaDB 10.6.28) |

**Konsekvens av separat database:** strom-prosjektet får to PDO-koblinger:
- `$pdo` – arves fra `_auth/db.php` (portaldatabasen) – brukes til `lak_brukere`, `lak_otp_koder` m.fl.
- `$strom_pdo` – egen kobling fra `strom/includes/db.php` (strom-databasen) – brukes til alle `strom_*`-tabeller.

Credentials legges i `strom/includes/config.php` på serveren (ikke i git).

---

## 9. Avhengigheter og rekkefølge

```
Fase 0 (godkjent) →
  Fase 1 (OTP) – parallelt med Fase 2 er OK, men OTP bør deployes før Fase 2 er live
  Fase 2 (data inn) – krever Fase 0 godkjent, cron-svar og database opprettet
  Fase 3 (visninger) – krever Fase 2 (trenger data)
  Fase 4 (kurstest) – krever Fase 2 (trenger rådata) og Fase 3 (trenger graf-infrastruktur)
  Fase 5 (sikkerhet) – siste, parallelt med Fase 4
```

---

## 10. Referanse: kurser fra kurser.csv

| Nr | Navn (forkortet) | Sikring | Prioritet |
|---|---|---|---|
| 6  | Varmepumpe? Kontor lys? | C10 | 1 |
| 8  | Vaskerom/kjeller/varmekabler/fryser | C10 | 1 |
| 9  | (Kloakkpumpe?) | C16 400V | 1 |
| 10 | (Overvannspumpe?) | C16 400V | 1 |
| 11 | Varmekabler kjeller | C10 | 1 |
| 13 | (uten navn) | **C25 400V** | 1 ← OSO/el-tilskudd |
| 14 | (uten navn) | C16 400V | 1 ← OSO/el-tilskudd |
| 17 | Varmepumpe kompressor | C16 | 2 |
| 18 | (Varmepumpe tilskuddsvarme?) | C20 | 1 |
| 21 | Kjøkken/kjøleskap | C15 | 2 |
| 3  | Gang/soverom/**ROUTER** | C10 | 2 ← spesialbehandling |
| 5  | Kjellerstue/hagebod (gul tape?) | C10 | 2 |
| 15 | Garasje++ (ukjent) | C16 | 2 |
| 1  | Spisestue/TV | C10 | 3 |
| 2  | Platetopp | C20 | 3 |
| 12 | Pumpe-display? | C10 | 3 |
| 4  | Oppvaskmaskin | C16 | 4 |
| 7  | Vaskemaskin | C16 | 4 |
| 16 | Elbillader | C32 400V | 4 |
| 19 | Stekeovn | C15 | 4 |
| 20 | Mikrobølgeovn | C15 | 4 |
