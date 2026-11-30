<?php
// Sporer varmepumpe-sesjoner. kWh estimeres fra watt_est × tid.
// Krever innlogget bruker – ikke tilgjengelig via CLI.

if (php_sapi_name() === 'cli') { http_response_code(403); exit; }

require_once dirname(__DIR__) . '/includes/db.php';
session_start_sikker();
krev_innlogging();

header('Content-Type: application/json; charset=utf-8');

$sti = dirname(__DIR__) . '/data/varmepumpe.sqlite';
try {
    $db = new PDO('sqlite:' . $sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('CREATE TABLE IF NOT EXISTS sesjon (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        ts_start  INTEGER NOT NULL,
        ts_stopp  INTEGER,
        modus     TEXT NOT NULL DEFAULT \'varme\',
        watt_est  INTEGER,
        kwh_est   REAL,
        kommentar TEXT
    )');
} catch (\Throwable) {
    http_response_code(500);
    echo json_encode(['feil' => 'Databasefeil']);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'status';

function aktiv_sesjon(PDO $db): ?array {
    $r = $db->query('SELECT * FROM sesjon WHERE ts_stopp IS NULL ORDER BY ts_start DESC LIMIT 1')->fetch();
    return $r ?: null;
}

function maned_stats(PDO $db): array {
    $start = mktime(0, 0, 0, (int)date('n'), 1);
    $st = $db->prepare('SELECT COUNT(*) AS antall, SUM(kwh_est) AS kwh FROM sesjon WHERE ts_start >= ? AND ts_stopp IS NOT NULL');
    $st->execute([$start]);
    return $st->fetch();
}

if ($action === 'status') {
    $sesjon = aktiv_sesjon($db);
    $maned  = maned_stats($db);
    $siste  = $db->query('SELECT * FROM sesjon WHERE ts_stopp IS NOT NULL ORDER BY ts_stopp DESC LIMIT 1')->fetch() ?: null;
    echo json_encode([
        'sesjon'       => $sesjon,
        'maned_antall' => (int)($maned['antall'] ?? 0),
        'maned_kwh'    => round((float)($maned['kwh'] ?? 0), 2),
        'siste'        => $siste,
    ]);
    exit;
}

if ($action === 'start') {
    if (aktiv_sesjon($db)) {
        echo json_encode(['feil' => 'Sesjon allerede aktiv']);
        exit;
    }
    $modus    = in_array($_POST['modus'] ?? 'varme', ['varme','kjoling','vifte']) ? $_POST['modus'] : 'varme';
    $watt_est = isset($_POST['watt_est']) && (int)$_POST['watt_est'] > 0 ? (int)$_POST['watt_est'] : null;
    $ts_start = isset($_POST['ts_start']) && (int)$_POST['ts_start'] > 0
        ? min(time(), (int)$_POST['ts_start'])  // ikke tillat fremtidig tid
        : time();
    $db->prepare('INSERT INTO sesjon (ts_start, modus, watt_est) VALUES (?, ?, ?)')->execute([$ts_start, $modus, $watt_est]);
    echo json_encode(['ok' => true, 'sesjon' => aktiv_sesjon($db)]);
    exit;
}

if ($action === 'stopp') {
    $sesjon = aktiv_sesjon($db);
    if (!$sesjon) {
        echo json_encode(['feil' => 'Ingen aktiv sesjon']);
        exit;
    }
    $ts_stopp = time();
    $timer    = ($ts_stopp - (int)$sesjon['ts_start']) / 3600;
    $kwh_est  = $sesjon['watt_est'] ? round((int)$sesjon['watt_est'] * $timer / 1000, 3) : null;
    $db->prepare('UPDATE sesjon SET ts_stopp=?, kwh_est=? WHERE id=?')
       ->execute([$ts_stopp, $kwh_est, (int)$sesjon['id']]);
    echo json_encode(['ok' => true, 'kwh_est' => $kwh_est, 'varighet_min' => round($timer * 60)]);
    exit;
}

if ($action === 'historikk') {
    $n = min(50, max(1, (int)($_GET['n'] ?? 20)));
    $rader = $db->query('SELECT * FROM sesjon ORDER BY ts_start DESC LIMIT ' . $n)->fetchAll();
    echo json_encode(['rader' => $rader]);
    exit;
}

http_response_code(400);
echo json_encode(['feil' => 'Ukjent action']);
