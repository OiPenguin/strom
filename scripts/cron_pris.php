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

function tibber_kall(string $url, string $gql, array $vars, string $token): mixed {
    $body = json_encode(['query' => $gql, 'variables' => $vars]);
    $ctx  = stream_context_create(['http' => [
        'method'  => 'POST',
        'header'  => implode("\r\n", [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
            'User-Agent: lak.kvisle.no-strom/1.0',
        ]),
        'content' => $body,
        'timeout' => 30,
    ]]);
    $svar = @file_get_contents($url, false, $ctx);
    if ($svar === false) return false;
    return json_decode($svar, true);
}

// Hent hjem-ID automatisk hvis ikke satt i config
$hjem_id = TIBBER_HJEM_ID ?: null;
if (!$hjem_id) {
    $res = tibber_kall($TIBBER_URL, '{ viewer { homes { id } } }', [], TIBBER_TOKEN);
    $hjem_id = $res['data']['viewer']['homes'][0]['id'] ?? null;
    if (!$hjem_id) {
        fwrite(STDERR, "cron_pris: fant ingen Tibber-hjem. Svar: " . json_encode($res) . "\n");
        exit(1);
    }
    echo "cron_pris: auto-hentet hjem-ID: $hjem_id\n";
}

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

$data = tibber_kall($TIBBER_URL, $sporring, ['id' => $hjem_id], TIBBER_TOKEN);
if ($data === false) {
    fwrite(STDERR, "cron_pris: feil ved kall til Tibber API\n");
    exit(1);
}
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
