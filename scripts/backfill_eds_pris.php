<?php
// Henter historiske timepriser fra Energi Data Service (energidataservice.dk)
// for NO2-prissonen og lagrer i strom_pris.
// Brukes for perioder der Tibber ikke har historikk (mer enn ~31 dager tilbake).
// Kjøres én gang via CLI:
//   /opt/plesk/php/8.3/bin/php backfill_eds_pris.php [fra-dato] [til-dato] [eur-nok-kurs]
// Eksempel: php backfill_eds_pris.php 2026-11-01 2026-11-15 11.75

if (php_sapi_name() !== 'cli') { exit; }
require_once dirname(__DIR__) . '/includes/db.php';

$fra_dato = $argv[1] ?? '2026-11-01';
$til_dato = $argv[2] ?? '2026-11-15';
$eur_nok  = isset($argv[3]) ? (float)$argv[3] : 11.75;

if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $fra_dato) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $til_dato)) {
    fwrite(STDERR, "Ugyldig dato-format. Bruk YYYY-MM-DD.\n");
    exit(1);
}

echo date('H:i:s') . " Backfill EDS-priser: $fra_dato – $til_dato (kurs: {$eur_nok} NOK/EUR)\n";

$tz = new DateTimeZone('Europe/Oslo');
$fra_ts = (int)(new DateTimeImmutable($fra_dato . 'T00:00:00', $tz))->getTimestamp();
$til_ts = (int)(new DateTimeImmutable($til_dato . 'T23:59:59', $tz))->getTimestamp();

$sj = $strom_pdo->prepare('SELECT COUNT(*) FROM strom_pris WHERE ts >= ? AND ts <= ?');
$sj->execute([$fra_ts, $til_ts]);
echo date('H:i:s') . " Eksisterende rader i perioden: " . (int)$sj->fetchColumn() . "\n";

// EDS-parametere: start/end er lokaltid (CET/CEST)
$neste_dag = date('Y-m-d', strtotime($til_dato . ' +1 day'));
$url = 'https://api.energidataservice.dk/dataset/Elspotprices'
    . '?start=' . urlencode($fra_dato . 'T00:00')
    . '&end='   . urlencode($neste_dag . 'T00:00')
    . '&filter=' . urlencode('{"PriceArea":"NO2"}')
    . '&sort=HourUTC%20ASC'
    . '&limit=500';

echo date('H:i:s') . " Henter fra EDS...\n";

$ctx = stream_context_create(['http' => [
    'timeout' => 30,
    'header'  => 'User-Agent: lak.kvisle.no-strom/1.0',
    'ignore_errors' => true,
]]);
$svar = @file_get_contents($url, false, $ctx);
if ($svar === false) {
    fwrite(STDERR, "Nettverksfeil mot EDS\n");
    exit(1);
}

$json = json_decode($svar, true);
if (!isset($json['records'])) {
    fwrite(STDERR, "Uventet svar fra EDS: " . substr($svar, 0, 300) . "\n");
    exit(1);
}

echo date('H:i:s') . " Mottok " . count($json['records']) . " rader\n";

$ins = $strom_pdo->prepare(
    'INSERT IGNORE INTO strom_pris (ts, kr, nivaa, energy_kr) VALUES (:ts, :kr, :nivaa, :energy_kr)'
);

$ant_ny = 0;
$datoer_berort = [];

foreach ($json['records'] as $r) {
    if (!isset($r['HourUTC'], $r['SpotPriceEUR'])) continue;

    $tid     = new DateTimeImmutable(trim($r['HourUTC']), new DateTimeZone('UTC'));
    $ts      = (int)$tid->getTimestamp();
    $dato    = $tid->setTimezone($tz)->format('Y-m-d');
    $nok_kwh = round((float)$r['SpotPriceEUR'] / 1000.0 * $eur_nok, 5);

    $ins->execute([':ts' => $ts, ':kr' => $nok_kwh, ':nivaa' => null, ':energy_kr' => $nok_kwh]);
    if ($ins->rowCount() > 0) {
        $ant_ny++;
        $datoer_berort[$dato] = true;
    }
}

echo date('H:i:s') . " $ant_ny nye priser lagret for " . count($datoer_berort) . " dager\n";

if (empty($datoer_berort)) {
    echo date('H:i:s') . " Ferdig (ingen nye rader).\n";
    exit(0);
}

// Oppdater strom_dogn.kostnad for berørte dager
$stotte_terskel_eks = defined('STROMSTOTTE_TERSKEL')   ? (float)STROMSTOTTE_TERSKEL   : 0.77;
$stotte_terskel     = round($stotte_terskel_eks * 1.25, 4);
$nettleie_per_kwh   = defined('NETTLEIE_ENERGILEDD')   ? (float)NETTLEIE_ENERGILEDD   : 0.46;
$paaslag            = defined('STROM_PAASLAG_KR_KWH')  ? (float)STROM_PAASLAG_KR_KWH : 0.0;

$stmt_timer = $strom_pdo->prepare(
    'SELECT t.kwh, p.energy_kr FROM strom_time t
     LEFT JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= ? AND t.ts <= ? AND p.energy_kr IS NOT NULL'
);
$upd_dogn = $strom_pdo->prepare('UPDATE strom_dogn SET kostnad = ? WHERE dato = ?');
$oppdatert_dogn = 0;

foreach (array_keys($datoer_berort) as $dato) {
    $d_fra = (new DateTimeImmutable($dato . 'T00:00:00', $tz))->getTimestamp();
    $d_til = (new DateTimeImmutable($dato . 'T23:59:59', $tz))->getTimestamp();

    $stmt_timer->execute([$d_fra, $d_til]);
    $rader = $stmt_timer->fetchAll();
    if (empty($rader)) continue;

    $kost = 0.0;
    foreach ($rader as $t) {
        $kwh    = (float)$t['kwh'] / 1000;
        $energy = (float)$t['energy_kr'];
        $stotte = max(0.0, ($energy - $stotte_terskel) * 0.90);
        $kost  += $kwh * ($energy - $stotte + $nettleie_per_kwh + $paaslag);
    }
    $upd_dogn->execute([round($kost, 2), $dato]);
    $oppdatert_dogn++;
}

echo date('H:i:s') . " Oppdaterte kostnad på $oppdatert_dogn dager.\n";
echo date('H:i:s') . " Ferdig.\n";
