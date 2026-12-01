<?php
// Henter strømpriser fra Tibber API og lagrer i strom_pris.
// Kjøres av Plesk-cron, f.eks. hvert 30. minutt.
// CLI-only: avbrytes hvis kalt via web.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

require_once dirname(__DIR__) . '/includes/db.php';

$TIBBER_URL = 'https://api.tibber.com/v1-beta/gql';

function tibber_kall(string $url, string $gql, string $token): mixed {
    $body = json_encode(['query' => $gql]);
    $ctx  = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => implode("\r\n", [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'User-Agent: lak.kvisle.no-strom/1.0',
        ]),
        'content' => $body,
        'timeout' => 30,
        'ignore_errors' => true,
    ]]);
    $svar = @file_get_contents($url, false, $ctx);
    if ($svar === false) return false;
    return json_decode($svar, true);
}

$sporring = <<<'GQL'
{
  viewer {
    homes {
      id
      currentSubscription {
        priceInfo {
          today    { total energy startsAt level }
          tomorrow { total energy startsAt level }
        }
      }
    }
  }
}
GQL;

$data = tibber_kall($TIBBER_URL, $sporring, TIBBER_TOKEN);
if ($data === false) {
    fwrite(STDERR, "cron_pris: feil ved kall til Tibber API\n");
    exit(1);
}

if (isset($data['errors'])) {
    fwrite(STDERR, "cron_pris: GraphQL-feil: " . json_encode($data['errors']) . "\n");
    exit(1);
}

$homes = $data['data']['viewer']['homes'] ?? [];
if (empty($homes)) {
    fwrite(STDERR, "cron_pris: ingen hjem funnet. Fullt svar: " . json_encode($data) . "\n");
    exit(1);
}

// Bruk det første hjemmet som har prisdata
$alle = [];
foreach ($homes as $home) {
    $pi = $home['currentSubscription']['priceInfo'] ?? null;
    if (!$pi) continue;
    $alle = array_merge($pi['today'] ?? [], $pi['tomorrow'] ?? []);
    if (!empty($alle)) {
        echo "cron_pris: bruker hjem-ID: " . $home['id'] . "\n";
        break;
    }
}

if (empty($alle)) {
    fwrite(STDERR, "cron_pris: ingen prisdata funnet i noen hjem. Svar: " . json_encode($data) . "\n");
    exit(1);
}

$ins   = $strom_pdo->prepare(
    'INSERT INTO strom_pris (ts, kr, nivaa, energy_kr) VALUES (:ts, :kr, :nivaa, :energy_kr)
     ON DUPLICATE KEY UPDATE kr=VALUES(kr), nivaa=VALUES(nivaa), energy_kr=VALUES(energy_kr)'
);
$antall = 0;
foreach ($alle as $p) {
    if (!isset($p['total'], $p['startsAt'])) continue;
    $ts = (int)(new DateTimeImmutable($p['startsAt']))->getTimestamp();
    $ins->execute([
        ':ts'        => $ts,
        ':kr'        => (float)$p['total'],
        ':nivaa'     => $p['level'] ?? null,
        ':energy_kr' => isset($p['energy']) ? (float)$p['energy'] : null,
    ]);
    $antall++;
}

echo date('H:i:s') . " cron_pris: lagret $antall priser\n";
