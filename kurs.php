<?php
require_once __DIR__ . '/includes/db.php';
session_start_sikker();
krev_innlogging();

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);

$_dager_no = ['Monday'=>'Mandag','Tuesday'=>'Tirsdag','Wednesday'=>'Onsdag','Thursday'=>'Torsdag','Friday'=>'Fredag','Saturday'=>'Lørdag','Sunday'=>'Søndag'];
$_mnd_no   = ['January'=>'januar','February'=>'februar','March'=>'mars','April'=>'april','May'=>'mai','June'=>'juni','July'=>'juli','August'=>'august','September'=>'september','October'=>'oktober','November'=>'november','December'=>'desember'];
$dag_no    = $_dager_no[$naa->format('l')] ?? $naa->format('l');
$dato_no   = $naa->format('j') . '. ' . ($_mnd_no[$naa->format('F')] ?? $naa->format('F')) . ' ' . $naa->format('Y');

// Siste råmåling (totalt watt – finnes i alle pakker)
$siste = $strom_pdo->query(
    'SELECT ts, watt FROM strom_raa ORDER BY ts DESC LIMIT 1'
)->fetch();

// Siste råmåling MED fase-data (AMS sender dette sjeldnere)
$siste_fase = $strom_pdo->query(
    'SELECT ts, i1, i3, u1, u3 FROM strom_raa WHERE i1 IS NOT NULL ORDER BY ts DESC LIMIT 1'
)->fetch();

$ts_sek   = $siste ? (int)($siste['ts'] / 1000) : null;
$alder    = $ts_sek ? (time() - $ts_sek) : null;
$fersk    = $alder !== null && $alder < 30;

$fase_ts_sek = $siste_fase ? (int)($siste_fase['ts'] / 1000) : null;
$fase_alder  = $fase_ts_sek ? (time() - $fase_ts_sek) : null;

$i1    = $siste_fase && $siste_fase['i1'] !== null ? (float)$siste_fase['i1']  : null;
$i3    = $siste_fase && $siste_fase['i3'] !== null ? (float)$siste_fase['i3']  : null;
$u1    = $siste_fase && $siste_fase['u1'] !== null ? (float)$siste_fase['u1']  : 230.0;
$u3    = $siste_fase && $siste_fase['u3'] !== null ? (float)$siste_fase['u3']  : 230.0;
$watt  = $siste ? (int)$siste['watt'] : null;

$maks_a = defined('FUSE_AMP_PER_FASE') ? FUSE_AMP_PER_FASE : 25;

// Siste 60 minutter fra strom_minutt
$fra60 = time() - 3600;
$stmt  = $strom_pdo->prepare(
    'SELECT ts, watt_snitt FROM strom_minutt WHERE ts >= ? ORDER BY ts'
);
$stmt->execute([$fra60]);
$minutt_rader = $stmt->fetchAll();

$graf_labels = $graf_watt = [];
foreach ($minutt_rader as $r) {
    $dt = (new DateTimeImmutable('@' . $r['ts']))->setTimezone($tz);
    $graf_labels[] = $dt->format('H:i');
    $graf_watt[]   = (int)$r['watt_snitt'];
}

function fase_farge(float $a, float $maks): string {
    $pst = $a / $maks;
    if ($pst >= 0.80) return '#b5262e';
    if ($pst >= 0.60) return '#d97706';
    return '#16a34a';
}

function alder_kort(?int $sek): string {
    if ($sek === null) return '—';
    if ($sek < 5)      return 'nå';
    if ($sek < 60)     return $sek . ' sek siden';
    return round($sek / 60) . ' min siden';
}
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Sikringer – lak.kvisle.no</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<script src="/strom/static/chart.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;
  --bg:#ffffff;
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
.portal-lenke{font-size:.72rem;color:var(--header-ink-lt);text-decoration:none;display:block;text-align:right;margin-bottom:3px;letter-spacing:.02em}
.portal-lenke:hover{color:var(--header-ink)}
.header-dateline{font-size:.8rem;color:var(--header-ink-lt);letter-spacing:.06em;text-transform:uppercase;text-align:right;line-height:1.6}
.header-nav{max-width:var(--max);margin:0 auto;padding:0 24px;background:var(--header-bg);border-top:1px solid var(--header-rule);display:flex;overflow-x:auto}
.header-nav a{font-size:.8rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--header-ink-lt);text-decoration:none;padding:9px 16px 8px;border-bottom:2px solid transparent;white-space:nowrap;transition:color .15s,border-color .15s}
.header-nav a:hover,.header-nav a.aktiv{color:var(--header-ink);border-color:var(--topbar)}
.header-nav a.logout{margin-left:auto;color:var(--header-ink-lt)}
main{flex:1;max-width:var(--max);margin:0 auto;width:100%;padding:36px 24px 80px}
.section-head{display:flex;align-items:center;gap:12px;margin-bottom:20px}
.section-kicker{font-size:.82rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--accent);white-space:nowrap}
.section-rule{flex:1;height:1px;background:var(--rule)}
.seksjon{margin-bottom:48px}

/* Fase-blokker */
.fase-rad{display:grid;grid-template-columns:repeat(3,1fr);gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:16px}
.fase-boks{background:var(--bg);padding:20px 20px 16px}
.fase-label{font-size:.72rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:10px}
.fase-ampere{font-family:var(--serif);font-size:2rem;font-weight:700;line-height:1;letter-spacing:-.02em}
.fase-enhet{font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:3px;font-family:var(--sans)}
.fase-watt{font-size:.78rem;color:var(--ink-lt);margin-top:5px}
.fase-bar-wrap{margin-top:12px;height:6px;background:#ebebeb;border-radius:3px;overflow:hidden}
.fase-bar{height:6px;border-radius:3px;transition:width .4s}
.fase-na{color:var(--ink-lt);font-size:.85rem;padding-top:8px}

/* Totalt */
.totalt-boks{border:1px solid var(--rule);padding:14px 20px;margin-bottom:30px;display:flex;align-items:center;gap:24px}
.totalt-watt{font-family:var(--serif);font-size:1.8rem;font-weight:700}
.totalt-meta{font-size:.78rem;color:var(--ink-lt);line-height:1.8}
.puls{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--green);margin-right:5px;vertical-align:middle}
.puls.gammel{background:#ccc}

/* Graf */
.chart-boks{border:1px solid var(--rule);padding:20px 20px 16px;margin-bottom:40px}
.chart-tittel{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:16px}
.chart-wrap{position:relative;height:140px}

/* Aktiv test-banner */
.aktiv-test-banner{background:#f0f7f0;border:1px solid var(--green);padding:16px 20px;margin-bottom:24px;display:none}
.aktiv-test-banner.synlig{display:flex;align-items:center;gap:20px;flex-wrap:wrap}
.aktiv-test-info{flex:1;min-width:0}
.aktiv-test-navn{font-weight:600;font-size:.95rem;margin-bottom:4px}
.aktiv-test-meta{font-size:.82rem;color:var(--ink-lt);line-height:1.6}
.aktiv-test-watt{font-family:var(--serif);font-size:1.6rem;font-weight:700;color:var(--green);min-width:90px;text-align:right}
.aktiv-test-knapper{display:flex;gap:8px;flex-shrink:0}

/* Knapper */
.btn{display:inline-block;padding:8px 16px;font-size:.82rem;font-weight:500;border:1px solid;cursor:pointer;font-family:var(--sans);letter-spacing:.02em;transition:background .12s,color .12s;text-align:center;white-space:nowrap}
.btn-prim{background:var(--green);border-color:var(--green);color:#fff}
.btn-prim:hover{background:#15803d;border-color:#15803d}
.btn-prim:disabled{background:#9ca3af;border-color:#9ca3af;cursor:default}
.btn-farlig{background:#fff;border-color:#9ca3af;color:var(--ink-lt)}
.btn-farlig:hover{border-color:var(--red);color:var(--red)}
.btn-liten{padding:5px 10px;font-size:.75rem}
.btn-start{background:#f0f7f0;border-color:var(--green);color:var(--green)}
.btn-start:hover{background:var(--green);color:#fff}
.btn-start:disabled{background:#f5f5f5;border-color:#ccc;color:#9ca3af;cursor:default}

/* Kurstabell */
.kurs-tab{width:100%;border-collapse:collapse;font-size:.85rem}
.kurs-tab thead th{font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);padding:0 12px 8px;text-align:left;border-bottom:1px solid var(--rule)}
.kurs-tab thead th:last-child{text-align:right}
.kurs-tab tbody tr{border-bottom:1px solid var(--rule-lt)}
.kurs-tab tbody tr:last-child{border-bottom:none}
.kurs-tab tbody tr:hover{background:#fafaf8}
.kurs-tab td{padding:11px 12px;vertical-align:middle}
.kurs-tab td:last-child{text-align:right}
.kurs-navn{font-weight:500}
.kurs-merknad{font-size:.75rem;color:var(--ink-lt);display:block;margin-top:2px;font-weight:400}
.kurs-fase-badge{display:inline-block;font-size:.7rem;font-weight:600;padding:1px 6px;border-radius:2px;letter-spacing:.04em;font-family:monospace}
.fase-1{background:#e8f4e8;color:#15803d}
.fase-3{background:#e8eef8;color:#1d4ed8}
.fase-uk{background:#f3f4f6;color:#6b7280}
.sikring-badge{font-size:.75rem;font-family:monospace;font-weight:500;color:var(--ink-mid)}
.estimat-god{color:var(--green);font-weight:600}
.estimat-usikker{color:var(--amber);font-weight:500}
.estimat-tom{color:var(--rule);font-style:italic;font-size:.78rem}
.estimat-std{font-size:.72rem;color:var(--ink-lt);font-weight:400}
.test-teller{font-size:.72rem;color:var(--ink-lt)}

/* Resultatrad */
.resultat-rad{display:none;background:#f9f9f7}
.resultat-rad.synlig{display:table-row}
.resultat-celle{padding:0 12px 12px !important;vertical-align:top}
.resultat-innhold{background:#fff;border:1px solid var(--rule-lt);padding:12px 16px;font-size:.82rem;line-height:1.7}
.res-tall{font-family:var(--serif);font-size:1.1rem;font-weight:700}
.res-god{color:var(--green)}
.res-usikker{color:var(--amber)}
.res-feilet{color:var(--red)}

/* Historietabell */
.hist-tab{width:100%;border-collapse:collapse;font-size:.78rem;margin-top:8px}
.hist-tab td{padding:4px 8px;border-bottom:1px solid var(--rule-lt);color:var(--ink-lt)}
.hist-tab td:first-child{color:var(--ink)}
.hist-tab tr:last-child td{border-bottom:none}
.historik-lenke{font-size:.72rem;color:var(--accent);cursor:pointer;text-decoration:underline;padding:0;background:none;border:none;font-family:var(--sans)}

/* Kursstatus */
.status-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:7px;vertical-align:middle;flex-shrink:0}
.status-paa{background:var(--green)}
.status-feil{background:var(--red)}
.status-sparing{background:var(--amber)}
.status-arbeid,.status-annet{background:#9ca3af}
.av-badge{font-size:.72rem;font-weight:500;padding:1px 6px;border-radius:2px;margin-left:4px;vertical-align:middle}
.av-feil{background:#fde8e8;color:var(--red)}
.av-sparing{background:#fef3c7;color:#92400e}
.av-arbeid,.av-annet{background:#f3f4f6;color:#6b7280}
.av-siden{font-size:.72rem;color:var(--ink-lt);display:block;margin-top:2px}

/* Merk av-panel */
.merkav-rad{display:none;background:#fafaf8}
.merkav-rad.synlig{display:table-row}
.merkav-celle{padding:8px 12px 12px !important}
.merkav-innhold{display:flex;gap:8px;flex-wrap:wrap;align-items:center;font-size:.82rem}
.merkav-label{color:var(--ink-lt);flex-shrink:0}
.btn-grunn{padding:5px 12px;font-size:.78rem;border:1px solid;cursor:pointer;font-family:var(--sans);border-radius:2px;background:#fff}
.btn-grunn-feil{border-color:#fca5a5;color:var(--red)}
.btn-grunn-feil:hover{background:#fde8e8}
.btn-grunn-sparing{border-color:#fcd34d;color:#92400e}
.btn-grunn-sparing:hover{background:#fef3c7}
.btn-grunn-arbeid,.btn-grunn-annet{border-color:#d1d5db;color:#6b7280}
.btn-grunn-arbeid:hover,.btn-grunn-annet:hover{background:#f3f4f6}

/* Rediger-panel */
.rediger-rad{display:none;background:#f7faff}
.rediger-rad.synlig{display:table-row}
.rediger-celle{padding:8px 12px 12px !important}
.rediger-form{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end}
.rediger-felt{display:flex;flex-direction:column;gap:3px}
.rediger-felt label{font-size:.7rem;font-weight:500;letter-spacing:.06em;text-transform:uppercase;color:var(--ink-lt)}
.rediger-felt input[type=text],.rediger-felt select{font-family:var(--sans);font-size:.85rem;padding:5px 8px;border:1px solid var(--rule);background:#fff;color:var(--ink)}
.rediger-navn{width:220px}
.rediger-sik{width:75px}
.rediger-fase{width:62px}
.rediger-merk{width:200px}

.ingen-data{font-family:var(--serif);font-style:italic;color:var(--ink-lt);padding:30px 0}
.veil-boks{font-size:.82rem;color:var(--ink-lt);border-top:1px solid var(--rule-lt);padding-top:16px;line-height:1.9;margin-top:8px}
.sortbar{cursor:pointer;user-select:none}
.sortbar:hover{color:var(--ink)}
.sort-pil{font-size:.75em;margin-left:2px;opacity:.4}
.aktiv-sort .sort-pil{opacity:1}
footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}

/* Timer-animasjon */
@keyframes blink{0%,100%{opacity:1}50%{opacity:.4}}
.timer-blinking{animation:blink 1s ease-in-out infinite}

@media(max-width:680px){
  .fase-rad{grid-template-columns:1fr}
  .kurs-tab thead th.skjul-mobil,.kurs-tab td.skjul-mobil{display:none}
  .aktiv-test-banner.synlig{flex-direction:column;align-items:flex-start}
  main{padding:16px 12px 48px}
  .masthead{font-size:1.4rem}
  .masthead-logo{height:34px;width:34px}
  .header-top{padding:14px 14px 10px}
  .header-nav{padding:0 10px}
  .header-dateline{display:none}
  .totalt-boks{flex-direction:column;align-items:flex-start;gap:10px}
}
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
    <a href="/strom/">Strøm</a>
    <a href="/strom/kurs.php" class="aktiv">Sikringer</a>
    <a href="/strom/status.php">Status</a>
    <a href="/strom/status.php#varsling">Varsling</a>
    <a href="/strom/om.php">Om</a>
    <?php if (er_strom_admin()): ?><a href="/strom/brukere.php">Brukere</a><?php endif; ?>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>

  <!-- ── Fasemåling ────────────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Fasemåling</span>
      <div class="section-rule"></div>
      <?php if ($ts_sek): ?>
      <span style="font-size:.72rem;color:var(--ink-lt)">
        <span class="puls <?= $fersk ? '' : 'gammel' ?>"></span>
        <span id="alder-tekst"><?= alder_kort($alder) ?></span>
      </span>
      <?php endif; ?>
    </div>

    <?php if ($fase_alder !== null && $fase_alder > 60): ?>
    <div style="font-size:.78rem;color:var(--ink-lt);margin-bottom:8px">Fase-data: <?= alder_kort($fase_alder) ?> (AMS sender sjeldnere enn totalmåling)</div>
    <?php endif; ?>

    <?php if (!$siste): ?>
    <div class="ingen-data">Ingen måledata ennå</div>
    <?php else: ?>

    <div class="fase-rad">
      <?php
      $faser = [
          1 => ['label' => 'Fase 1 (L1)', 'i' => $i1, 'u' => $u1],
          2 => ['label' => 'Fase 2 (L2)', 'i' => null, 'u' => null],
          3 => ['label' => 'Fase 3 (L3)', 'i' => $i3, 'u' => $u3],
      ];
      foreach ($faser as $fasedata):
          $a   = $fasedata['i'];
          $u   = $fasedata['u'] ?? 230;
          $pst = $a !== null ? min(100, round($a / $maks_a * 100)) : 0;
          $farge = $a !== null ? fase_farge($a, $maks_a) : '#ccc';
      ?>
      <div class="fase-boks">
        <div class="fase-label"><?= $fasedata['label'] ?></div>
        <?php if ($a !== null): ?>
        <div class="fase-ampere" style="color:<?= $farge ?>"><?= number_format($a, 1, ',', '') ?><span class="fase-enhet">A</span></div>
        <div class="fase-watt">≈ <?= number_format(round($a * $u), 0, ',', '&nbsp;') ?> W · <?= $pst ?>% av <?= $maks_a ?> A</div>
        <div class="fase-bar-wrap"><div class="fase-bar" style="width:<?= $pst ?>%;background:<?= $farge ?>"></div></div>
        <?php else: ?>
        <div class="fase-na">Ikke tilgjengelig<br><span style="font-size:.72rem">fra AMS-grensesnitt</span></div>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
    </div>

    <div class="totalt-boks">
      <div>
        <div style="font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:4px">Totalt</div>
        <div class="totalt-watt" id="totalt-watt"><?= number_format($watt, 0, ',', '&nbsp;') ?><span style="font-size:.85rem;font-weight:400;color:var(--ink-mid);margin-left:4px;font-family:var(--sans)">W</span></div>
      </div>
      <div class="totalt-meta">
        L2 ikke tilgjengelig fra AMS-grensesnitt · Maks per fase: <?= $maks_a ?> A<br>
        L1: <span id="live-i1"><?= $i1 !== null ? number_format($i1, 1, ',', '') . ' A' : '—' ?></span>
        &nbsp;·&nbsp;
        L3: <span id="live-i3"><?= $i3 !== null ? number_format($i3, 1, ',', '') . ' A' : '—' ?></span>
      </div>
    </div>

    <?php endif; // $siste ?>
  </div>

  <!-- ── Graf siste time ───────────────────────────────────────────── -->
  <?php if (!empty($graf_watt)): ?>
  <div class="chart-boks">
    <div class="chart-tittel">Effekt siste time (W)</div>
    <div class="chart-wrap"><canvas id="chartKurs"></canvas></div>
  </div>
  <?php endif; ?>

  <!-- ── Kursmåling ───────────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Kursmåling</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Slå av en kurs, registrer, slå på igjen</span>
    </div>

    <!-- Aktiv test-banner -->
    <div class="aktiv-test-banner" id="aktiv-banner">
      <div class="aktiv-test-info">
        <div class="aktiv-test-navn" id="aktiv-navn">—</div>
        <div class="aktiv-test-meta">
          Sikringen ble slått av <span id="aktiv-tid">—</span> ·
          Varighet: <span id="aktiv-timer" class="timer-blinking">0:00</span> ·
          Minimum 90 sek
        </div>
      </div>
      <div class="aktiv-test-watt" id="aktiv-watt">— W</div>
      <div class="aktiv-test-knapper">
        <button class="btn btn-prim" id="btn-stopp" onclick="stoppTest()">Slå på igjen / stopp</button>
        <button class="btn btn-farlig" id="btn-avbryt" onclick="avbrytTest()">Avbryt</button>
      </div>
    </div>

    <!-- Kurstabell -->
    <div id="kurs-laster" style="color:var(--ink-lt);font-size:.85rem;padding:20px 0">Laster kurser…</div>
    <table class="kurs-tab" id="kurs-tab" style="display:none">
      <thead>
        <tr>
          <th class="sortbar aktiv-sort" data-kol="nr" onclick="sorterTabell('nr')" style="width:4%;text-align:right;padding-right:8px">Nr<span class="sort-pil">↑</span></th>
          <th style="width:36%">Kurs</th>
          <th class="skjul-mobil sortbar" data-kol="fase" onclick="sorterTabell('fase')" style="width:8%">Fase<span class="sort-pil"></span></th>
          <th class="skjul-mobil sortbar" data-kol="sikring" onclick="sorterTabell('sikring')" style="width:8%">Sikring<span class="sort-pil"></span></th>
          <th class="sortbar" data-kol="estimat" onclick="sorterTabell('estimat')" style="width:18%">Estimat<span class="sort-pil"></span></th>
          <th class="skjul-mobil sortbar" data-kol="tester" onclick="sorterTabell('tester')" style="width:8%">Tester<span class="sort-pil"></span></th>
          <th style="width:18%"></th>
        </tr>
      </thead>
      <tbody id="kurs-tbody">
      </tbody>
    </table>

    <div class="veil-boks" id="veil-boks" style="display:none">
      <strong>Slik gjør du det:</strong>
      Klikk «Start test» for en kurs → gå til sikringsskapet og slå av sikringen (eller koble fra lasten) →
      vent minst 90 sekunder → klikk «Slå på igjen / stopp» → skru sikringen tilbake på.
      Gjenta for bedre nøyaktighet. Estimatet blir mer presist for hver test.
    </div>
  </div>

</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / sikringer</span><span id="live-tid">—</span></div></footer>

<?php if (!empty($graf_watt)): ?>
<script>
new Chart(document.getElementById('chartKurs'), {
  type: 'line',
  data: {
    labels: <?= json_encode($graf_labels) ?>,
    datasets: [{
      data: <?= json_encode($graf_watt) ?>,
      borderColor: '#1a2e1a', backgroundColor: 'rgba(26,46,26,.07)',
      borderWidth: 1.5, pointRadius: 0, fill: true, spanGaps: false
    }]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: false } },
    scales: {
      x: { grid: { display: false }, ticks: { font: { size: 10 }, maxTicksLimit: 10, maxRotation: 0 } },
      y: { grid: { color: '#ebebeb' }, beginAtZero: true,
           ticks: { font: { size: 10 }, callback: v => v >= 1000 ? (v/1000).toFixed(1)+'k' : v } }
    }
  }
});
</script>
<?php endif; ?>

<script>
const API = '/strom/api/kurstest.php';
const erAdmin = <?= er_strom_admin() ? 'true' : 'false' ?>;
let aktivTestId   = null;
let aktivStartTs  = null;
let aktivKursId   = null;
let liveInterval  = null;
let statusInterval = null;
let timerInterval = null;
let kursData = {};
let alleKurser = [];
let sortering = {kol: 'nr', asc: true};

function sorterKurser(kurser) {
  return [...kurser].sort((a, b) => {
    let va, vb;
    switch (sortering.kol) {
      case 'nr':      va = a.nr ?? 999;                       vb = b.nr ?? 999;                       break;
      case 'fase':    va = a.fase ?? 9;                       vb = b.fase ?? 9;                       break;
      case 'sikring': va = a.sikring ?? '';                   vb = b.sikring ?? '';                   break;
      case 'estimat': va = a.estimat?.estimat_w ?? -1;        vb = b.estimat?.estimat_w ?? -1;        break;
      case 'tester':  va = a.siste_tester?.length ?? 0;       vb = b.siste_tester?.length ?? 0;       break;
      default:        va = a.nr ?? 999;                       vb = b.nr ?? 999;
    }
    if (typeof va === 'string') return sortering.asc ? va.localeCompare(vb,'no') : vb.localeCompare(va,'no');
    const diff = sortering.asc ? va - vb : vb - va;
    return diff !== 0 ? diff : (a.nr ?? 999) - (b.nr ?? 999);
  });
}

function sorterTabell(kol) {
  if (sortering.kol === kol) sortering.asc = !sortering.asc;
  else { sortering.kol = kol; sortering.asc = kol !== 'estimat' && kol !== 'tester'; }
  document.querySelectorAll('.sortbar').forEach(th => {
    const aktiv = th.dataset.kol === sortering.kol;
    th.classList.toggle('aktiv-sort', aktiv);
    const pil = th.querySelector('.sort-pil');
    if (pil) pil.textContent = aktiv ? (sortering.asc ? '↑' : '↓') : '';
  });
  byggTabell(alleKurser, aktivKursId);
}

// ── Hjelpere ──────────────────────────────────────────────────
function fmtW(w) {
  if (w === null || w === undefined) return '—';
  return new Intl.NumberFormat('no').format(w) + ' W';
}
function fmtTid(ts) {
  if (!ts) return '—';
  return new Date(ts * 1000).toLocaleTimeString('no-NO', {hour:'2-digit', minute:'2-digit', second:'2-digit'});
}
function fmtDato(ts) {
  if (!ts) return '—';
  return new Date(ts * 1000).toLocaleString('no-NO', {day:'2-digit',month:'2-digit',hour:'2-digit',minute:'2-digit'});
}
function faseBadge(fase) {
  if (fase == 1) return '<span class="kurs-fase-badge fase-1">L1</span>';
  if (fase == 3) return '<span class="kurs-fase-badge fase-3">L3</span>';
  return '<span class="kurs-fase-badge fase-uk">—</span>';
}
function statusDot(k) {
  if (k.status !== 'av') return '<span class="status-dot status-paa"></span>';
  return '<span class="status-dot status-' + (k.av_grunn || 'annet') + '"></span>';
}
function avBadge(k) {
  if (k.status !== 'av') return '';
  const etiketter = {feil:'Feil',sparing:'Sparing',arbeid:'Arbeid',annet:'Annet'};
  const cls = k.av_grunn || 'annet';
  const siden = k.av_siden ? ' siden ' + fmtDato(k.av_siden) : '';
  return '<span class="av-badge av-' + cls + '">' + (etiketter[cls]||'Av') + '</span>'
       + (siden ? '<span class="av-siden">' + siden + '</span>' : '');
}
function kvalitetFarge(k) {
  if (k === 'god')     return 'res-god';
  if (k === 'usikker') return 'res-usikker';
  return 'res-feilet';
}
async function apiGet(action) {
  const r = await fetch(API + '?action=' + action);
  return r.json();
}
async function apiPost(data) {
  const r = await fetch(API, {method:'POST', headers:{'Content-Type':'application/json'}, body:JSON.stringify(data)});
  return r.json();
}

// ── Live-oppdatering (5 sek) ──────────────────────────────────
async function oppdaterLive() {
  try {
    const d = await apiGet('live');
    if (d.watt != null && !isNaN(d.watt)) {
      document.getElementById('totalt-watt').innerHTML =
        new Intl.NumberFormat('no').format(d.watt) + '<span style="font-size:.85rem;font-weight:400;color:var(--ink-mid);margin-left:4px;font-family:var(--sans)">W</span>';
    }
    if (d.i1 !== null) document.getElementById('live-i1').textContent = d.i1.toFixed(1).replace('.',',') + ' A';
    if (d.i3 !== null) document.getElementById('live-i3').textContent = d.i3.toFixed(1).replace('.',',') + ' A';
    if (aktivTestId) {
      const w = d.watt !== null ? new Intl.NumberFormat('no').format(d.watt) + ' W' : '— W';
      document.getElementById('aktiv-watt').textContent = w;
    }
    const naa = new Date();
    document.getElementById('live-tid').textContent = 'Sist oppdatert ' + naa.toLocaleTimeString('no-NO');
  } catch(e) {}
}

// ── Timer ─────────────────────────────────────────────────────
function startTimer() {
  clearInterval(timerInterval);
  timerInterval = setInterval(() => {
    if (!aktivStartTs) return;
    const sek = Math.floor(Date.now()/1000 - aktivStartTs);
    const m = Math.floor(sek / 60);
    const s = sek % 60;
    const el = document.getElementById('aktiv-timer');
    el.textContent = m + ':' + String(s).padStart(2,'0');
    const btnStopp = document.getElementById('btn-stopp');
    if (sek >= 90) {
      el.classList.remove('timer-blinking');
      btnStopp.disabled = false;
    } else {
      el.classList.add('timer-blinking');
      btnStopp.disabled = true;
    }
  }, 1000);
}

// ── Vis/skjul aktiv test-banner ───────────────────────────────
function visBanner(test) {
  const banner = document.getElementById('aktiv-banner');
  if (!test) {
    banner.classList.remove('synlig');
    aktivTestId = null;
    aktivStartTs = null;
    clearInterval(timerInterval);
    return;
  }
  aktivTestId  = test.id;
  aktivStartTs = test.ts_av;
  aktivKursId  = test.kurs_id;
  document.getElementById('aktiv-navn').textContent  = test.navn + ' (' + (test.sikring || '') + ')';
  document.getElementById('aktiv-tid').textContent   = fmtTid(test.ts_av);
  document.getElementById('aktiv-watt').textContent  = '— W';
  banner.classList.add('synlig');
  startTimer();
}

// ── Bygg kurstabell ───────────────────────────────────────────
function byggTabell(kurser, aktivId) {
  alleKurser = kurser;
  const tbody = document.getElementById('kurs-tbody');
  tbody.innerHTML = '';
  for (const k of sorterKurser(kurser)) {
    kursData[k.id] = k;
    const erAktiv = (aktivId && k.id == aktivKursId);
    const est = k.estimat;
    let estimatHtml;
    if (est && est.estimat_w) {
      const klasse = est.n_god > 0 ? 'estimat-god' : 'estimat-usikker';
      const std = est.std_w ? ' <span class="estimat-std">±' + est.std_w + '</span>' : '';
      estimatHtml = '<span class="' + klasse + '">' + fmtW(est.estimat_w) + '</span>' + std;
    } else {
      estimatHtml = '<span class="estimat-tom">ikke målt</span>';
    }

    const harHistorie = k.siste_tester && k.siste_tester.length > 0;
    const testerTekst = k.siste_tester ? k.siste_tester.length + (k.siste_tester.length === 1 ? ' test' : ' tester') : '0 tester';

    const erAv = k.status === 'av';
    const tr = document.createElement('tr');
    tr.id = 'rad-' + k.id;
    tr.style.opacity = erAv ? '0.75' : '1';
    tr.innerHTML = `
      <td style="text-align:right;padding-right:8px;font-size:.8rem;color:var(--ink-lt);font-variant-numeric:tabular-nums">${k.nr ?? ''}</td>
      <td>
        <div style="display:flex;align-items:flex-start;gap:0">
          ${statusDot(k)}
          <div>
            <span class="kurs-navn">${k.navn}</span>${avBadge(k)}
            ${k.merknad ? '<span class="kurs-merknad">' + k.merknad + '</span>' : ''}
          </div>
        </div>
      </td>
      <td class="skjul-mobil">${faseBadge(k.fase)}</td>
      <td class="skjul-mobil"><span class="sikring-badge">${k.sikring || '—'}</span></td>
      <td>${estimatHtml}</td>
      <td class="skjul-mobil">
        <span class="test-teller">${testerTekst}</span>
        ${harHistorie ? '<br><button class="historik-lenke" onclick="toggleHistorie(' + k.id + ')">vis</button>' : ''}
      </td>
      <td style="white-space:nowrap">
        ${erAv
          ? `<button class="btn btn-liten btn-prim" onclick="merkPaa(${k.id})">Slå på igjen</button>`
          : `<button class="btn btn-liten btn-start" id="btn-start-${k.id}"
               onclick="startTest(${k.id}, '${k.navn.replace(/'/g, "\\'")}')"
               ${aktivId ? 'disabled' : ''}>Start test</button>
             <button class="btn btn-liten btn-farlig" style="margin-left:4px"
               onclick="toggleMerkAv(${k.id})">Merk av</button>`
        }
        ${erAdmin ? `<button class="historik-lenke" style="margin-left:6px" onclick="toggleRediger(${k.id})">Rediger</button>` : ''}
      </td>`;
    tbody.appendChild(tr);

    // Resultatrad (skjult) for feedback
    const resTr = document.createElement('tr');
    resTr.id = 'res-rad-' + k.id;
    resTr.className = 'resultat-rad';
    resTr.innerHTML = '<td class="resultat-celle" colspan="7"><div class="resultat-innhold" id="res-innhold-' + k.id + '"></div></td>';
    tbody.appendChild(resTr);

    // Merk av-panel (skjult, bare for kurser som er på)
    if (!erAv) {
      const merkTr = document.createElement('tr');
      merkTr.id = 'merkav-rad-' + k.id;
      merkTr.className = 'merkav-rad';
      merkTr.innerHTML = `<td class="merkav-celle" colspan="7">
        <div class="merkav-innhold">
          <span class="merkav-label">Årsak til utkobling:</span>
          <button class="btn-grunn btn-grunn-feil"    onclick="bekreftAv(${k.id},'feil')">Feil/defekt</button>
          <button class="btn-grunn btn-grunn-sparing" onclick="bekreftAv(${k.id},'sparing')">Strømsparing</button>
          <button class="btn-grunn btn-grunn-arbeid"  onclick="bekreftAv(${k.id},'arbeid')">El-arbeid</button>
          <button class="btn-grunn btn-grunn-annet"   onclick="bekreftAv(${k.id},'annet')">Annet</button>
          <button class="btn btn-liten btn-farlig" onclick="toggleMerkAv(${k.id})">Avbryt</button>
        </div>
      </td>`;
      tbody.appendChild(merkTr);
    }

    // Historieaksjon (skjult)
    const histTr = document.createElement('tr');
    histTr.id = 'hist-rad-' + k.id;
    histTr.style.display = 'none';
    histTr.innerHTML = '<td class="resultat-celle" colspan="7">' + byggHistorie(k.siste_tester) + '</td>';
    tbody.appendChild(histTr);

    // Redigerrad (skjult)
    const sikringer = ['B6','B10','B13','B16','B20','B25','B32','C6','C10','C13','C16','C20','C25','C32'];
    const sikOpts = sikringer.map(s => `<option${k.sikring===s?' selected':''}>${s}</option>`).join('');
    const redigerTr = document.createElement('tr');
    redigerTr.id = 'rediger-rad-' + k.id;
    redigerTr.className = 'rediger-rad';
    redigerTr.innerHTML = `<td class="rediger-celle" colspan="7">
      <div class="rediger-form">
        <div class="rediger-felt">
          <label for="red-navn-${k.id}">Navn</label>
          <input type="text" id="red-navn-${k.id}" class="rediger-navn" value="${k.navn.replace(/"/g,'&quot;')}">
        </div>
        <div class="rediger-felt">
          <label for="red-sik-${k.id}">Sikring</label>
          <select id="red-sik-${k.id}" class="rediger-sik">${sikOpts}</select>
        </div>
        <div class="rediger-felt">
          <label for="red-fase-${k.id}">Fase</label>
          <select id="red-fase-${k.id}" class="rediger-fase">
            <option value=""${!k.fase?' selected':''}>—</option>
            <option value="1"${k.fase==1?' selected':''}>L1</option>
            <option value="2"${k.fase==2?' selected':''}>L2</option>
            <option value="3"${k.fase==3?' selected':''}>L3</option>
          </select>
        </div>
        <div class="rediger-felt" style="flex:1;min-width:140px">
          <label for="red-merk-${k.id}">Merknad</label>
          <input type="text" id="red-merk-${k.id}" class="rediger-merk" style="width:100%" value="${(k.merknad||'').replace(/"/g,'&quot;')}">
        </div>
        <div class="rediger-felt" style="justify-content:flex-end">
          <div style="display:flex;gap:6px">
            <button class="btn btn-prim btn-liten" onclick="lagreRediger(${k.id})">Lagre</button>
            <button class="btn btn-farlig btn-liten" onclick="toggleRediger(${k.id})">Avbryt</button>
          </div>
        </div>
      </div>
    </td>`;
    tbody.appendChild(redigerTr);
  }
}

function byggHistorie(tester) {
  if (!tester || !tester.length) return '<em style="font-size:.78rem;color:var(--ink-lt)">Ingen tester ennå</em>';
  let html = '<table class="hist-tab"><tr><td><strong>Tidspunkt</strong></td><td><strong>Estimat</strong></td><td><strong>Kvalitet</strong></td></tr>';
  for (const t of tester) {
    if (t.ignorert) continue;
    const klass = kvalitetFarge(t.kvalitet);
    html += `<tr>
      <td>${fmtDato(t.ts_av)}</td>
      <td>${t.estimat_w ? fmtW(t.estimat_w) : '—'}</td>
      <td class="${klass}">${t.kvalitet || '—'}</td>
    </tr>`;
  }
  return html + '</table>';
}

function toggleHistorie(kursId) {
  const rad = document.getElementById('hist-rad-' + kursId);
  rad.style.display = rad.style.display === 'none' ? 'table-row' : 'none';
}
function toggleMerkAv(kursId) {
  const rad = document.getElementById('merkav-rad-' + kursId);
  if (!rad) return;
  rad.classList.toggle('synlig');
}
async function bekreftAv(kursId, grunn) {
  const res = await apiPost({action: 'kurs_merk_av', id: kursId, grunn});
  if (res.feil) { alert('Feil: ' + res.feil); return; }
  await lastStatus();
}
async function merkPaa(kursId) {
  const res = await apiPost({action: 'kurs_merk_paa', id: kursId});
  if (res.feil) { alert('Feil: ' + res.feil); return; }
  await lastStatus();
}

// ── Last status ───────────────────────────────────────────────
async function lastStatus() {
  try {
    const r = await fetch(API + '?action=status');
    const tekst = await r.text();
    let d;
    try { d = JSON.parse(tekst); } catch(_) {
      document.getElementById('kurs-laster').textContent = 'Feil (ikke JSON): ' + tekst.substring(0, 200);
      return;
    }
    if (d.feil) {
      document.getElementById('kurs-laster').textContent = 'Feil: ' + d.feil;
      return;
    }
    document.getElementById('kurs-laster').style.display = 'none';
    document.getElementById('kurs-tab').style.display    = 'table';
    document.getElementById('veil-boks').style.display   = 'block';
    visBanner(d.aktiv_test);
    byggTabell(d.kurser, d.aktiv_test ? d.aktiv_test.id : null);
  } catch(e) {
    document.getElementById('kurs-laster').textContent = 'Nettverksfeil: ' + e.message;
  }
}

// ── Start test ────────────────────────────────────────────────
async function startTest(kursId, kursNavn) {
  if (aktivTestId) {
    if (!confirm('Det pågår allerede en test. Avbryt den og start ny?')) return;
  }
  const res = await apiPost({action:'test_start', kurs_id: kursId});
  if (res.feil) { alert('Feil: ' + res.feil); return; }
  await lastStatus();
}

// ── Stopp test ────────────────────────────────────────────────
async function stoppTest() {
  if (!aktivTestId) return;
  document.getElementById('btn-stopp').disabled = true;
  document.getElementById('btn-stopp').textContent = 'Analyserer…';
  const res = await apiPost({action:'test_stopp', test_id: aktivTestId});
  if (res.feil) {
    alert(res.feil);
    document.getElementById('btn-stopp').disabled = false;
    document.getElementById('btn-stopp').textContent = 'Slå på igjen / stopp';
    return;
  }
  const kursId = aktivKursId;
  await lastStatus();
  if (res.ok) visResultat(kursId, res);
}

// ── Avbryt test ───────────────────────────────────────────────
async function avbrytTest() {
  if (!aktivTestId) return;
  if (!confirm('Avbryt testen uten å lagre resultater?')) return;
  await apiPost({action:'test_avbryt', test_id: aktivTestId});
  await lastStatus();
}

// ── Vis resultat ──────────────────────────────────────────────
function visResultat(kursId, res) {
  const rad = document.getElementById('res-rad-' + kursId);
  if (!rad) return;
  rad.classList.add('synlig');

  const klass = kvalitetFarge(res.kvalitet);
  let html = '<div style="display:flex;gap:24px;flex-wrap:wrap;align-items:flex-start">';

  html += '<div>';
  html += '<div style="font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:4px">Denne testen</div>';
  html += '<div class="res-tall ' + klass + '">' + (res.estimat_w ? fmtW(res.estimat_w) : '—') + '</div>';
  if (res.fall_w)     html += '<div style="font-size:.78rem;color:var(--ink-lt)">Fall: ' + fmtW(res.fall_w) + '</div>';
  if (res.stigning_w) html += '<div style="font-size:.78rem;color:var(--ink-lt)">Stigning: ' + fmtW(res.stigning_w) + '</div>';
  html += '<div style="font-size:.78rem;color:var(--ink-lt)">Kvalitet: <span class="' + klass + '">' + (res.kvalitet || '—') + '</span></div>';
  html += '</div>';

  if (res.akkumulert && res.akkumulert.estimat_w) {
    const akk = res.akkumulert;
    html += '<div>';
    html += '<div style="font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:4px">Akkumulert (' + akk.n_tester + ' tester)</div>';
    html += '<div class="res-tall ' + (akk.n_god > 0 ? 'res-god' : 'res-usikker') + '">' + fmtW(akk.estimat_w) + '</div>';
    if (akk.std_w) html += '<div style="font-size:.78rem;color:var(--ink-lt)">Spredning: ±' + fmtW(akk.std_w) + '</div>';
    html += '</div>';
  }

  html += '</div>';
  if (res.kvalitet === 'feilet') {
    const feilTekst = res.grunn
      ? res.grunn
      : 'Ikke nok måledata. Prøv igjen – kursen må ha vært av i minst 3–4 minutter, og data fra strom_minutt må være tilgjengelig.';
    html += '<div style="margin-top:8px;font-size:.78rem;color:var(--red)">' + feilTekst + '</div>';
  }

  document.getElementById('res-innhold-' + kursId).innerHTML = html;
  setTimeout(() => rad.classList.remove('synlig'), 30000);
}

// ── Rediger kurs ─────────────────────────────────────────────
function toggleRediger(kursId) {
  const rad = document.getElementById('rediger-rad-' + kursId);
  if (!rad) return;
  if (!rad.classList.contains('synlig')) {
    const k = kursData[kursId];
    if (k) {
      document.getElementById('red-navn-' + kursId).value  = k.navn || '';
      document.getElementById('red-sik-'  + kursId).value  = k.sikring || 'B16';
      document.getElementById('red-fase-' + kursId).value  = k.fase || '';
      document.getElementById('red-merk-' + kursId).value  = k.merknad || '';
    }
  }
  rad.classList.toggle('synlig');
}
async function lagreRediger(kursId) {
  const navn = document.getElementById('red-navn-' + kursId).value.trim();
  if (!navn) { alert('Navn kan ikke være tomt'); return; }
  const sikring  = document.getElementById('red-sik-'  + kursId).value;
  const faseVal  = document.getElementById('red-fase-' + kursId).value;
  const merknad  = document.getElementById('red-merk-' + kursId).value.trim();
  const res = await apiPost({
    action: 'kurs_update', id: kursId,
    navn, sikring,
    fase: faseVal !== '' ? parseInt(faseVal) : '',
    merknad
  });
  if (res.feil) { alert('Feil: ' + res.feil); return; }
  document.getElementById('rediger-rad-' + kursId).classList.remove('synlig');
  await lastStatus();
}

// ── Polling ───────────────────────────────────────────────────
liveInterval = setInterval(oppdaterLive, 5000);

// ── Init ──────────────────────────────────────────────────────
lastStatus();
</script>
</body>
</html>
