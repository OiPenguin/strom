<?php
// Overvåker at ingest-pipelinen mottar data fra e12b.
// Sender e-post hvis det har gått mer enn 15 minutter siden siste ingest.
// Kjøres av Plesk-cron hvert 5. minutt.
// CLI-only: avbrytes hvis kalt via web.

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit;
}

require_once dirname(__DIR__) . '/includes/db.php';

define('GRENSE_SEK',   15 * 60); // varsle etter 15 min uten data
define('ROLIG_SEK',    60 * 60); // ikke varsle mer enn én gang per time

if (!defined('STROM_VARSLING_EPOST')) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " FEIL: STROM_VARSLING_EPOST ikke definert i config.php\n");
    exit(1);
}

function send_varsling(string $emne, string $tekst): void {
    $headers = 'From: lak.kvisle.no <noreply@kvisle.no>' . "\r\n"
             . 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
    mail(STROM_VARSLING_EPOST, $emne, $tekst, $headers);
}

// Hent siste ingest-tidspunkt
$rad = $strom_pdo->query("SELECT verdi FROM strom_status WHERE nokkel = 'siste_ingest_tid'")->fetch();
if (!$rad) {
    echo date('H:i:s') . " cron_sjekk: ingen ingest registrert ennå\n";
    exit;
}

$siste = strtotime($rad['verdi']);
$alder = time() - $siste;

if ($alder <= GRENSE_SEK) {
    echo date('H:i:s') . " cron_sjekk: ok (siste ingest for " . round($alder / 60, 1) . " min siden)\n";
    exit;
}

// Sjekk om vi allerede har varslet nylig
$sist_varslet_rad = $strom_pdo->query("SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_gap'")->fetch();
if ($sist_varslet_rad && (time() - strtotime($sist_varslet_rad['verdi'])) < ROLIG_SEK) {
    echo date('H:i:s') . " cron_sjekk: gap oppdaget, men varslet nylig – hopper over\n";
    exit;
}

// Send varsling
$minutter = (int)round($alder / 60);
$siste_tid = date('d.m.Y H:i', $siste);

$emne   = "Strøm: ingen data på {$minutter} minutter";
$tekst  = "Siste ingest fra e12b: {$siste_tid}\n"
        . "Det er nå gått {$minutter} minutter uten ny data.\n\n"
        . "Sjekk systemd-tjenesten på e12b:\n"
        . "  journalctl --user -u strom-avsender -n 50\n";

send_varsling($emne, $tekst);

$strom_pdo->prepare(
    "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_varslet_gap', NOW())
     ON DUPLICATE KEY UPDATE verdi=NOW()"
)->execute();

echo date('H:i:s') . " cron_sjekk: VARSEL sendt – gap på {$minutter} min\n";
