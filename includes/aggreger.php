<?php
// Aggregerer rådata (strom_raa) til minutt-, time- og døgnverdier.
// Tidssoner: rådata i UTC (ms), aggregater i UTC (sekunder), døgn i Europe/Oslo.

function aggreger_fra_til(PDO $pdo, int $ts_sek_min, int $ts_sek_maks): void {
    $min_start  = (int)floor($ts_sek_min  / 60)   * 60;
    $min_slutt  = (int)floor($ts_sek_maks / 60)   * 60;
    $time_start = (int)floor($ts_sek_min  / 3600)  * 3600;
    $time_slutt = (int)floor($ts_sek_maks / 3600)  * 3600;

    for ($t = $min_start; $t <= $min_slutt; $t += 60) {
        _aggreger_minutt($pdo, $t);
    }
    for ($t = $time_start; $t <= $time_slutt; $t += 3600) {
        _aggreger_time($pdo, $t);
    }

    // Døgn i Europe/Oslo – finn berørte lokale datoer
    $tz     = new DateTimeZone('Europe/Oslo');
    $d_min  = (new DateTimeImmutable('@' . $ts_sek_min,  $tz))->setTimezone($tz)->format('Y-m-d');
    $d_maks = (new DateTimeImmutable('@' . $ts_sek_maks, $tz))->setTimezone($tz)->format('Y-m-d');
    $dato   = new DateTimeImmutable($d_min, $tz);
    $slutt  = new DateTimeImmutable($d_maks, $tz);
    while ($dato <= $slutt) {
        _aggreger_dogn($pdo, $dato->format('Y-m-d'), $tz);
        $dato = $dato->modify('+1 day');
    }
}

function _aggreger_minutt(PDO $pdo, int $ts_minutt): void {
    $ts_ms_fra = $ts_minutt * 1000;
    $ts_ms_til = $ts_ms_fra + 60000;

    $stmt = $pdo->prepare(
        'SELECT COUNT(*) n,
                ROUND(AVG(watt)) watt_snitt,
                MIN(watt)        watt_min,
                MAX(watt)        watt_maks,
                AVG(i1)          i1_snitt,
                MAX(i1)          i1_maks,
                AVG(i3)          i3_snitt,
                MAX(i3)          i3_maks
         FROM strom_raa
         WHERE ts >= ? AND ts < ?');
    $stmt->execute([$ts_ms_fra, $ts_ms_til]);
    $r = $stmt->fetch();

    if (!$r || (int)$r['n'] === 0) {
        $pdo->prepare('DELETE FROM strom_minutt WHERE ts = ?')->execute([$ts_minutt]);
        return;
    }

    $pdo->prepare(
        'INSERT INTO strom_minutt (ts, n, watt_snitt, watt_min, watt_maks, i1_snitt, i1_maks, i3_snitt, i3_maks)
         VALUES (:ts, :n, :snitt, :min, :maks, :i1s, :i1m, :i3s, :i3m)
         ON DUPLICATE KEY UPDATE
           n=VALUES(n), watt_snitt=VALUES(watt_snitt), watt_min=VALUES(watt_min),
           watt_maks=VALUES(watt_maks), i1_snitt=VALUES(i1_snitt), i1_maks=VALUES(i1_maks),
           i3_snitt=VALUES(i3_snitt), i3_maks=VALUES(i3_maks)'
    )->execute([
        ':ts'   => $ts_minutt,
        ':n'    => (int)$r['n'],
        ':snitt' => (int)round($r['watt_snitt']),
        ':min'  => (int)$r['watt_min'],
        ':maks' => (int)$r['watt_maks'],
        ':i1s'  => $r['i1_snitt'] !== null ? (float)$r['i1_snitt'] : null,
        ':i1m'  => $r['i1_maks']  !== null ? (float)$r['i1_maks']  : null,
        ':i3s'  => $r['i3_snitt'] !== null ? (float)$r['i3_snitt'] : null,
        ':i3m'  => $r['i3_maks']  !== null ? (float)$r['i3_maks']  : null,
    ]);
}

function _aggreger_time(PDO $pdo, int $ts_time): void {
    $ts_slutt = $ts_time + 3600;

    // kWh fra minuttverdier (watt_snitt * 1 min / 60)
    $stmt = $pdo->prepare(
        'SELECT COUNT(*) n_min,
                SUM(watt_snitt) / 60.0 kwh,
                ROUND(AVG(watt_snitt))  watt_snitt,
                MIN(watt_min)           watt_lav,
                MAX(watt_maks)          watt_topp,
                AVG(i1_snitt)           i1_snitt,
                AVG(i3_snitt)           i3_snitt
         FROM strom_minutt
         WHERE ts >= ? AND ts < ?');
    $stmt->execute([$ts_time, $ts_slutt]);
    $r = $stmt->fetch();

    if (!$r || (int)$r['n_min'] === 0) {
        $pdo->prepare('DELETE FROM strom_time WHERE ts = ? AND kilde = ?')
            ->execute([$ts_time, 'pulse']);
        return;
    }

    $pdo->prepare(
        'INSERT INTO strom_time (ts, kwh, watt_snitt, watt_lav, watt_topp, i1_snitt, i3_snitt, n_min, kilde)
         VALUES (:ts, :kwh, :snitt, :lav, :topp, :i1, :i3, :n, "pulse")
         ON DUPLICATE KEY UPDATE
           kwh=VALUES(kwh), watt_snitt=VALUES(watt_snitt), watt_lav=VALUES(watt_lav),
           watt_topp=VALUES(watt_topp), i1_snitt=VALUES(i1_snitt), i3_snitt=VALUES(i3_snitt),
           n_min=VALUES(n_min), kilde="pulse"'
    )->execute([
        ':ts'    => $ts_time,
        ':kwh'   => round((float)$r['kwh'], 4),
        ':snitt' => (int)round($r['watt_snitt']),
        ':lav'   => (int)$r['watt_lav'],
        ':topp'  => (int)$r['watt_topp'],
        ':i1'    => $r['i1_snitt'] !== null ? round((float)$r['i1_snitt'], 3) : null,
        ':i3'    => $r['i3_snitt'] !== null ? round((float)$r['i3_snitt'], 3) : null,
        ':n'     => (int)$r['n_min'],
    ]);
}

function _aggreger_dogn(PDO $pdo, string $dato_lokal, DateTimeZone $tz): void {
    $fra    = (new DateTimeImmutable($dato_lokal . ' 00:00:00', $tz))->getTimestamp();
    $til    = $fra + 86400; // NB: sommertid gir 23 eller 25 timer, men vi avrunder til 86400

    $stmt = $pdo->prepare(
        'SELECT SUM(kwh) kwh, MIN(watt_snitt) grunnlast, MAX(watt_topp) topp
         FROM strom_time WHERE ts >= ? AND ts < ?');
    $stmt->execute([$fra, $til]);
    $r = $stmt->fetch();

    if (!$r || $r['kwh'] === null) {
        $pdo->prepare('DELETE FROM strom_dogn WHERE dato = ?')->execute([$dato_lokal]);
        return;
    }

    // Utetemp: snitt av strom_temp for dagen
    $stmt2 = $pdo->prepare('SELECT AVG(temp) FROM strom_temp WHERE ts >= ? AND ts < ?');
    $stmt2->execute([$fra, $til]);
    $temp = $stmt2->fetchColumn();

    $pdo->prepare(
        'INSERT INTO strom_dogn (dato, kwh, grunnlast, topp, utetemp)
         VALUES (:dato, :kwh, :grunn, :topp, :temp)
         ON DUPLICATE KEY UPDATE
           kwh=VALUES(kwh), grunnlast=VALUES(grunnlast),
           topp=VALUES(topp), utetemp=VALUES(utetemp)'
    )->execute([
        ':dato'  => $dato_lokal,
        ':kwh'   => round((float)$r['kwh'], 3),
        ':grunn' => $r['grunnlast'] !== null ? (int)$r['grunnlast'] : null,
        ':topp'  => $r['topp']      !== null ? (int)$r['topp']      : null,
        ':temp'  => $temp !== null            ? round((float)$temp, 1) : null,
    ]);
}
