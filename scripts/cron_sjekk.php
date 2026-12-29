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

// Logg-rotasjon: trimmer logs/update_sqlite.log til 2000 linjer om den overstiger 5 MB
(function () {
    $sti = dirname(__DIR__) . '/logs/update_sqlite.log';
    if (!is_file($sti) || filesize($sti) < 5 * 1024 * 1024) return;
    $linjer = file($sti, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    $trimmet = array_slice($linjer, -2000);
    file_put_contents($sti, implode("\n", $trimmet) . "\n");
    echo date('H:i:s') . " cron_sjekk: trimmet update_sqlite.log til 2000 linjer\n";
})();

// Logg at cron_sjekk kjørte (vises i status-siden via cron_export → SQLite)
$strom_pdo->prepare(
    "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_sjekk_kjort', NOW())
     ON DUPLICATE KEY UPDATE verdi=NOW()"
)->execute();

if (!defined('STROM_VARSLING_EPOST')) {
    fwrite(STDERR, date('Y-m-d H:i:s') . " FEIL: STROM_VARSLING_EPOST ikke definert i config.php\n");
    exit(1);
}

// Konfigurerbart i config.php:
// define('STROM_FRA_NAVN',  'E12b Strøm');
// define('STROM_FRA_EPOST', 'lars@kvisle.no');
function send_varsling(string $emne, string $tekst): void {
    $fra_navn  = defined('STROM_FRA_NAVN')  ? STROM_FRA_NAVN  : 'E12b Strøm';
    $fra_epost = defined('STROM_FRA_EPOST') ? STROM_FRA_EPOST : STROM_VARSLING_EPOST;
    $headers = "From: {$fra_navn} <{$fra_epost}>\r\nContent-Type: text/plain; charset=UTF-8\r\n";
    mail(STROM_VARSLING_EPOST, $emne, $tekst, $headers);
}

function norsk_maned(int $n): string {
    return ['','januar','februar','mars','april','mai','juni',
            'juli','august','september','oktober','november','desember'][$n] ?? '';
}
function norsk_dag_kort(int $ts): string {
    $d = ['','man','tir','ons','tor','fre','lør','søn'][(int)date('N', $ts)] ?? '';
    $m = ['','jan','feb','mar','apr','mai','jun','jul','aug','sep','okt','nov','des'][(int)date('n', $ts)] ?? '';
    return $d . '. ' . (int)date('j', $ts) . '. ' . $m;
}

// Sjekk om varsling er pauset
$pause_til = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'varsling_pause_til'"
)->fetchColumn();
$varsling_pauset = $pause_til && strtotime($pause_til) > time();
if ($varsling_pauset) {
    $gj_min = (int)round((strtotime($pause_til) - time()) / 60);
    echo date('H:i:s') . " cron_sjekk: varsling pauset (om {$gj_min} min)\n";
}

$avvik_pause_til = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'varsling_avvik_pause_til'"
)->fetchColumn();
$avvik_pauset = $avvik_pause_til && strtotime($avvik_pause_til) > time();
if ($avvik_pauset) {
    $gj_min_a = (int)round((strtotime($avvik_pause_til) - time()) / 60);
    echo date('H:i:s') . " cron_sjekk: høyt-forbruk-varsling pauset (om {$gj_min_a} min)\n";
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
                    if (!$varsling_pauset && (!$varslet_trinn || date('Y-m-d', strtotime($varslet_trinn)) !== date('Y-m-d'))) {
                        $emne_t = sprintf('Strøm: %.2f kW fra neste effekttrinn (%d–%d kW)',
                                      $kw_til, (int)$trinn['fra_kw'], (int)$trinn['til_kw']);
                        $dager_igjen = (int)date('t') - (int)date('j');
                        $topp3_linjer = '';
                        $rang = 1;
                        foreach (array_slice($topp3_d9, 0, 3, true) as $dato => $kw_dag) {
                            $topp3_linjer .= sprintf("  %d. %s: %.2f kW\n",
                                $rang, norsk_dag_kort(strtotime($dato)), $kw_dag);
                            $rang++;
                        }
                        $tekst_t = sprintf(
                            "Kapasitetsledd %s %d\n\n"
                            . "Gjeldende snitt (3 topp-dager): %.2f kW\n%s\n"
                            . "Neste trinn ved: %d kW (du er %.2f kW unna)\n"
                            . "Neste trinn koster %d kr/mnd (+%d kr/mnd ekstra).\n"
                            . "Det er %d dag%s igjen av måneden.\n\n"
                            . "Hva betyr dette?\n"
                            . "Kapasitetsledd beregnes av gjennomsnittet av dine 3 høyeste\n"
                            . "enkelt-time-forbruk (kWh/t) på 3 ulike dager i måneden.\n"
                            . "En ny toppdag over %d kW erstatter laveste topp-dag og\n"
                            . "øker kapasitetsleddet med opptil %d kr/mnd.\n\n"
                            . "Hva bør du gjøre?\n"
                            . "– Unngå å kjøre elbil-lader, platetopp/stekeovn og varmepumpe\n"
                            . "  samtidig de neste dagene.\n"
                            . "– Om du lader elbil: reduser til 10 A (2,3 kW) inntil månedsskifte.\n"
                            . "– Flytt vaskemaskin og oppvaskmaskin til tider med lavt forbruk ellers.\n"
                            . "\nSe detaljer: https://lak.kvisle.no/strom/\n",
                            ucfirst(norsk_maned((int)date('n'))), (int)date('Y'),
                            $kap_kw, $topp3_linjer,
                            (int)$trinn['til_kw'], $kw_til,
                            (int)$neste_t['kr'], (int)($neste_t['kr'] - $trinn['kr']),
                            $dager_igjen, $dager_igjen === 1 ? '' : 'er',
                            (int)$trinn['til_kw'], (int)($neste_t['kr'] - $trinn['kr'])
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

// D10: Avviksdeteksjon – varsle ved uvanlig høyt forbruk (>2,5× snitt siste 7 dager)
$siste_minutt = $strom_pdo->query(
    'SELECT ts, watt_snitt FROM strom_minutt ORDER BY ts DESC LIMIT 1'
)->fetch();
// Kun kjør D10 hvis data er ferskt (< 10 min) – ellers er det et pipeline-gap, ikke avvik
if ($siste_minutt && (time() - (int)$siste_minutt['ts']) < 600) {
    $siste_watt = (int)$siste_minutt['watt_snitt'];
    $uke_start = time() - 7 * 86400;
    $snitt_stmt = $strom_pdo->prepare('SELECT AVG(watt_snitt) FROM strom_minutt WHERE ts >= ?');
    $snitt_stmt->execute([$uke_start]);
    $snitt_w = (float)($snitt_stmt->fetchColumn() ?: 0);

    $terskel_avvik = max(5000, $snitt_w * 2.5);
    if ($snitt_w > 100 && $siste_watt > $terskel_avvik) {
        $varslet_avvik = $strom_pdo->query(
            "SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_avvik'"
        )->fetchColumn();
        if (!$varsling_pauset && !$avvik_pauset && (!$varslet_avvik || (time() - strtotime($varslet_avvik)) > 3600)) {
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

if (!$varsling_pauset) {
    send_varsling($emne, $tekst);

    $strom_pdo->prepare(
        "INSERT INTO strom_status (nokkel, verdi) VALUES ('sist_varslet_gap', NOW())
         ON DUPLICATE KEY UPDATE verdi=NOW()"
    )->execute();

    echo date('H:i:s') . " cron_sjekk: VARSEL sendt – gap på {$minutter} min\n";
} else {
    echo date('H:i:s') . " cron_sjekk: gap på {$minutter} min – varsling pauset\n";
}
