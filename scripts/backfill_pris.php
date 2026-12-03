<?php
// Henter historiske timepriser fra Tibber API (range, siste 1000 timer ≈ 41 dager)
// og lagrer i strom_pris (INSERT IGNORE – overskriv ikke eksisterende data).
// Oppdaterer strom_dogn.kostnad for berørte dager.
// Kjøres én gang via CLI: /opt/plesk/php/8.3/bin/php backfill_pris.php

if (php_sapi_name() !== 'cli') { exit; }
require_once dirname(__DIR__) . '/includes/db.php';

$TIBBER_URL = 'https://api.tibber.com/v1-beta/gql';

$sporring = <<<'GQL'
{
  viewer {
    homes {
      currentSubscription {
        priceInfo {
          range(resolution: HOURLY, last: 1000) {
            nodes {
              total
              energy
              startsAt
              level
            }
          }
        }
      }
    }
  }
}
GQL;

$body = json_encode(['query' => $sporring]);
$ctx  = stream_context_create(['http' => [
    'method'  => 'POST',
    'header'  => implode("\r\n", [
        'Authorization: Bearer ' . TIBBER_TOKEN,
        'Content-Type: application/json',
        'User-Agent: lak.kvisle.no-strom/1.0',
    ]),
    'content' => $body,
    'timeout' => 30,
    'ignore_errors' => true,
]]);

echo date('H:i:s') . " Henter priser fra Tibber...\n";
$svar = @file_get_contents($TIBBER_URL, false, $ctx);
if ($svar === false) {
    fwrite(STDERR, "Nettverksfeil mot Tibber API\n");
    exit(1);
}
$data = json_decode($svar, true);
if (isset($data['errors'])) {
    fwrite(STDERR, "GraphQL-feil: " . json_encode($data['errors']) . "\n");
    exit(1);
}

$nodes = $data['data']['viewer']['homes'][0]['currentSubscription']['priceInfo']['range']['nodes'] ?? null;
if (!$nodes) {
    fwrite(STDERR, "Ingen nodes i svar: $svar\n");
    exit(1);
}
echo date('H:i:s') . " Mottok " . count($nodes) . " historiske timer\n";

// Sett inn priser – INSERT IGNORE beholder eksisterende rader
$ins = $strom_pdo->prepare(
    'INSERT IGNORE INTO strom_pris (ts, kr, nivaa, energy_kr)
     VALUES (:ts, :kr, :nivaa, :energy_kr)'
);
// Oppdater energy_kr der den mangler på eksisterende rader
$upd_energy = $strom_pdo->prepare(
    'UPDATE strom_pris SET energy_kr = :e WHERE ts = :ts AND energy_kr IS NULL'
);

$ant_ny = $ant_upd_e = 0;
$datoer_berort = [];
$tz = new DateTimeZone('Europe/Oslo');

foreach ($nodes as $p) {
    if (!isset($p['total'], $p['startsAt'])) continue;
    $ts   = (int)(new DateTimeImmutable($p['startsAt']))->getTimestamp();
    $dato = (new DateTimeImmutable($p['startsAt']))->setTimezone($tz)->format('Y-m-d');

    $ins->execute([
        ':ts'        => $ts,
        ':kr'        => (float)$p['total'],
        ':nivaa'     => $p['level'] ?? null,
        ':energy_kr' => isset($p['energy']) ? (float)$p['energy'] : null,
    ]);
    if ($ins->rowCount() > 0) {
        $ant_ny++;
        $datoer_berort[$dato] = true;
    } elseif (isset($p['energy'])) {
        // Eksisterende rad – fyll inn energy_kr om den mangler
        $upd_energy->execute([':e' => (float)$p['energy'], ':ts' => $ts]);
        if ($upd_energy->rowCount() > 0) $ant_upd_e++;
    }
}

echo date('H:i:s') . " $ant_ny nye priser lagret, $ant_upd_e energy_kr fylt inn\n";

// Oppdater strom_dogn.kostnad for berørte dager
$stotte_terskel_eks = defined('STROMSTOTTE_TERSKEL')   ? (float)STROMSTOTTE_TERSKEL   : 0.77;
$stotte_terskel     = round($stotte_terskel_eks * 1.25, 4);
$nettleie_per_kwh   = defined('NETTLEIE_ENERGILEDD')   ? (float)NETTLEIE_ENERGILEDD   : 0.46;
$paaslag            = defined('STROM_PAASLAG_KR_KWH')  ? (float)STROM_PAASLAG_KR_KWH : 0.0;

echo date('H:i:s') . " Beregner dagskostnad for " . count($datoer_berort) . " dager...\n";

$stmt_timer = $strom_pdo->prepare(
    'SELECT t.kwh, p.energy_kr FROM strom_time t
     LEFT JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= ? AND t.ts <= ? AND p.energy_kr IS NOT NULL'
);
$upd_dogn = $strom_pdo->prepare('UPDATE strom_dogn SET kostnad = ? WHERE dato = ?');
$oppdatert_dogn = 0;

foreach (array_keys($datoer_berort) as $dato) {
    $fra = (new DateTimeImmutable($dato . ' 00:00:00', $tz))->getTimestamp();
    $til = (new DateTimeImmutable($dato . ' 23:59:59', $tz))->getTimestamp();

    $stmt_timer->execute([$fra, $til]);
    $rader = $stmt_timer->fetchAll();
    if (empty($rader)) continue;

    $kost = 0.0;
    foreach ($rader as $r) {
        $kwh    = (float)$r['kwh'] / 1000;
        $energy = (float)$r['energy_kr'];
        $stotte = max(0.0, ($energy - $stotte_terskel) * 0.90);
        $kost  += $kwh * ($energy - $stotte + $nettleie_per_kwh + $paaslag);
    }
    $upd_dogn->execute([round($kost, 2), $dato]);
    $oppdatert_dogn++;
}

echo date('H:i:s') . " Oppdaterte kostnad på $oppdatert_dogn dager.\n";
echo date('H:i:s') . " Ferdig.\n";
