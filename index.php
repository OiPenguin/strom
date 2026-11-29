<?php
require_once __DIR__ . '/includes/db.php';
session_start_sikker();
krev_innlogging();

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);

// Siste råmåling
$siste = $strom_pdo->query(
    'SELECT watt, kwh_i_dag, ts FROM strom_raa ORDER BY ts DESC LIMIT 1'
)->fetch();

// Siste ingest-tidspunkt
$sist_tid = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'siste_ingest_tid'"
)->fetchColumn();

// Timeverdier siste 24 timer
$fra_24t = $naa->getTimestamp() - 86400;
$stmt = $strom_pdo->prepare(
    'SELECT ts, kwh, watt_snitt FROM strom_time WHERE ts >= ? ORDER BY ts'
);
$stmt->execute([$fra_24t]);
$timer_24t = $stmt->fetchAll();

// Siste 30 dager (inkl. utetemperatur for sekundær-akse)
$dogn_30 = array_reverse($strom_pdo->query(
    'SELECT dato, kwh, utetemp FROM strom_dogn ORDER BY dato DESC LIMIT 30'
)->fetchAll());

// Chart-data
$timer_labels = $timer_kwh = $timer_watt = [];
foreach ($timer_24t as $t) {
    $dt = (new DateTimeImmutable('@' . $t['ts']))->setTimezone($tz);
    $timer_labels[] = $dt->format('H:i');
    $timer_kwh[]    = round((float)$t['kwh'] / 1000, 3);
    $timer_watt[]   = (int)$t['watt_snitt'];
}

$dogn_labels = $dogn_kwh = $dogn_temp = [];
$har_temp = false;
foreach ($dogn_30 as $d) {
    [$y, $m, $dag] = explode('-', $d['dato']);
    $dogn_labels[] = "$dag.$m";
    $dogn_kwh[]    = round((float)$d['kwh'] / 1000, 2);
    $t = $d['utetemp'] !== null ? round((float)$d['utetemp'], 1) : null;
    $dogn_temp[]   = $t;
    if ($t !== null) $har_temp = true;
}

// Nøkkeltall
$watt_naa  = $siste ? (int)$siste['watt'] : null;
$kwh_i_dag = $siste ? round((float)$siste['kwh_i_dag'], 2) : null;
$sist_sek  = $siste ? (int)(time() - $siste['ts'] / 1000) : null;
$fersk     = $sist_sek !== null && $sist_sek < 30;

$kwh_siste_24t = array_sum($timer_kwh);
$kwh_30d_snitt = !empty($dogn_kwh) ? round(array_sum($dogn_kwh) / count($dogn_kwh), 1) : null;

$nettleie_per_kwh = defined('NETTLEIE_ENERGILEDD') ? NETTLEIE_ENERGILEDD : 0.46;
$dagskostnad = $kwh_i_dag !== null ? round($kwh_i_dag * $nettleie_per_kwh, 2) : null;

// Spotpris for inneværende time (fra strom_pris, om cron_pris har kjørt)
$time_ts = (int)floor(time() / 3600) * 3600;
$pris_rad = $strom_pdo->prepare('SELECT kr, nivaa FROM strom_pris WHERE ts = ?');
$pris_rad->execute([$time_ts]);
$spotpris = $pris_rad->fetch() ?: null;

// Strømstøtte: staten dekker 90% av det over terskel (konfigurerbart i config.php)
$stotte_terskel  = defined('STROMSTOTTE_TERSKEL') ? STROMSTOTTE_TERSKEL : 0.73;
$stotte_per_kwh  = $spotpris ? max(0, ($spotpris['kr'] - $stotte_terskel) * 0.90) : 0;
$netto_spot      = $spotpris ? $spotpris['kr'] - $stotte_per_kwh : null;
$total_kr_kwh    = $netto_spot !== null ? round($netto_spot + $nettleie_per_kwh, 4) : null;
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
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta http-equiv="refresh" content="30">
<title>Strøm – lak.kvisle.no</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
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
html{font-size:16px}
body{font-family:var(--sans);background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column}
.top-bar{height:3px;background:var(--topbar)}
header{background:var(--header-bg);border-bottom:none}
.header-top{max-width:var(--max);margin:0 auto;padding:22px 24px 16px;display:flex;align-items:center;justify-content:space-between;gap:16px}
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

/* Puls-indikator */
.puls{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--green);margin-right:5px;vertical-align:middle}
.puls.gammel{background:#ccc}

/* Grafer */
.chart-grid{display:grid;grid-template-columns:1fr 1fr;gap:24px;margin-bottom:40px}
.chart-boks{border:1px solid var(--rule);padding:20px 20px 16px}
.chart-tittel{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:16px}
.chart-wrap{position:relative;height:220px}

/* Ingen data */
.ingen-data{text-align:center;font-family:var(--serif);font-style:italic;color:var(--ink-lt);padding:60px 0}

footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}

@media(max-width:800px){
  .kort-rad{grid-template-columns:repeat(2,1fr)}
  .chart-grid{grid-template-columns:1fr}
}
@media(max-width:520px){
  .kort-rad{grid-template-columns:1fr 1fr}
  .kort-verdi{font-size:1.6rem}
  main{padding:20px 16px 60px}
  .masthead{font-size:1.5rem}
  .header-dateline{display:none}
}
</style>
</head>
<body>
<div class="top-bar"></div>
<header>
  <div class="header-top">
    <a class="masthead" href="/strom/">lak.kvisle.no</a>
    <div>
      <a href="/" class="portal-lenke">← Portal</a>
      <div class="header-dateline"><?=date('l')?><br><?=date('j. F Y')?></div>
    </div>
  </div>
  <nav class="header-nav">
    <a href="/strom/" class="aktiv">Strøm</a>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/kurs.php">Sikringer</a>
    <a href="/strom/status.php">Status</a>
    <a href="/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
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

  <div class="kort-rad">
    <div class="kort">
      <div class="kort-etikett">Nå</div>
      <?php if ($watt_naa !== null): ?>
      <div class="kort-verdi <?=$watt_klasse?>"><?=number_format($watt_naa, 0, ',', '&nbsp;')?><span class="kort-enhet">W</span></div>
      <?php if ($kostnad_per_time !== null): ?>
      <div class="kort-sub"><?=number_format($kostnad_per_time, 2, ',', '&nbsp;')?> kr/t · <?=number_format($total_kr_kwh, 2, ',', '')?> kr/kWh</div>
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
      <div class="kort-sub">≈ <?=number_format($dagskostnad_total, 2, ',', '&nbsp;')?> kr (spot+nett)</div>
      <?php elseif ($dagskostnad !== null): ?>
      <div class="kort-sub">≈ <?=number_format($dagskostnad, 2, ',', '&nbsp;')?> kr nettleie</div>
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

  <div class="chart-grid">
    <div class="chart-boks">
      <div class="chart-tittel">Forbruk per time – siste 24 timer (kWh)</div>
      <?php if (!empty($timer_kwh)): ?>
      <div class="chart-wrap"><canvas id="chart24t"></canvas></div>
      <?php else: ?>
      <div class="ingen-data">Ingen timedata ennå</div>
      <?php endif; ?>
    </div>
    <div class="chart-boks">
      <div class="chart-tittel">Forbruk per dag – siste 30 dager (kWh<?= $har_temp ? ' · °C' : '' ?>)</div>
      <?php if (!empty($dogn_kwh)): ?>
      <div class="chart-wrap"><canvas id="chart30d"></canvas></div>
      <?php else: ?>
      <div class="ingen-data">Ingen dagsdata ennå</div>
      <?php endif; ?>
    </div>
  </div>

</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / strøm</span><span>Oppdateres hvert 30. sek</span></div></footer>

<script>
const opts = {
  responsive: true,
  maintainAspectRatio: false,
  plugins: { legend: { display: false } },
  scales: {
    x: { grid: { display: false }, ticks: { font: { size: 10 }, maxRotation: 0 } },
    y: { grid: { color: '#ebebeb' }, ticks: { font: { size: 10 } }, beginAtZero: true }
  }
};
<?php if (!empty($timer_kwh)): ?>
new Chart(document.getElementById('chart24t'), {
  type: 'bar',
  data: {
    labels: <?=json_encode($timer_labels)?>,
    datasets: [{ data: <?=json_encode($timer_kwh)?>, backgroundColor: '#1a2e1a', borderRadius: 2 }]
  },
  options: opts
});
<?php endif; ?>
<?php if (!empty($dogn_kwh)): ?>
new Chart(document.getElementById('chart30d'), {
  type: 'bar',
  data: {
    labels: <?=json_encode($dogn_labels)?>,
    datasets: [
      { type:'bar',  data: <?=json_encode($dogn_kwh)?>, backgroundColor:'#111111', borderRadius:2, yAxisID:'y', order:2 },
      <?php if ($har_temp): ?>
      { type:'line', data: <?=json_encode($dogn_temp)?>, borderColor:'#b5262e', backgroundColor:'transparent',
        borderWidth:1.5, pointRadius:2, pointBackgroundColor:'#b5262e',
        yAxisID:'y2', order:1, spanGaps:false }
      <?php endif; ?>
    ]
  },
  options: {
    responsive: true, maintainAspectRatio: false,
    plugins: { legend: { display: false } },
    scales: {
      x:  { grid: { display: false }, ticks: { font: { size: 10 }, maxRotation: 0 } },
      y:  { grid: { color: '#ebebeb' }, ticks: { font: { size: 10 } }, beginAtZero: true, position:'left' },
      <?php if ($har_temp): ?>
      y2: { position:'right', grid: { drawOnChartArea: false },
            ticks: { font: { size: 9 }, color:'#b5262e',
                     callback: v => v + '°' } }
      <?php endif; ?>
    }
  }
});
<?php endif; ?>
</script>
</body>
</html>
