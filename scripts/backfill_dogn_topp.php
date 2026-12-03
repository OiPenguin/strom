<?php
// Fyller inn strom_dogn.topp for dager der det mangler, fra strom_time.
// topp = maks timeforbruk (Wh) på dagen (Oslo-tid).
// Kjøres én gang via CLI: /opt/plesk/php/8.3/bin/php backfill_dogn_topp.php

if (php_sapi_name() !== 'cli') { exit; }
require_once dirname(__DIR__) . '/includes/db.php';

$tz = new DateTimeZone('Europe/Oslo');

$dager = $strom_pdo->query(
    "SELECT dato FROM strom_dogn WHERE topp IS NULL ORDER BY dato"
)->fetchAll(PDO::FETCH_COLUMN);

echo date('H:i:s') . " Finner topp for " . count($dager) . " dager...\n";

$upd       = $strom_pdo->prepare('UPDATE strom_dogn SET topp = ? WHERE dato = ?');
$stmt_maks = $strom_pdo->prepare('SELECT MAX(kwh) FROM strom_time WHERE ts >= ? AND ts <= ?');
$oppdatert = $hoppet = 0;

foreach ($dager as $dato) {
    $fra = (new DateTimeImmutable($dato . ' 00:00:00', $tz))->getTimestamp();
    $til = (new DateTimeImmutable($dato . ' 23:59:59', $tz))->getTimestamp();

    $stmt_maks->execute([$fra, $til]);
    $topp = $stmt_maks->fetchColumn();

    if ($topp !== null && (float)$topp > 0) {
        $upd->execute([(int)round((float)$topp), $dato]);
        $oppdatert++;
    } else {
        $hoppet++;
    }
}

echo date('H:i:s') . " Ferdig: $oppdatert dager oppdatert, $hoppet uten strom_time-data.\n";
