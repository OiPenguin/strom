<?php
// Midlertidig diagnostikk – slett etter bruk
// Auth: ?key=<DEPLOY_SECRET fra .env>
require_once dirname(__DIR__) . '/includes/config.php';
$key = defined('STROM_EXPORT_SECRET') ? STROM_EXPORT_SECRET : '';
if (!$key || ($_GET['key'] ?? '') !== $key) {
    http_response_code(403); exit('Ingen tilgang');
}

header('Content-Type: application/json; charset=utf-8');

$sqlite_sti = dirname(__DIR__) . '/data/strom.sqlite';
if (!file_exists($sqlite_sti)) {
    echo json_encode(['feil' => 'strom.sqlite mangler']); exit;
}

$pdo = new PDO('sqlite:' . $sqlite_sti, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);

$tz      = new DateTimeZone('Europe/Oslo');
$naa     = new DateTimeImmutable('now', $tz);
$fra_24t = $naa->getTimestamp() - 86400;
$fra_min = $naa->getTimestamp() - 3600;

$timer_rows  = $pdo->prepare('SELECT ts, kwh, watt_snitt FROM strom_time WHERE ts >= ? ORDER BY ts');
$timer_rows->execute([$fra_24t]);
$timer_rows  = $timer_rows->fetchAll();

$all_time_max = $pdo->query('SELECT MAX(ts) mx, COUNT(*) cnt FROM strom_time')->fetch();
$dogn_rows    = $pdo->query('SELECT dato, kwh FROM strom_dogn ORDER BY dato DESC LIMIT 5')->fetchAll();
$minutt_cnt   = $pdo->prepare('SELECT COUNT(*) FROM strom_minutt WHERE ts >= ?');
$minutt_cnt->execute([$fra_min]);
$minutt_cnt   = $minutt_cnt->fetchColumn();

echo json_encode([
    'server_time'    => date('Y-m-d H:i:s'),
    'fra_24t'        => $fra_24t,
    'fra_24t_human'  => date('Y-m-d H:i', $fra_24t),
    'sqlite_mtime'   => date('Y-m-d H:i:s', filemtime($sqlite_sti)),
    'strom_time_all' => ['max_ts' => $all_time_max['mx'], 'max_human' => date('Y-m-d H:i', (int)$all_time_max['mx']), 'total_count' => $all_time_max['cnt']],
    'strom_time_24h' => ['count' => count($timer_rows), 'sample' => array_map(fn($r) => ['ts' => $r['ts'], 'ts_h' => date('Y-m-d H:i', (int)$r['ts']), 'kwh_raw' => $r['kwh'], 'kwh_div1000' => round((float)$r['kwh']/1000, 4)], array_slice($timer_rows, -5))],
    'strom_dogn'     => ['count' => count($dogn_rows), 'rows' => $dogn_rows],
    'minutt_last_1h' => $minutt_cnt,
], JSON_PRETTY_PRINT);
