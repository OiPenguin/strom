<?php
require_once __DIR__ . '/includes/db.php';
session_start_sikker();
krev_innlogging();

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);

// Siste råmåling (ts er i millisekunder)
$siste = $strom_pdo->query(
    'SELECT ts, watt, i1, i3, u1, u2, u3 FROM strom_raa ORDER BY ts DESC LIMIT 1'
)->fetch();

$ts_sek   = $siste ? (int)($siste['ts'] / 1000) : null;
$alder    = $ts_sek ? (time() - $ts_sek) : null;
$fersk    = $alder !== null && $alder < 30;

$i1    = $siste && $siste['i1'] !== null  ? (float)$siste['i1']  : null;
$i3    = $siste && $siste['i3'] !== null  ? (float)$siste['i3']  : null;
$u1    = $siste && $siste['u1'] !== null  ? (float)$siste['u1']  : 230.0;
$u3    = $siste && $siste['u3'] !== null  ? (float)$siste['u3']  : 230.0;
$watt  = $siste ? (int)$siste['watt'] : null;

// Maks ampere per fase (fra config eller standard 25 A)
$maks_a = defined('FUSE_AMP_PER_FASE') ? FUSE_AMP_PER_FASE : 25;

// Siste 60 minutter fra strom_minutt (for testgraf)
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

// Kurskonfig: les fra strom_kurs i SQLite om data finnes, ellers PHP-config
$kurs_fra_db = false;
try {
    $kurs_rader = $strom_pdo->query(
        'SELECT nr, navn, sikring, fasemonster, merknad, test_ikke FROM strom_kurs ORDER BY nr'
    )->fetchAll();
    if (!empty($kurs_rader)) {
        $kurs_fra_db = true;
        $kurser = array_map(fn($r) => [
            'navn'  => $r['navn'],
            'fase'  => match($r['fasemonster']) {
                'I1'     => 1,
                'I3'     => 3,
                'I1+I3'  => 0,
                default  => 0,
            },
            'A'     => (int)preg_replace('/\D/', '', $r['sikring']) ?: 16,
            'info'  => $r['merknad'] ?? '',
            'aktiv' => !$r['test_ikke'],
            'sikring_tekst' => $r['sikring'],
        ], $kurs_rader);
    } else {
        $kurser = require __DIR__ . '/includes/kurs_config.php';
    }
} catch (\Throwable) {
    $kurser = require __DIR__ . '/includes/kurs_config.php';
}

$etter_fase = [1 => [], 2 => [], 3 => [], 0 => []]; // 0 = trefase/ukjent
foreach ($kurser as $k) {
    if (!($k['aktiv'] ?? true)) continue;
    $f = $k['fase'] ?? 0;
    $etter_fase[$f][] = $k;
}

function fase_farge(float $a, float $maks): string {
    $pst = $a / $maks;
    if ($pst >= 0.80) return '#b5262e';
    if ($pst >= 0.60) return '#7a4f00';
    return '#2a6b3a';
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
<meta http-equiv="refresh" content="15">
<title>Sikringer – lak.kvisle.no</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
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
html{font-size:16px}
body{font-family:var(--sans);background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column}
.top-bar{height:3px;background:var(--topbar)}
header{background:var(--header-bg);border-bottom:none}
.header-top{max-width:var(--max);margin:0 auto;padding:22px 24px 16px;display:flex;align-items:center;justify-content:space-between;gap:16px}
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
.seksjon{margin-bottom:40px}

/* Fase-blokker */
.fase-rad{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:1px;background:var(--rule);border:1px solid var(--rule);margin-bottom:40px}
.fase-boks{background:var(--bg);padding:20px 20px 16px}
.fase-label{font-size:.72rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:10px}
.fase-ampere{font-family:var(--serif);font-size:2rem;font-weight:700;line-height:1;letter-spacing:-.02em}
.fase-enhet{font-size:.8rem;font-weight:400;color:var(--ink-mid);margin-left:3px;font-family:var(--sans)}
.fase-watt{font-size:.78rem;color:var(--ink-lt);margin-top:5px}
.fase-bar-wrap{margin-top:12px;height:6px;background:#ebebeb;border-radius:3px;overflow:hidden}
.fase-bar{height:6px;border-radius:3px;transition:width .4s}
.fase-na{color:var(--ink-lt);font-size:.85rem;padding-top:8px}

/* Totalt */
.totalt-boks{border:1px solid var(--rule);padding:16px 20px;margin-bottom:30px;display:flex;align-items:center;gap:24px}
.totalt-watt{font-family:var(--serif);font-size:2rem;font-weight:700}
.totalt-meta{font-size:.78rem;color:var(--ink-lt);line-height:1.8}
.puls{display:inline-block;width:7px;height:7px;border-radius:50%;background:var(--green);margin-right:5px;vertical-align:middle}
.puls.gammel{background:#ccc}

/* Kurstabell */
.kurs-seksjon{margin-bottom:28px}
.kurs-fase-tittel{font-size:.72rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:8px;padding-bottom:4px;border-bottom:1px solid var(--rule)}
.kurs-tab{width:100%;border-collapse:collapse;font-size:.85rem}
.kurs-tab td{padding:9px 12px;border-bottom:1px solid var(--rule-lt);vertical-align:top}
.kurs-tab tr:last-child td{border:none}
.kurs-tab td:nth-child(2){color:var(--ink-lt);font-size:.78rem;white-space:nowrap}
.kurs-tab td:nth-child(3){text-align:right;font-size:.78rem;color:var(--ink-lt);white-space:nowrap}
.kurs-info{font-size:.75rem;color:var(--ink-lt);display:block;margin-top:2px}
.sikring{font-weight:500;font-family:monospace;font-size:.8rem}

/* Graf */
.chart-boks{border:1px solid var(--rule);padding:20px 20px 16px;margin-bottom:36px}
.chart-tittel{font-size:.78rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:16px}
.chart-wrap{position:relative;height:160px}

.ingen-data{font-family:var(--serif);font-style:italic;color:var(--ink-lt);padding:30px 0}
footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}
@media(max-width:600px){main{padding:20px 16px 60px}.fase-ampere{font-size:1.5rem}}
</style>
</head>
<body>
<div class="top-bar"></div>
<header>
  <div class="header-top">
    <a class="masthead" href="/strom/">lak.kvisle.no</a>
    <div>
      <a href="/" class="portal-lenke">← Portal</a>
      <div class="header-dateline"><?=$naa->format('l')?><br><?=$naa->format('j. F Y')?></div>
    </div>
  </div>
  <nav class="header-nav">
    <a href="/strom/">Strøm</a>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/kurs.php" class="aktiv">Sikringer</a>
    <a href="/strom/status.php">Status</a>
    <a href="/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>

  <!-- ── Totalt nå ─────────────────────────────────────────────────── -->
  <div class="section-head">
    <span class="section-kicker">Sikringer</span>
    <div class="section-rule"></div>
    <?php if ($ts_sek): ?>
    <span style="font-size:.72rem;color:var(--ink-lt)">
      <span class="puls <?= $fersk ? '' : 'gammel' ?>"></span><?= alder_kort($alder) ?>
    </span>
    <?php endif; ?>
  </div>

  <?php if (!$siste): ?>
  <div class="ingen-data">Ingen måledata ennå – sett opp cron_export.php</div>
  <?php else: ?>

  <div class="totalt-boks">
    <div>
      <div style="font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:6px">Totalt nå</div>
      <div class="totalt-watt"><?= number_format($watt, 0, ',', '&nbsp;') ?><span style="font-size:.9rem;font-weight:400;color:var(--ink-mid);margin-left:4px;font-family:var(--sans)">W</span></div>
    </div>
    <div class="totalt-meta">
      Sist oppdatert: <?= $ts_sek ? (new DateTimeImmutable('@'.$ts_sek))->setTimezone($tz)->format('H:i:s') : '—' ?><br>
      Fasemåling: L1 og L3 fra AMS-grensesnitt · L2 ikke tilgjengelig<br>
      Maks per fase: <?= $maks_a ?> A · Oppdateres hvert 15 sek
    </div>
  </div>

  <!-- ── Fasemåling ────────────────────────────────────────────────── -->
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

  <!-- ── Graf siste time ───────────────────────────────────────────── -->
  <?php if (!empty($graf_watt)): ?>
  <div class="chart-boks">
    <div class="chart-tittel">Effekt siste time (W) — nyttig under kursmåling</div>
    <div class="chart-wrap"><canvas id="chartKurs"></canvas></div>
  </div>
  <?php endif; ?>

  <?php endif; // $siste ?>

  <!-- ── Kursoversikt ──────────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Kursregister</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)"><?= $kurs_fra_db ? 'Fra strom_kurs (MariaDB → SQLite)' : 'Fra kurs_config.php – oppdater via Claude Code' ?></span>
    </div>

    <?php
    $fase_navn = [1 => 'Fase 1 (L1)', 2 => 'Fase 2 (L2)', 3 => 'Fase 3 (L3)', 0 => 'Trefase / ukjent fase'];
    foreach ([1, 2, 3, 0] as $f):
        if (empty($etter_fase[$f])) continue;
    ?>
    <div class="kurs-seksjon">
      <div class="kurs-fase-tittel"><?= $fase_navn[$f] ?></div>
      <table class="kurs-tab">
        <tbody>
        <?php foreach ($etter_fase[$f] as $k): ?>
        <tr>
          <td>
            <?= htmlspecialchars($k['navn']) ?>
            <?php if (!empty($k['info'])): ?><span class="kurs-info"><?= htmlspecialchars($k['info']) ?></span><?php endif; ?>
          </td>
          <td><?php if ($f > 0): ?>L<?= $f ?><?php else: ?>3∅<?php endif; ?></td>
          <td><span class="sikring"><?= htmlspecialchars($k['sikring_tekst'] ?? 'B'.(int)$k['A']) ?></span></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <?php endforeach; ?>
  </div>

  <div style="font-size:.78rem;color:var(--ink-lt);border-top:1px solid var(--rule-lt);padding-top:16px;line-height:1.7">
    <strong>Slik tester du en kurs:</strong>
    Slå av sikringen eller koble fra lasten. Observer hvilken fase (L1 eller L3) som faller i strøm –
    og med hvor mye. Differansen i ampere gir deg kursens belastning.
    Effekten er ca. ampere × 230 V. Grafen over viser de siste 60 minuttene minutt for minutt.
  </div>

</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / sikringer</span><span>Oppdateres hvert 15 sek</span></div></footer>

<?php if (!empty($graf_watt)): ?>
<script>
new Chart(document.getElementById('chartKurs'), {
  type: 'line',
  data: {
    labels: <?= json_encode($graf_labels) ?>,
    datasets: [{
      data: <?= json_encode($graf_watt) ?>,
      borderColor: '#111111', backgroundColor: 'rgba(17,17,17,.05)',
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
</body>
</html>
