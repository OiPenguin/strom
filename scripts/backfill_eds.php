<?php
declare(strict_types=1);
// Backfill historiske timepriser fra Energi Data Service (NO2) til MariaDB.
// Kjøres via CLI: /opt/plesk/php/8.3/bin/php backfill_eds.php [fra] [til] [eur_nok]
// Eksempel:       backfill_eds.php 2025-12-01 2026-10-31 11.75
//
// Priser lagres som spotpris inkl. 25% mva (uten Tibber-påslag, da STROM_PAASLAG_KR_KWH håndterer det).
// Nettleie bruker gjeldende cache-satser som tilnærming for historiske perioder.

if (php_sapi_name() !== 'cli') { exit; }
require_once dirname(__DIR__) . '/includes/db.php';
require_once dirname(__DIR__) . '/includes/nettleie.php';

$fra_dato = $argv[1] ?? date('Y-m-d', strtotime('-60 days'));
$til_dato = $argv[2] ?? date('Y-m-d', strtotime('-1 day'));
$eur_nok  = isset($argv[3]) ? (float)$argv[3] : 11.75;

$stotte_terskel_eks = defined('STROMSTOTTE_TERSKEL')  ? (float)STROMSTOTTE_TERSKEL  : 0.77;
$stotte_terskel     = round($stotte_terskel_eks * 1.25, 4);
$paaslag            = defined('STROM_PAASLAG_KR_KWH') ? (float)STROM_PAASLAG_KR_KWH : 0.0;
$nettleie_cache     = nettleie_hent_cache();

echo date('d.m.Y H:i:s') . " Backfill EDS priser: $fra_dato – $til_dato (kurs $eur_nok NOK/EUR)\n";

$ins = $strom_pdo->prepare(
    'INSERT IGNORE INTO strom_pris (ts, kr, nivaa, energy_kr)
     VALUES (:ts, :kr, NULL, :energy_kr)'
);

$tz_utc  = new DateTimeZone('UTC');
$tz_oslo = new DateTimeZone('Europe/Oslo');
$ant_ny  = 0;
$alle_datoer = [];

// Hent i bolker på ~30 dager (EDS-API limit)
$cursor   = new DateTimeImmutable($fra_dato . 'T00:00:00', $tz_utc);
$stopp    = (new DateTimeImmutable($til_dato . 'T23:59:59', $tz_utc))->modify('+1 hour');

while ($cursor < $stopp) {
    $chunk_til = min($cursor->modify('+31 days'), $stopp);

    $url = 'https://api.energidataservice.dk/dataset/Elspotprices'
        . '?start=' . urlencode($cursor->format('Y-m-d\TH:i'))
        . '&end='   . urlencode($chunk_til->format('Y-m-d\TH:i'))
        . '&filter=' . urlencode('{"PriceArea":"NO2"}')
        . '&sort=HourUTC%20ASC'
        . '&limit=800';

    $ctx  = stream_context_create(['http' => [
        'timeout'       => 30,
        'header'        => 'User-Agent: lak.kvisle.no-strom/1.0',
        'ignore_errors' => true,
    ]]);
    $svar = @file_get_contents($url, false, $ctx);

    if ($svar === false) {
        echo "FEIL: nettverksfeil for periode " . $cursor->format('Y-m-d') . "\n";
        $cursor = $chunk_til;
        continue;
    }

    $json = json_decode($svar, true);
    if (!isset($json['records'])) {
        echo "FEIL: uventet svar fra EDS – " . substr($svar, 0, 120) . "\n";
        break;
    }

    $chunk_ny = 0;
    foreach ($json['records'] as $r) {
        if (!isset($r['HourUTC'], $r['SpotPriceEUR'])) continue;
        $ts = (int)(new DateTimeImmutable(trim($r['HourUTC']), $tz_utc))->getTimestamp();
        // EUR/MWh → NOK/kWh inkl. 25% mva
        $energy_kr = round((float)$r['SpotPriceEUR'] / 1000.0 * $eur_nok * 1.25, 5);
        $ins->execute([':ts' => $ts, ':kr' => $energy_kr, ':energy_kr' => $energy_kr]);
        if ($ins->rowCount() > 0) {
            $chunk_ny++;
            $dato = (new DateTimeImmutable('@' . $ts))->setTimezone($tz_oslo)->format('Y-m-d');
            $alle_datoer[$dato] = true;
        }
    }

    printf("  %s – %s: %d rader hentet, %d nye\n",
        $cursor->format('Y-m-d'), $chunk_til->format('Y-m-d'),
        count($json['records']), $chunk_ny);
    $ant_ny  += $chunk_ny;
    $cursor   = $chunk_til;
}

echo date('d.m.Y H:i:s') . " $ant_ny nye timepriser lagret totalt\n";

if (empty($alle_datoer)) {
    echo "Alle priser fantes allerede i databasen.\n";
    exit(0);
}

// Beregn strom_dogn.kostnad for berørte dager
echo date('d.m.Y H:i:s') . " Beregner dagskostnad for " . count($alle_datoer) . " dager...\n";

$stmt_timer = $strom_pdo->prepare(
    'SELECT t.ts, t.kwh, p.energy_kr FROM strom_time t
     JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= ? AND t.ts < ?'
);
$upd_dogn = $strom_pdo->prepare('UPDATE strom_dogn SET kostnad = ? WHERE dato = ?');
$oppdatert = 0;

foreach (array_keys($alle_datoer) as $dato) {
    $fra = (int)(new DateTimeImmutable($dato . 'T00:00:00', $tz_oslo))->getTimestamp();
    $til = (int)(new DateTimeImmutable($dato . 'T00:00:00', $tz_oslo))->modify('+1 day')->getTimestamp();
    $stmt_timer->execute([$fra, $til]);
    $rader = $stmt_timer->fetchAll();
    if (empty($rader)) continue;

    $kost = 0.0;
    foreach ($rader as $r) {
        $kwh    = (float)$r['kwh'] / 1000;
        $energy = (float)$r['energy_kr'];
        $nl     = nettleie_energiledd_for_ts((int)$r['ts'], $nettleie_cache);
        $stotte = max(0.0, ($energy - $stotte_terskel) * 0.90);
        $kost  += $kwh * ($energy - $stotte + $nl + $paaslag);
    }
    $upd_dogn->execute([round($kost, 2), $dato]);
    $oppdatert++;
}

echo date('d.m.Y H:i:s') . " Oppdaterte $oppdatert dager i strom_dogn.\n";
echo date('d.m.Y H:i:s') . " Ferdig – neste cron_export synkroniserer til SQLite.\n";
