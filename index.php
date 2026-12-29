<?php
require_once __DIR__ . '/includes/db.php';
require_once __DIR__ . '/includes/nettleie.php';
session_start_sikker();
krev_innlogging();

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);

$_dager_no = ['Monday'=>'Mandag','Tuesday'=>'Tirsdag','Wednesday'=>'Onsdag','Thursday'=>'Torsdag','Friday'=>'Fredag','Saturday'=>'Lørdag','Sunday'=>'Søndag'];
$_mnd_no   = ['January'=>'januar','February'=>'februar','March'=>'mars','April'=>'april','May'=>'mai','June'=>'juni','July'=>'juli','August'=>'august','September'=>'september','October'=>'oktober','November'=>'november','December'=>'desember'];
$dag_no    = $_dager_no[$naa->format('l')] ?? $naa->format('l');
$dato_no   = $naa->format('j') . '. ' . ($_mnd_no[$naa->format('F')] ?? $naa->format('F')) . ' ' . $naa->format('Y');

// Siste råmåling
$siste = $strom_pdo->query(
    'SELECT watt, kwh_i_dag, ts FROM strom_raa ORDER BY ts DESC LIMIT 1'
)->fetch();

// Siste ingest-tidspunkt
$sist_tid = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'siste_ingest_tid'"
)->fetchColumn();

// Pris/nettleie-konstanter brukes i chart-beregning (definert tidlig)
$nettleie_cache     = nettleie_hent_cache();
$nettleie_per_kwh   = nettleie_energiledd_naa($nettleie_cache);     // dag/natt-bevisst, nå
$kapasitetsledd_trinn = nettleie_kapasitetsledd($nettleie_cache);   // fra cache eller config
// Strømstøtte: avsluttet – settes til 0
$stotte_terskel_eks = 0.0;
$stotte_terskel     = 0.0;
$paaslag            = defined('STROM_PAASLAG_KR_KWH')           ? (float)STROM_PAASLAG_KR_KWH           : 0.0;
$leverandor_fast    = defined('STROM_LEVERANDOR_FAST_KR_MND')   ? (float)STROM_LEVERANDOR_FAST_KR_MND   : 0.0;
$norgespris_aktiv   = defined('NORGESPRIS_AKTIV')               ? (bool)NORGESPRIS_AKTIV                : false;
$norgespris_kr      = defined('NORGESPRIS_KR_KWH')              ? (float)NORGESPRIS_KR_KWH              : 0.50;

// Dag-navigasjon: ?dag=YYYY-MM-DD viser en historisk dag i 24t-grafen
$dag_valgt = null;
if (!empty($_GET['dag']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $_GET['dag'])) {
    try {
        $_dag_dt = new DateTimeImmutable($_GET['dag'] . ' 00:00:00', $tz);
        if ($_dag_dt->format('Y-m-d') <= $naa->format('Y-m-d')) $dag_valgt = $_dag_dt->format('Y-m-d');
    } catch (\Exception $e) {}
}
$dag_forrige = $dag_valgt
    ? (new DateTimeImmutable($dag_valgt, $tz))->modify('-1 day')->format('Y-m-d')
    : $naa->modify('-1 day')->format('Y-m-d');
$dag_neste = $dag_valgt && $dag_valgt < $naa->format('Y-m-d')
    ? (new DateTimeImmutable($dag_valgt, $tz))->modify('+1 day')->format('Y-m-d')
    : null;

// Timeverdier – valgt dag eller siste 24 timer
if ($dag_valgt) {
    $_d_fra = (new DateTimeImmutable($dag_valgt . ' 00:00:00', $tz))->getTimestamp();
    $_d_til = (new DateTimeImmutable($dag_valgt . ' 23:00:00', $tz))->getTimestamp();
    $fra_24t = $_d_fra;
    $stmt = $strom_pdo->prepare(
        'SELECT t.ts, t.kwh, t.watt_snitt, p.kr, p.energy_kr FROM strom_time t
         LEFT JOIN strom_pris p ON p.ts = t.ts
         WHERE t.ts >= ? AND t.ts <= ? ORDER BY t.ts'
    );
    $stmt->execute([$_d_fra, $_d_til]);
} else {
    $fra_24t = $naa->getTimestamp() - 86400;
    $stmt = $strom_pdo->prepare(
        'SELECT t.ts, t.kwh, t.watt_snitt, p.kr, p.energy_kr FROM strom_time t
         LEFT JOIN strom_pris p ON p.ts = t.ts
         WHERE t.ts >= ? ORDER BY t.ts'
    );
    $stmt->execute([$fra_24t]);
}
$timer_24t = $stmt->fetchAll();

// Siste 30 dager
$dogn_30 = array_reverse($strom_pdo->query(
    'SELECT dato, kwh FROM strom_dogn ORDER BY dato DESC LIMIT 30'
)->fetchAll());

// 30-dagers timer+pris for kostnad per dag og månedsoversikt
$fra_30d_ts = $naa->getTimestamp() - 30 * 86400;
$stm_30d = $strom_pdo->prepare(
    'SELECT t.ts, t.kwh, p.kr, p.energy_kr FROM strom_time t
     LEFT JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= ? ORDER BY t.ts'
);
$stm_30d->execute([$fra_30d_ts]);
$kost_per_dag = [];
$maned_tp     = [];
foreach ($stm_30d->fetchAll() as $_t30) {
    $_dato30 = (new DateTimeImmutable('@'.(int)$_t30['ts']))->setTimezone($tz)->format('Y-m-d');
    $_mk30   = substr($_dato30, 0, 7);
    if (!isset($maned_tp[$_mk30])) $maned_tp[$_mk30] = ['kr'=>0.0,'tt'=>0,'tp'=>0];
    $maned_tp[$_mk30]['tt']++;
    if ($_t30['energy_kr'] !== null) {
        $_kwh30 = (float)$_t30['kwh'] / 1000.0;
        $_e30   = (float)$_t30['energy_kr'];
        $_nl30  = nettleie_energiledd_for_ts((int)$_t30['ts'], $nettleie_cache);
        if ($norgespris_aktiv) {
            $_kost30 = $_kwh30 * ($norgespris_kr + $_nl30 + $paaslag);
        } else {
            $_kost30 = $_kwh30 * ($_e30 + $_nl30 + $paaslag);
        }
        $kost_per_dag[$_dato30] = ($kost_per_dag[$_dato30] ?? 0.0) + $_kost30;
        $maned_tp[$_mk30]['kr'] += $_kost30;
        $maned_tp[$_mk30]['tp']++;
    }
}

// Chart-data 24t
$timer_labels = $timer_kwh = $timer_watt = $timer_kost = [];
foreach ($timer_24t as $t) {
    $dt = (new DateTimeImmutable('@' . $t['ts']))->setTimezone($tz);
    $timer_labels[] = $dt->format('H:i');
    $_kwh_t = round((float)$t['kwh'] / 1000, 3);
    $timer_kwh[]  = $_kwh_t;
    $timer_watt[] = (int)$t['watt_snitt'];
    if ($t['energy_kr'] !== null) {
        $_e_t  = (float)$t['energy_kr'];
        $_nl_t = nettleie_energiledd_for_ts((int)$t['ts'], $nettleie_cache);
        if ($norgespris_aktiv) {
            $timer_kost[] = round($_kwh_t * ($norgespris_kr + $_nl_t + $paaslag), 2);
        } else {
            $timer_kost[] = round($_kwh_t * ($_e_t + $_nl_t + $paaslag), 2);
        }
    } else {
        $timer_kost[] = null;
    }
}

// Chart-data 30d (kostnad erstatter temperatur)
$dogn_labels = $dogn_kwh = $dogn_kost = [];
$ant_dager = count($dogn_30);
foreach ($dogn_30 as $d) {
    [$y, $m, $dag] = explode('-', $d['dato']);
    $dogn_labels[] = "$dag.$m";
    $dogn_kwh[]    = round((float)$d['kwh'] / 1000, 2);
    $dogn_kost[]   = isset($kost_per_dag[$d['dato']]) ? round($kost_per_dag[$d['dato']], 0) : null;
}
$har_dogn_kost = !empty(array_filter($dogn_kost, fn($v) => $v !== null));

// I går – sammenligning med samme tidspunkt i dag
$igaar_kwh_tid = null;
if ((int)$naa->format('H') > 0) {
    $igaar_s = $strom_pdo->prepare('SELECT SUM(kwh) FROM strom_time WHERE ts >= ? AND ts < ?');
    $igaar_s->execute([
        (int)(new DateTimeImmutable('yesterday 00:00:00', $tz))->getTimestamp(),
        (int)(new DateTimeImmutable('yesterday ' . $naa->format('H') . ':00:00', $tz))->getTimestamp(),
    ]);
    $_igv = round((float)($igaar_s->fetchColumn() ?: 0) / 1000, 2);
    $igaar_kwh_tid = $_igv > 0 ? $_igv : null;
}

// Månedsoversikt fra strom_dogn (opptil 365 dager)
$_mnd_no_hist = ['01'=>'jan','02'=>'feb','03'=>'mar','04'=>'apr','05'=>'mai','06'=>'jun',
                 '07'=>'jul','08'=>'aug','09'=>'sep','10'=>'okt','11'=>'nov','12'=>'des'];
$maned_hist    = [];
$maned_topp_hi = []; // {YYYY-MM => [{dato, kw}]} for historisk effekttrinn
$_dag_naa_mnd  = $naa->format('Y-m');
foreach ($strom_pdo->query('SELECT dato, kwh, topp FROM strom_dogn ORDER BY dato')->fetchAll() as $_dh) {
    $mk = substr($_dh['dato'],0,7);
    if (!isset($maned_hist[$mk])) $maned_hist[$mk] = [
        'mnd_no' => ($_mnd_no_hist[substr($_dh['dato'],5,2)]??'').' '.substr($_dh['dato'],0,4),
        'kwh'    => 0.0,
    ];
    $maned_hist[$mk]['kwh'] += (float)$_dh['kwh']/1000.0;
    // Samle topp-data for historiske måneder (ikke inneværende)
    if ($mk !== $_dag_naa_mnd && $_dh['topp'] !== null && (float)$_dh['topp'] > 0) {
        $maned_topp_hi[$mk][] = ['dato' => $_dh['dato'], 'kw' => round((float)$_dh['topp'] / 1000, 3)];
    }
}

// Historisk effekttrinn per måned
$hist_trinn = [];
if (!empty($kapasitetsledd_trinn) && !empty($maned_topp_hi)) {
    foreach ($maned_topp_hi as $_mhi_mnd => $_mhi_dager) {
        usort($_mhi_dager, fn($a, $b) => $b['kw'] <=> $a['kw']);
        $_mhi_top3 = array_slice($_mhi_dager, 0, 3);
        if (count($_mhi_top3) < 3) continue;
        $_mhi_kap = round(array_sum(array_column($_mhi_top3, 'kw')) / 3, 2);
        $_mhi_trinn = $_mhi_kr = null;
        foreach ($kapasitetsledd_trinn as $_tr) {
            $_mhi_trinn = $_tr;
            $_mhi_kr    = (float)$_tr['kr'];
            if ($_mhi_kap < (float)$_tr['til_kw']) break;
        }
        $hist_trinn[$_mhi_mnd] = [
            'maned'  => $_mhi_mnd,
            'kap_kw' => $_mhi_kap,
            'trinn'  => $_mhi_trinn,
            'kr'     => $_mhi_kr,
            'topp3'  => $_mhi_top3,
            'n_dager'=> count($_mhi_dager),
        ];
    }
    krsort($hist_trinn); // nyeste først
}
krsort($maned_hist);

// Nøkkeltall
$watt_naa  = $siste ? (int)$siste['watt'] : null;
$kwh_i_dag = $siste ? round((float)$siste['kwh_i_dag'], 2) : null;
$sist_sek  = $siste ? (int)(time() - $siste['ts'] / 1000) : null;
$fersk     = $sist_sek !== null && $sist_sek < 30;

$kwh_siste_24t = array_sum($timer_kwh);
$kwh_30d_snitt = !empty($dogn_kwh) ? round(array_sum($dogn_kwh) / count($dogn_kwh), 1) : null;

$dagskostnad = $kwh_i_dag !== null ? round($kwh_i_dag * $nettleie_per_kwh, 2) : null;

// Spotpris for inneværende time (fra strom_pris, om cron_pris har kjørt)
$time_ts = (int)floor(time() / 3600) * 3600;
$pris_rad = $strom_pdo->prepare('SELECT kr, nivaa, energy_kr FROM strom_pris WHERE ts = ?');
$pris_rad->execute([$time_ts]);
$spotpris = $pris_rad->fetch() ?: null;

// Strømstøtte: terskel (config, eks.mva.) × 1.25 → inkl.mva. → sammenlign mot energy_kr (inkl.mva.)
// støtte = max(0, energy_kr − terskel_inkl) × 0,90  |  netto = energy_kr − støtte
if ($norgespris_aktiv) {
    $stotte_per_kwh = 0.0;
    $netto_spot     = $norgespris_kr;
} else {
    $stotte_per_kwh = 0.0;
    $netto_spot = ($spotpris && $spotpris['energy_kr'] !== null)
        ? (float)$spotpris['energy_kr']
        : null;
}
$total_kr_kwh = $netto_spot !== null ? round($netto_spot + $nettleie_per_kwh + $paaslag, 4) : null;
$kostnad_per_time = ($total_kr_kwh && $watt_naa !== null)
    ? round($total_kr_kwh * $watt_naa / 1000, 2) : null;
$dagskostnad_total = ($total_kr_kwh && $kwh_i_dag !== null)
    ? round($kwh_i_dag * $total_kr_kwh, 2) : null;

// Watt-klasse for farge
$watt_klasse = 'w-lav';
if ($watt_naa !== null) {
    if ($watt_naa > 5000)       $watt_klasse = 'w-hoy';
    elseif ($watt_naa > 2000)   $watt_klasse = 'w-mid';
}

// ── A1 + A3: Månedskostnad og effekttrinn ──────────────────────────────────
$maned_start = (int)(new DateTimeImmutable('first day of this month 00:00:00', $tz))->getTimestamp();
$dager_i_maned = (int)$naa->format('t');
$dager_gatt    = (int)$naa->format('j');

// B5: Månedlig sammenligning – forrige måned
$forrige_start = (int)(new DateTimeImmutable('first day of last month 00:00:00', $tz))->getTimestamp();
$forrige_slutt  = (int)(new DateTimeImmutable('last day of last month 23:59:59', $tz))->getTimestamp();
$forrige_navn   = (new DateTimeImmutable('first day of last month', $tz))->format('F');
$forrige_stmt   = $strom_pdo->prepare('SELECT SUM(kwh) FROM strom_time WHERE ts >= ? AND ts <= ?');
$forrige_stmt->execute([$forrige_start, $forrige_slutt]);
$forrige_kwh = round((float)($forrige_stmt->fetchColumn() ?: 0) / 1000, 1);

$timer_maned = $strom_pdo->query(
    "SELECT t.ts, t.kwh, p.kr, p.energy_kr
     FROM strom_time t
     LEFT JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= {$maned_start}
     ORDER BY t.ts"
)->fetchAll();

$energi_kr   = 0.0;
$nettleie_kr = 0.0;
$maned_kwh   = 0.0;
$topp_per_dag = [];

foreach ($timer_maned as $t) {
    $kwh  = (float)$t['kwh'] / 1000;
    $maned_kwh += $kwh;
    $dato = (new DateTimeImmutable('@' . (int)$t['ts']))->setTimezone($tz)->format('Y-m-d');
    if (!isset($topp_per_dag[$dato]) || $kwh > $topp_per_dag[$dato]) {
        $topp_per_dag[$dato] = $kwh;
    }
    $nettleie_kr += $kwh * nettleie_energiledd_for_ts((int)$t['ts'], $nettleie_cache);
    if ($norgespris_aktiv) {
        $energi_kr += $kwh * ($norgespris_kr + $paaslag);
    } elseif ($t['energy_kr'] !== null) {
        $energi_kr += $kwh * ((float)$t['energy_kr'] + $paaslag);
    }
}

// Kapasitetsledd: gjennomsnitt av de 3 høyeste dagstoppene
arsort($topp_per_dag);
$topp3        = array_slice($topp_per_dag, 0, 3, true);
$kapasitet_kw = count($topp3) > 0 ? round(array_sum($topp3) / count($topp3), 2) : 0.0;

// Effekttrinn-graf: daglig topp sortert etter dato
$topp3_dager = array_keys($topp3);
$et_for_graf = $topp_per_dag;
ksort($et_for_graf);
$et_labels = $et_values = $et_colors = [];
foreach ($et_for_graf as $dato => $kw) {
    [, , $d] = explode('-', $dato);
    $et_labels[] = (int)$d;
    $et_values[] = round($kw, 2);
    $et_colors[] = in_array($dato, $topp3_dager) ? '#d97706' : '#16a34a';
}
$kapasitet_kr     = 0.0;
$kapasitet_trinn  = null;
$neste_trinn      = null;
if (!empty($kapasitetsledd_trinn)) {
    $trinn_liste = $kapasitetsledd_trinn;
    foreach ($trinn_liste as $i => $trinn) {
        if ($kapasitet_kw < $trinn['til_kw']) {
            $kapasitet_kr    = (float)$trinn['kr'];
            $kapasitet_trinn = $trinn;
            if (isset($trinn_liste[$i + 1])) $neste_trinn = $trinn_liste[$i + 1];
            break;
        }
        // Highest tier
        $kapasitet_kr    = (float)$trinn['kr'];
        $kapasitet_trinn = $trinn;
    }
}

$total_maned_kr   = $energi_kr + $nettleie_kr + $kapasitet_kr + $leverandor_fast;
$skalering        = $dager_gatt > 1 ? $dager_i_maned / $dager_gatt : 1;
$prognose_kr      = ($energi_kr + $nettleie_kr) * $skalering + $kapasitet_kr + $leverandor_fast;
$prognose_kwh     = $maned_kwh * $skalering;

// Trinn-progressbar: hvor langt i gjeldende trinn
$trinn_pst = 0;
if ($kapasitet_trinn) {
    $trinn_bredde = $kapasitet_trinn['til_kw'] - $kapasitet_trinn['fra_kw'];
    $trinn_pst = $trinn_bredde > 0
        ? min(100, round(($kapasitet_kw - $kapasitet_trinn['fra_kw']) / $trinn_bredde * 100))
        : 100;
}
$kw_til_neste = $neste_trinn ? round($neste_trinn['fra_kw'] - $kapasitet_kw, 2) : null;

// Trinngrenser for graflinjer – cap til neste trinn for å unngå astronomisk y-akse (YAML har 999 kW siste trinn)
$et_grenser_cap = $neste_trinn
    ? (float)$neste_trinn['til_kw']
    : ($kapasitet_trinn ? (float)$kapasitet_trinn['til_kw'] * 1.5 : 25.0);
$et_grenser = !empty($kapasitetsledd_trinn)
    ? array_values(array_filter(
        array_map(fn($tr) => (float)$tr['til_kw'], $kapasitetsledd_trinn),
        fn($g) => $g <= $et_grenser_cap
      ))
    : [];
$et_y_max = round(max($et_grenser_cap * 1.05, $kapasitet_kw * 1.2), 1);

// Effekttrinn-advarsel: sammenlikn øyeblikkelig watt mot trinngrensen
$et_advarsel     = null; // 'advarsel' eller 'kritisk'
$et_advarsel_pst = 0;
if ($watt_naa !== null && $neste_trinn !== null && $sist_sek !== null && $sist_sek < 300) {
    $watt_kw    = $watt_naa / 1000;
    $grense_kw  = (float)$neste_trinn['fra_kw'];
    if ($grense_kw > 0) {
        $et_advarsel_pst = (int)round($watt_kw / $grense_kw * 100);
        if ($watt_kw >= $grense_kw)         $et_advarsel = 'kritisk';
        elseif ($et_advarsel_pst >= 85)     $et_advarsel = 'advarsel';
    }
}

// ── A2: Kost per kurs fra kurstest.sqlite ──────────────────────────────────
// C8: Prisbevissthet – morgendagens priser og beste/dårligste timer
$imorgen_start = (int)(new DateTimeImmutable('tomorrow 00:00:00', $tz))->getTimestamp();
$imorgen_slutt  = $imorgen_start + 86399;
$pris_imorgen = $strom_pdo->prepare(
    'SELECT ts, kr FROM strom_pris WHERE ts >= ? AND ts <= ? ORDER BY ts'
);
$pris_imorgen->execute([$imorgen_start, $imorgen_slutt]);
$imorgen_rader = $pris_imorgen->fetchAll();

$imorgen_labels = $imorgen_kr = [];
foreach ($imorgen_rader as $p) {
    $dt = (new DateTimeImmutable('@' . (int)$p['ts']))->setTimezone($tz);
    $imorgen_labels[] = $dt->format('H');
    $imorgen_kr[]     = round((float)$p['kr'] * 100, 1); // øre
}
$imorgen_min = !empty($imorgen_kr) ? min($imorgen_kr) : null;
$imorgen_maks = !empty($imorgen_kr) ? max($imorgen_kr) : null;
$imorgen_min_time = $imorgen_min !== null ? array_search($imorgen_min, $imorgen_kr) : null;
$imorgen_maks_time = $imorgen_maks !== null ? array_search($imorgen_maks, $imorgen_kr) : null;

// Fasemåling: siste råmåling med fase-data (kun rader der i1 faktisk er målt)
$fase_rad = $strom_pdo->query(
    'SELECT ts, i1, i3, u1, u2, u3 FROM strom_raa WHERE i1 IS NOT NULL ORDER BY ts DESC LIMIT 1'
)->fetch();

// Siste time med minutt-oppløsning
$fra_time_ts  = $naa->getTimestamp() - 3600;
$stmt_minutt  = $strom_pdo->prepare('SELECT ts, watt_snitt FROM strom_minutt WHERE ts >= ? ORDER BY ts');
$stmt_minutt->execute([$fra_time_ts]);
$minutt_labels = $minutt_watt = $minutt_ts = [];
foreach ($stmt_minutt->fetchAll() as $m) {
    $dt = (new DateTimeImmutable('@' . (int)$m['ts']))->setTimezone($tz);
    $minutt_labels[] = $dt->format('H:i');
    $minutt_watt[]   = (int)$m['watt_snitt'];
    $minutt_ts[]     = (int)$m['ts'];
}

$kurs_estimater = [];
$ksq_sti = __DIR__ . '/data/kurstest.sqlite';
if (file_exists($ksq_sti)) {
    try {
        $ksq = new PDO('sqlite:' . $ksq_sti, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_SILENT,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $kurs_estimater = $ksq->query("
            SELECT k.id, k.navn, k.fase, k.status, k.av_grunn,
                   (SELECT CAST(
                       SUM(CAST(estimat_w AS REAL) * CASE WHEN kvalitet='god' THEN 1.0 ELSE 0.5 END) AS REAL
                    ) / SUM(CASE WHEN kvalitet='god' THEN 1.0 ELSE 0.5 END)
                    FROM kurstest
                    WHERE kurs_id = k.id AND ignorert = 0 AND estimat_w > 0
                   ) AS estimat_w,
                   (SELECT COUNT(*) FROM kurstest
                    WHERE kurs_id = k.id AND ignorert = 0 AND estimat_w > 0
                   ) AS n_tester
            FROM kurs k
            WHERE k.aktiv = 1
            ORDER BY estimat_w DESC
        ")->fetchAll() ?: [];
    } catch (\Throwable) {}
}

// Varmepumpe-sporing
$vp_sesjon          = null;
$vp_maned_kwh       = 0.0;
$vp_maned_antall    = 0;
$vp_siste           = null;
$vp_watt_est        = null;
$vp_antydning       = null;   // ['retning'=>'paa','delta'=>int,'ts'=>int|null]

// Hent watt-estimat for Varmepumpe kompressor fra allerede innlastet kurstest-data
foreach ($kurs_estimater as $_k) {
    if (stripos($_k['navn'], 'Varmepumpe') !== false && stripos($_k['navn'], 'kompressor') !== false && $_k['estimat_w'] > 0) {
        $vp_watt_est = (int)$_k['estimat_w'];
        break;
    }
}

$vp_sti = __DIR__ . '/data/varmepumpe.sqlite';
if (file_exists($vp_sti)) {
    try {
        $vpdb = new PDO('sqlite:' . $vp_sti, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_SILENT,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $vp_sesjon = $vpdb->query('SELECT * FROM sesjon WHERE ts_stopp IS NULL ORDER BY ts_start DESC LIMIT 1')->fetch() ?: null;
        $vm_start  = mktime(0, 0, 0, (int)$naa->format('n'), 1);
        $vms = $vpdb->prepare('SELECT COUNT(*) AS antall, SUM(kwh_est) AS kwh FROM sesjon WHERE ts_start >= ? AND ts_stopp IS NOT NULL');
        $vms->execute([$vm_start]);
        $vmr = $vms->fetch();
        $vp_maned_antall = (int)($vmr['antall'] ?? 0);
        $vp_maned_kwh    = round((float)($vmr['kwh'] ?? 0), 2);
        $vp_siste = $vpdb->query('SELECT * FROM sesjon WHERE ts_stopp IS NOT NULL ORDER BY ts_stopp DESC LIMIT 1')->fetch() ?: null;
    } catch (\Throwable) {}
}

// Auto-deteksjon: sammenlign siste 5 min vs 15–25 min siden
// Bare aktiv når: varmepumpe er "av", estimat er kjent, og AMS-data er ferske (< 10 min)
if (!$vp_sesjon && $vp_watt_est >= 500 && !empty($minutt_ts)
    && (time() - end($minutt_ts)) < 600) {
    $terskel   = max(400, (int)($vp_watt_est * 0.60));
    $naa_ts_vp = time();

    // Gjennomsnitt siste 5 min
    $siste5_w = [];
    foreach (array_reverse(array_keys($minutt_ts)) as $idx) {
        if ($naa_ts_vp - $minutt_ts[$idx] <= 300) $siste5_w[] = $minutt_watt[$idx];
        if (count($siste5_w) >= 5) break;
    }

    // Gjennomsnitt 15–25 min siden
    $for_w = [];
    foreach (array_keys($minutt_ts) as $idx) {
        $alder_min = ($naa_ts_vp - $minutt_ts[$idx]) / 60;
        if ($alder_min >= 15 && $alder_min <= 25) $for_w[] = $minutt_watt[$idx];
    }

    if (count($siste5_w) >= 3 && count($for_w) >= 3) {
        $avg_naa = array_sum($siste5_w) / count($siste5_w);
        $avg_for = array_sum($for_w) / count($for_w);
        $delta   = (int)round($avg_naa - $avg_for);
        if ($delta >= $terskel) {
            // Finn ca. tidspunkt for spranget
            $jump_ts = null;
            foreach (array_keys($minutt_ts) as $idx) {
                if ($minutt_watt[$idx] > $avg_for + $terskel * 0.5) {
                    $jump_ts = $minutt_ts[$idx];
                    break;
                }
            }
            $vp_antydning = ['retning' => 'paa', 'delta' => $delta, 'ts' => $jump_ts];
        }
    }
}

// Elbil-lading
$elbil_sesjon       = null;
$elbil_maned_kwh    = 0.0;
$elbil_maned_antall = 0;
$elbil_siste        = null;
$elbil_sti = __DIR__ . '/data/elbil.sqlite';
if (file_exists($elbil_sti)) {
    try {
        $edb = new PDO('sqlite:' . $elbil_sti, null, null, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_SILENT,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $elbil_sesjon = $edb->query('SELECT * FROM lading WHERE ts_stopp IS NULL ORDER BY ts_start DESC LIMIT 1')->fetch() ?: null;
        $em_start = mktime(0, 0, 0, (int)$naa->format('n'), 1);
        $ems = $edb->prepare('SELECT COUNT(*) AS antall, SUM(kwh_est) AS kwh FROM lading WHERE ts_start >= ? AND ts_stopp IS NOT NULL');
        $ems->execute([$em_start]);
        $emr = $ems->fetch();
        $elbil_maned_antall = (int)($emr['antall'] ?? 0);
        $elbil_maned_kwh    = round((float)($emr['kwh'] ?? 0), 2);
        $elbil_siste = $edb->query('SELECT * FROM lading WHERE ts_stopp IS NOT NULL ORDER BY ts_stopp DESC LIMIT 1')->fetch() ?: null;
    } catch (\Throwable) {}
}
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Strøm – lak.kvisle.no</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<script src="/strom/static/chart.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;
  --bg:#ffffff;--bg-warm:#faf9f7;
  --red:#b5262e;--green:#16a34a;--amber:#d97706;
  --header-bg:#1a2e1a;--header-ink:#f0f7f0;--header-ink-lt:#8fb88f;--header-rule:#2d4a2d;
  --topbar:#16a34a;--accent:#16a34a;
  --serif:'Playfair Display',Georgia,serif;
  --sans:'DM Sans','Helvetica Neue',Arial,sans-serif;
  --max:1080px;
}
html{font-size:17px;scrollbar-gutter:stable}
body{font-family:var(--sans);background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column}
.top-bar{height:3px;background:var(--topbar)}
header{background:var(--header-bg);border-bottom:none}
.header-top{max-width:var(--max);margin:0 auto;padding:22px 24px 16px;display:flex;align-items:center;justify-content:space-between;gap:16px}
.masthead-logo{height:56px;width:56px;vertical-align:middle;margin-right:10px}
.masthead{font-family:var(--serif);font-size:2rem;font-weight:700;color:var(--header-ink);letter-spacing:-.03em;text-decoration:none;line-height:1}
.header-dateline{font-size:.8rem;color:var(--header-ink-lt);letter-spacing:.06em;text-transform:uppercase;text-align:right;line-height:1.6}
.header-nav{max-width:var(--max);margin:0 auto;padding:0 24px;background:var(--header-bg);border-top:1px solid var(--header-rule);display:flex;overflow-x:auto}
.header-nav a{font-size:.8rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--header-ink-lt);text-decoration:none;padding:9px 16px 8px;border-bottom:2px solid transparent;white-space:nowrap;transition:color .15s,border-color .15s}
.header-nav a:hover,.header-nav a.aktiv{color:var(--header-ink);border-color:var(--topbar)}
.header-nav a.logout{margin-left:auto;color:var(--header-ink-lt)}
.portal-lenke{font-size:.72rem;color:var(--header-ink-lt);text-decoration:none;display:block;text-align:right;margin-bottom:3px;letter-spacing:.02em}
.portal-lenke:hover{color:var(--header-ink)}
main{flex:1;max-width:var(--max);margin:0 auto;width:100%;padding:36px 24px 80px}
.section-head{display:flex;align-items:center;gap:12px;margin-bottom:28px}
.section-kicker{font-size:.82rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--accent);white-space:nowrap}
.section-rule{flex:1;height:1px;background:var(--rule)}

/* Nøkkeltall */
.kort-rad{display:grid;grid-template-columns:repeat(4,1fr);gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:40px}
.kort{background:var(--bg);padding:24px 20px}
.kort-etikett{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:10px}
.kort-verdi{font-family:var(--serif);font-size:2.2rem;font-weight:700;line-height:1;letter-spacing:-.02em}
.kort-enhet{font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px;font-family:var(--sans)}
.kort-sub{font-size:.72rem;color:var(--ink-lt);margin-top:6px;font-weight:300}
.w-lav{color:var(--green)}
.w-mid{color:var(--amber)}
.w-hoy{color:var(--red)}

/* Effekttrinn-advarsel */
.et-banner{padding:13px 18px;border-radius:3px;font-size:.85rem;line-height:1.55;margin-bottom:20px;display:flex;align-items:flex-start;gap:12px}
.et-banner-ikon{font-size:1.1rem;line-height:1.3;flex-shrink:0}
.et-banner.advarsel{background:#fffbeb;border:1px solid #fcd34d;color:#92400e}
.et-banner.kritisk{background:#fef2f2;border:2px solid var(--red);color:#991b1b}

/* Puls-indikator */
.puls{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--green);margin-right:5px;vertical-align:middle}
.puls.gammel{background:#ccc}

/* Grafer */
.chart-grid{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:40px}
.chart-boks{border:1px solid var(--rule);padding:20px 20px 16px}
.chart-tittel{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:16px}
.chart-wrap{position:relative;height:220px;width:100%;display:block}
.dag-nav{display:flex;gap:12px;align-items:center;margin-bottom:12px}
.dag-nav a{font-size:.78rem;font-weight:500;color:var(--accent);text-decoration:none;padding:2px 6px;border:1px solid var(--accent);border-radius:3px}
.dag-nav a:hover{background:var(--accent);color:#fff}
.dag-nav-dis{font-size:.78rem;font-weight:500;color:var(--ink-lt);padding:2px 6px;border:1px solid var(--rule);border-radius:3px}
.dag-nav-dato{font-size:.78rem;font-weight:600;color:var(--ink);flex:1;text-align:center}

/* Ingen data */
.ingen-data{text-align:center;font-family:var(--serif);font-style:italic;color:var(--ink-lt);padding:60px 0}

/* Historisk effekttrinn */
.hist-trinn-tab{width:100%;border-collapse:collapse;font-size:.85rem}
.hist-trinn-tab thead th{font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);padding:0 12px 8px;text-align:left;border-bottom:1px solid var(--rule)}
.hist-trinn-tab tbody tr{border-bottom:1px solid var(--rule-lt)}
.hist-trinn-tab tbody tr:last-child{border-bottom:none}
.hist-trinn-tab td{padding:9px 12px;vertical-align:middle}
.hist-trinn-tab td.num{text-align:right;font-variant-numeric:tabular-nums}
.hist-trinn-badge{display:inline-block;padding:1px 7px;border-radius:3px;font-size:.75rem;font-weight:600;background:#ebebeb;color:var(--ink-mid)}

/* Månedskostnad */
.seksjon{margin-bottom:48px}
.section-head{display:flex;align-items:center;gap:12px;margin-bottom:24px}
.maned-rad{display:grid;grid-template-columns:repeat(4,1fr);gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:20px}
.maned-boks{background:var(--bg);padding:18px 20px}
.maned-etikett{font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:8px}
.maned-verdi{font-family:var(--serif);font-size:1.6rem;font-weight:700;line-height:1}
.maned-sub{font-size:.72rem;color:var(--ink-lt);margin-top:5px;line-height:1.5}
.maned-prognose{font-size:.82rem;color:var(--ink-lt);border-top:1px solid var(--rule-lt);padding-top:12px;line-height:1.8}
.maned-prognose strong{color:var(--ink)}

/* Effekttrinn */
.trinn-boks{border:1px solid var(--rule);padding:16px 20px;margin-bottom:20px}
.trinn-topp{display:flex;align-items:center;justify-content:space-between;gap:16px;margin-bottom:12px;flex-wrap:wrap}
.trinn-label{font-family:var(--serif);font-size:1.3rem;font-weight:700}
.trinn-kw{font-size:.82rem;color:var(--ink-lt);line-height:1.6}
.trinn-bar-wrap{height:8px;background:#ebebeb;border-radius:4px;overflow:hidden;margin-bottom:8px}
.trinn-bar{height:8px;border-radius:4px;background:var(--green);transition:width .4s}
.trinn-bar.warn{background:var(--amber)}
.trinn-bar.hoy{background:var(--red)}
.trinn-meta{font-size:.78rem;color:var(--ink-lt);display:flex;justify-content:space-between;flex-wrap:wrap;gap:8px}

/* Kost per kurs */
.kost-tab{width:100%;border-collapse:collapse;font-size:.85rem}
.kost-tab thead th{font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);padding:0 12px 8px;text-align:left;border-bottom:1px solid var(--rule)}
.kost-tab thead th:last-child,.kost-tab thead th:nth-child(3),.kost-tab thead th:nth-child(4){text-align:right}
.kost-tab tbody tr{border-bottom:1px solid var(--rule-lt)}
.kost-tab tbody tr:last-child{border-bottom:none}
.kost-tab td{padding:9px 12px;vertical-align:middle}
.kost-tab td:nth-child(3),.kost-tab td:nth-child(4){text-align:right;font-variant-numeric:tabular-nums}
.kost-watt{font-weight:600}
.kost-sub{font-size:.72rem;color:var(--ink-lt);display:block;margin-top:1px}
.kost-av{opacity:.5;font-style:italic}

footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}
.pause-knapp{background:none;border:1px solid var(--rule);padding:2px 8px;font-family:var(--sans);font-size:.7rem;color:var(--ink-lt);cursor:pointer;border-radius:2px;vertical-align:middle;margin-left:6px}
.pause-knapp:hover{border-color:var(--ink-mid);color:var(--ink)}
.pause-knapp.pauset{background:var(--amber);border-color:var(--amber);color:#fff}

/* Elbil-lading */
.elbil-boks{border:1px solid var(--rule);padding:16px 20px;margin-bottom:12px}
.elbil-puls{display:inline-block;width:9px;height:9px;border-radius:50%;background:var(--green);margin-right:5px;vertical-align:middle;animation:blink 1.6s ease-in-out infinite}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.4}}
.elbil-rad{display:grid;grid-template-columns:repeat(3,1fr);gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:14px}
.elbil-celle{background:var(--bg);padding:12px 16px}
.elbil-etikett{font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:5px}
.elbil-verdi{font-family:var(--serif);font-size:1.3rem;font-weight:700;line-height:1}
.elbil-knapp{display:inline-flex;align-items:center;gap:6px;padding:9px 20px;border:none;border-radius:3px;font-family:var(--sans);font-size:.85rem;font-weight:500;cursor:pointer;transition:opacity .15s}
.elbil-knapp.start{background:var(--accent);color:#fff}
.elbil-knapp.stopp{background:var(--red);color:#fff}
.elbil-knapp:hover{opacity:.85}
.elbil-amp-sel{font-family:var(--sans);font-size:.85rem;padding:8px 10px;border:1px solid var(--rule);border-radius:3px;background:var(--bg);color:var(--ink)}

/* Varmepumpe-antydning */
.vp-antydning{background:#fffbeb;border:1px solid #fcd34d;padding:12px 16px;margin-top:10px;display:flex;align-items:flex-start;gap:12px;flex-wrap:wrap;font-size:.82rem;line-height:1.6}
.vp-antydning-tekst{flex:1;min-width:0}
.vp-ant-knapp{padding:6px 14px;border:1px solid #d97706;background:#fff;color:#92400e;border-radius:3px;font-size:.8rem;cursor:pointer;font-family:var(--sans);white-space:nowrap;transition:background .12s}
.vp-ant-knapp:hover{background:#fef3c7}

/* Fasemåling: 3-kolonne → kollapser separat fra 4-kol nøkkeltall */
.fase-kort-rad{grid-template-columns:repeat(3,1fr)}

@media(max-width:800px){
  .kort-rad{grid-template-columns:repeat(2,1fr)}
  .chart-grid{grid-template-columns:1fr}
  .maned-rad{grid-template-columns:repeat(2,1fr)}
}
@media(max-width:800px){
  .header-top{padding:16px 16px 12px}
  .masthead-logo{height:44px;width:44px}
  .header-nav{padding:0 12px}
  .chart-boks{padding:14px 12px 12px}
  .maned-boks{padding:12px 14px}
  .kost-tab td{padding:7px 8px}
  .kost-tab thead th{padding:0 8px 8px}
  footer{padding:12px 16px}
}
@media(max-width:520px){
  .kort-rad{grid-template-columns:1fr 1fr}
  .kort-verdi{font-size:1.6rem}
  .maned-rad{grid-template-columns:1fr 1fr}
  .maned-verdi{font-size:1.3rem}
  .fase-kort-rad{grid-template-columns:1fr}
  main{padding:16px 12px 48px}
  .masthead{font-size:1.4rem}
  .masthead-logo{height:34px;width:34px}
  .header-dateline{display:none}
  .kost-tab thead th:nth-child(3),.kost-tab td:nth-child(3){display:none}
  .kost-tab thead th:nth-child(4),.kost-tab td:nth-child(4){display:none}
  .elbil-rad{grid-template-columns:1fr 1fr}
  .elbil-rad .elbil-celle:last-child{grid-column:span 2}
  .maned-prognose{font-size:.78rem}
  .dag-nav a,.dag-nav-dis{font-size:.72rem;padding:3px 5px}
  .footer-inner{flex-direction:column;gap:4px}
  .hist-skjul-mobil{display:none}
}

/* Ekspanderbare seksjoner */
details.seksjon-detaljer > summary,
details.detaljer-inline > summary {
  cursor: pointer;
  list-style: none;
  user-select: none;
}
details.seksjon-detaljer > summary::-webkit-details-marker,
details.detaljer-inline > summary::-webkit-details-marker { display: none; }

details.seksjon-detaljer > summary {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 24px;
}
details.seksjon-detaljer > summary .section-kicker { pointer-events: none }
details.seksjon-detaljer > summary .toggle-pil {
  font-size: .78rem; color: var(--accent); font-weight: 500; white-space: nowrap;
  margin-left: 4px; transition: transform .18s;
}
details.seksjon-detaljer[open] > summary .toggle-pil { transform: rotate(90deg); }

details.detaljer-inline { margin-top: 10px; }
details.detaljer-inline > summary {
  font-size: .78rem; color: var(--accent); font-weight: 500;
  display: inline-flex; align-items: center; gap: 4px;
  padding: 2px 0; border: none; background: none;
}
details.detaljer-inline > summary::after { content: ' ▼'; font-size: .7rem; }
details.detaljer-inline[open] > summary::after { content: ' ▲'; }
</style>
</head>
<body>
<div class="top-bar"></div>
<header>
  <div class="header-top">
    <a class="masthead" href="/strom/"><img src="/strom/static/favicon.svg" alt="" class="masthead-logo">Strøm E12b</a>
    <div>
      <a href="/" class="portal-lenke">← Portal</a>
      <div class="header-dateline"><?= $dag_no ?><br><?= $dato_no ?></div>
    </div>
  </div>
  <nav class="header-nav">
    <a href="/strom/" class="aktiv">Strøm</a>
    <a href="/strom/kurs.php">Sikringer</a>
    <a href="/strom/status.php">Status</a>
    <a href="/strom/status.php#varsling">Varsling</a>
    <a href="/strom/om.php">Om</a>
    <?php if (er_strom_admin()): ?><a href="/strom/brukere.php">Brukere</a><?php endif; ?>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>
  <div class="section-head">
    <span class="section-kicker">Strøm</span>
    <div class="section-rule"></div>
    <?php if ($siste): ?>
    <span style="font-size:.68rem;color:var(--ink-lt)">
      <span class="puls <?= $fersk ? '' : 'gammel' ?>"></span>
      <?php if ($fersk): ?>
        Oppdatert nå
      <?php else: ?>
        Sist for <?= $sist_sek < 3600 ? round($sist_sek/60).'&nbsp;min' : round($sist_sek/3600).'&nbsp;t' ?> siden
      <?php endif; ?>
    </span>
    <?php endif; ?>
  </div>

  <?php if ($et_advarsel): ?>
  <div class="et-banner <?= $et_advarsel ?>">
    <span class="et-banner-ikon"><?= $et_advarsel === 'kritisk' ? '⚠' : '▲' ?></span>
    <span>
    <?php if ($et_advarsel === 'kritisk'): ?>
      <strong>Over effekttrinn-grensen!</strong> Nåværende forbruk er <?= round($watt_naa / 1000, 2) ?>&nbsp;kW – overskrider grensen på <?= number_format($neste_trinn['fra_kw'], 0) ?>&nbsp;kW.
      Om dette vedvarer en time kan det heve effekttrinnet (+<?= number_format($neste_trinn['kr'] - $kapasitet_kr, 0, ',', '&nbsp;') ?>&nbsp;kr/mnd).
    <?php else: ?>
      <strong>Nærmer seg effekttrinn-grensen!</strong> Nåværende forbruk er <?= round($watt_naa / 1000, 2) ?>&nbsp;kW (<?= $et_advarsel_pst ?>&nbsp;% av grensen på <?= number_format($neste_trinn['fra_kw'], 0) ?>&nbsp;kW) – kun <?= round($neste_trinn['fra_kw'] - $watt_naa / 1000, 2) ?>&nbsp;kW igjen til neste trinn (+<?= number_format($neste_trinn['kr'] - $kapasitet_kr, 0, ',', '&nbsp;') ?>&nbsp;kr/mnd).
    <?php endif; ?>
    </span>
  </div>
  <?php endif; ?>

  <div class="kort-rad">
    <div class="kort">
      <div class="kort-etikett">Nå</div>
      <?php if ($watt_naa !== null): ?>
      <div class="kort-verdi <?=$watt_klasse?>"><?=number_format($watt_naa, 0, ',', '&nbsp;')?><span class="kort-enhet">W</span></div>
      <?php if ($kostnad_per_time !== null): ?>
      <div class="kort-sub"><?=number_format($kostnad_per_time, 2, ',', '&nbsp;')?> kr/t · <?=number_format($total_kr_kwh, 2, ',', '')?> kr/kWh<?php
        if ($spotpris !== null):
          $_so = round($spotpris['energy_kr'] * 100, 1); $_ne = round($nettleie_per_kwh * 100, 1);
        ?><br><span style="font-size:.68rem"><?= number_format($_so,1,',','') ?>ø spot + <?= number_format($_ne,1,',','') ?>ø nett</span><?php endif; ?></div>
      <?php else: ?>
      <div class="kort-sub"><?=round($watt_naa/1000, 2)?> kW</div>
      <?php endif; ?>
      <?php else: ?>
      <div class="kort-verdi" style="color:var(--ink-lt)">—</div>
      <?php endif; ?>
    </div>
    <div class="kort">
      <div class="kort-etikett">I dag</div>
      <?php if ($kwh_i_dag !== null): ?>
      <div class="kort-verdi"><?=number_format($kwh_i_dag, 2, ',', '&nbsp;')?><span class="kort-enhet">kWh</span></div>
      <?php if ($dagskostnad_total !== null): ?>
      <div class="kort-sub">≈ <?=number_format($dagskostnad_total, 2, ',', '&nbsp;')?> kr (spot+nett)<?php if ($igaar_kwh_tid !== null): ?><br>I går kl. <?= $naa->format('H') ?>: <?= number_format($igaar_kwh_tid, 2, ',', '') ?> kWh<?php endif; ?></div>
      <?php elseif ($dagskostnad !== null): ?>
      <div class="kort-sub">≈ <?=number_format($dagskostnad, 2, ',', '&nbsp;')?> kr nettleie<?php if ($igaar_kwh_tid !== null): ?><br>I går kl. <?= $naa->format('H') ?>: <?= number_format($igaar_kwh_tid, 2, ',', '') ?> kWh<?php endif; ?></div>
      <?php elseif ($igaar_kwh_tid !== null): ?>
      <div class="kort-sub">I går kl. <?= $naa->format('H') ?>: <?= number_format($igaar_kwh_tid, 2, ',', '') ?> kWh</div>
      <?php endif; ?>
      <?php else: ?>
      <div class="kort-verdi" style="color:var(--ink-lt)">—</div>
      <?php endif; ?>
    </div>
    <div class="kort">
      <div class="kort-etikett">Siste 24 timer</div>
      <?php if ($kwh_siste_24t > 0): ?>
      <div class="kort-verdi"><?=number_format($kwh_siste_24t, 2, ',', '&nbsp;')?><span class="kort-enhet">kWh</span></div>
      <?php else: ?>
      <div class="kort-verdi" style="color:var(--ink-lt)">—</div>
      <?php endif; ?>
    </div>
    <div class="kort">
      <div class="kort-etikett">Snitt per dag (30d)</div>
      <?php if ($kwh_30d_snitt !== null): ?>
      <div class="kort-verdi"><?=number_format($kwh_30d_snitt, 1, ',', '&nbsp;')?><span class="kort-enhet">kWh</span></div>
      <?php else: ?>
      <div class="kort-verdi" style="color:var(--ink-lt)">—</div>
      <div class="kort-sub">Bygger historikk</div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ── Fasemåling ────────────────────────────────────────────────── -->
  <?php
  $l1_w = $l2_w = $l3_w = null;
  if ($fase_rad && $fase_rad['i1'] !== null) $l1_w = round(($fase_rad['u1'] ?? 230) * $fase_rad['i1']);
  if ($fase_rad && $fase_rad['i3'] !== null) $l3_w = round(($fase_rad['u3'] ?? 230) * $fase_rad['i3']);
  if ($l1_w !== null && $l3_w !== null && $watt_naa !== null) $l2_w = max(0, $watt_naa - $l1_w - $l3_w);
  $fase_alder_sek = $fase_rad ? (int)(time() - (int)$fase_rad['ts'] / 1000) : null;
  $fase_gammel    = $fase_alder_sek !== null && $fase_alder_sek > 90;
  function fase_alder_txt(int $sek): string {
      if ($sek < 120) return $sek . ' sek siden';
      if ($sek < 3600) return round($sek / 60) . ' min siden';
      return round($sek / 3600, 1) . ' t siden';
  }
  ?>
  <div class="seksjon" style="margin-bottom:24px">
    <div class="section-head">
      <span class="section-kicker">Fasemåling</span>
      <div class="section-rule"></div>
      <?php if ($siste): ?>
      <span style="font-size:.68rem;color:var(--ink-lt)">
        <span class="puls <?= $fersk ? '' : 'gammel' ?>"></span>
        <?= $fersk ? 'Oppdatert nå' : (($sist_sek < 3600 ? round($sist_sek/60).' min' : round($sist_sek/3600,1).' t').' siden') ?>
      </span>
      <?php endif; ?>
      <?php if ($fase_gammel): ?>
      <span style="font-size:.68rem;color:var(--amber)">
        Fase-data: <?= fase_alder_txt($fase_alder_sek) ?>
      </span>
      <?php endif; ?>
    </div>

    <div class="kort-rad fase-kort-rad" style="margin-bottom:12px">
      <div class="kort">
        <div class="kort-etikett">Fase 1 (L1)</div>
        <?php if ($l1_w !== null): ?>
          <div class="kort-verdi" <?= $fase_gammel ? 'style="color:var(--amber)"' : '' ?>><?= number_format($l1_w, 0, ',', '&nbsp;') ?><span class="kort-enhet">W</span></div>
          <div class="kort-sub"><?= round($fase_rad['i1'], 1) ?> A<?= $fase_rad['u1'] ? ' · ' . round($fase_rad['u1']) . ' V' : '' ?></div>
        <?php else: ?>
          <div class="kort-verdi" style="font-size:1rem;color:var(--ink-lt);font-family:var(--sans)">Ikke tilgjengelig</div>
          <div class="kort-sub">ingen utvidet telegram mottatt ennå</div>
        <?php endif; ?>
      </div>
      <div class="kort">
        <div class="kort-etikett">Fase 2 (L2)</div>
        <?php if ($l2_w !== null): ?>
          <div class="kort-verdi" <?= $fase_gammel ? 'style="color:var(--amber)"' : '' ?>><?= number_format($l2_w, 0, ',', '&nbsp;') ?><span class="kort-enhet">W</span></div>
          <div class="kort-sub">beregnet (total − L1 − L3)<?= $fase_rad['u2'] ? ' · ' . round($fase_rad['u2']) . ' V' : '' ?></div>
        <?php else: ?>
          <div class="kort-verdi" style="font-size:1rem;color:var(--ink-lt);font-family:var(--sans)">Ikke tilgjengelig</div>
          <div class="kort-sub">beregnes fra L1 + L3</div>
        <?php endif; ?>
      </div>
      <div class="kort">
        <div class="kort-etikett">Fase 3 (L3)</div>
        <?php if ($l3_w !== null): ?>
          <div class="kort-verdi" <?= $fase_gammel ? 'style="color:var(--amber)"' : '' ?>><?= number_format($l3_w, 0, ',', '&nbsp;') ?><span class="kort-enhet">W</span></div>
          <div class="kort-sub"><?= round($fase_rad['i3'], 1) ?> A<?= $fase_rad['u3'] ? ' · ' . round($fase_rad['u3']) . ' V' : '' ?></div>
        <?php else: ?>
          <div class="kort-verdi" style="font-size:1rem;color:var(--ink-lt);font-family:var(--sans)">Ikke tilgjengelig</div>
          <div class="kort-sub">ingen utvidet telegram mottatt ennå</div>
        <?php endif; ?>
      </div>
    </div>

    <div class="chart-boks" style="margin-bottom:0">
      <div style="display:flex;align-items:baseline;gap:20px;flex-wrap:wrap;margin-bottom:8px">
        <div>
          <div class="kort-etikett" style="margin-bottom:4px">Totalt</div>
          <div class="kort-verdi <?=$watt_klasse?>" style="font-size:1.6rem">
            <?= $watt_naa !== null ? number_format($watt_naa, 0, ',', '&nbsp;') : '—' ?><span class="kort-enhet">W</span>
          </div>
        </div>
        <div style="font-size:.78rem;color:var(--ink-lt);line-height:1.8">
          <?= ($l1_w === null) ? 'Fase-data ikke tilgjengelig fra AMS-grensesnitt · ' : '' ?>Maks per fase: 25&nbsp;A<br>
          L1: <?= $l1_w !== null ? number_format($l1_w, 0, ',', '&nbsp;').' W' : '—' ?> ·
          L2: <?= $l2_w !== null ? number_format($l2_w, 0, ',', '&nbsp;').' W' : '—' ?> ·
          L3: <?= $l3_w !== null ? number_format($l3_w, 0, ',', '&nbsp;').' W' : '—' ?>
        </div>
      </div>
      <?php if (!empty($minutt_watt)): ?>
      <details class="detaljer-inline">
        <summary>Effekt siste time</summary>
        <div style="margin-top:12px">
          <div class="chart-tittel">Effekt siste time (W)</div>
          <div class="chart-wrap"><canvas id="chartMinutt"></canvas></div>
        </div>
      </details>
      <?php endif; ?>
    </div>
  </div>

  <div class="chart-grid">
    <div class="chart-boks">
      <?php
        $_har_timer_kost = !empty(array_filter($timer_kost, fn($v) => $v !== null));
        if ($dag_valgt) {
            $_dag_dt_vis = new DateTimeImmutable($dag_valgt . ' 00:00:00', $tz);
            $_tittel_dag = $_dag_dt_vis->format('j') . '. ' . ($_mnd_no[$_dag_dt_vis->format('F')] ?? $_dag_dt_vis->format('F')) . ' ' . $_dag_dt_vis->format('Y');
        }
        $_24t_tittel = $dag_valgt ? $_tittel_dag : 'siste 24 timer';
      ?>
      <div class="dag-nav">
        <a href="?dag=<?= htmlspecialchars($dag_forrige) ?>">← Forrige</a>
        <?php if ($dag_valgt): ?>
        <span class="dag-nav-dato"><?= htmlspecialchars($_tittel_dag) ?></span>
        <a href="/strom/">I dag</a>
        <?php else: ?>
        <span class="dag-nav-dato"></span>
        <?php endif; ?>
        <?php if ($dag_neste): ?>
        <a href="?dag=<?= htmlspecialchars($dag_neste) ?>">Neste →</a>
        <?php else: ?>
        <span class="dag-nav-dis">Neste →</span>
        <?php endif; ?>
      </div>
      <div class="chart-tittel">Forbruk per time – <?= $_24t_tittel ?> (kWh<?= $_har_timer_kost ? ' · kr' : '' ?>)</div>
      <?php if (!empty($timer_kwh)): ?>
      <div class="chart-wrap"><canvas id="chart24t"></canvas></div>
      <?php else: ?>
      <div class="ingen-data">Ingen timedata ennå</div>
      <?php endif; ?>
    </div>
    <div class="chart-boks">
      <?php
        $_dogn_tittel = ($ant_dager < 28 && !empty($dogn_30))
          ? (new DateTimeImmutable($dogn_30[0]['dato']))->format('j. ') . ($_mnd_no_hist[substr($dogn_30[0]['dato'],5,2)]??'') . ' – ' .
            (new DateTimeImmutable($dogn_30[$ant_dager-1]['dato']))->format('j. ') . ($_mnd_no_hist[substr($dogn_30[$ant_dager-1]['dato'],5,2)]??'')
          : 'siste 30 dager';
      ?>
      <div class="chart-tittel">Forbruk per dag – <?= $_dogn_tittel ?> (kWh<?= $har_dogn_kost ? ' · kr' : '' ?>)</div>
      <?php if (!empty($dogn_kwh)): ?>
      <div class="chart-wrap"><canvas id="chart30d"></canvas></div>
      <?php else: ?>
      <div class="ingen-data">Ingen dagsdata ennå</div>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($har_dogn_kost || $_har_timer_kost): ?>
  <details class="detaljer-inline" style="margin-bottom:28px">
    <summary>Kostnadsberegning</summary>
    <p style="font-size:.72rem;color:var(--ink-lt);line-height:1.6;margin-top:8px">
      Kostnad: Tibber spotpris inkl.&nbsp;mva. (energy_kr) og nettleie/el-avgift fra Elvia (<?= number_format($nettleie_per_kwh, 4, ',', '') ?>&nbsp;kr/kWh inkl.&nbsp;mva.).<?php if ($paaslag > 0): ?> Leverandørpåslag: <?= number_format($paaslag, 4, ',', '') ?>&nbsp;kr/kWh.<?php endif; ?>
      Ikke inkludert: fastledd og eventuelle andre nettleie-komponenter.
    </p>
  </details>
  <?php endif; ?>

  <?php if (!empty($timer_maned)): ?>
  <!-- ── Månedskostnad (A1) ─────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Månedskostnad</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)"><?= $naa->format('F Y') ?> · <?= $dager_gatt ?> av <?= $dager_i_maned ?> dager</span>
    </div>

    <div class="maned-rad">
      <div class="maned-boks">
        <div class="maned-etikett">Energi (Tibber)</div>
        <div class="maned-verdi"><?= number_format($energi_kr, 0, ',', '&nbsp;') ?><span style="font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px">kr</span></div>
        <div class="maned-sub"><?= number_format($maned_kwh, 1, ',', '&nbsp;') ?> kWh</div>
      </div>
      <div class="maned-boks">
        <div class="maned-etikett">Nettleie energiledd</div>
        <div class="maned-verdi"><?= number_format($nettleie_kr, 0, ',', '&nbsp;') ?><span style="font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px">kr</span></div>
        <div class="maned-sub">
          dag <?= number_format($nettleie_cache ? $nettleie_cache['energiledd_dag_kr'] : $nettleie_per_kwh, 4, ',', '') ?> / natt <?= number_format($nettleie_cache ? $nettleie_cache['energiledd_natt_kr'] : $nettleie_per_kwh, 4, ',', '') ?> kr/kWh
          <?php if ($nettleie_cache && isset($nettleie_cache['elvia_sist_oppdatert'])): ?><br><span style="font-size:.68rem">Elvia <?= date('d.m.Y', strtotime($nettleie_cache['elvia_sist_oppdatert'])) ?></span><?php endif; ?>
        </div>
      </div>
      <div class="maned-boks">
        <div class="maned-etikett">Kapasitetsledd</div>
        <div class="maned-verdi"><?= number_format($kapasitet_kr, 0, ',', '&nbsp;') ?><span style="font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px">kr</span></div>
        <div class="maned-sub">
          <?php if ($kapasitet_trinn): ?>
            <?= number_format($kapasitet_trinn['fra_kw'], 0, ',', '') ?>–<?= number_format($kapasitet_trinn['til_kw'], 0, ',', '') ?> kW · <?= number_format($kapasitet_kw, 1, ',', '') ?> kW topp
          <?php else: ?>Ikke beregnet<?php endif; ?>
        </div>
      </div>
      <div class="maned-boks" style="background:var(--bg)">
        <div class="maned-etikett">Totalt så langt</div>
        <div class="maned-verdi" style="color:var(--accent)"><?= number_format($total_maned_kr, 0, ',', '&nbsp;') ?><span style="font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px">kr</span></div>
        <div class="maned-sub">Prognose måneden: <strong style="color:var(--ink)"><?= number_format($prognose_kr, 0, ',', '&nbsp;') ?> kr</strong></div>
      </div>
    </div>

    <?php if ($kapasitet_trinn): ?>
    <div class="trinn-boks">
      <div class="trinn-topp">
        <div>
          <div class="trinn-label">
            Effekttrinn <?= number_format($kapasitet_trinn['fra_kw'], 0, ',', '') ?>–<?= number_format($kapasitet_trinn['til_kw'], 0, ',', '') ?> kW
            <span style="font-size:.8rem;font-weight:400;color:var(--ink-mid);font-family:var(--sans)"> · <?= number_format($kapasitet_kr, 0, ',', '&nbsp;') ?> kr/mnd</span>
          </div>
        </div>
        <div class="trinn-kw" style="text-align:right">
          Høyeste topp: <strong><?= number_format($kapasitet_kw, 2, ',', '') ?> kW</strong>
          (<?= count($topp3) ?> dag<?= count($topp3) != 1 ? 'er' : '' ?>)<br>
          <?php if ($kw_til_neste !== null && $kw_til_neste > 0): ?>
            <?= number_format($kw_til_neste, 2, ',', '') ?> kW til neste trinn (<?= number_format($neste_trinn['kr'], 0, ',', '&nbsp;') ?> kr/mnd)
          <?php else: ?>
            Øverste trinn nådd
          <?php endif; ?>
        </div>
      </div>
      <?php
        $trinn_farge = $trinn_pst >= 80 ? 'hoy' : ($trinn_pst >= 50 ? 'warn' : '');
      ?>
      <div class="trinn-bar-wrap">
        <div class="trinn-bar <?= $trinn_farge ?>" style="width:<?= $trinn_pst ?>%"></div>
      </div>
      <div class="trinn-meta">
        <span><?= number_format($kapasitet_trinn['fra_kw'], 0, ',', '') ?> kW</span>
        <span><?= number_format($trinn_pst, 0, ',', '') ?>% av trinnets bredde</span>
        <span><?= number_format($kapasitet_trinn['til_kw'], 0, ',', '') ?> kW</span>
      </div>
      <div style="font-size:.78rem;color:var(--ink-lt);margin-top:12px;border-top:1px solid var(--rule-lt);padding-top:10px;line-height:1.65">
        <strong style="color:var(--ink-mid)">Kapasitetsledd</strong> er en månedlig nettleie-kostnad fra Elvia, beregnet ut fra gjennomsnittet av dine 3 høyeste enkelt-time-forbruk (kW) på 3 ulike dager i måneden.
        <details class="detaljer-inline" style="margin-top:6px">
          <summary>Les mer</summary>
          <div style="margin-top:8px">
          <?php if (!empty($kapasitetsledd_trinn)): $trinn_liste_vis = $kapasitetsledd_trinn; $siste_trinn = end($trinn_liste_vis); ?>
          Trinnene er:
          <?php foreach ($trinn_liste_vis as $tr): ?>
            <?= number_format($tr['fra_kw'], 0) ?>–<?= number_format($tr['til_kw'], 0) ?>&nbsp;kW (<?= number_format($tr['kr'], 0, ',', '&nbsp;') ?>&nbsp;kr/mnd)<?= $tr === $siste_trinn ? '.' : ',' ?>
          <?php endforeach; ?>
          <?php endif; ?>
          <?php if ($kapasitet_trinn && $neste_trinn): ?>
          Du er nå på trinn <strong><?= number_format($kapasitet_trinn['fra_kw'], 0) ?>–<?= number_format($kapasitet_trinn['til_kw'], 0) ?>&nbsp;kW</strong>.
          Å overskride <?= number_format($kapasitet_trinn['til_kw'], 0) ?>&nbsp;kW i gjennomsnitt øker fakturaen med <strong><?= number_format($neste_trinn['kr'] - $kapasitet_kr, 0, ',', '&nbsp;') ?>&nbsp;kr/mnd</strong>.
          <?php endif; ?>
          Reduser toppene ved å spre forbruk utover dagen og unngå å kjøre komfyr, varmepumpe og varmt vann samtidig.
          <?php if ($nettleie_cache && isset($nettleie_cache['neste_tariff_fra'])): ?>
          <br><strong style="color:var(--ink-mid)">Ny tariff fra <?= date('d.m.Y', strtotime($nettleie_cache['neste_tariff_fra'])) ?>:</strong>
          dag <?= round($nettleie_cache['neste_energiledd_dag_kr'] * 100, 2) ?>&nbsp;øre/kWh,
          natt <?= round($nettleie_cache['neste_energiledd_natt_kr'] * 100, 2) ?>&nbsp;øre/kWh.
          <?php if (!empty($nettleie_cache['neste_kapasitetsledd'])): $n_kap = $nettleie_cache['neste_kapasitetsledd']; ?>
          Kapasitetsledd endres:
          <?php foreach (array_slice($n_kap, 0, 6) as $nt): ?>
            <?= number_format($nt['fra_kw'], 0) ?>–<?= number_format($nt['til_kw'], 0) ?>&nbsp;kW → <?= number_format($nt['kr'], 0, ',', '&nbsp;') ?>&nbsp;kr/mnd<?= $nt !== end($n_kap) ? ',' : '.' ?>
          <?php endforeach; ?>
          <?php endif; ?>
          <?php endif; ?>
          </div>
        </details>
      </div>
    </div>
    <?php endif; ?>

    <?php if (!empty($et_values)): ?>
    <div class="chart-boks" style="margin-top:20px">
      <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:12px;flex-wrap:wrap;gap:8px">
        <div class="chart-tittel" style="margin-bottom:0">Effekttopp per dag – <?= ['','jan','feb','mar','apr','mai','jun','jul','aug','sep','okt','nov','des'][(int)$naa->format('n')] ?> <?= $naa->format('Y') ?></div>
        <div style="font-size:.7rem;color:var(--ink-lt)">
          <span style="display:inline-block;width:9px;height:9px;background:#d97706;border-radius:1px;margin-right:4px;vertical-align:middle"></span>Topp-dag&nbsp;&nbsp;
          <span style="display:inline-block;width:9px;height:9px;background:#16a34a;border-radius:1px;margin-right:4px;vertical-align:middle"></span>Andre dager
          <?php if ($kapasitet_kw > 0 && count($topp3) >= 2): ?>
          &nbsp;&nbsp;<span style="display:inline-block;width:18px;height:0;border-top:2px dashed #d97706;margin-right:4px;vertical-align:middle"></span>Snitt topp-dager
          <?php endif; ?>
        </div>
      </div>
      <div class="chart-wrap" style="height:200px"><canvas id="chartEt"></canvas></div>
    </div>
    <?php endif; ?>

    <div class="maned-prognose">
      Prognose basert på <?= $dager_gatt ?> dager: <strong><?= number_format($prognose_kwh, 0, ',', '&nbsp;') ?> kWh</strong>
      og <strong><?= number_format($prognose_kr, 0, ',', '&nbsp;') ?> kr</strong> for <?= $naa->format('F') ?>.
      Kapasitetsledd fastsettes ut ifra <?= count($topp3) ?> av 3 nødvendige topp-dager.
      <?php if ($forrige_kwh > 0): ?>
      · <?= ucfirst($forrige_navn) ?>: <strong><?= number_format($forrige_kwh, 1, ',', '&nbsp;') ?> kWh</strong>
      <?php if ($prognose_kwh > 0): $endring_pst = round(($prognose_kwh - $forrige_kwh) / $forrige_kwh * 100); ?>
        <span style="color:<?= $endring_pst > 0 ? 'var(--red)' : 'var(--green)' ?>">(<?= $endring_pst > 0 ? '+' : '' ?><?= $endring_pst ?>%)</span>
      <?php endif; ?>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>

  <?php if (!empty($maned_hist)): ?>
  <!-- ── Månedsoversikt ─────────────────────────────────────────── -->
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Månedsoversikt</span>
      <div class="section-rule"></div>
      <span class="toggle-pil">▶ Vis</span>
    </summary>
    <table class="kost-tab">
      <thead><tr>
        <th>Måned</th>
        <th style="text-align:right">kWh</th>
        <th style="text-align:right">Kostnad (est.)</th>
      </tr></thead>
      <tbody>
      <?php foreach ($maned_hist as $mk => $mh): ?>
      <tr>
        <td><?= htmlspecialchars($mh['mnd_no']) ?></td>
        <td style="text-align:right;font-variant-numeric:tabular-nums"><?= number_format($mh['kwh'], 0, ',', '&nbsp;') ?></td>
        <td style="text-align:right;font-variant-numeric:tabular-nums">
          <?php if (isset($maned_tp[$mk]) && $maned_tp[$mk]['kr'] > 0): ?>
            <?= number_format($maned_tp[$mk]['kr'], 0, ',', '&nbsp;') ?>&nbsp;kr
          <?php else: ?>
            <span style="color:var(--ink-lt)">—</span>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p style="font-size:.72rem;color:var(--ink-lt);margin-top:8px;line-height:1.5">
      Kostnad: Tibber-pris, strømstøtte og nettleie energiledd. Kun siste 30 dager har prisdata tilgjengelig.
    </p>
  </details>
  <?php endif; ?>

  <!-- ── Historisk effekttrinn ────────────────────────────────── -->
  <?php if (!empty($hist_trinn)): ?>
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Historisk effekttrinn</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Siste 12 måneder · kapasitetsledd Elvia</span>
      <span class="toggle-pil">▶ Vis</span>
    </summary>
    <table class="hist-trinn-tab">
      <thead>
        <tr>
          <th>Måned</th>
          <th class="num">Kapasitet kW</th>
          <th>Trinn</th>
          <th class="num">Kr/mnd</th>
          <th class="hist-skjul-mobil">Topp 3 dager</th>
        </tr>
      </thead>
      <tbody>
      <?php
        $_mnd_no_disp = ['01'=>'januar','02'=>'februar','03'=>'mars','04'=>'april','05'=>'mai','06'=>'juni',
                         '07'=>'juli','08'=>'august','09'=>'september','10'=>'oktober','11'=>'november','12'=>'desember'];
        foreach ($hist_trinn as $hi):
          $_hi_mnd_txt = ($_mnd_no_disp[substr($hi['maned'],5,2)]??'') . ' ' . substr($hi['maned'],0,4);
          // Bestem badge-farge
          $_hi_pst = $hi['trinn'] ? min(100, round(($hi['kap_kw'] - $hi['trinn']['fra_kw'])
              / max(0.01, $hi['trinn']['til_kw'] - $hi['trinn']['fra_kw']) * 100)) : 0;
          $_hi_farge = $_hi_pst >= 80 ? '#fee2e2;color:#991b1b' : ($_hi_pst >= 50 ? '#fef3c7;color:#92400e' : '#d1fae5;color:#065f46');
      ?>
      <tr>
        <td><strong><?= htmlspecialchars($_hi_mnd_txt) ?></strong></td>
        <td class="num"><?= number_format($hi['kap_kw'], 2, ',', '') ?></td>
        <td>
          <?php if ($hi['trinn']): ?>
          <span class="hist-trinn-badge" style="background:<?= $_hi_farge ?>">
            <?= number_format($hi['trinn']['fra_kw'],0) ?>–<?= number_format($hi['trinn']['til_kw'],0) ?> kW
          </span>
          <?php endif; ?>
        </td>
        <td class="num"><strong><?= number_format($hi['kr'], 0, ',', '&nbsp;') ?></strong> kr</td>
        <td class="hist-skjul-mobil" style="font-size:.78rem;color:var(--ink-lt)">
          <?= implode(' · ', array_map(
            fn($d) => substr($d['dato'],8,2).'.'.substr($d['dato'],5,2).' <span style="color:var(--ink);font-weight:500">'.number_format($d['kw'],2,',','').'</span> kW',
            $hi['topp3']
          )) ?>
        </td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p style="font-size:.72rem;color:var(--ink-lt);margin-top:8px;line-height:1.5">
      Kapasitet = snitt av de 3 høyeste enkelt-time-forbruk (kW) på 3 ulike dager. Kun dager i SQLite-vinduet (siste 365 dager) er med.
    </p>
  </details>
  <?php endif; ?>

  <!-- ── Varmepumpe ───────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Varmepumpe</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Kurs 17 · C16 · manuell sporing<?= $vp_watt_est ? ' · ' . number_format($vp_watt_est, 0, ',', '&nbsp;') . ' W est.' : '' ?></span>
    </div>

    <div class="elbil-boks">
    <?php if ($vp_sesjon): ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
        <span class="elbil-puls"></span>
        <strong>Varmepumpe kjører</strong>
        <span style="font-size:.8rem;color:var(--ink-lt)">
          siden <?= date('H:i', (int)$vp_sesjon['ts_start']) ?>
          · <?= htmlspecialchars($vp_sesjon['modus'] === 'kjoling' ? 'kjøling' : ($vp_sesjon['modus'] === 'vifte' ? 'vifte' : 'varme')) ?>
        </span>
      </div>
      <div class="elbil-rad">
        <div class="elbil-celle">
          <div class="elbil-etikett">Varighet</div>
          <div class="elbil-verdi" id="vpVarighet">—</div>
        </div>
        <div class="elbil-celle">
          <div class="elbil-etikett">Est. kWh</div>
          <div class="elbil-verdi" id="vpKwh"><?= $vp_sesjon['watt_est'] ? '—' : '<span style="font-size:.85rem;font-family:var(--sans);color:var(--ink-lt)">ingen est.</span>' ?></div>
        </div>
        <div class="elbil-celle">
          <div class="elbil-etikett">Effekt</div>
          <div class="elbil-verdi"><?= $vp_sesjon['watt_est'] ? number_format((int)$vp_sesjon['watt_est'], 0, ',', '&nbsp;') . '<span style="font-size:.8rem;font-family:var(--sans);font-weight:400;color:var(--ink-mid);margin-left:3px">W</span>' : '<span style="font-size:.85rem;font-family:var(--sans);color:var(--ink-lt)">—</span>' ?></div>
        </div>
      </div>
      <button class="elbil-knapp stopp" onclick="vpStopp()">Stopp</button>
    <?php else: ?>
      <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap">
        <label style="font-size:.82rem;color:var(--ink-lt)" for="vpModus">Modus:</label>
        <select id="vpModus" class="elbil-amp-sel">
          <option value="varme">Varme</option>
          <option value="kjoling">Kjøling</option>
          <option value="vifte">Vifte</option>
        </select>
        <button class="elbil-knapp start" onclick="vpStart()">Start</button>
      </div>
      <?php if ($vp_siste): ?>
      <div style="font-size:.8rem;color:var(--ink-lt);line-height:1.8;border-top:1px solid var(--rule-lt);padding-top:10px">
        Sist: <?= date('d.m.Y H:i', (int)$vp_siste['ts_start']) ?>–<?= date('H:i', (int)$vp_siste['ts_stopp']) ?>
        · <?= htmlspecialchars($vp_siste['modus'] === 'kjoling' ? 'kjøling' : ($vp_siste['modus'] === 'vifte' ? 'vifte' : 'varme')) ?>
        <?php if ($vp_siste['kwh_est'] !== null): ?>
        · <?= number_format((float)$vp_siste['kwh_est'], 2, ',', '') ?> kWh
        <?php endif; ?>
      </div>
      <?php elseif (!$vp_watt_est): ?>
      <div style="font-size:.78rem;color:var(--ink-lt);border-top:1px solid var(--rule-lt);padding-top:10px;line-height:1.6">
        Gjør en kursmåling av <strong>Varmepumpe kompressor</strong> (kurs 17) i Sikringer-fanen for å aktivere effektestimater og automatisk deteksjon.
      </div>
      <?php endif; ?>
    <?php endif; ?>

    <?php if ($vp_antydning): ?>
    <div class="vp-antydning">
      <div class="vp-antydning-tekst">
        Strømmåler viser +<?= number_format($vp_antydning['delta'], 0, ',', '&nbsp;') ?> W
        <?php if ($vp_antydning['ts']): ?>
          fra ca. kl. <?= date('H:i', (int)$vp_antydning['ts']) ?>
        <?php endif; ?>.
        Startet varmepumpen?
      </div>
      <button class="vp-ant-knapp" onclick="vpStart(<?= (int)($vp_antydning['ts'] ?? 0) ?>)">Ja, logg dette</button>
    </div>
    <?php endif; ?>
    </div>

    <?php if ($vp_maned_antall > 0 || $vp_sesjon): ?>
    <div style="display:flex;gap:24px;flex-wrap:wrap;font-size:.82rem;color:var(--ink-lt)">
      <span>Denne måneden: <strong style="color:var(--ink)"><?= $vp_maned_antall ?> økt<?= $vp_maned_antall != 1 ? 'er' : '' ?></strong></span>
      <?php if ($vp_maned_kwh > 0): ?>
      <span>Totalt: <strong style="color:var(--ink)"><?= number_format($vp_maned_kwh, 1, ',', '') ?> kWh</strong></span>
      <?php if ($total_kr_kwh): ?>
      <span>Kostnad: <strong style="color:var(--ink)">≈ <?= number_format($vp_maned_kwh * $total_kr_kwh, 0, ',', '&nbsp;') ?> kr</strong></span>
      <?php endif; ?>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </div>

  <!-- ── Elbil-lading ─────────────────────────────────────────── -->
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Elbil-lading</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Kurs 16 · C32 · estimert forbruk</span>
      <span class="toggle-pil">▶ Vis</span>
    </summary>

    <div class="elbil-boks">
    <?php if ($elbil_sesjon): ?>
      <div style="display:flex;align-items:center;gap:10px;margin-bottom:14px">
        <span class="elbil-puls"></span>
        <strong>Lading pågår</strong>
        <span style="font-size:.8rem;color:var(--ink-lt)">siden <?= date('H:i', (int)$elbil_sesjon['ts_start']) ?></span>
      </div>
      <div class="elbil-rad">
        <div class="elbil-celle">
          <div class="elbil-etikett">Varighet</div>
          <div class="elbil-verdi" id="elbilVarighet">—</div>
        </div>
        <div class="elbil-celle">
          <div class="elbil-etikett">Est. kWh</div>
          <div class="elbil-verdi" id="elbilKwh">—</div>
        </div>
        <div class="elbil-celle">
          <div class="elbil-etikett">Ampere</div>
          <div class="elbil-verdi"><?= (int)$elbil_sesjon['ampere'] ?> A</div>
        </div>
      </div>
      <button class="elbil-knapp stopp" onclick="elbilStopp()">Stopp lading</button>
    <?php else: ?>
      <div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;flex-wrap:wrap">
        <label style="font-size:.82rem;color:var(--ink-lt)" for="elbilAmp">Ampere:</label>
        <select id="elbilAmp" class="elbil-amp-sel">
          <option value="6">6 A (1,4 kW)</option>
          <option value="8">8 A (1,8 kW)</option>
          <option value="10">10 A (2,3 kW)</option>
          <option value="16" selected>16 A (3,7 kW)</option>
          <option value="32">32 A (7,4 kW)</option>
        </select>
        <button class="elbil-knapp start" onclick="elbilStart()">Start lading</button>
      </div>
      <?php if ($elbil_siste): ?>
      <div style="font-size:.8rem;color:var(--ink-lt);line-height:1.8;border-top:1px solid var(--rule-lt);padding-top:10px">
        Sist ladet: <?= date('d.m.Y H:i', (int)$elbil_siste['ts_start']) ?>–<?= date('H:i', (int)$elbil_siste['ts_stopp']) ?>
        · <?= (int)$elbil_siste['ampere'] ?> A
        · <?= number_format((float)$elbil_siste['kwh_est'], 2, ',', '') ?> kWh
      </div>
      <?php endif; ?>
    <?php endif; ?>
    </div>

    <?php if ($elbil_maned_antall > 0 || $elbil_sesjon): ?>
    <div style="display:flex;gap:24px;flex-wrap:wrap;font-size:.82rem;color:var(--ink-lt)">
      <span>Denne måneden: <strong style="color:var(--ink)"><?= $elbil_maned_antall ?> økt<?= $elbil_maned_antall != 1 ? 'er' : '' ?></strong></span>
      <span>Totalt: <strong style="color:var(--ink)"><?= number_format($elbil_maned_kwh, 1, ',', '') ?> kWh</strong></span>
      <?php if ($total_kr_kwh && $elbil_maned_kwh > 0): ?>
      <span>Kostnad: <strong style="color:var(--ink)">≈ <?= number_format($elbil_maned_kwh * $total_kr_kwh, 0, ',', '&nbsp;') ?> kr</strong></span>
      <?php endif; ?>
    </div>
    <?php endif; ?>
  </details>

  <?php
  $kurs_med_estimat = array_filter($kurs_estimater, fn($k) => $k['estimat_w'] > 0);
  if (!empty($kurs_med_estimat)):
  ?>
  <!-- ── Kost per kurs (A2) ─────────────────────────────────────── -->
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Kost per kurs</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Basert på kursmålinger · <?= number_format($total_kr_kwh ?? ($nettleie_per_kwh + ($spotpris['kr'] ?? 0)), 2, ',', '') ?> kr/kWh nå</span>
      <span class="toggle-pil">▶ Vis</span>
    </summary>
    <table class="kost-tab">
      <thead>
        <tr>
          <th style="width:40%">Kurs</th>
          <th style="width:15%">Effekt</th>
          <th style="width:15%">kr/time</th>
          <th style="width:15%">kr/mnd (alltid på)</th>
          <th style="width:15%">Tester</th>
        </tr>
      </thead>
      <tbody>
      <?php
      $pris_naa = $total_kr_kwh ?? ($nettleie_per_kwh + (float)($spotpris['kr'] ?? 0));
      foreach ($kurs_med_estimat as $k):
          $w   = (float)$k['estimat_w'];
          $kph = round($w / 1000 * $pris_naa, 2);
          $kpm = round($w / 1000 * 24 * 30 * $pris_naa, 0);
          $er_av = $k['status'] === 'av';
      ?>
      <tr class="<?= $er_av ? 'kost-av' : '' ?>">
        <td>
          <?= htmlspecialchars($k['navn']) ?>
          <?php if ($er_av): ?>
            <span style="font-size:.72rem;color:var(--ink-lt)"> · av (<?= htmlspecialchars($k['av_grunn'] ?? '') ?>)</span>
          <?php endif; ?>
        </td>
        <td><span class="kost-watt"><?= number_format($w, 0, ',', '&nbsp;') ?> W</span></td>
        <td><?= number_format($kph, 2, ',', '') ?> kr</td>
        <td><?= number_format($kpm, 0, ',', '&nbsp;') ?> kr</td>
        <td><span class="kost-sub"><?= (int)$k['n_tester'] ?> test<?= $k['n_tester'] != 1 ? 'er' : '' ?></span></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <p style="font-size:.75rem;color:var(--ink-lt);margin-top:10px;line-height:1.7">
      kr/mnd er beregnet som om kursen er på hele måneden — reelt forbruk avhenger av bruksmønster.
      Gjør kursmålinger i Sikringer-fanen for å legge til flere kurser.
    </p>
  </details>
  <?php endif; ?>

  <?php if (!empty($imorgen_rader)): ?>
  <!-- ── C8: Prisbevissthet ─────────────────────────────────────── -->
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Priser i morgen</span>
      <div class="section-rule"></div>
      <?php if ($imorgen_min !== null): ?>
      <span style="font-size:.72rem;color:var(--ink-lt)">Billigst: <strong style="color:var(--green)"><?= number_format($imorgen_min, 1, ',', '') ?> øre</strong> kl. <?= $imorgen_labels[$imorgen_min_time] ?>:00</span>
      <?php endif; ?>
      <span class="toggle-pil">▶ Vis</span>
    </summary>
    <div style="border:1px solid var(--rule);padding:16px 20px;margin-bottom:12px">
      <div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:16px">
        <?php if ($imorgen_min !== null): ?>
        <div>
          <div class="kort-etikett" style="margin-bottom:4px">Billigste time</div>
          <div style="font-family:var(--serif);font-size:1.3rem;font-weight:700;color:var(--green)">
            <?= number_format($imorgen_min, 1, ',', '') ?> øre
          </div>
          <div style="font-size:.78rem;color:var(--ink-lt)">kl. <?= $imorgen_labels[$imorgen_min_time] ?>:00</div>
        </div>
        <?php endif; ?>
        <?php if ($imorgen_maks !== null): ?>
        <div>
          <div class="kort-etikett" style="margin-bottom:4px">Dyreste time</div>
          <div style="font-family:var(--serif);font-size:1.3rem;font-weight:700;color:var(--red)">
            <?= number_format($imorgen_maks, 1, ',', '') ?> øre
          </div>
          <div style="font-size:.78rem;color:var(--ink-lt)">kl. <?= $imorgen_labels[$imorgen_maks_time] ?>:00</div>
        </div>
        <?php endif; ?>
        <?php if ($imorgen_min !== null && $imorgen_maks !== null): ?>
        <div>
          <div class="kort-etikett" style="margin-bottom:4px">Spenn</div>
          <div style="font-family:var(--serif);font-size:1.3rem;font-weight:700">
            <?= number_format($imorgen_maks - $imorgen_min, 1, ',', '') ?> øre
          </div>
          <div style="font-size:.78rem;color:var(--ink-lt)">maks − min</div>
        </div>
        <?php endif; ?>
      </div>
      <div class="chart-tittel">Spotpris i morgen (øre/kWh ekskl. mva)</div>
      <div class="chart-wrap" style="height:120px"><canvas id="chartImorgen"></canvas></div>
    </div>
    <p style="font-size:.72rem;color:var(--ink-lt);line-height:1.5">
      Flytt tungt forbruk (vaskmaskin, oppvaskmaskin, el-bil-lading) til billigste timer.
    </p>
  </details>
  <?php endif; ?>

  <?php
  $aktive_kurs = array_values(array_filter($kurs_estimater, fn($k) => $k['estimat_w'] > 0 && $k['status'] !== 'av'));
  $total_estimat_w = array_sum(array_map(fn($k) => (float)$k['estimat_w'], $aktive_kurs));
  if (!empty($aktive_kurs) && $total_estimat_w > 0):
      $pris_naa_c7 = $total_kr_kwh ?? ($nettleie_per_kwh + (float)($spotpris['kr'] ?? 0));
      $total_kpm_c7 = array_sum(array_map(fn($k) => (float)$k['estimat_w'] / 1000 * 24 * 30 * $pris_naa_c7, $aktive_kurs));
  ?>
  <!-- ── C7: Sparepotensial ─────────────────────────────────────── -->
  <details class="seksjon-detaljer seksjon">
    <summary>
      <span class="section-kicker">Sparepotensial</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Aktive kurs · <?= number_format($total_kpm_c7, 0, ',', '&nbsp;') ?> kr/mnd totalt (kontinuerlig bruk)</span>
      <span class="toggle-pil">▶ Vis</span>
    </summary>
    <div style="display:flex;flex-direction:column;gap:9px">
    <?php foreach ($aktive_kurs as $i => $k):
        $w   = (float)$k['estimat_w'];
        $kpm = round($w / 1000 * 24 * 30 * $pris_naa_c7, 0);
        $pst = $total_estimat_w > 0 ? round($w / $total_estimat_w * 100) : 0;
        $farge = $pst >= 25 ? 'var(--red)' : ($pst >= 10 ? 'var(--amber)' : 'var(--ink-mid)');
    ?>
    <div style="display:grid;grid-template-columns:24px 1fr 72px;align-items:center;gap:10px">
      <div style="font-size:.72rem;color:var(--ink-lt);text-align:right"><?= $i+1 ?>.</div>
      <div>
        <div style="display:flex;justify-content:space-between;align-items:baseline;margin-bottom:3px">
          <span style="font-size:.85rem"><?= htmlspecialchars($k['navn']) ?></span>
          <span style="font-size:.72rem;color:var(--ink-lt)"><?= number_format($w, 0, ',', '&nbsp;') ?>&nbsp;W · <?= $pst ?>%</span>
        </div>
        <div style="height:5px;background:var(--rule-lt);border-radius:3px;overflow:hidden">
          <div style="height:5px;width:<?= $pst ?>%;background:<?= $farge ?>;border-radius:3px"></div>
        </div>
      </div>
      <div style="text-align:right;font-size:.85rem;font-weight:600;color:<?= $farge ?>"><?= number_format($kpm, 0, ',', '&nbsp;') ?>&nbsp;kr</div>
    </div>
    <?php endforeach; ?>
    </div>
    <p style="font-size:.72rem;color:var(--ink-lt);margin-top:10px;line-height:1.5">
      Rød ≥ 25% av total – høyt sparepotensial. Legg til kursmålinger i Sikringer-fanen for bedre data.
    </p>
  </details>
  <?php endif; ?>

</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / strøm &nbsp;·&nbsp; © <?=date('Y')?> Lars Arnesen Termonukleære Industrier</span><span>Om <span id="nedtelling">30</span>&nbsp;sek<button class="pause-knapp" id="pauseKnapp" onclick="togglePause()">Pause</button></span></div></footer>

<script>
requestAnimationFrame(function() {
const opts = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: { legend: { display: false } },
  scales: {
    x: { grid: { display: false }, ticks: { font: { size: 10 }, maxRotation: 0 } },
    y: { grid: { color: '#ebebeb' }, ticks: { font: { size: 10 } }, beginAtZero: true }
  }
};
<?php if (!empty($minutt_watt)): ?>
new Chart(document.getElementById('chartMinutt'), {
  type: 'line',
  data: {
    labels: <?= json_encode($minutt_labels) ?>,
    datasets: [{ data: <?= json_encode($minutt_watt) ?>,
      borderColor: '#1a2e1a', backgroundColor: 'rgba(26,46,26,.07)',
      borderWidth: 1.5, pointRadius: 0, fill: true, spanGaps: false }]
  },
  options: { ...opts, scales: { ...opts.scales,
    y: { ...opts.scales.y, ticks: { font:{size:10},
         callback: v => v >= 1000 ? (v/1000).toFixed(1)+'k' : v } } } }
});
<?php endif; ?>
<?php if (!empty($timer_kwh)): ?>
new Chart(document.getElementById('chart24t'), {
  type: 'bar',
  data: {
    labels: <?=json_encode($timer_labels)?>,
    datasets: [
      { type:'bar', data: <?=json_encode($timer_kwh)?>, backgroundColor:'#1a2e1a', borderRadius:2, yAxisID:'y', order:2 },
      <?php if ($_har_timer_kost): ?>
      { type:'line', data: <?=json_encode($timer_kost)?>, borderColor:'#d97706', backgroundColor:'transparent',
        borderWidth:1.5, pointRadius:2, pointBackgroundColor:'#d97706',
        yAxisID:'y2', order:1, spanGaps:true }
      <?php endif; ?>
    ]
  },
  options: {
    responsive:true, maintainAspectRatio:false,
    plugins:{ legend:{display:false} },
    scales:{
      x: { grid:{display:false}, ticks:{font:{size:10},maxRotation:0} },
      y: { grid:{color:'#ebebeb'}, ticks:{font:{size:10}}, beginAtZero:true, position:'left' },
      <?php if ($_har_timer_kost): ?>
      y2:{ position:'right', grid:{drawOnChartArea:false},
           ticks:{font:{size:9},color:'#d97706', callback: v => v+' kr'} }
      <?php endif; ?>
    }
  }
});
<?php endif; ?>
<?php if (!empty($dogn_kwh)): ?>
new Chart(document.getElementById('chart30d'), {
  type: 'bar',
  data: {
    labels: <?=json_encode($dogn_labels)?>,
    datasets: [
      { type:'bar',  data: <?=json_encode($dogn_kwh)?>, backgroundColor:'#111111', borderRadius:2, yAxisID:'y', order:2 },
      <?php if ($har_dogn_kost): ?>
      { type:'line', data: <?=json_encode($dogn_kost)?>, borderColor:'#d97706', backgroundColor:'transparent',
        borderWidth:1.5, pointRadius:2, pointBackgroundColor:'#d97706',
        yAxisID:'y2', order:1, spanGaps:false }
      <?php endif; ?>
    ]
  },
  options: {
    responsive:true, maintainAspectRatio:false,
    plugins:{ legend:{display:false} },
    scales:{
      x:  { grid:{display:false}, ticks:{font:{size:10},maxRotation:0} },
      y:  { grid:{color:'#ebebeb'}, ticks:{font:{size:10}}, beginAtZero:true, position:'left' },
      <?php if ($har_dogn_kost): ?>
      y2: { position:'right', grid:{drawOnChartArea:false},
            ticks:{font:{size:9},color:'#d97706', callback: v => v+' kr'} }
      <?php endif; ?>
    }
  }
});
<?php endif; ?>
<?php if (!empty($et_values)): ?>
new Chart(document.getElementById('chartEt'), {
  type: 'bar',
  data: {
    labels: <?= json_encode($et_labels) ?>,
    datasets: [
      { type:'bar', data: <?= json_encode($et_values) ?>,
        backgroundColor: <?= json_encode($et_colors) ?>, borderRadius: 2, order: 2 },
      <?php if (count($et_values) > 1 && $kapasitet_kw > 0 && count($topp3) >= 2): ?>
      { type:'line', data: <?= json_encode(array_fill(0, count($et_values), $kapasitet_kw)) ?>,
        borderColor:'#d97706', borderDash:[5,3], borderWidth:1.5, pointRadius:0, fill:false, order:1 },
      <?php endif; ?>
      <?php foreach ($et_grenser as $grense): ?>
      { type:'line', data: <?= json_encode(array_fill(0, count($et_values), $grense)) ?>,
        borderColor:'rgba(170,170,170,0.5)', borderDash:[2,4], borderWidth:1, pointRadius:0, fill:false, order:1 },
      <?php endforeach; ?>
    ]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: { legend:{display:false},
      tooltip:{ filter: i => i.dataset.type==='bar',
        callbacks:{ label: ctx => ctx.parsed.y.toFixed(2).replace('.',',')+' kW' } } },
    scales: {
      x: { grid:{display:false}, ticks:{font:{size:9}, maxRotation:0} },
      y: { beginAtZero:true, suggestedMax: <?= $et_y_max ?>, grid:{color:'#ebebeb'},
           ticks:{font:{size:10}, callback: v => v+' kW'} }
    }
  }
});
<?php endif; ?>
<?php if (!empty($imorgen_kr)): ?>
new Chart(document.getElementById('chartImorgen'), {
  type: 'bar',
  data: {
    labels: <?= json_encode($imorgen_labels) ?>,
    datasets: [{ data: <?= json_encode($imorgen_kr) ?>,
      backgroundColor: <?= json_encode(array_map(fn($v) => $v === $imorgen_min ? '#16a34a' : ($v === $imorgen_maks ? '#b5262e' : '#1a4f8a'), $imorgen_kr)) ?>,
      borderRadius: 2 }]
  },
  options: { ...opts, scales: { ...opts.scales,
    x: { ...opts.scales.x, ticks: { font:{size:9}, callback: function(v){ return this.getLabelForValue(v)+':00'; } } },
    y: { ...opts.scales.y, ticks: { font:{size:9}, callback: v => v+' ø' } } } }
});
<?php endif; ?>
}); // requestAnimationFrame

// Resize charts inside <details> when opened (Chart.js kan ha rendret dem med 0px bredde)
document.querySelectorAll('details').forEach(function(d) {
  d.addEventListener('toggle', function() {
    if (!d.open) return;
    d.querySelectorAll('canvas').forEach(function(c) {
      var chart = Chart.getChart(c);
      if (chart) chart.resize();
    });
  });
});

<?php if ($elbil_sesjon): ?>
(function() {
  const tsStart = <?= (int)$elbil_sesjon['ts_start'] ?>;
  const ampere  = <?= (int)$elbil_sesjon['ampere'] ?>;
  function oppdater() {
    const sek = Math.floor(Date.now() / 1000) - tsStart;
    const min = Math.floor(sek / 60);
    const kwh = ampere * 230 * (sek / 3600) / 1000;
    const ev = document.getElementById('elbilVarighet');
    const ek = document.getElementById('elbilKwh');
    if (ev) ev.textContent = min >= 60 ? Math.floor(min/60)+'t '+(min%60)+'m' : min+'m';
    if (ek) ek.textContent = kwh.toFixed(2).replace('.',',') + ' kWh';
  }
  oppdater();
  setInterval(oppdater, 15000);
})();
<?php endif; ?>
<?php if ($vp_sesjon): ?>
(function() {
  const tsStart  = <?= (int)$vp_sesjon['ts_start'] ?>;
  const wattEst  = <?= (int)($vp_sesjon['watt_est'] ?? 0) ?>;
  function oppdater() {
    const sek = Math.floor(Date.now() / 1000) - tsStart;
    const min = Math.floor(sek / 60);
    const ev  = document.getElementById('vpVarighet');
    const ek  = document.getElementById('vpKwh');
    if (ev) ev.textContent = min >= 60 ? Math.floor(min/60)+'t '+(min%60)+'m' : min+'m';
    if (ek && wattEst > 0) ek.textContent = (wattEst * (sek/3600) / 1000).toFixed(2).replace('.',',') + ' kWh';
  }
  oppdater();
  setInterval(oppdater, 15000);
})();
<?php endif; ?>
function vpStart(tsStart) {
  const modus = document.getElementById('vpModus')?.value ?? 'varme';
  const watt  = <?= $vp_watt_est ? (int)$vp_watt_est : 0 ?>;
  const body  = 'action=start&modus=' + encodeURIComponent(modus)
              + (watt ? '&watt_est=' + watt : '')
              + (tsStart ? '&ts_start=' + tsStart : '');
  fetch('/strom/api/varmepumpe.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body
  }).then(r => r.json()).then(d => {
    if (d.ok) location.reload();
    else alert(d.feil ?? 'Feil ved start');
  }).catch(() => alert('Nettverksfeil'));
}
function vpStopp() {
  if (!confirm('Stopp og lagre varmepumpe-økt?')) return;
  fetch('/strom/api/varmepumpe.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: 'action=stopp'
  }).then(r => r.json()).then(d => {
    if (d.ok) location.reload();
    else alert(d.feil ?? 'Feil ved stopp');
  }).catch(() => alert('Nettverksfeil'));
}
function elbilStart() {
  const amp = document.getElementById('elbilAmp')?.value ?? 16;
  fetch('/strom/api/elbil.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: 'action=start&ampere=' + encodeURIComponent(amp)
  }).then(r => r.json()).then(d => {
    if (d.ok) location.reload();
    else alert(d.feil ?? 'Feil ved start');
  }).catch(() => alert('Nettverksfeil'));
}
function elbilStopp() {
  if (!confirm('Stopp ladings-økt og lagre estimat?')) return;
  fetch('/strom/api/elbil.php', {
    method: 'POST',
    headers: {'Content-Type':'application/x-www-form-urlencoded'},
    body: 'action=stopp'
  }).then(r => r.json()).then(d => {
    if (d.ok) location.reload();
    else alert(d.feil ?? 'Feil ved stopp');
  }).catch(() => alert('Nettverksfeil'));
}
(function() {
  <?php if ($dag_valgt): ?>
  // Historisk dag – ingen auto-reload
  const ned = document.getElementById('nedtelling');
  if (ned) ned.textContent = '–';
  <?php else: ?>
  let pauset = false, sek = 30;
  const ned = document.getElementById('nedtelling');
  const knapp = document.getElementById('pauseKnapp');
  window.togglePause = function() {
    pauset = !pauset;
    if (knapp) { knapp.textContent = pauset ? 'Fortsett' : 'Pause'; knapp.classList.toggle('pauset', pauset); }
  };
  setInterval(function() {
    if (pauset) return;
    sek--;
    if (ned) ned.textContent = sek;
    if (sek <= 0) location.reload();
  }, 1000);
  <?php endif; ?>
})();
</script>
</body>
</html>
