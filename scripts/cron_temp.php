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
     . "&hourly=temperature_2m,precipitation,wind_speed_10m&past_days=7&forecast_days=2&timezone=GMT";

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

// Legg til kolonner hvis de ikke finnes (kjøres bare første gang)
// Bruker SHOW COLUMNS for å sjekke, unngår stille feil fra try/catch
foreach (['nedbor' => 'DOUBLE', 'vind_ms' => 'DOUBLE'] as $kol => $type) {
    $rad = $strom_pdo->query("SHOW COLUMNS FROM strom_temp LIKE '$kol'")->fetch();
    if (!$rad) {
        $strom_pdo->exec("ALTER TABLE strom_temp ADD COLUMN $kol $type NULL");
        echo "cron_temp: la til kolonne $kol i strom_temp\n";
    }
}

$tider   = $data['hourly']['time'];
$temper  = $data['hourly']['temperature_2m'];
$nedbor  = $data['hourly']['precipitation'] ?? [];
$vind    = $data['hourly']['wind_speed_10m'] ?? [];

$ins = $strom_pdo->prepare(
    'INSERT INTO strom_temp (ts, temp, nedbor, vind_ms) VALUES (:ts, :temp, :nedbor, :vind)
     ON DUPLICATE KEY UPDATE temp=VALUES(temp), nedbor=VALUES(nedbor), vind_ms=VALUES(vind_ms)'
);
$antall = 0;
foreach ($tider as $i => $tid) {
    $c = $temper[$i] ?? null;
    if ($c === null) continue;
    $ts = (int)(new DateTimeImmutable($tid, new DateTimeZone('UTC')))->getTimestamp();
    $ins->execute([
        ':ts'    => $ts,
        ':temp'  => (float)$c,
        ':nedbor' => isset($nedbor[$i]) ? (float)$nedbor[$i] : null,
        ':vind'  => isset($vind[$i]) ? (float)$vind[$i] : null,
    ]);
    $antall++;
}

echo date('H:i:s') . " cron_temp: lagret $antall verdier (temp + nedbør + vind)\n";
