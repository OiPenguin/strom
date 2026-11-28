<?php
// Eksporterer strom-data fra MariaDB til SQLite for web-dashboard.
// Kjøres av Plesk-cron hvert minutt.
// Nødvendig fordi CageFS-proxy blokkerer web-PHP fra å nå MariaDB direkte.
// CLI-only.

if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

require_once dirname(__DIR__) . '/includes/config.php';

// SQLite-destinasjon: cage-visible httpdocs/strom/data/
// Fungerer fra begge stier: httpdocs/strom/ (cage-visible) og lak.kvisle.no/strom/ (SSH-deployed)
$strom_rot = dirname(__DIR__);
if (defined('STROM_DATA_PATH')) {
    $maal_dir = STROM_DATA_PATH;
} elseif (strpos($strom_rot, '/httpdocs/') !== false) {
    $maal_dir = $strom_rot . '/data';                                 // kjører fra cage-visible
} else {
    $maal_dir = dirname($strom_rot) . '/httpdocs/strom/data';         // kjører fra SSH-deployed
}

if (!is_dir($maal_dir)) {
    if (!mkdir($maal_dir, 0755, true)) {
        fwrite(STDERR, "cron_export: kan ikke opprette katalog: $maal_dir\n");
        exit(1);
    }
}

$sqlite_sti = $maal_dir . '/strom.sqlite';
$tmp_sti    = $maal_dir . '/strom.sqlite.tmp';

// Koble til MariaDB
try {
    $pdo = new PDO(
        'mysql:host=' . STROM_DB_HOST . ';port=' . STROM_DB_PORT
        . ';dbname=' . STROM_DB_NAME . ';charset=utf8mb4',
        STROM_DB_USER,
        STROM_DB_PASS,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
} catch (PDOException $e) {
    fwrite(STDERR, "cron_export: MariaDB-feil: " . $e->getMessage() . "\n");
    exit(1);
}

// Skriv til midlertidig fil, rename atomisk til endelig
if (file_exists($tmp_sti)) unlink($tmp_sti);

$sq = new PDO('sqlite:' . $tmp_sti, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$sq->exec('PRAGMA journal_mode=WAL');
$sq->exec('PRAGMA synchronous=NORMAL');

// ── Skjema ────────────────────────────────────────────────────────────────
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

// ── Hjelpefunksjon ────────────────────────────────────────────────────────
function eksporter(PDO $fra, PDO $til, string $tabell, string $where = ''): int
{
    $sql   = "SELECT * FROM {$tabell}" . ($where !== '' ? " WHERE $where" : '');
    $rader = $fra->query($sql)->fetchAll();
    if (empty($rader)) return 0;
    $kolonner = implode(',', array_keys($rader[0]));
    $params   = implode(',', array_fill(0, count($rader[0]), '?'));
    $ins = $til->prepare("INSERT OR REPLACE INTO {$tabell} ({$kolonner}) VALUES ({$params})");
    $til->beginTransaction();
    foreach ($rader as $rad) {
        $ins->execute(array_values($rad));
    }
    $til->commit();
    return count($rader);
}

// ── Eksporter tabeller ────────────────────────────────────────────────────
$grense_raa_ms = (time() - 14 * 86400) * 1000;
$grense_minutt = time() - 2 * 86400;
$grense_time   = time() - 7 * 86400;
$grense_dogn   = date('Y-m-d', time() - 30 * 86400);
$grense_pris   = time() - 86400;
$grense_temp   = time() - 7 * 86400;

$ant_raa    = eksporter($pdo, $sq, 'strom_raa',    "ts >= $grense_raa_ms");
$ant_minutt = eksporter($pdo, $sq, 'strom_minutt', "ts >= $grense_minutt");
$ant_time   = eksporter($pdo, $sq, 'strom_time',   "ts >= $grense_time");
$ant_dogn   = eksporter($pdo, $sq, 'strom_dogn',   "dato >= '$grense_dogn'");
$ant_pris   = eksporter($pdo, $sq, 'strom_pris',   "ts >= $grense_pris");
$ant_temp   = eksporter($pdo, $sq, 'strom_temp',   "ts >= $grense_temp");
eksporter($pdo, $sq, 'strom_status', '');

// Lukk SQLite-tilkobling før rename
unset($sq);

// Atomisk rename
if (!rename($tmp_sti, $sqlite_sti)) {
    fwrite(STDERR, "cron_export: rename feilet: $tmp_sti -> $sqlite_sti\n");
    exit(1);
}

echo date('H:i:s') . " cron_export OK:"
    . " raa=$ant_raa minutt=$ant_minutt time=$ant_time"
    . " dogn=$ant_dogn pris=$ant_pris temp=$ant_temp\n";
