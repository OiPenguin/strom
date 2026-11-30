<?php
// Midlertidig diagnostikk – slett etter bruk
require_once dirname(__DIR__) . '/includes/db.php';
session_start_sikker();
krev_innlogging();

header('Content-Type: application/json; charset=utf-8');

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);
$fra_24t   = $naa->getTimestamp() - 86400;
$fra_time  = $naa->getTimestamp() - 3600;
$maned_start = (int)(new DateTimeImmutable('first day of this month 00:00:00', $tz))->getTimestamp();

$timer = $strom_pdo->prepare('SELECT ts, kwh, watt_snitt FROM strom_time WHERE ts >= ? ORDER BY ts');
$timer->execute([$fra_24t]);
$timer_rows = $timer->fetchAll();

$dogn = $strom_pdo->query('SELECT dato, kwh, utetemp FROM strom_dogn ORDER BY dato DESC LIMIT 30')->fetchAll();

$minutt = $strom_pdo->prepare('SELECT ts, watt_snitt FROM strom_minutt WHERE ts >= ? ORDER BY ts');
$minutt->execute([$fra_time]);
$minutt_rows = $minutt->fetchAll();

$sqlite_sti = dirname(__DIR__) . '/data/strom.sqlite';

echo json_encode([
    'server_now'    => date('Y-m-d H:i:s'),
    'fra_24t'       => $fra_24t,
    'sqlite_mtime'  => file_exists($sqlite_sti) ? date('Y-m-d H:i:s', filemtime($sqlite_sti)) : null,
    'strom_time'    => [
        'count'   => count($timer_rows),
        'kwh_sum' => round(array_sum(array_column($timer_rows, 'kwh')), 1),
        'sample'  => array_map(fn($r) => [
            'ts'       => $r['ts'],
            'ts_human' => date('Y-m-d H:i', (int)$r['ts']),
            'kwh_raw'  => $r['kwh'],
            'kwh_div1000' => round((float)$r['kwh'] / 1000, 4),
            'watt_snitt' => $r['watt_snitt'],
        ], array_slice($timer_rows, 0, 5)),
    ],
    'strom_dogn'    => [
        'count'  => count($dogn),
        'sample' => array_slice($dogn, 0, 5),
    ],
    'strom_minutt'  => [
        'count'   => count($minutt_rows),
        'watt_last' => !empty($minutt_rows) ? end($minutt_rows)['watt_snitt'] : null,
    ],
], JSON_PRETTY_PRINT);
