<?php
// Midlertidig diagnostikk – slett etter bruk
header('Content-Type: text/plain; charset=utf-8');

echo "=== PHP FILESYSTEM PATHS ===\n";
echo "__FILE__:    " . __FILE__ . "\n";
echo "__DIR__:     " . __DIR__ . "\n";
echo "getcwd():    " . getcwd() . "\n";
echo "realpath(.): " . realpath('.') . "\n";
echo "\n";

echo "=== STROM ROT (dirname(__DIR__)) ===\n";
$rot = __DIR__;
echo "rot: $rot\n";
echo "\n";

echo "=== FILER I ROT ===\n";
foreach (glob($rot . '/*') ?: [] as $f) {
    echo ($f) . (is_dir($f) ? '/' : '') . "\n";
}
echo "\n";

echo "=== FILER I scripts/ ===\n";
foreach (glob($rot . '/scripts/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== FILER I logs/ ===\n";
foreach (glob($rot . '/logs/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== FILER I includes/ ===\n";
foreach (glob($rot . '/includes/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== FILER I data/ ===\n";
foreach (glob($rot . '/data/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== SKRIVE-TEST data/ ===\n";
$test_fil = $rot . '/data/.write_test';
if (file_put_contents($test_fil, '1') !== false) {
    echo "OK – kan skrive til data/\n";
    unlink($test_fil);
} else {
    echo "FEIL – kan ikke skrive til data/\n";
}
echo "\n";

echo "=== VERSJON: api/update_sqlite.php ===\n";
$us = $rot . '/api/update_sqlite.php';
if (file_exists($us)) {
    $linjer = file($us);
    // Finn linjen med secret
    foreach ($linjer as $l) {
        if (strpos($l, 'cd50d0') !== false) { echo "NY VERSJON (hardkodet secret funnet)\n"; break; }
        if (strpos($l, 'STROM_DB_PASS') !== false && strpos($l, 'hash_hmac') !== false) { echo "GAMMEL VERSJON (bruker STROM_DB_PASS)\n"; break; }
    }
    echo "Filstørrelse: " . filesize($us) . " bytes, mtime: " . date('H:i:s', filemtime($us)) . "\n";
} else {
    echo "FILEN FINNES IKKE\n";
}
echo "\n";

echo "=== export_debug.log ===\n";
$dlogg = $rot . '/logs/export_debug.log';
echo file_exists($dlogg) ? file_get_contents($dlogg) : "Ingen debug-logg ennå\n";
echo "\n";

echo "=== deploy.log (siste 10 linjer) ===\n";
$logg = $rot . '/logs/deploy.log';
if (file_exists($logg)) {
    $linjer = file($logg);
    echo implode('', array_slice($linjer, -10));
} else {
    echo "IKKE FUNNET: $logg\n";
}

echo "\n=== STROM.SQLITE strom_time (siste 3, siste 24t-antall) ===\n";
$sqlite_sti = $rot . '/data/strom.sqlite';
if (file_exists($sqlite_sti)) {
    $sq = new PDO('sqlite:' . $sqlite_sti);
    $r = $sq->query('SELECT ts, kwh, watt_snitt FROM strom_time ORDER BY ts DESC LIMIT 3')->fetchAll(PDO::FETCH_ASSOC);
    foreach ($r as $row) {
        echo "ts=" . $row['ts'] . " (" . date('Y-m-d H:i', (int)$row['ts']) . ") kwh=" . round($row['kwh']/1000,2) . " kWh watt=" . $row['watt_snitt'] . "\n";
    }
    $cnt24 = $sq->query('SELECT COUNT(*) FROM strom_time WHERE ts >= ' . (time()-86400))->fetchColumn();
    echo "Antall rader siste 24t: $cnt24\n";
    $mtime = filemtime($sqlite_sti);
    echo "sqlite mtime: " . date('Y-m-d H:i:s', $mtime) . "\n";
} else {
    echo "FILEN FINNES IKKE\n";
}
