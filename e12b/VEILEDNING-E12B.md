# Veiledning: installer avsender på e12b

Kjøres på e12b (192.168.1.11) og i lokal terminal (lars-Swift). Én kommando per kodeblokk.

---

## 1. Generer SSH-nøkkelpar (e12b)

```bash
ssh-keygen -t ed25519 -f ~/.ssh/strom_server -N ""
```

Vis public key – du trenger denne i neste steg:

```bash
cat ~/.ssh/strom_server.pub
```

---

## 2. Legg inn public key på serveren (lokal terminal lars-Swift)

Erstatt `LIMES_INN_PUBLIC_KEY` med hele linjen fra steg 1 (starter med `ssh-ed25519 ...`):

```bash
ssh kuffokex@91.189.182.5 "mkdir -p ~/.ssh && chmod 700 ~/.ssh && echo 'LIMES_INN_PUBLIC_KEY' >> ~/.ssh/authorized_keys && chmod 600 ~/.ssh/authorized_keys"
```

Test at nøkkelen virker:

```bash
ssh -i ~/.ssh/strom_server -o BatchMode=yes kuffokex@91.189.182.5 echo OK
```

Du skal se `OK` uten passordspørsmål.

---

## 3. Kopier avsender-skriptet til e12b (lokal terminal lars-Swift)

```bash
scp ~/programmering/strom/e12b/tibber_til_portal.py lars@192.168.1.11:~/tibber/tibber_til_portal.py
```

---

## 4. Opprett konfig-fil (e12b)

```bash
mkdir -p ~/.config/strom && chmod 700 ~/.config/strom
```

```bash
cat > ~/.config/strom/env << 'EOF'
SSH_HOST=kuffokex@91.189.182.5
SSH_KEY=/home/lars/.ssh/strom_server
SSH_SCRIPT=/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/cli_ingest.php
PULSE_DB=/home/lars/tibber/pulse.sqlite
TILSTAND_FIL=/home/lars/.config/strom/sist_sendt_ts
EOF
```

```bash
chmod 600 ~/.config/strom/env
```

---

## 5. Test skriptet manuelt (e12b – avslutt med Ctrl+C etter noen linjer)

```bash
~/tibber/venv/bin/python3 ~/tibber/tibber_til_portal.py
```

Du skal se linjer som:
```
12:34:56 Starter. Siste bekreftet ts: 0
12:34:56 Sendt 2000 målinger, sist ts=1700000000000
```

---

## 6. Installer systemd-brukertjeneste (e12b)

```bash
cp ~/programmering/strom/e12b/strom-avsender.service ~/.config/systemd/user/strom-avsender.service
```

Merk: e12b har ikke `~/programmering/strom/`. Kopier service-filen fra lokal terminal først:

```bash
# (lokal terminal lars-Swift)
scp ~/programmering/strom/e12b/strom-avsender.service lars@192.168.1.11:~/.config/systemd/user/strom-avsender.service
```

```bash
# (e12b)
mkdir -p ~/.config/systemd/user
systemctl --user daemon-reload
systemctl --user enable --now strom-avsender
systemctl --user status strom-avsender
```

---

## 7. Verifiser at data flyter (e12b)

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

Test SSH-tunnelen manuelt (e12b):

```bash
echo '{"malinger":[],"trinn":[]}' | ssh -i ~/.ssh/strom_server kuffokex@91.189.182.5 "php /var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/cli_ingest.php"
```

Du skal se: `{"ok":true,"sist_ts":null}`
