#!/usr/bin/env python3
"""
tibber_til_portal.py – sender målinger fra pulse.sqlite til portalen.

Leser nye rader fra ~/tibber/pulse.sqlite etter siste bekreftede tidsstempel,
sender batcher på maks 2000 rader til POST /strom/api/ingest hvert 5. sekund.
Tar igjen etterslep automatisk etter nettbrudd.

Konfig leses fra ~/.config/strom/env (chmod 600):
  STROM_URL=https://lak.kvisle.no/strom/api/ingest
  STROM_NOKKEL=din-nokkel-her
  PULSE_DB=/home/lars/tibber/pulse.sqlite
  TILSTAND_FIL=/home/lars/.config/strom/sist_sendt_ts
"""

import json
import os
import sqlite3
import sys
import time
import urllib.error
import urllib.request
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
    for paakreved in ("STROM_URL", "STROM_NOKKEL", "PULSE_DB"):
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
    # ts i pulse.sqlite er ISO-8601-streng, ikke epoch
    # Vi konverterer til ms-epoch i SELECT
    rader = db.execute(
        """
        SELECT
            CAST(strftime('%s', ts) AS INTEGER) * 1000 +
            CAST(strftime('%f', ts) * 1000 AS INTEGER) % 1000  AS ts_ms,
            power          AS watt,
            accumulatedConsumption                              AS kwh_i_dag,
            currentL1      AS i1,
            currentL3      AS i3,
            voltagePhase1  AS u1,
            voltagePhase2  AS u2,
            voltagePhase3  AS u3
        FROM maling
        WHERE CAST(strftime('%s', ts) AS INTEGER) * 1000 > ?
        ORDER BY ts
        LIMIT ?
        """,
        (etter_ts, grense),
    ).fetchall()
    return [dict(r) for r in rader]


def hent_trinn(db: sqlite3.Connection, etter_ts: int, grense: int) -> list:
    try:
        rader = db.execute(
            """
            SELECT
                CAST(strftime('%s', ts) AS INTEGER) * 1000 AS ts_ms,
                endring    AS endring_w,
                for_effekt AS watt_for,
                etter      AS watt_etter,
                NULL       AS endring_i1,
                NULL       AS endring_i3
            FROM trinn
            WHERE CAST(strftime('%s', ts) AS INTEGER) * 1000 > ?
            ORDER BY ts
            LIMIT ?
            """,
            (etter_ts, grense),
        ).fetchall()
        return [dict(r) for r in rader]
    except sqlite3.OperationalError:
        return []


def send_batch(url: str, nokkel: str, malinger: list, trinn: list) -> int | None:
    kropp = json.dumps({"malinger": malinger, "trinn": trinn}).encode()
    req = urllib.request.Request(
        url,
        data=kropp,
        headers={
            "Authorization": f"Bearer {nokkel}",
            "Content-Type": "application/json",
        },
        method="POST",
    )
    try:
        with urllib.request.urlopen(req, timeout=15) as r:
            svar = json.load(r)
            return svar.get("sist_ts")
    except urllib.error.HTTPError as e:
        print(f"{tid()} FEIL HTTP {e.code}: {e.read()[:200]}", flush=True)
    except urllib.error.URLError as e:
        print(f"{tid()} FEIL tilkobling: {e.reason}", flush=True)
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

            ny_ts = send_batch(cfg["STROM_URL"], cfg["STROM_NOKKEL"], malinger, trinn)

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
