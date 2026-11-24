<?php
// Henter utetemperatur fra open-meteo og lagrer i strom_temp.
// Kjøres av Plesk-cron, f.eks. hver time.
// CLI-only: avbrytes hvis kalt via web.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

require_once dirname(__DIR__) . '/includes/db.php';

$lat = urlencode(STROM_LAT);
$lon = urlencode(STROM_LON);

// 7 dagers historikk + 2 dager fremover, UTC
$url = "https://api.open-meteo.com/v1/forecast?latitude={$lat}&longitude={$lon}"
     . "&hourly=temperature_2m&past_days=7&forecast_days=2&timezone=GMT";

$kontekst = stream_context_create(['http' => [
    'timeout'    => 30,
    'user_agent' => 'lak.kvisle.no-strom/1.0',
]]);
$svar = @file_get_contents($url, false, $kontekst);
if ($svar === false) {
    fwrite(STDERR, "cron_temp: feil ved kall til open-meteo\n");
    exit(1);
}

$data = json_decode($svar, true);
if (!isset($data['hourly']['time'], $data['hourly']['temperature_2m'])) {
    fwrite(STDERR, "cron_temp: uventet svar fra open-meteo\n");
    exit(1);
}

$tider  = $data['hourly']['time'];
$temper = $data['hourly']['temperature_2m'];

$ins    = $strom_pdo->prepare(
    'INSERT INTO strom_temp (ts, temp) VALUES (:ts, :temp)
     ON DUPLICATE KEY UPDATE temp=VALUES(temp)'
);
$antall = 0;
foreach ($tider as $i => $tid) {
    $c = $temper[$i] ?? null;
    if ($c === null) continue;
    // open-meteo returnerer "2024-01-01T12:00" uten sone – er UTC (GMT)
    $ts = (int)(new DateTimeImmutable($tid, new DateTimeZone('UTC')))->getTimestamp();
    $ins->execute([':ts' => $ts, ':temp' => (float)$c]);
    $antall++;
}

echo date('H:i:s') . " cron_temp: lagret $antall temperaturverdier\n";
