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

// 30 dager historikk + 2 dager fremover
$fra_ts = $naa->getTimestamp() - 30 * 86400;
$stmt   = $strom_pdo->prepare(
    'SELECT ts, temp, nedbor, vind_ms FROM strom_temp WHERE ts >= ? ORDER BY ts'
);
$stmt->execute([$fra_ts]);
$rader = $stmt->fetchAll();

$labels = $temp_data = $nedbor_data = $vind_data = [];
$har_nedbor = $har_vind = false;

foreach ($rader as $r) {
    $dt       = (new DateTimeImmutable('@' . $r['ts']))->setTimezone($tz);
    $labels[] = $dt->format('d.m H:i');
    $temp_data[]   = $r['temp'] !== null  ? round((float)$r['temp'], 1)   : null;
    $nedbor_data[] = $r['nedbor'] !== null ? round((float)$r['nedbor'], 1) : null;
    $vind_data[]   = $r['vind_ms'] !== null ? round((float)$r['vind_ms'] * 3.6, 1) : null; // m/s → km/t
    if ($r['nedbor'] !== null)  $har_nedbor = true;
    if ($r['vind_ms'] !== null) $har_vind   = true;
}

// Bruk siste *fortidlige* verdi for "Nå ute"-boksene (prognose gir feil for fremtiden)
$naa_ts     = $naa->getTimestamp();
$siste_temp = null;
$siste_vind = null;
$nedbor_24h = [];
foreach ($rader as $r) {
    if ((int)$r['ts'] > $naa_ts) continue;
    if ($r['temp']    !== null) $siste_temp = round((float)$r['temp'], 1);
    if ($r['vind_ms'] !== null) $siste_vind = round((float)$r['vind_ms'] * 3.6, 1);
    if ($r['nedbor']  !== null) $nedbor_24h[] = round((float)$r['nedbor'], 1);
}
$nedbor_siste_24t = array_sum(array_slice($nedbor_24h, -24));
$siste_ts = !empty($rader) ? (int)end($rader)['ts'] : null;

// B4: Temperaturkorrelasjon – forbruk vs. utetemperatur (strom_dogn)
$korr_stmt = $strom_pdo->query(
    'SELECT kwh, utetemp FROM strom_dogn WHERE utetemp IS NOT NULL AND kwh > 0 ORDER BY dato'
);
$korr_points = [];
foreach ($korr_stmt->fetchAll() as $r) {
    $korr_points[] = ['x' => round((float)$r['utetemp'], 1), 'y' => round((float)$r['kwh'] / 1000, 2)];
}
$r_kvadrat = null;
$reg_linje = [];
$korr_stigning = null;
if (count($korr_points) >= 3) {
    $n = count($korr_points);
    $sx = $sy = $sxy = $sx2 = 0;
    foreach ($korr_points as $p) { $sx += $p['x']; $sy += $p['y']; $sxy += $p['x']*$p['y']; $sx2 += $p['x']**2; }
    $denom = $n * $sx2 - $sx ** 2;
    if (abs($denom) > 1e-9) {
        $korr_stigning  = ($n * $sxy - $sx * $sy) / $denom;
        $skjaering = ($sy - $korr_stigning * $sx) / $n;
        $y_snitt = $sy / $n;
        $ss_tot = $ss_res = 0;
        foreach ($korr_points as $p) { $ss_tot += ($p['y'] - $y_snitt)**2; $ss_res += ($p['y'] - ($korr_stigning*$p['x']+$skjaering))**2; }
        $r_kvadrat = $ss_tot > 0 ? round(1 - $ss_res / $ss_tot, 2) : null;
        $min_t = min(array_column($korr_points, 'x'));
        $max_t = max(array_column($korr_points, 'x'));
        $reg_linje = [['x'=>$min_t,'y'=>round($korr_stigning*$min_t+$skjaering,2)],['x'=>$max_t,'y'=>round($korr_stigning*$max_t+$skjaering,2)]];
    }
}
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta http-equiv="refresh" content="1800">
<title>Vær – lak.kvisle.no</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<script src="/strom/static/chart.min.js"></script>
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;
  --bg:#ffffff;--red:#b5262e;--green:#16a34a;--blue:#1a4f8a;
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
.kort-rad{display:grid;grid-template-columns:repeat(3,1fr);gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:40px}
.kort{background:var(--bg);padding:24px 20px}
.kort-etikett{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:10px}
.kort-verdi{font-family:var(--serif);font-size:2.2rem;font-weight:700;line-height:1;letter-spacing:-.02em}
.kort-enhet{font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:4px;font-family:var(--sans)}
.kort-sub{font-size:.78rem;color:var(--ink-lt);margin-top:6px}
.chart-boks{border:1px solid var(--rule);padding:20px 20px 16px;margin-bottom:24px}
.chart-tittel{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:16px}
.chart-wrap{position:relative;height:200px}
.ingen-data{text-align:center;font-family:var(--serif);font-style:italic;color:var(--ink-lt);padding:60px 0}
footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.8rem;color:var(--ink-lt);font-weight:300}
@media(max-width:600px){
  .kort-rad{grid-template-columns:repeat(2,1fr)}
  .kort-verdi{font-size:1.6rem}
  main{padding:16px 12px 48px}
  .masthead{font-size:1.4rem}
  .masthead-logo{height:34px;width:34px}
  .header-top{padding:14px 14px 10px}
  .header-nav{padding:0 10px}
  .header-dateline{display:none}
  .chart-boks{padding:14px 12px 12px}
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
    <a href="/strom/kurs.php">Sikringer</a>
    <a href="/strom/status.php">Status</a>
    <a href="/strom/status.php#varsling">Varsling</a>
    <a href="/strom/om.php">Om</a>
    <?php if (er_strom_admin()): ?><a href="/strom/brukere.php">Brukere</a><?php endif; ?>
    <a href="/strom/vaer.php" class="aktiv">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>
  <div class="section-head">
    <span class="section-kicker">Vær</span>
    <div class="section-rule"></div>
    <?php if ($siste_ts): ?>
    <span style="font-size:.78rem;color:var(--ink-lt)">
      Data: open-meteo · <?= $siste_ts ? (new DateTimeImmutable('@'.$siste_ts))->setTimezone($tz)->format('d.m H:i') : '—' ?>
    </span>
    <?php endif; ?>
  </div>

  <?php if (empty($rader)): ?>
    <div class="ingen-data">Ingen værdata ennå – sett opp cron_temp.php</div>
  <?php else: ?>

  <div class="kort-rad">
    <div class="kort">
      <div class="kort-etikett">Nå ute</div>
      <?php if ($siste_temp !== null): ?>
      <div class="kort-verdi" style="color:<?= $siste_temp < 0 ? '#1a4f8a' : ($siste_temp > 20 ? '#b5262e' : '#111') ?>"><?= number_format($siste_temp, 1, ',', '') ?><span class="kort-enhet">°C</span></div>
      <?php else: ?><div class="kort-verdi" style="color:#ccc">—</div><?php endif; ?>
    </div>
    <?php if ($har_nedbor): ?>
    <div class="kort">
      <div class="kort-etikett">Nedbør siste 24t</div>
      <div class="kort-verdi"><?= number_format($nedbor_siste_24t, 1, ',', '') ?><span class="kort-enhet">mm</span></div>
    </div>
    <?php endif; ?>
    <?php if ($har_vind): ?>
    <div class="kort">
      <div class="kort-etikett">Vind nå</div>
      <div class="kort-verdi"><?= $siste_vind !== null ? number_format($siste_vind, 0, ',', '') : '—' ?><span class="kort-enhet">km/t</span></div>
    </div>
    <?php endif; ?>
  </div>

  <div class="chart-boks">
    <div class="chart-tittel">Temperatur siste 30 dager (°C)</div>
    <div class="chart-wrap"><canvas id="chartTemp"></canvas></div>
  </div>

  <?php if ($har_nedbor): ?>
  <div class="chart-boks">
    <div class="chart-tittel">Nedbør siste 30 dager (mm/time)</div>
    <div class="chart-wrap"><canvas id="chartNedbor"></canvas></div>
  </div>
  <?php endif; ?>

  <?php if ($har_vind): ?>
  <div class="chart-boks">
    <div class="chart-tittel">Vind siste 30 dager (km/t)</div>
    <div class="chart-wrap"><canvas id="chartVind"></canvas></div>
  </div>
  <?php endif; ?>

  <?php if (count($korr_points) >= 3): ?>
  <div class="chart-boks">
    <div class="chart-tittel">
      Forbruk vs. temperatur (daglig kWh)
      <?php if ($r_kvadrat !== null): ?>
        <span style="font-weight:400;color:var(--ink-lt);letter-spacing:0;text-transform:none">
          · R² = <?= number_format($r_kvadrat, 2, ',', '') ?>
          <?php if ($korr_stigning !== null): ?>
            · <?= $korr_stigning < 0 ? 'negativt sammenheng (mer forbruk ved kulde)' : 'positivt sammenheng' ?>
          <?php endif; ?>
        </span>
      <?php endif; ?>
    </div>
    <div class="chart-wrap" style="height:240px"><canvas id="chartKorr"></canvas></div>
    <p style="font-size:.72rem;color:var(--ink-lt);margin-top:8px;line-height:1.5">
      Hvert punkt er én dag. Stiplet linje er lineær regresjon.
      <?php if ($korr_stigning !== null && $r_kvadrat > 0.3): ?>
        Forbruket endres med ca. <?= number_format(abs($korr_stigning), 1, ',', '') ?> kWh per grad.
      <?php endif; ?>
    </p>
  </div>
  <?php endif; ?>

  <?php endif; ?>
</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / vær</span><span>Kilde: open-meteo.com</span></div></footer>

<script>
const baseOpts = {
  responsive: true, maintainAspectRatio: false,
  plugins: { legend: { display: false } },
  scales: {
    x: { grid: { display: false }, ticks: { font: { size: 10 }, maxTicksLimit: 12, maxRotation: 0 } },
    y: { grid: { color: '#ebebeb' }, ticks: { font: { size: 10 } } }
  }
};
<?php if (!empty($temp_data)): ?>
new Chart(document.getElementById('chartTemp'), {
  type: 'line',
  data: {
    labels: <?= json_encode($labels) ?>,
    datasets: [{
      data: <?= json_encode($temp_data) ?>,
      borderColor: '#b5262e', backgroundColor: 'rgba(181,38,46,.06)',
      borderWidth: 1.5, pointRadius: 0, fill: true, spanGaps: false
    }]
  },
  options: { ...baseOpts, scales: { ...baseOpts.scales,
    y: { ...baseOpts.scales.y,
      ticks: { font: { size: 10 }, callback: v => v + '°' } } } }
});
<?php endif; ?>
<?php if ($har_nedbor): ?>
new Chart(document.getElementById('chartNedbor'), {
  type: 'bar',
  data: {
    labels: <?= json_encode($labels) ?>,
    datasets: [{
      data: <?= json_encode($nedbor_data) ?>,
      backgroundColor: '#1a4f8a', borderRadius: 1
    }]
  },
  options: { ...baseOpts, scales: { ...baseOpts.scales,
    y: { ...baseOpts.scales.y, beginAtZero: true,
         ticks: { font: { size: 10 }, callback: v => v + ' mm' } } } }
});
<?php endif; ?>
<?php if ($har_vind): ?>
new Chart(document.getElementById('chartVind'), {
  type: 'line',
  data: {
    labels: <?= json_encode($labels) ?>,
    datasets: [{
      data: <?= json_encode($vind_data) ?>,
      borderColor: '#6b7280', backgroundColor: 'rgba(107,114,128,.06)',
      borderWidth: 1.5, pointRadius: 0, fill: true, spanGaps: false
    }]
  },
  options: { ...baseOpts, scales: { ...baseOpts.scales,
    y: { ...baseOpts.scales.y, beginAtZero: true,
         ticks: { font: { size: 10 }, callback: v => v + ' km/t' } } } }
});
<?php endif; ?>
<?php if (count($korr_points) >= 3): ?>
new Chart(document.getElementById('chartKorr'), {
  type: 'scatter',
  data: {
    datasets: [
      { label: 'Dager', data: <?= json_encode($korr_points) ?>,
        backgroundColor: 'rgba(26,79,138,.55)', pointRadius: 5, pointHoverRadius: 7 },
      <?php if (!empty($reg_linje)): ?>
      { label: 'Trend', type: 'line', data: <?= json_encode($reg_linje) ?>,
        borderColor: '#b5262e', borderWidth: 1.5, borderDash: [5,3],
        pointRadius: 0, fill: false }
      <?php endif; ?>
    ]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: false },
      tooltip: { callbacks: { label: ctx => ctx.parsed.x + '°C  –  ' + ctx.parsed.y + ' kWh' } } },
    scales: {
      x: { title: { display: true, text: 'Temperatur (°C)', font: { size: 10 } },
           grid: { display: false }, ticks: { font: { size: 10 }, callback: v => v + '°' } },
      y: { title: { display: true, text: 'kWh/dag', font: { size: 10 } },
           grid: { color: '#ebebeb' }, ticks: { font: { size: 10 } }, beginAtZero: true }
    }
  }
});
<?php endif; ?>
</script>
</body>
</html>
