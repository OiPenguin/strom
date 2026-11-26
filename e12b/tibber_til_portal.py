#!/usr/bin/env python3
"""
tibber_til_portal.py – sender målinger fra pulse.sqlite til portalen via SSH.

Leser nye rader fra ~/tibber/pulse.sqlite etter siste bekreftede tidsstempel,
sender batcher på maks 2000 rader via SSH til cli_ingest.php hvert 5. sekund.
Tar igjen etterslep automatisk etter nettbrudd.

Konfig leses fra ~/.config/strom/env (chmod 600):
  SSH_HOST=kuffokex@91.189.182.5
  SSH_KEY=/home/lars/.ssh/strom_server
  SSH_SCRIPT=/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts/cli_ingest.php
  PULSE_DB=/home/lars/tibber/pulse.sqlite
  TILSTAND_FIL=/home/lars/.config/strom/sist_sendt_ts
"""

import json
import sqlite3
import subprocess
import sys
import time
from pathlib import Path

KONFIG_FIL = Path.home() / ".config" / "strom" / "env"
BATCH_STR  = 2000
INTERVALL  = 5  # sekunder mellom batcher


def les_konfig() -> dict:
    konfig = {}
    if not KONFIG_FIL.exists():
        sys.exit(f"Finner ikke konfig-fil: {KONFIG_FIL}")
    with open(KONFIG_FIL) as f:
        for linje in f:
            linje = linje.strip()
            if not linje or linje.startswith("#") or "=" not in linje:
                continue
            k, v = linje.split("=", 1)
            konfig[k.strip()] = v.strip()
    for paakreved in ("SSH_HOST", "SSH_KEY", "SSH_SCRIPT", "PULSE_DB"):
        if paakreved not in konfig:
            sys.exit(f"Mangler {paakreved} i {KONFIG_FIL}")
    konfig.setdefault(
        "TILSTAND_FIL",
        str(Path.home() / ".config" / "strom" / "sist_sendt_ts"),
    )
    return konfig


def les_sist_ts(tilstand_fil: str) -> int:
    try:
        return int(Path(tilstand_fil).read_text().strip())
    except Exception:
        return 0


def skriv_sist_ts(tilstand_fil: str, ts: int) -> None:
    Path(tilstand_fil).parent.mkdir(parents=True, exist_ok=True)
    Path(tilstand_fil).write_text(str(ts))


def aapne_db(db_sti: str) -> sqlite3.Connection:
    db = sqlite3.connect(db_sti, timeout=10)
    db.execute("PRAGMA journal_mode=WAL")
    db.row_factory = sqlite3.Row
    return db


def hent_malinger(db: sqlite3.Connection, etter_ts: int, grense: int) -> list:
    # ts i pulse.sqlite er ISO-8601-streng med soneoffset – SQLite strftime('%s') konverterer til UTC
    MS = "CAST(strftime('%s', ts) AS INTEGER) * 1000 + CAST(strftime('%f', ts) * 1000 AS INTEGER) % 1000"
    rader = db.execute(
        f"""
        SELECT
            {MS}            AS ts_ms,
            power           AS watt,
            akkumulert      AS kwh_i_dag,
            i1,
            i3,
            u1,
            u2,
            u3
        FROM maling
        WHERE {MS} > ?
        ORDER BY ts
        LIMIT ?
        """,
        (etter_ts, grense),
    ).fetchall()
    result = []
    for r in rader:
        d = dict(r)
        d["ts"] = d.pop("ts_ms")
        result.append(d)
    return result


def hent_trinn(db: sqlite3.Connection, etter_ts: int, grense: int) -> list:
    MS = "CAST(strftime('%s', ts) AS INTEGER) * 1000 + CAST(strftime('%f', ts) * 1000 AS INTEGER) % 1000"
    try:
        rader = db.execute(
            f"""
            SELECT
                {MS}       AS ts_ms,
                endring_w,
                for_w      AS watt_for,
                etter_w    AS watt_etter,
                di1        AS endring_i1,
                di3        AS endring_i3
            FROM trinn
            WHERE {MS} > ?
            ORDER BY ts
            LIMIT ?
            """,
            (etter_ts, grense),
        ).fetchall()
        result = []
        for r in rader:
            d = dict(r)
            d["ts"] = d.pop("ts_ms")
            result.append(d)
        return result
    except sqlite3.OperationalError:
        return []


def send_batch(ssh_host: str, ssh_key: str, ssh_script: str, malinger: list, trinn: list) -> int | None:
    kropp = json.dumps({"malinger": malinger, "trinn": trinn}).encode()
    kommando = [
        "ssh",
        "-q",
        "-i", ssh_key,
        "-o", "StrictHostKeyChecking=no",
        "-o", "BatchMode=yes",
        "-o", "ConnectTimeout=15",
        ssh_host,
        f"php {ssh_script}",
    ]
    try:
        resultat = subprocess.run(
            kommando,
            input=kropp,
            capture_output=True,
            timeout=30,
        )
        if resultat.returncode != 0:
            feil = resultat.stderr.decode(errors="replace")[:200]
            print(f"{tid()} FEIL SSH (exit {resultat.returncode}): {feil}", flush=True)
            return None
        svar = json.loads(resultat.stdout)
        return svar.get("sist_ts")
    except subprocess.TimeoutExpired:
        print(f"{tid()} FEIL SSH: tidsavbrudd", flush=True)
    except json.JSONDecodeError as e:
        utdata = resultat.stdout.decode(errors="replace")[:200] if resultat else ""
        print(f"{tid()} FEIL JSON-svar: {e} — stdout: {utdata}", flush=True)
    except Exception as e:
        print(f"{tid()} FEIL: {e}", flush=True)
    return None


def tid() -> str:
    return time.strftime("%H:%M:%S")


def main() -> None:
    cfg         = les_konfig()
    tilstand    = cfg["TILSTAND_FIL"]
    sist_ts     = les_sist_ts(tilstand)
    feil_teller = 0

    print(f"{tid()} Starter. Siste bekreftet ts: {sist_ts}", flush=True)

    while True:
        try:
            db       = aapne_db(cfg["PULSE_DB"])
            malinger = hent_malinger(db, sist_ts, BATCH_STR)
            trinn    = hent_trinn(db, sist_ts, BATCH_STR)
            db.close()

            if not malinger and not trinn:
                feil_teller = 0
                time.sleep(INTERVALL)
                continue

            ny_ts = send_batch(cfg["SSH_HOST"], cfg["SSH_KEY"], cfg["SSH_SCRIPT"], malinger, trinn)

            if ny_ts is not None:
                skriv_sist_ts(tilstand, ny_ts)
                sist_ts     = ny_ts
                feil_teller = 0
                antall      = len(malinger)
                print(f"{tid()} Sendt {antall} målinger, sist ts={ny_ts}", flush=True)
            else:
                feil_teller += 1
                ventetid = min(300, INTERVALL * (2 ** min(feil_teller, 6)))
                print(f"{tid()} Send feilet (forsøk {feil_teller}), venter {ventetid}s", flush=True)
                time.sleep(ventetid)
                continue

        except sqlite3.OperationalError as e:
            print(f"{tid()} DB-feil: {e}", flush=True)
            time.sleep(30)
            continue

        time.sleep(INTERVALL)


if __name__ == "__main__":
    main()
