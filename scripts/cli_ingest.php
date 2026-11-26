<?php
// CLI-ingest: leser JSON fra stdin, skriver til strom-DB.
// Kjøres via SSH fra e12b – ingen HTTP-auth nødvendig.
// Bruk: echo '<json>' | php cli_ingest.php

require_once dirname(__DIR__) . '/includes/config.php';
require_once dirname(__DIR__) . '/includes/aggreger.php';

try {
    $strom_pdo = new PDO(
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
    $strom_pdo->exec("SET time_zone = '+00:00'");
} catch (PDOException $e) {
    fwrite(STDERR, "Databasefeil: " . $e->getMessage() . "\n");
    exit(1);
}

$raa = file_get_contents('php://stdin');
if (strlen($raa) > 2 * 1024 * 1024) {
    fwrite(STDERR, "For stor input\n");
    exit(1);
}

$data = json_decode($raa, true);
if (!is_array($data)) {
    fwrite(STDERR, "Ugyldig JSON\n");
    exit(1);
}

$malinger = $data['malinger'] ?? [];
$trinn    = $data['trinn']    ?? [];
$grense   = (time() + 3600) * 1000;

$lagret_ts  = [];
$sist_ts_ms = null;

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
            ':watt' => (int)($m['watt']       ?? 0),
            ':kwh'  => (float)($m['kwh_i_dag'] ?? 0),
            ':i1'   => isset($m['i1'])  ? (float)$m['i1']  : null,
            ':i3'   => isset($m['i3'])  ? (float)$m['i3']  : null,
            ':u1'   => isset($m['u1'])  ? (float)$m['u1']  : null,
            ':u2'   => isset($m['u2'])  ? (float)$m['u2']  : null,
            ':u3'   => isset($m['u3'])  ? (float)$m['u3']  : null,
        ]);
        $lagret_ts[] = (int)floor($ts / 1000);
        if ($sist_ts_ms === null || $ts > $sist_ts_ms) $sist_ts_ms = $ts;
    }
    $strom_pdo->commit();
}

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

_rydd_raa_hvis_tid($strom_pdo);

if (!empty($lagret_ts)) {
    aggreger_fra_til($strom_pdo, min($lagret_ts), max($lagret_ts));
}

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

function _rydd_raa_hvis_tid(PDO $pdo): void {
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
