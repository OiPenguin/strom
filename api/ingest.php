<?php
// POST /strom/api/ingest
// Tar imot måledata fra e12b og lagrer i strom-databasen.
// Ingen session-auth – bruker Bearer-nøkkel fra config.

require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/aggreger.php';

header('Content-Type: application/json; charset=utf-8');

// ── Autentisering ────────────────────────────────────────────────────────────
$auth = $_SERVER['HTTP_AUTHORIZATION'] ?? getallheaders()['Authorization'] ?? '';
if (!hash_equals('Bearer ' . STROM_INGEST_NOKKEL, $auth)) {
    http_response_code(401);
    echo json_encode(['feil' => 'Uautorisert']);
    exit;
}

// ── Kun POST ─────────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['feil' => 'Kun POST']);
    exit;
}

// ── Les body ─────────────────────────────────────────────────────────────────
$raa = file_get_contents('php://input');
if (strlen($raa) > 2 * 1024 * 1024) { // maks 2 MB
    http_response_code(413);
    echo json_encode(['feil' => 'For stor body']);
    exit;
}

$data = json_decode($raa, true);
if (!is_array($data)) {
    http_response_code(400);
    echo json_encode(['feil' => 'Ugyldig JSON']);
    exit;
}

$malinger = $data['malinger'] ?? [];
$trinn    = $data['trinn']    ?? [];
$grense   = (time() + 3600) * 1000; // avvis målinger mer enn 1 time frem i tid

// ── Lagre rådata ──────────────────────────────────────────────────────────────
$lagret_ts    = [];
$sist_ts_ms   = null;

if (!empty($malinger) && is_array($malinger)) {
    $ins = $strom_pdo->prepare(
        'INSERT INTO strom_raa (ts, watt, kwh_i_dag, i1, i3, u1, u2, u3)
         VALUES (:ts, :watt, :kwh, :i1, :i3, :u1, :u2, :u3)
         ON DUPLICATE KEY UPDATE
           watt=VALUES(watt), kwh_i_dag=VALUES(kwh_i_dag),
           i1=VALUES(i1), i3=VALUES(i3),
           u1=VALUES(u1), u2=VALUES(u2), u3=VALUES(u3)'
    );

    $strom_pdo->beginTransaction();
    foreach ($malinger as $m) {
        $ts = isset($m['ts']) ? (int)$m['ts'] : 0;
        if ($ts <= 0 || $ts > $grense) continue;
        $ins->execute([
            ':ts'   => $ts,
            ':watt' => (int)($m['watt']      ?? 0),
            ':kwh'  => (float)($m['kwh_i_dag'] ?? 0),
            ':i1'   => isset($m['i1'])  ? (float)$m['i1']  : null,
            ':i3'   => isset($m['i3'])  ? (float)$m['i3']  : null,
            ':u1'   => isset($m['u1'])  ? (float)$m['u1']  : null,
            ':u2'   => isset($m['u2'])  ? (float)$m['u2']  : null,
            ':u3'   => isset($m['u3'])  ? (float)$m['u3']  : null,
        ]);
        $lagret_ts[] = (int)floor($ts / 1000); // sekunder for aggregering
        if ($sist_ts_ms === null || $ts > $sist_ts_ms) $sist_ts_ms = $ts;
    }
    $strom_pdo->commit();
}

// ── Lagre trinn ───────────────────────────────────────────────────────────────
if (!empty($trinn) && is_array($trinn)) {
    $ins = $strom_pdo->prepare(
        'INSERT INTO strom_trinn (ts, endring_w, watt_for, watt_etter, endring_i1, endring_i3)
         VALUES (:ts, :dw, :for, :etter, :di1, :di3)
         ON DUPLICATE KEY UPDATE
           endring_w=VALUES(endring_w), watt_for=VALUES(watt_for),
           watt_etter=VALUES(watt_etter)'
    );
    $strom_pdo->beginTransaction();
    foreach ($trinn as $t) {
        $ts = isset($t['ts']) ? (int)$t['ts'] : 0;
        if ($ts <= 0 || $ts > $grense) continue;
        $ins->execute([
            ':ts'    => $ts,
            ':dw'    => (int)($t['endring_w']   ?? 0),
            ':for'   => (int)($t['watt_for']     ?? 0),
            ':etter' => (int)($t['watt_etter']   ?? 0),
            ':di1'   => isset($t['endring_i1']) ? (float)$t['endring_i1'] : null,
            ':di3'   => isset($t['endring_i3']) ? (float)$t['endring_i3'] : null,
        ]);
    }
    $strom_pdo->commit();
}

// ── Rydd rådata eldre enn 14 dager ───────────────────────────────────────────
_rydd_raa_hvis_tid($strom_pdo);

// ── Aggreger berørte minutter/timer/døgn ─────────────────────────────────────
if (!empty($lagret_ts)) {
    $ts_min = min($lagret_ts);
    $ts_max = max($lagret_ts);
    aggreger_fra_til($strom_pdo, $ts_min, $ts_max);
}

// ── Oppdater status ───────────────────────────────────────────────────────────
if ($sist_ts_ms !== null) {
    $strom_pdo->prepare(
        'INSERT INTO strom_status (nokkel, verdi) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE verdi=VALUES(verdi)'
    )->execute(['siste_ingest_ts', (string)$sist_ts_ms]);
    $strom_pdo->prepare(
        'INSERT INTO strom_status (nokkel, verdi) VALUES (?, NOW())
         ON DUPLICATE KEY UPDATE verdi=NOW()'
    )->execute(['siste_ingest_tid']);
}

echo json_encode(['ok' => true, 'sist_ts' => $sist_ts_ms]);

// ─────────────────────────────────────────────────────────────────────────────

function _rydd_raa_hvis_tid(PDO $pdo): void {
    // Maks én gang per time
    $stmt = $pdo->prepare("SELECT verdi FROM strom_status WHERE nokkel = 'sist_ryddet'");
    $stmt->execute();
    $rad = $stmt->fetch();
    if ($rad && strtotime($rad['verdi']) > time() - 3600) return;

    $grense_ms = (time() - 14 * 86400) * 1000;
    $pdo->prepare('DELETE FROM strom_raa WHERE ts < ?')->execute([$grense_ms]);
    $pdo->prepare(
        "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_ryddet', NOW())
         ON DUPLICATE KEY UPDATE verdi=NOW()"
    )->execute();
}
