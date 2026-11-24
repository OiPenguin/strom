<?php
// Importerer historikk fra Elvia-eksport (historikk.json) til strom_time.
//
// Bruk: php importer_historikk.php /sti/til/historikk.json
//
// Elvia-formatet: JSON med {"Years":[{"Year":Y,"Months":[{"Month":M,"Days":[
//   {"Day":D,"Hours":[{"Hour":H,"Consumption":{"Value":9.52,"Status":"OK"},...},...]},...]},...]}
// Tidssone er Europe/Oslo (lokal tid). Timeverdier lagres i strom_time med kilde='elvia'.
// CLI-only: avbrytes hvis kalt via web.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

if ($argc < 2) {
    fwrite(STDERR, "Bruk: php importer_historikk.php /sti/til/historikk.json\n");
    exit(1);
}

$fil = $argv[1];
if (!file_exists($fil)) {
    fwrite(STDERR, "Finner ikke filen: $fil\n");
    exit(1);
}

require_once dirname(__DIR__) . '/includes/db.php';

$json = json_decode(file_get_contents($fil), true);
if (!isset($json['Years'])) {
    fwrite(STDERR, "Ugyldig format – mangler 'Years'\n");
    exit(1);
}

$tz  = new DateTimeZone('Europe/Oslo');
$ins = $strom_pdo->prepare(
    'INSERT INTO strom_time (ts, kwh, watt_snitt, watt_lav, watt_topp, n_min, kilde)
     VALUES (:ts, :kwh, NULL, NULL, NULL, 0, "elvia")
     ON DUPLICATE KEY UPDATE
       kwh=IF(kilde="elvia", VALUES(kwh), kwh),
       kilde=IF(kilde="elvia", "elvia", kilde)'
);

$antall   = 0;
$hoppet   = 0;

foreach ($json['Years'] as $ar) {
    foreach ($ar['Months'] as $maned) {
        foreach ($maned['Days'] as $dag) {
            foreach ($dag['Hours'] as $time) {
                $kwh = $time['Consumption']['Value'] ?? null;
                if ($kwh === null) {
                    $hoppet++;
                    continue;
                }

                $y = (int)$dag['Year'];
                $m = (int)$dag['Month'];
                $d = (int)$dag['Day'];
                $h = (int)$time['Hour'];

                // Lokal tid → UTC epoch
                $dato = sprintf('%04d-%02d-%02dT%02d:00:00', $y, $m, $d, $h);
                try {
                    $ts = (new DateTimeImmutable($dato, $tz))->getTimestamp();
                } catch (Exception $e) {
                    $hoppet++;
                    continue;
                }

                $ins->execute([':ts' => $ts, ':kwh' => round((float)$kwh, 4)]);
                $antall++;
            }
        }
    }
}

echo date('H:i:s') . " importer_historikk: lagret $antall timer, hoppet over $hoppet\n";
