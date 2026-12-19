<?php
// Sporer elbil-ladeøkter. Estimerer kWh fra ampere × 230V × tid.
// Krever innlogget bruker – ikke tilgjengelig via CLI.

if (php_sapi_name() === 'cli') { http_response_code(403); exit; }

require_once dirname(__DIR__) . '/includes/db.php';
session_start_sikker();
krev_innlogging();

header('Content-Type: application/json; charset=utf-8');

$sti = dirname(__DIR__) . '/data/elbil.sqlite';
try {
    $db = new PDO('sqlite:' . $sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA journal_mode=WAL');
    $db->exec('CREATE TABLE IF NOT EXISTS lading (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        ts_start  INTEGER NOT NULL,
        ts_stopp  INTEGER,
        ampere    INTEGER NOT NULL DEFAULT 16,
        kwh_est   REAL,
        kommentar TEXT
    )');
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['feil' => 'Databasefeil']);
    exit;
}

$action = $_POST['action'] ?? $_GET['action'] ?? 'status';

function aktiv_sesjon(PDO $db): ?array {
    $r = $db->query('SELECT * FROM lading WHERE ts_stopp IS NULL ORDER BY ts_start DESC LIMIT 1')->fetch();
    return $r ?: null;
}

function maned_stats(PDO $db): array {
    $start = mktime(0, 0, 0, (int)date('n'), 1);
    $st = $db->prepare('SELECT COUNT(*) AS antall, SUM(kwh_est) AS kwh FROM lading WHERE ts_start >= ? AND ts_stopp IS NOT NULL');
    $st->execute([$start]);
    return $st->fetch();
}

if ($action === 'status') {
    $sesjon = aktiv_sesjon($db);
    $maned  = maned_stats($db);
    $siste  = $db->query('SELECT * FROM lading WHERE ts_stopp IS NOT NULL ORDER BY ts_stopp DESC LIMIT 1')->fetch() ?: null;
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
        echo json_encode(['feil' => 'Lading allerede aktiv']);
        exit;
    }
    $ampere = max(6, min(32, (int)($_POST['ampere'] ?? 16)));
    $db->prepare('INSERT INTO lading (ts_start, ampere) VALUES (?, ?)')->execute([time(), $ampere]);
    echo json_encode(['ok' => true, 'sesjon' => aktiv_sesjon($db)]);
    exit;
}

if ($action === 'stopp') {
    $sesjon = aktiv_sesjon($db);
    if (!$sesjon) {
        echo json_encode(['feil' => 'Ingen aktiv lading']);
        exit;
    }
    $ts_stopp = time();
    $timer    = ($ts_stopp - (int)$sesjon['ts_start']) / 3600;
    $kwh_est  = round((int)$sesjon['ampere'] * 230 * $timer / 1000, 3);
    $db->prepare('UPDATE lading SET ts_stopp=?, kwh_est=? WHERE id=?')
       ->execute([$ts_stopp, $kwh_est, (int)$sesjon['id']]);
    echo json_encode(['ok' => true, 'kwh_est' => $kwh_est, 'varighet_min' => round($timer * 60)]);
    exit;
}

if ($action === 'historikk') {
    $n = min(50, max(1, (int)($_GET['n'] ?? 20)));
    $rader = $db->query('SELECT * FROM lading ORDER BY ts_start DESC LIMIT ' . $n)->fetchAll();
    echo json_encode(['rader' => $rader]);
    exit;
}

http_response_code(400);
echo json_encode(['feil' => 'Ukjent action']);
