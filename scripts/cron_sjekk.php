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

// D9: Effekttrinn-varsling – kjøres alltid, uavhengig av pipeline-status
if (defined('KAPASITETSLEDD_TRINN')) {
    $maned_start_ts = mktime(0, 0, 0, (int)date('n'), 1);
    $stmt_topp = $strom_pdo->prepare('SELECT ts, kwh FROM strom_time WHERE ts >= ?');
    $stmt_topp->execute([$maned_start_ts]);
    $topp_per_dag_d9 = [];
    foreach ($stmt_topp->fetchAll() as $t) {
        $d = date('Y-m-d', (int)$t['ts']);
        $kwh = (float)$t['kwh'] / 1000;
        if (!isset($topp_per_dag_d9[$d]) || $kwh > $topp_per_dag_d9[$d]) $topp_per_dag_d9[$d] = $kwh;
    }
    arsort($topp_per_dag_d9);
    $topp3_d9 = array_slice($topp_per_dag_d9, 0, 3, true);
    if (count($topp3_d9) >= 3) {
        $kap_kw = array_sum($topp3_d9) / 3;
        $trinn_liste = KAPASITETSLEDD_TRINN;
        foreach ($trinn_liste as $i => $trinn) {
            if ($kap_kw < $trinn['til_kw']) {
                $kw_til = $trinn['til_kw'] - $kap_kw;
                $terskel = max(0.3, ($trinn['til_kw'] - $trinn['fra_kw']) * 0.10);
                $neste_t = $trinn_liste[$i + 1] ?? null;
                if ($neste_t && $kw_til <= $terskel) {
                    $varslet_trinn = $strom_pdo->query(
                        "SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_trinn'"
                    )->fetchColumn();
                    if (!$varslet_trinn || date('Y-m-d', strtotime($varslet_trinn)) !== date('Y-m-d')) {
                        $emne_t  = sprintf('Strøm: %.2f kW fra neste effekttrinn (%d–%d kW)',
                                       $kw_til, (int)$trinn['fra_kw'], (int)$trinn['til_kw']);
                        $tekst_t = sprintf(
                            "Kapasitetsledd %s:\nGjeldende snitt (3 topp-dager): %.2f kW\n"
                            . "Neste trinn ved: %d kW (avstand: %.2f kW)\n"
                            . "Neste trinn koster %d kr/mnd (+%d kr)\n\n"
                            . "Unngå nye toppbelastninger de neste dagene!\n",
                            date('F Y'), $kap_kw,
                            (int)$trinn['til_kw'], $kw_til,
                            (int)$neste_t['kr'], (int)($neste_t['kr'] - $trinn['kr'])
                        );
                        send_varsling($emne_t, $tekst_t);
                        $strom_pdo->prepare(
                            "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_varslet_trinn', NOW())
                             ON DUPLICATE KEY UPDATE verdi=NOW()"
                        )->execute();
                        echo date('H:i:s') . " cron_sjekk: TRINN-VARSEL – {$kw_til} kW til neste trinn\n";
                    }
                }
                break;
            }
        }
    }
}

// D10: Avviksdeteksjon – varsle ved uvanlig høyt forbruk (>2× snitt siste 7 dager)
$siste_watt = $strom_pdo->query(
    'SELECT watt_snitt FROM strom_minutt ORDER BY ts DESC LIMIT 1'
)->fetchColumn();
if ($siste_watt !== false) {
    $siste_watt = (int)$siste_watt;
    $uke_start = time() - 7 * 86400;
    $snitt_stmt = $strom_pdo->prepare('SELECT AVG(watt_snitt) FROM strom_minutt WHERE ts >= ?');
    $snitt_stmt->execute([$uke_start]);
    $snitt_w = (float)($snitt_stmt->fetchColumn() ?: 0);

    $terskel_avvik = max(5000, $snitt_w * 2.5);
    if ($snitt_w > 100 && $siste_watt > $terskel_avvik) {
        $varslet_avvik = $strom_pdo->query(
            "SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_avvik'"
        )->fetchColumn();
        if (!$varslet_avvik || (time() - strtotime($varslet_avvik)) > 3600) {
            $emne_av  = sprintf('Strøm: høyt forbruk – %d W (snitt %d W)', $siste_watt, (int)$snitt_w);
            $tekst_av = sprintf(
                "Uvanlig høyt forbruk detektert:\nNå: %d W\nSnitt siste 7 dager: %d W\nFaktor: %.1f×\n\n"
                . "Sjekk om noe står på utilsiktet.\n",
                $siste_watt, (int)$snitt_w, $siste_watt / max(1, $snitt_w)
            );
            send_varsling($emne_av, $tekst_av);
            $strom_pdo->prepare(
                "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_varslet_avvik', NOW())
                 ON DUPLICATE KEY UPDATE verdi=NOW()"
            )->execute();
            echo date('H:i:s') . " cron_sjekk: AVVIK-VARSEL – {$siste_watt} W (snitt {$snitt_w} W)\n";
        }
    }
}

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

    $maned_start_ts = mktime(0, 0, 0, (int)date('n'), 1);
    $stmt_topp = $strom_pdo->prepare('SELECT ts, kwh FROM strom_time WHERE ts >= ?');
    $stmt_topp->execute([$maned_start_ts]);
    $topp_per_dag_d9 = [];
    foreach ($stmt_topp->fetchAll() as $t) {
        $d = date('Y-m-d', (int)$t['ts']);
        $kwh = (float)$t['kwh'] / 1000;
        if (!isset($topp_per_dag_d9[$d]) || $kwh > $topp_per_dag_d9[$d]) $topp_per_dag_d9[$d] = $kwh;
    }
    arsort($topp_per_dag_d9);
    $topp3_d9 = array_slice($topp_per_dag_d9, 0, 3, true);
    if (count($topp3_d9) >= 3) {
        $kap_kw = array_sum($topp3_d9) / 3;
        $trinn_liste = KAPASITETSLEDD_TRINN;
        foreach ($trinn_liste as $i => $trinn) {
            if ($kap_kw < $trinn['til_kw']) {
                $kw_til = $trinn['til_kw'] - $kap_kw;
                $terskel = max(0.3, ($trinn['til_kw'] - $trinn['fra_kw']) * 0.10);
                $neste_t = $trinn_liste[$i + 1] ?? null;
                if ($neste_t && $kw_til <= $terskel) {
                    $varslet_trinn = $strom_pdo->query(
                        "SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_trinn'"
                    )->fetchColumn();
                    if (!$varslet_trinn || date('Y-m-d', strtotime($varslet_trinn)) !== date('Y-m-d')) {
                        $emne_t  = sprintf('Strøm: %.2f kW fra neste effekttrinn (%d–%d kW)',
                                       $kw_til, (int)$trinn['fra_kw'], (int)$trinn['til_kw']);
                        $tekst_t = sprintf(
                            "Kapasitetsledd %s:\nGjeldende snitt (3 topp-dager): %.2f kW\n"
                            . "Neste trinn ved: %d kW (avstand: %.2f kW)\n"
                            . "Neste trinn koster %d kr/mnd (+%d kr)\n\n"
                            . "Unngå nye toppbelastninger de neste dagene!\n",
                            date('F Y'), $kap_kw,
                            (int)$trinn['til_kw'], $kw_til,
                            (int)$neste_t['kr'], (int)($neste_t['kr'] - $trinn['kr'])
                        );
                        send_varsling($emne_t, $tekst_t);
                        $strom_pdo->prepare(
                            "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_varslet_trinn', NOW())
                             ON DUPLICATE KEY UPDATE verdi=NOW()"
                        )->execute();
                        echo date('H:i:s') . " cron_sjekk: TRINN-VARSEL – {$kw_til} kW til neste trinn\n";
                    }
                }
                break;
            }
        }
    }
}
