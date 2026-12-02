<?php
// Importerer historiske timeforbruksdata fra nettleverandørens JSON-eksport.
// Format: { "Years": [ { "Months": [ { "Days": [ { "Hours": [...] } ] } ] } ] }
// Tidsstempler i JSON er lokal norsk tid (CET/CEST) → konverteres til UTC.
// Kjøres én gang via CLI: /opt/plesk/php/8.3/bin/php import_nettselskap.php <json-fil>

if (php_sapi_name() !== 'cli') { exit; }

$json_fil = $argv[1] ?? null;
if (!$json_fil || !file_exists($json_fil)) {
    fwrite(STDERR, "Bruk: php import_nettselskap.php /sti/til/filen.json\n");
    exit(1);
}

require_once dirname(__DIR__) . '/includes/db.php';

$tz = new DateTimeZone('Europe/Oslo');

echo "Leser JSON... ";
$data = json_decode(file_get_contents($json_fil), true);
if (!$data || !isset($data['Years'])) {
    fwrite(STDERR, "Ugyldig JSON-format\n");
    exit(1);
}
echo "OK\n";

$ins_time = $strom_pdo->prepare(
    'INSERT IGNORE INTO strom_time (ts, kwh, watt_snitt, watt_lav, watt_topp, i1_snitt, i3_snitt, n_min, kilde)
     VALUES (?, ?, ?, ?, ?, NULL, NULL, 60, "nettselskap")'
);

// Akkumuler dagsforbruk (sum av Wh per Oslo-dato)
$dogn_map = [];
$batch    = 0;
$time_ok  = $time_skip = 0;

$strom_pdo->beginTransaction();

foreach ($data['Years'] as $y) {
    echo date('H:i:s') . " År {$y['Year']}... ";
    $y_ok = 0;
    foreach ($y['Months'] as $m) {
        foreach ($m['Days'] as $d) {
            foreach ($d['Hours'] as $h) {
                $cons = $h['Consumption']['Value'] ?? null;
                if ($cons === null) { $time_skip++; continue; }

                $dt  = new DateTimeImmutable(
                    sprintf('%04d-%02d-%02d %02d:00:00', $h['Year'], $h['Month'], $h['Day'], $h['Hour']),
                    $tz
                );
                $ts  = $dt->getTimestamp();
                $wh  = (int)round($cons * 1000); // kWh → Wh
                $w   = $wh;                       // gjennomsnittswatt = Wh/t

                $ins_time->execute([$ts, $wh, $w, $w, $w]);
                $dato = $dt->format('Y-m-d');
                $dogn_map[$dato] = ($dogn_map[$dato] ?? 0.0) + (float)$wh;

                $time_ok++;
                $y_ok++;
                $batch++;
                if ($batch >= 1000) {
                    $strom_pdo->commit();
                    $strom_pdo->beginTransaction();
                    $batch = 0;
                }
            }
        }
    }
    echo "$y_ok timer\n";
}
$strom_pdo->commit();

// strom_dogn – én rad per dag, INSERT IGNORE (ikke overskriv pipeline-data)
$ins_dogn = $strom_pdo->prepare('INSERT IGNORE INTO strom_dogn (dato, kwh) VALUES (?, ?)');
$strom_pdo->beginTransaction();
$dogn_ok = 0;
foreach ($dogn_map as $dato => $wh) {
    $ins_dogn->execute([$dato, (int)round($wh)]);
    $dogn_ok++;
}
$strom_pdo->commit();

echo date('H:i:s') . " Ferdig: $time_ok timer importert ($time_skip hoppet over), $dogn_ok dager aggregert.\n";
if ($time_skip > 0) echo "NB: $time_skip timer uten forbruksdata i JSON ble hoppet over.\n";
