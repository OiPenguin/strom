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

$sporring = <<<'GQL'
query($id: ID!) {
  viewer {
    home(id: $id) {
      currentSubscription {
        priceInfo {
          today    { total startsAt level }
          tomorrow { total startsAt level }
        }
      }
    }
  }
}
GQL;

$body    = json_encode(['query' => $sporring, 'variables' => ['id' => TIBBER_HJEM_ID]]);
$kontekst = stream_context_create(['http' => [
    'method'  => 'POST',
    'header'  => implode("\r\n", [
        'Authorization: Bearer ' . TIBBER_TOKEN,
        'Content-Type: application/json',
        'User-Agent: lak.kvisle.no-strom/1.0',
    ]),
    'content' => $body,
    'timeout' => 30,
]]);

$svar = @file_get_contents($TIBBER_URL, false, $kontekst);
if ($svar === false) {
    fwrite(STDERR, "cron_pris: feil ved kall til Tibber API\n");
    exit(1);
}

$data = json_decode($svar, true);
if (!isset($data['data']['viewer']['home']['currentSubscription']['priceInfo'])) {
    fwrite(STDERR, "cron_pris: uventet svar fra Tibber: " . substr($svar, 0, 300) . "\n");
    exit(1);
}

$pi   = $data['data']['viewer']['home']['currentSubscription']['priceInfo'];
$alle = array_merge($pi['today'] ?? [], $pi['tomorrow'] ?? []);

$ins   = $strom_pdo->prepare(
    'INSERT INTO strom_pris (ts, kr, nivaa) VALUES (:ts, :kr, :nivaa)
     ON DUPLICATE KEY UPDATE kr=VALUES(kr), nivaa=VALUES(nivaa)'
);
$antall = 0;
foreach ($alle as $p) {
    if (!isset($p['total'], $p['startsAt'])) continue;
    $ts = (int)(new DateTimeImmutable($p['startsAt']))->getTimestamp();
    $ins->execute([':ts' => $ts, ':kr' => (float)$p['total'], ':nivaa' => $p['level'] ?? null]);
    $antall++;
}

echo date('H:i:s') . " cron_pris: lagret $antall priser\n";
