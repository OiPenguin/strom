<?php
// Leser strom-data fra MariaDB og sender til web-PHP via HTTP POST.
// web-PHP (api/update_sqlite.php) skriver data til SQLite inne i CageFS.
// Kjøres av Plesk-cron hvert minutt som CLI-PHP (utenfor CageFS).

if (php_sapi_name() !== 'cli') { http_response_code(403); exit; }

require_once dirname(__DIR__) . '/includes/config.php';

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

// Importer ventende EDS-priser fra web-endpoint (inject_eds_pris.php)
$pending_sti = dirname(__DIR__) . '/data/eds_pris_pending.json';
if (is_file($pending_sti)) {
    $rader = json_decode(file_get_contents($pending_sti), true) ?? [];
    unlink($pending_sti);
    if (!empty($rader)) {
        $ins_eds = $pdo->prepare(
            'INSERT IGNORE INTO strom_pris (ts, kr, nivaa, energy_kr) VALUES (:ts, :kr, NULL, :energy_kr)'
        );
        $ant_eds = 0;
        foreach ($rader as $r) {
            if (!isset($r['ts'], $r['kr'])) continue;
            $ins_eds->execute([':ts' => (int)$r['ts'], ':kr' => (float)$r['kr'], ':energy_kr' => (float)$r['energy_kr']]);
            if ($ins_eds->rowCount() > 0) $ant_eds++;
        }
        echo date('H:i:s') . " cron_export: importerte $ant_eds EDS-priser fra pending-fil\n";
    }
}

// Datavinduer
$grense_raa_ms = (time() - 2 * 86400) * 1000;   // 48 timer (ms)
$grense_minutt = time() - 7 * 86400;
$grense_time   = time() - 30 * 86400;
$grense_dogn   = date('Y-m-d', time() - 365 * 86400);
$grense_pris   = time() - 35 * 86400;
$grense_temp   = time() - 30 * 86400;

$data = [
    'strom_raa'    => $pdo->query("SELECT * FROM strom_raa    WHERE ts >= $grense_raa_ms")->fetchAll(),
    'strom_minutt' => $pdo->query("SELECT * FROM strom_minutt WHERE ts >= $grense_minutt")->fetchAll(),
    'strom_time'   => $pdo->query("SELECT * FROM strom_time   WHERE ts >= $grense_time")->fetchAll(),
    'strom_dogn'   => $pdo->query("SELECT * FROM strom_dogn   WHERE dato >= '$grense_dogn'")->fetchAll(),
    'strom_pris'   => $pdo->query("SELECT * FROM strom_pris   WHERE ts >= $grense_pris")->fetchAll(),
    'strom_temp'   => $pdo->query("SELECT * FROM strom_temp   WHERE ts >= $grense_temp")->fetchAll(),
    'strom_kurs'   => $pdo->query("SELECT * FROM strom_kurs ORDER BY nr")->fetchAll(),
    'strom_status' => $pdo->query("SELECT * FROM strom_status")->fetchAll(),
];
unset($pdo);

$json   = json_encode($data);
if (!defined('STROM_EXPORT_SECRET') || !STROM_EXPORT_SECRET) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " FEIL: STROM_EXPORT_SECRET ikke definert i config.php\n");
    exit(1);
}
$secret = STROM_EXPORT_SECRET;
$sig    = hash_hmac('sha256', $json, $secret);   // sign JSON før gzip
$kropp  = gzencode($json, 6);

$url = defined('STROM_WEB_URL')
    ? STROM_WEB_URL . '/api/update_sqlite.php'
    : 'https://lak.kvisle.no/strom/api/update_sqlite.php';

$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => $kropp,
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT        => 30,
    CURLOPT_HTTPHEADER     => [
        'Content-Type: application/octet-stream',
        'X-Export-Sig: ' . $sig,
    ],
]);
$svar = curl_exec($ch);
$kode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$feil = curl_error($ch);
curl_close($ch);

if ($kode !== 200) {
    fwrite(STDERR, "cron_export: HTTP $kode fra update_sqlite: $svar $feil\n");
    exit(1);
}

$res = json_decode($svar, true);
$ant = $res['antall'] ?? [];
echo date('H:i:s') . " cron_export OK:"
    . " raa=" . ($ant['strom_raa'] ?? '?')
    . " minutt=" . ($ant['strom_minutt'] ?? '?')
    . " time=" . ($ant['strom_time'] ?? '?')
    . " dogn=" . ($ant['strom_dogn'] ?? '?')
    . " pris=" . ($ant['strom_pris'] ?? '?')
    . " temp=" . ($ant['strom_temp'] ?? '?')
    . " kurs=" . ($ant['strom_kurs'] ?? '?')
    . "\n";
