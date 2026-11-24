# Veiledning: installer avsender på e12b

Kjøres på e12b (192.168.1.11). Én kommando per kodeblokk.

## 1. Oppdater tibber_logg.py

Erstatt den eksisterende filen med oppdatert versjon (WAL + commit hvert 5. måling):

```bash
cp ~/tibber/tibber_logg.py ~/tibber/tibber_logg.py.bak
```

```bash
cp ~/programmering/strom-referanse/dashbord/tibber_logg.py ~/tibber/tibber_logg.py
```

Sjekk at den oppdaterte versjonen har WAL og batch-commit:

```bash
grep -n "WAL\|executemany\|commit" ~/tibber/tibber_logg.py | head -20
```

Start `pulse`-tjenesten på nytt:

```bash
systemctl --user restart pulse
```

Verifiser at den kjører:

```bash
systemctl --user status pulse
```

---

## 2. Legg inn avsender-skriptet

```bash
cp ~/programmering/strom/e12b/tibber_til_portal.py ~/tibber/tibber_til_portal.py
```

---

## 3. Opprett konfig-fil

```bash
mkdir -p ~/.config/strom
```

```bash
chmod 700 ~/.config/strom
```

```bash
cat > ~/.config/strom/env << 'EOF'
STROM_URL=https://lak.kvisle.no/strom/api/ingest
STROM_NOKKEL=LIMES_INN_NOKKEL_FRA_INCLUDES_CONFIG_PHP
PULSE_DB=/home/lars/tibber/pulse.sqlite
TILSTAND_FIL=/home/lars/.config/strom/sist_sendt_ts
EOF
```

```bash
chmod 600 ~/.config/strom/env
```

Erstatt `LIMES_INN_NOKKEL_FRA_INCLUDES_CONFIG_PHP` med verdien av `STROM_INGEST_NOKKEL` fra `strom/includes/config.php` på serveren.

---

## 4. Test skriptet manuelt (avslutt med Ctrl+C etter noen linjer)

```bash
~/tibber/venv/bin/python3 ~/tibber/tibber_til_portal.py
```

Du skal se linjer som:
```
12:34:56 Starter. Siste bekreftet ts: 0
12:34:56 Sendt 2000 målinger, sist ts=1700000000000
```

---

## 5. Installer systemd-brukertjeneste

```bash
cp ~/programmering/strom/e12b/strom-avsender.service ~/.config/systemd/user/strom-avsender.service
```

```bash
systemctl --user daemon-reload
```

```bash
systemctl --user enable --now strom-avsender
```

```bash
systemctl --user status strom-avsender
```

---

## 6. Verifiser at data flyter

Sjekk at portalen mottar data (du kan se dette på status-siden etter at strom-portalen er oppe):

```bash
systemctl --user status strom-avsender --no-pager -l
```

---

## Feilsøking

Vis logg for avsender:

```bash
journalctl --user -u strom-avsender -f
```

Sjekk om pulse-tjenesten skriver data:

```bash
sqlite3 ~/tibber/pulse.sqlite "SELECT ts, power FROM maling ORDER BY ts DESC LIMIT 5;"
```

Sjekk siste bekreftede tidsstempel:

```bash
cat ~/.config/strom/sist_sendt_ts
```

Nullstill og send all historikk på nytt (kun ved behov):

```bash
echo 0 > ~/.config/strom/sist_sendt_ts
```
