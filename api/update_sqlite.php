<?php
// Web-PHP endpoint: tar imot eksportdata fra cron_export (CLI-PHP), skriver SQLite.
// CLI-PHP kan lese MariaDB men ikke skrive til cage-filsystemet.
// Denne kjøres inni CageFS og kan skrive til data/strom.sqlite.

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Kun POST');
}

require_once dirname(__DIR__) . '/includes/config.php';

$kropp  = file_get_contents('php://input');
$sig    = $_SERVER['HTTP_X_EXPORT_SIG'] ?? '';
$secret = defined('STROM_EXPORT_SECRET') ? STROM_EXPORT_SECRET : 'cd50d0a93d727dc853a2c74452569865c28a65a40312e5cb3b6ca31816de3fb7';

$forventet = hash_hmac('sha256', $kropp, $secret);
if (!$sig || !hash_equals($forventet, $sig)) {
    $logg_dir = dirname(__DIR__) . '/logs';
    if (!is_dir($logg_dir)) mkdir($logg_dir, 0755, true);
    file_put_contents($logg_dir . '/export_debug.log',
        date('[Y-m-d H:i:s]')
        . ' kropp_len=' . strlen($kropp)
        . ' secret_kilde=' . (defined('STROM_EXPORT_SECRET') ? 'config' : 'hardkodet')
        . ' forventet=' . substr($forventet, 0, 12) . '...'
        . ' mottatt_sig=' . substr($sig, 0, 12) . '...'
        . "\n", FILE_APPEND);
    http_response_code(403);
    exit('Ugyldig signatur');
}

$json = gzdecode($kropp);
if ($json === false) { http_response_code(400); exit('Dekompresjonfeil'); }

$data = json_decode($json, true);
if (!is_array($data)) { http_response_code(400); exit('Ugyldig JSON'); }

$strom_rot = dirname(__DIR__);
$maal_dir  = $strom_rot . '/data';
if (!is_dir($maal_dir)) mkdir($maal_dir, 0755, true);

$sqlite_sti = $maal_dir . '/strom.sqlite';
$tmp_sti    = $maal_dir . '/strom.sqlite.tmp';

if (file_exists($tmp_sti)) unlink($tmp_sti);

$sq = new PDO('sqlite:' . $tmp_sti, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$sq->exec('PRAGMA journal_mode=WAL');
$sq->exec('PRAGMA synchronous=NORMAL');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_raa (
    ts INTEGER PRIMARY KEY, watt INTEGER, kwh_i_dag REAL,
    i1 REAL, i3 REAL, u1 REAL, u2 REAL, u3 REAL)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_minutt (
    ts INTEGER PRIMARY KEY, n INTEGER,
    watt_snitt INTEGER, watt_min INTEGER, watt_maks INTEGER,
    i1_snitt REAL, i1_maks REAL, i3_snitt REAL, i3_maks REAL)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_time (
    ts INTEGER PRIMARY KEY, kwh REAL,
    watt_snitt INTEGER, watt_lav INTEGER, watt_topp INTEGER,
    i1_snitt REAL, i3_snitt REAL, n_min INTEGER, kilde TEXT)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_dogn (
    dato TEXT PRIMARY KEY, kwh REAL,
    grunnlast INTEGER, topp INTEGER, utetemp REAL, kostnad REAL)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_pris (
    ts INTEGER PRIMARY KEY, kr REAL, nivaa TEXT)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_temp (
    ts INTEGER PRIMARY KEY, temp REAL)');

$sq->exec('CREATE TABLE IF NOT EXISTS strom_status (
    nokkel TEXT PRIMARY KEY, verdi TEXT, oppdatert TEXT)');

function skriv_tabell(PDO $sq, string $tabell, array $rader): int
{
    if (empty($rader)) return 0;
    $kolonner = implode(',', array_keys($rader[0]));
    $params   = implode(',', array_fill(0, count($rader[0]), '?'));
    $ins = $sq->prepare("INSERT OR REPLACE INTO {$tabell} ({$kolonner}) VALUES ({$params})");
    $sq->beginTransaction();
    foreach ($rader as $rad) {
        $ins->execute(array_values($rad));
    }
    $sq->commit();
    return count($rader);
}

$antall = [];
foreach (['strom_raa', 'strom_minutt', 'strom_time', 'strom_dogn',
          'strom_pris', 'strom_temp', 'strom_status'] as $t) {
    $antall[$t] = isset($data[$t]) ? skriv_tabell($sq, $t, $data[$t]) : 0;
}

unset($sq);

if (!rename($tmp_sti, $sqlite_sti)) {
    http_response_code(500);
    exit('Rename feilet');
}

http_response_code(200);
echo json_encode(['ok' => true, 'antall' => $antall]);
