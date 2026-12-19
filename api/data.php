<?php
// Les-bart API for energidata – for bruk av claude.ai-prosjekt og andre klienter.
// Auth: ?key=<STROM_EXPORT_SECRET fra config.php>

require_once dirname(__DIR__) . '/includes/config.php';
$key = defined('STROM_EXPORT_SECRET') ? STROM_EXPORT_SECRET : '';
if (!$key || ($_GET['key'] ?? '') !== $key) {
    http_response_code(403);
    header('Content-Type: application/json');
    echo json_encode(['feil' => 'Ingen tilgang – oppgi ?key=']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$sqlite_sti = dirname(__DIR__) . '/data/strom.sqlite';
if (!file_exists($sqlite_sti)) {
    http_response_code(503);
    echo json_encode(['feil' => 'Ingen data ennå']);
    exit;
}

$pdo = new PDO('sqlite:' . $sqlite_sti, null, null, [
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
]);

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);
$naa_ts = $naa->getTimestamp();

// ── Nåverdi ──────────────────────────────────────────────────────────
$siste = $pdo->query('SELECT ts, watt, kwh_i_dag, i1, i3, u1, u2, u3 FROM strom_raa ORDER BY ts DESC LIMIT 1')->fetch() ?: [];
$status = [];
foreach ($pdo->query('SELECT nokkel, verdi FROM strom_status')->fetchAll() as $r) {
    $status[$r['nokkel']] = $r['verdi'];
}

$naa_watt = $siste ? (int)$siste['watt'] : null;
$l1_w = ($siste && $siste['i1'] !== null) ? (int)round(($siste['u1'] ?? 230) * $siste['i1']) : null;
$l3_w = ($siste && $siste['i3'] !== null) ? (int)round(($siste['u3'] ?? 230) * $siste['i3']) : null;
$l2_w = ($l1_w !== null && $l3_w !== null && $naa_watt !== null) ? max(0, $naa_watt - $l1_w - $l3_w) : null;
$siste_ts_ms = $siste ? (int)$siste['ts'] : null;
$alder_sek   = $siste_ts_ms ? (int)($naa_ts - $siste_ts_ms / 1000) : null;

// ── Spotpris ──────────────────────────────────────────────────────────
$time_ts = (int)floor($naa_ts / 3600) * 3600;
$pris_naa = $pdo->prepare('SELECT kr, nivaa, energy_kr FROM strom_pris WHERE ts = ?');
$pris_naa->execute([$time_ts]);
$pris_naa = $pris_naa->fetch() ?: null;

// Priser i dag
$dag_start = (int)(new DateTimeImmutable('today 00:00:00', $tz))->getTimestamp();
$priser_dag = $pdo->prepare('SELECT ts, kr FROM strom_pris WHERE ts >= ? AND ts < ? ORDER BY ts');
$priser_dag->execute([$dag_start, $dag_start + 86400]);
$priser_dag = $priser_dag->fetchAll();

// Priser i morgen (fra Nordpool, tilgjengelig fra ~13:00)
$imorgen_start = (int)(new DateTimeImmutable('tomorrow 00:00:00', $tz))->getTimestamp();
$priser_imorgen = $pdo->prepare('SELECT ts, kr FROM strom_pris WHERE ts >= ? AND ts < ? ORDER BY ts');
$priser_imorgen->execute([$imorgen_start, $imorgen_start + 86400]);
$priser_imorgen = $priser_imorgen->fetchAll();

// ── Timeverdi siste 48t ───────────────────────────────────────────────
$fra_48t = $naa_ts - 2 * 86400;
$timer_stmt = $pdo->prepare('SELECT ts, kwh, watt_snitt FROM strom_time WHERE ts >= ? ORDER BY ts');
$timer_stmt->execute([$fra_48t]);
$timer_48t = array_map(fn($r) => [
    'ts'         => (int)$r['ts'],
    'tid'        => (new DateTimeImmutable('@' . $r['ts']))->setTimezone($tz)->format('Y-m-d H:i'),
    'kwh'        => round((float)$r['kwh'] / 1000, 3),
    'watt_snitt' => (int)$r['watt_snitt'],
], $timer_stmt->fetchAll());

// ── Dagsverdi siste 30 dager ──────────────────────────────────────────
$dogn_stmt = $pdo->query('SELECT dato, kwh, grunnlast, topp, utetemp, kostnad FROM strom_dogn ORDER BY dato DESC LIMIT 30');
$dogn_30 = array_map(fn($r) => [
    'dato'      => $r['dato'],
    'kwh'       => round((float)$r['kwh'] / 1000, 2),
    'grunnlast' => $r['grunnlast'] !== null ? (int)$r['grunnlast'] : null,
    'topp'      => $r['topp']      !== null ? (int)$r['topp']      : null,
    'utetemp'   => $r['utetemp']   !== null ? round((float)$r['utetemp'], 1) : null,
    'kostnad'   => $r['kostnad']   !== null ? round((float)$r['kostnad'], 2) : null,
], $dogn_stmt->fetchAll());

// ── Månedskostnad og effekttrinn ───────────────────────────────────────
$maned_start = (int)(new DateTimeImmutable('first day of this month 00:00:00', $tz))->getTimestamp();
$dager_gatt  = (int)$naa->format('j');
$dager_i_maned = (int)$naa->format('t');
$stotte_terskel_eks = defined('STROMSTOTTE_TERSKEL')            ? (float)STROMSTOTTE_TERSKEL            : 0.77;
$stotte_terskel     = round($stotte_terskel_eks * 1.25, 4); // inkl. mva. → sammenlign mot energy_kr
$nettleie_per_kwh   = defined('NETTLEIE_ENERGILEDD')           ? (float)NETTLEIE_ENERGILEDD           : 0.46;
$paaslag            = defined('STROM_PAASLAG_KR_KWH')           ? (float)STROM_PAASLAG_KR_KWH           : 0.0;
$leverandor_fast    = defined('STROM_LEVERANDOR_FAST_KR_MND')   ? (float)STROM_LEVERANDOR_FAST_KR_MND   : 0.0;
$norgespris_aktiv   = defined('NORGESPRIS_AKTIV')               ? (bool)NORGESPRIS_AKTIV                : false;
$norgespris_kr      = defined('NORGESPRIS_KR_KWH')              ? (float)NORGESPRIS_KR_KWH              : 0.50;

$timer_maned = $pdo->query(
    "SELECT t.ts, t.kwh, p.kr, p.energy_kr FROM strom_time t
     LEFT JOIN strom_pris p ON p.ts = t.ts
     WHERE t.ts >= {$maned_start} ORDER BY t.ts"
)->fetchAll();

$energi_kr  = $stotte_kr = $maned_kwh = 0.0;
$topp_per_dag = [];
foreach ($timer_maned as $t) {
    $kwh  = (float)$t['kwh'] / 1000;
    $maned_kwh += $kwh;
    $dato = (new DateTimeImmutable('@' . (int)$t['ts']))->setTimezone($tz)->format('Y-m-d');
    if (!isset($topp_per_dag[$dato]) || $kwh > $topp_per_dag[$dato]) $topp_per_dag[$dato] = $kwh;
    if ($norgespris_aktiv) {
        $energi_kr += $kwh * ($norgespris_kr + $paaslag);
    } elseif ($t['energy_kr'] !== null) {
        $energy = (float)$t['energy_kr'];
        $stotte = max(0.0, ($energy - $stotte_terskel) * 0.90);
        $stotte_kr += $kwh * $stotte;
        $energi_kr += $kwh * ($energy - $stotte + $paaslag);
    }
}
$nettleie_kr = $maned_kwh * $nettleie_per_kwh;

arsort($topp_per_dag);
$topp3 = array_slice($topp_per_dag, 0, 3, true);
$kapasitet_kw = count($topp3) > 0 ? round(array_sum($topp3) / count($topp3), 2) : 0.0;

$kapasitet_kr = 0.0;
$kapasitet_trinn = null;
if (defined('KAPASITETSLEDD_TRINN')) {
    foreach (KAPASITETSLEDD_TRINN as $trinn) {
        if ($kapasitet_kw < $trinn['til_kw']) {
            $kapasitet_kr    = (float)$trinn['kr'];
            $kapasitet_trinn = $trinn;
            break;
        }
        $kapasitet_kr    = (float)$trinn['kr'];
        $kapasitet_trinn = $trinn;
    }
}

$skalering     = $dager_gatt > 1 ? $dager_i_maned / $dager_gatt : 1;
$prognose_kr   = ($energi_kr + $nettleie_kr) * $skalering + $kapasitet_kr + $leverandor_fast;
$prognose_kwh  = $maned_kwh * $skalering;

// Netto spotpris (med strømstøtte) – energy_kr er spotpris inkl. mva. fra Tibber
if ($norgespris_aktiv) {
    $stotte_per_kwh = 0.0;
    $netto_spot     = $norgespris_kr;
} else {
    $stotte_per_kwh = ($pris_naa && $pris_naa['energy_kr'] !== null)
        ? max(0.0, ((float)$pris_naa['energy_kr'] - $stotte_terskel) * 0.90) : 0.0;
    $netto_spot = ($pris_naa && $pris_naa['energy_kr'] !== null)
        ? (float)$pris_naa['energy_kr'] - $stotte_per_kwh : null;
}
$total_kr_kwh = $netto_spot !== null ? round($netto_spot + $nettleie_per_kwh + $paaslag, 4) : null;

// ── Kurs-estimater ────────────────────────────────────────────────────
$kurs_estimater = [];
$ksq_sti = dirname(__DIR__) . '/data/kurstest.sqlite';
if (file_exists($ksq_sti)) {
    try {
        $ksq = new PDO('sqlite:' . $ksq_sti, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $kurs_estimater = $ksq->query("
            SELECT k.id, k.nr, k.navn, k.fase, k.status, k.sikring, k.type_last,
                   (SELECT CAST(SUM(CAST(estimat_w AS REAL) * CASE WHEN kvalitet='god' THEN 1.0 ELSE 0.5 END) AS REAL)
                      / SUM(CASE WHEN kvalitet='god' THEN 1.0 ELSE 0.5 END)
                    FROM kurstest WHERE kurs_id = k.id AND ignorert = 0 AND estimat_w > 0
                   ) AS estimat_w,
                   (SELECT COUNT(*) FROM kurstest WHERE kurs_id = k.id AND ignorert = 0 AND estimat_w > 0) AS n_tester
            FROM kurs k WHERE k.aktiv = 1 ORDER BY estimat_w DESC
        ")->fetchAll() ?: [];
    } catch (\Throwable) {}
}

// ── Sett alt sammen ───────────────────────────────────────────────────
$svar = [
    'meta' => [
        'generert'       => $naa->format('Y-m-d H:i:s T'),
        'adresse'        => defined('STROM_ADRESSE') ? STROM_ADRESSE : '',
        'sqlite_mtime'   => date('Y-m-d H:i:s', filemtime($sqlite_sti)),
    ],
    'naa' => [
        'watt'           => $naa_watt,
        'watt_per_fase'  => ['L1' => $l1_w, 'L2' => $l2_w, 'L3' => $l3_w],
        'kwh_i_dag'      => $siste ? round((float)$siste['kwh_i_dag'], 2) : null,
        'data_alder_sek' => $alder_sek,
        'fersk'          => $alder_sek !== null && $alder_sek < 120,
        'sist_oppdatert' => $siste_ts_ms ? date('Y-m-d H:i:s', (int)($siste_ts_ms / 1000)) : null,
    ],
    'pris' => [
        'spot_kr_kwh'      => $pris_naa ? round($pris_naa['kr'], 4) : null,
        'spot_nivaa'       => $pris_naa['nivaa'] ?? null,
        'energy_kr_kwh'    => ($pris_naa && $pris_naa['energy_kr'] !== null) ? round($pris_naa['energy_kr'], 4) : null,
        'stotte_per_kwh'   => round($stotte_per_kwh, 4),
        'netto_spot_kr_kwh'=> $netto_spot !== null ? round($netto_spot, 4) : null,
        'nettleie_kr_kwh'  => $nettleie_per_kwh,
        'paaslag_kr_kwh'   => $paaslag,
        'total_kr_kwh'     => $total_kr_kwh,
        'stotte_terskel_inkl' => $stotte_terskel,
        'stotte_terskel_eks'  => $stotte_terskel_eks,
        'norgespris_aktiv' => $norgespris_aktiv,
        'priser_i_dag'     => array_map(fn($p) => [
            'tid'    => (new DateTimeImmutable('@' . (int)$p['ts']))->setTimezone($tz)->format('H:i'),
            'kr_kwh' => round((float)$p['kr'], 4),
        ], $priser_dag),
        'priser_imorgen' => array_map(fn($p) => [
            'tid'    => (new DateTimeImmutable('@' . (int)$p['ts']))->setTimezone($tz)->format('H:i'),
            'kr_kwh' => round((float)$p['kr'], 4),
        ], $priser_imorgen),
    ],
    'historikk' => [
        'timer_siste_48t' => $timer_48t,
        'dogn_siste_30d'  => $dogn_30,
    ],
    'maned' => [
        'navn'           => $naa->format('F Y'),
        'dager_gatt'     => $dager_gatt,
        'dager_total'    => $dager_i_maned,
        'kwh'            => round($maned_kwh, 1),
        'energi_kr'      => round($energi_kr, 0),
        'stotte_kr'      => round($stotte_kr, 0),
        'nettleie_kr'    => round($nettleie_kr, 0),
        'kapasitet_kr'   => round($kapasitet_kr, 0),
        'leverandor_fast_kr_mnd' => $leverandor_fast,
        'total_kr'       => round($energi_kr + $nettleie_kr + $kapasitet_kr + $leverandor_fast, 0),
        'prognose_kr'    => round($prognose_kr, 0),
        'prognose_kwh'   => round($prognose_kwh, 0),
    ],
    'effekttrinn' => [
        'kapasitet_kw'   => $kapasitet_kw,
        'topp3_dager'    => array_map(fn($dato, $kw) => ['dato' => $dato, 'kw' => round($kw, 2)], array_keys($topp3), $topp3),
        'gjeldende_trinn'=> $kapasitet_trinn,
        'trinn_liste'    => defined('KAPASITETSLEDD_TRINN') ? KAPASITETSLEDD_TRINN : [],
    ],
    'kurser' => array_map(fn($k) => [
        'nr'        => (int)$k['nr'],
        'navn'      => $k['navn'],
        'fase'      => $k['fase'],
        'sikring'   => $k['sikring'],
        'type_last' => $k['type_last'],
        'status'    => $k['status'],
        'estimat_w' => $k['estimat_w'] !== null ? (int)round($k['estimat_w']) : null,
        'n_tester'  => (int)$k['n_tester'],
        'kr_time'   => ($total_kr_kwh && $k['estimat_w'] > 0)
                       ? round($k['estimat_w'] / 1000 * $total_kr_kwh, 3) : null,
    ], $kurs_estimater),
];

echo json_encode($svar, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
