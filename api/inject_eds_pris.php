<?php
// Engangsscript: henter historiske timepriser fra Energi Data Service (NO2-sone)
// og lagrer dem i data/eds_pris_pending.json for import av cron_export.php.
// Autentiserer via DEPLOY_SECRET fra .env.
// Kall: https://lak.kvisle.no/strom/api/inject_eds_pris.php?key=SECRET&fra=2026-11-01&til=2026-11-15&kurs=11.75

$env_sti = dirname(__DIR__) . '/.env';
$deploy_secret = '';
if (is_file($env_sti)) {
    foreach (file($env_sti, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linje) {
        if (str_starts_with($linje, 'DEPLOY_SECRET=')) {
            $deploy_secret = trim(substr($linje, 14));
            break;
        }
    }
}

$key = $_GET['key'] ?? '';
if (!$deploy_secret || !hash_equals($deploy_secret, $key)) {
    http_response_code(403);
    exit('Ugyldig nøkkel.');
}

$fra_dato = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['fra'] ?? '') ? $_GET['fra'] : '2026-11-01';
$til_dato = preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['til'] ?? '') ? $_GET['til'] : '2026-11-15';
$eur_nok  = isset($_GET['kurs']) ? (float)$_GET['kurs'] : 11.75;

$neste_dag = date('Y-m-d', strtotime($til_dato . ' +1 day'));
$url = 'https://api.energidataservice.dk/dataset/Elspotprices'
    . '?start=' . urlencode($fra_dato . 'T00:00')
    . '&end='   . urlencode($neste_dag . 'T00:00')
    . '&filter=' . urlencode('{"PriceArea":"NO2"}')
    . '&sort=HourUTC%20ASC'
    . '&limit=500';

$ctx = stream_context_create(['http' => [
    'timeout' => 30,
    'header'  => 'User-Agent: lak.kvisle.no-strom/1.0',
    'ignore_errors' => true,
]]);
$svar = @file_get_contents($url, false, $ctx);
if ($svar === false) {
    http_response_code(502);
    exit('Nettverksfeil mot EDS.');
}

$json = json_decode($svar, true);
if (!isset($json['records'])) {
    http_response_code(502);
    exit('Uventet svar fra EDS: ' . substr($svar, 0, 200));
}

$tz      = new DateTimeZone('UTC');
$priser  = [];
foreach ($json['records'] as $r) {
    if (!isset($r['HourUTC'], $r['SpotPriceEUR'])) continue;
    $ts      = (int)(new DateTimeImmutable(trim($r['HourUTC']), $tz))->getTimestamp();
    $nok_kwh = round((float)$r['SpotPriceEUR'] / 1000.0 * $eur_nok, 5);
    $priser[] = ['ts' => $ts, 'kr' => $nok_kwh, 'energy_kr' => $nok_kwh];
}

$pending_sti = dirname(__DIR__) . '/data/eds_pris_pending.json';
if (file_put_contents($pending_sti, json_encode($priser)) === false) {
    http_response_code(500);
    exit('Kunne ikke skrive pending-fil.');
}

header('Content-Type: text/plain; charset=utf-8');
echo count($priser) . ' timepriser lastet ned ('
    . $fra_dato . ' – ' . $til_dato . ', kurs ' . $eur_nok . ' NOK/EUR)' . "\n"
    . 'Lagret i data/eds_pris_pending.json' . "\n"
    . 'Venter på neste cron_export-kjøring for MariaDB-import.' . "\n";
