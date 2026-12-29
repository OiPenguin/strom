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

$is_sqlite  = $strom_pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
$sqlite_sti = __DIR__ . '/data/strom.sqlite';
$export_sek = is_file($sqlite_sti) ? (time() - filemtime($sqlite_sti)) : null;

// ── Pipeline-helse ─────────────────────────────────────────────────────────────
$ingest_tid = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'siste_ingest_tid'"
)->fetchColumn();
$ingest_sek = $ingest_tid ? (int)(time() - strtotime($ingest_tid)) : null;

// ── Rå-data-statistikk ─────────────────────────────────────────────────────────
$raa_rad = $strom_pdo->query(
    'SELECT COUNT(*) ant, MAX(ts) sist_ms FROM strom_raa'
)->fetch();
$raa_ant   = (int)$raa_rad['ant'];
$raa_sist  = $raa_rad['sist_ms'] ? (int)($raa_rad['sist_ms'] / 1000) : null;

$dag_start_ts = (int)(new DateTimeImmutable('today', $tz))->getTimestamp();
$stmt_timer = $strom_pdo->prepare(
    'SELECT COUNT(DISTINCT ' . ($is_sqlite ? 'ts/3600' : 'FLOOR(ts/3600)') . ') FROM strom_minutt WHERE ts >= ?'
);
$stmt_timer->execute([$dag_start_ts]);
$timer_i_dag = (int)$stmt_timer->fetchColumn();

// ── Priser ─────────────────────────────────────────────────────────────────────
$imorgen_start = (int)(new DateTimeImmutable('tomorrow', $tz))->getTimestamp();
$stmt_pris = $strom_pdo->prepare('SELECT COUNT(*) FROM strom_pris WHERE ts >= ? AND ts < ?');
$stmt_pris->execute([$dag_start_ts, $imorgen_start]);
$pris_i_dag_ant = (int)$stmt_pris->fetchColumn();
$pris_imorgen_ant = (int)$strom_pdo->query(
    "SELECT COUNT(*) FROM strom_pris WHERE ts >= $imorgen_start"
)->fetchColumn();

$pris_sist_ts = $strom_pdo->query('SELECT MAX(ts) FROM strom_pris')->fetchColumn();

// ── Temperatur ─────────────────────────────────────────────────────────────────
$temp_stmt = $strom_pdo->prepare('SELECT ts, temp FROM strom_temp WHERE ts <= ? ORDER BY ts DESC LIMIT 1');
$temp_stmt->execute([time()]);
$temp_rad = $temp_stmt->fetch();

// ── Tabellstørrelser (bare MariaDB – information_schema finnes ikke i SQLite) ─
$tabeller = $is_sqlite ? [] : $strom_pdo->query(
    "SELECT table_name, table_rows, data_length + index_length bytes
     FROM information_schema.tables
     WHERE table_schema = DATABASE()
       AND table_name LIKE 'strom_%'
     ORDER BY table_name"
)->fetchAll();

// ── Hjelpere ───────────────────────────────────────────────────────────────────
function alder_tekst(?int $sek): string {
    if ($sek === null) return 'aldri';
    if ($sek < 0) return 'fremtidsdata';
    if ($sek < 60)   return $sek . ' sek siden';
    if ($sek < 3600) return (int)($sek / 60) . ' min siden';
    if ($sek < 86400) {
        $t = (int)($sek / 3600);
        $m = (int)(($sek % 3600) / 60);
        return $t . ' t' . ($m > 0 ? ' ' . $m . ' min' : '') . ' siden';
    }
    $d = (int)($sek / 86400);
    $t = (int)(($sek % 86400) / 3600);
    return $d . ' d' . ($t > 0 ? ' ' . $t . ' t' : '') . ' siden';
}

function status_klass(bool $ok, bool $warn = false): string {
    if ($ok)   return 'ok';
    if ($warn) return 'warn';
    return 'feil';
}

$ingest_ok   = $ingest_sek !== null && $ingest_sek < 900;   // ok < 15 min
$ingest_warn = $ingest_sek !== null && $ingest_sek < 3600;  // warn < 1 t

$cron_scriptsti = '/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom/scripts';

$sist_varslet_rad = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'sist_varslet_gap'"
)->fetchColumn();
$sjekk_varslet_sek = $sist_varslet_rad ? (int)(time() - strtotime($sist_varslet_rad)) : null;

$sist_sjekk_rad = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'sist_sjekk_kjort'"
)->fetchColumn();
$sjekk_kjort_sek = $sist_sjekk_rad ? (int)(time() - strtotime($sist_sjekk_rad)) : null;

// ── Nettleie-cache ─────────────────────────────────────────────────────────
$nl_cache_sti = __DIR__ . '/data/nettleie_cache.json';
$nl_cache = is_file($nl_cache_sti)
    ? (json_decode(file_get_contents($nl_cache_sti), true) ?? null)
    : null;
$nl_sek = ($nl_cache && isset($nl_cache['ts']))
    ? (int)(time() - $nl_cache['ts'])
    : null;

// ── Varsling-pause (POST-handler) ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['varsling_handling'])) {
    if (($_POST['_csrf'] ?? '') !== ($_SESSION['varsling_csrf'] ?? '')) {
        http_response_code(403); exit('Ugyldig forespørsel');
    }
    $h = $_POST['varsling_handling'];
    $global_pauser  = ['pause_1t'=>1,'pause_2t'=>2,'pause_4t'=>4,'pause_8t'=>8,'pause_24t'=>24];
    $avvik_pauser   = ['avvik_pause_1t'=>1,'avvik_pause_4t'=>4,'avvik_pause_8t'=>8];
    if (isset($global_pauser[$h])) {
        $til = date('Y-m-d H:i:s', time() + $global_pauser[$h] * 3600);
        $strom_pdo->prepare(
            "INSERT INTO strom_status (nokkel, verdi) VALUES ('varsling_pause_til', ?)
             ON DUPLICATE KEY UPDATE verdi=?"
        )->execute([$til, $til]);
    } elseif ($h === 'aktiver') {
        $strom_pdo->prepare(
            "INSERT INTO strom_status (nokkel, verdi) VALUES ('varsling_pause_til', '2000-01-01 00:00:00')
             ON DUPLICATE KEY UPDATE verdi='2000-01-01 00:00:00'"
        )->execute();
    } elseif (isset($avvik_pauser[$h])) {
        $til = date('Y-m-d H:i:s', time() + $avvik_pauser[$h] * 3600);
        $strom_pdo->prepare(
            "INSERT INTO strom_status (nokkel, verdi) VALUES ('varsling_avvik_pause_til', ?)
             ON DUPLICATE KEY UPDATE verdi=?"
        )->execute([$til, $til]);
    } elseif ($h === 'avvik_aktiver') {
        $strom_pdo->prepare(
            "INSERT INTO strom_status (nokkel, verdi) VALUES ('varsling_avvik_pause_til', '2000-01-01 00:00:00')
             ON DUPLICATE KEY UPDATE verdi='2000-01-01 00:00:00'"
        )->execute();
    }
    header('Location: /strom/status.php');
    exit;
}
// CSRF-token for varsling-skjemaet
if (empty($_SESSION['varsling_csrf'])) {
    $_SESSION['varsling_csrf'] = bin2hex(random_bytes(16));
}

// ── Varsling-status ─────────────────────────────────────────────────────────
$pause_til_rad = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'varsling_pause_til'"
)->fetchColumn();
$varsling_pauset     = $pause_til_rad && strtotime($pause_til_rad) > time();
$varsling_pause_sek  = $varsling_pauset ? (int)(strtotime($pause_til_rad) - time()) : null;

$avvik_pause_rad = $strom_pdo->query(
    "SELECT verdi FROM strom_status WHERE nokkel = 'varsling_avvik_pause_til'"
)->fetchColumn();
$avvik_pauset    = $avvik_pause_rad && strtotime($avvik_pause_rad) > time();
$avvik_pause_sek = $avvik_pauset ? (int)(strtotime($avvik_pause_rad) - time()) : null;
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<meta http-equiv="refresh" content="60">
<title>Strøm – status</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#ebebeb;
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
.header-nav{max-width:var(--max);margin:0 auto;padding:0 24px;background:var(--header-bg);border-top:1px solid var(--header-rule);display:flex;overflow-x:auto}
.header-nav a{font-size:.8rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--header-ink-lt);text-decoration:none;padding:9px 16px 8px;border-bottom:2px solid transparent;white-space:nowrap;transition:color .15s,border-color .15s}
.header-nav a:hover,.header-nav a.aktiv{color:var(--header-ink);border-color:var(--topbar)}
.header-nav a.logout{margin-left:auto;color:var(--header-ink-lt)}
.portal-lenke{font-size:.72rem;color:var(--header-ink-lt);text-decoration:none;display:block;text-align:right;letter-spacing:.02em}
.header-dateline{font-size:.8rem;color:var(--header-ink-lt);letter-spacing:.06em;text-transform:uppercase;text-align:right;line-height:1.6}
.portal-lenke:hover{color:var(--header-ink)}
main{flex:1;max-width:var(--max);margin:0 auto;width:100%;padding:36px 24px 80px}
.section-head{display:flex;align-items:center;gap:12px;margin-bottom:20px}
.section-kicker{font-size:.68rem;font-weight:500;letter-spacing:.14em;text-transform:uppercase;color:var(--accent);white-space:nowrap}
.section-rule{flex:1;height:1px;background:var(--rule)}
.seksjon{margin-bottom:40px}

/* Status-rader */
.status-rad{display:grid;grid-template-columns:220px 1fr auto;gap:0;border:1px solid var(--rule);border-bottom:none}
.status-rad:last-child{border-bottom:1px solid var(--rule)}
.status-rad > *{padding:11px 16px;border-bottom:1px solid var(--rule-lt);font-size:.85rem}
.status-rad > *:first-child{font-weight:500;color:var(--ink-mid);border-right:1px solid var(--rule-lt)}
.status-rad > *:last-child{text-align:right;min-width:80px}
.ok  {color:var(--green)}
.warn{color:var(--amber)}
.feil{color:var(--red);font-weight:500}

/* Tabellrad */
.db-tab{width:100%;border-collapse:collapse;font-size:.82rem}
.db-tab th{text-align:left;font-weight:500;color:var(--ink-lt);font-size:.68rem;letter-spacing:.08em;text-transform:uppercase;padding:8px 12px;border-bottom:2px solid var(--ink)}
.db-tab td{padding:8px 12px;border-bottom:1px solid var(--rule-lt)}
.db-tab tr:last-child td{border:none}
.db-tab td:nth-child(2),.db-tab td:nth-child(3){text-align:right;font-variant-numeric:tabular-nums}

/* Cron-instruksjoner */
.cron-tab{width:100%;border-collapse:collapse;font-size:.82rem;margin-top:12px}
.cron-tab th{text-align:left;font-weight:500;color:var(--ink-lt);font-size:.68rem;letter-spacing:.08em;text-transform:uppercase;padding:8px 12px;border-bottom:2px solid var(--ink)}
.cron-tab td{padding:10px 12px;border-bottom:1px solid var(--rule-lt);vertical-align:top}
.cron-tab tr:last-child td{border:none}
code{font-size:.78rem;background:#f0f0f0;padding:2px 6px;border-radius:2px;font-family:monospace}
pre{font-size:.78rem;background:#f0f0f0;padding:10px 14px;border-radius:2px;overflow-x:auto;white-space:pre-wrap;word-break:break-all}

footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}
@media(max-width:700px){
  .status-rad{grid-template-columns:1fr}
  .status-rad>*:last-child{text-align:left}
  .cron-tab th:nth-child(3),.cron-tab td:nth-child(3){display:none}
  main{padding:16px 12px 48px}
  .masthead{font-size:1.4rem}
  .masthead-logo{height:34px;width:34px}
  .header-top{padding:14px 14px 10px}
  .header-nav{padding:0 10px}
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
    <a href="/strom/status.php" class="aktiv">Status</a>
    <a href="/strom/status.php#varsling">Varsling</a>
    <a href="/strom/om.php">Om</a>
    <?php if (er_strom_admin()): ?><a href="/strom/brukere.php">Brukere</a><?php endif; ?>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>

  <!-- ── Pipeline ─────────────────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Pipeline</span>
      <div class="section-rule"></div>
    </div>
    <div>
      <div class="status-rad">
        <div>Siste ingest</div>
        <div><?php
          if ($ingest_tid) {
              $dt = (new DateTimeImmutable($ingest_tid))->setTimezone($tz);
              echo htmlspecialchars($dt->format('d.m.Y H:i:s'));
          } else {
              echo '<span class="feil">Ingen data mottatt ennå</span>';
          }
        ?></div>
        <div class="<?= $ingest_ok ? 'ok' : ($ingest_warn ? 'warn' : 'feil') ?>">
          <?= alder_tekst($ingest_sek) ?>
        </div>
      </div>
      <div class="status-rad">
        <div>Råmålinger totalt</div>
        <div><?= number_format($raa_ant, 0, ',', '&nbsp;') ?> rader (strom_raa)</div>
        <div class="<?= $raa_ant > 0 ? 'ok' : 'feil' ?>"><?= $raa_ant > 0 ? 'OK' : 'TOM' ?></div>
      </div>
      <div class="status-rad">
        <div>Siste råmåling</div>
        <div><?php
          if ($raa_sist) {
              $dt = (new DateTimeImmutable('@' . $raa_sist))->setTimezone($tz);
              echo htmlspecialchars($dt->format('d.m.Y H:i:s'));
          } else {
              echo '—';
          }
        ?></div>
        <div class="<?= ($raa_sist && (time() - $raa_sist) < 900) ? 'ok' : 'warn' ?>">
          <?= $raa_sist ? alder_tekst(time() - $raa_sist) : '—' ?>
        </div>
      </div>
      <div class="status-rad">
        <div>Timedekke i dag</div>
        <div><?= (int)$timer_i_dag ?>/<?= $naa->format('G') > 0 ? $naa->format('G') : 1 ?> timer aggregert</div>
        <div class="<?= $timer_i_dag > 0 ? 'ok' : 'warn' ?>"><?= $timer_i_dag > 0 ? 'OK' : 'NEI' ?></div>
      </div>
    </div>
  </div>

  <!-- ── Priser (cron_pris) ─────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Spotpriser</span>
      <div class="section-rule"></div>
      <?php if (!$pris_i_dag_ant): ?>
      <span style="font-size:.68rem;color:var(--red)">cron_pris ikke kjørt</span>
      <?php endif; ?>
    </div>
    <div>
      <div class="status-rad">
        <div>Priser i dag</div>
        <div><?= $pris_i_dag_ant ?> timer lastet</div>
        <div class="<?= $pris_i_dag_ant >= 24 ? 'ok' : ($pris_i_dag_ant > 0 ? 'warn' : 'feil') ?>">
          <?= $pris_i_dag_ant >= 24 ? 'OK' : ($pris_i_dag_ant > 0 ? 'DELVIS' : 'MANGLER') ?>
        </div>
      </div>
      <div class="status-rad">
        <div>Priser i morgen</div>
        <div><?= $pris_imorgen_ant ?> timer lastet</div>
        <div class="<?= $pris_imorgen_ant >= 24 ? 'ok' : ($pris_imorgen_ant > 0 ? 'warn' : ($naa->format('H') >= 13 ? 'feil' : 'warn')) ?>">
          <?= $pris_imorgen_ant >= 24 ? 'OK' : ($pris_imorgen_ant > 0 ? 'DELVIS' : ($naa->format('H') >= 13 ? 'MANGLER' : 'Ikke tilgjengelig ennå')) ?>
        </div>
      </div>
      <div class="status-rad">
        <div>Priser tilgjengelig til</div>
        <div><?php
          if ($pris_sist_ts) {
              $dt = (new DateTimeImmutable('@' . $pris_sist_ts))->setTimezone($tz);
              echo htmlspecialchars($dt->format('d.m.Y H:i'));
          } else {
              echo '<span class="feil">Ingen priser i databasen</span>';
          }
        ?></div>
        <div class="<?= ($pris_sist_ts && $pris_sist_ts >= $imorgen_start) ? 'ok' : ($pris_sist_ts >= $dag_start_ts ? 'warn' : 'feil') ?>">
          <?= ($pris_sist_ts && $pris_sist_ts >= $imorgen_start) ? 'OK' : ($pris_sist_ts >= $dag_start_ts ? 'Bare i dag' : 'MANGLER') ?>
        </div>
      </div>
    </div>
  </div>

  <!-- ── Temperatur (cron_temp) ────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Utetemperatur</span>
      <div class="section-rule"></div>
      <?php if (!$temp_rad): ?>
      <span style="font-size:.68rem;color:var(--red)">cron_temp ikke kjørt</span>
      <?php endif; ?>
    </div>
    <div>
      <div class="status-rad">
        <div>Siste temperaturverdi</div>
        <div><?php
          if ($temp_rad) {
              $dt = (new DateTimeImmutable('@' . $temp_rad['ts']))->setTimezone($tz);
              echo htmlspecialchars($dt->format('d.m.Y H:i') . ' — ' . number_format($temp_rad['temp'], 1, ',', '') . ' °C');
          } else {
              echo '<span class="feil">Ingen temperaturdata</span>';
          }
        ?></div>
        <div class="<?= ($temp_rad && (time() - $temp_rad['ts']) < 7200) ? 'ok' : 'warn' ?>">
          <?= $temp_rad ? alder_tekst(time() - $temp_rad['ts']) : '—' ?>
        </div>
      </div>
    </div>
  </div>

  <!-- ── Databasetabeller ──────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Database</span>
      <div class="section-rule"></div>
    </div>
    <?php if ($is_sqlite): ?>
    <p style="font-size:.85rem;color:var(--ink-mid);margin-bottom:8px">
      Web-dashboard leser fra SQLite-speil (MariaDB utilgjengelig via CageFS-proxy).
      <?php if ($export_sek !== null): ?>
      Speilet ble sist oppdatert <strong><?= $export_sek < 60 ? $export_sek . ' sek' : round($export_sek / 60, 1) . ' min' ?></strong> siden.
      <?php else: ?>
      <span class="feil">Speil ikke funnet – cron_export.php er ikke satt opp.</span>
      <?php endif; ?>
    </p>
    <?php else: ?>
    <table class="db-tab">
      <thead><tr><th>Tabell</th><th>Rader (est.)</th><th>Størrelse</th></tr></thead>
      <tbody>
        <?php foreach ($tabeller as $t):
          $kb = round($t['bytes'] / 1024);
          $mb = $kb >= 1024 ? round($kb / 1024, 1) . ' MB' : $kb . ' KB';
        ?>
        <tr>
          <td><code><?= htmlspecialchars($t['table_name']) ?></code></td>
          <td><?= number_format((int)$t['table_rows'], 0, ',', '&nbsp;') ?></td>
          <td><?= $mb ?></td>
        </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    <?php endif; ?>
  </div>

  <!-- ── Nettleie-tariff ──────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Nettleie-tariff</span>
      <div class="section-rule"></div>
      <?php if (!$nl_cache): ?><span style="font-size:.68rem;color:var(--red)">cron_nettleie ikke kjørt</span><?php endif; ?>
    </div>
    <div>
      <div class="status-rad">
        <div>Gjeldende tariff</div>
        <div><?php
          if ($nl_cache) {
              $periode = htmlspecialchars($nl_cache['periode_fra'] . ' – ' . ($nl_cache['periode_til'] ?? '...'));
              $dag  = number_format(($nl_cache['energiledd_dag_kr'] ?? 0) * 100, 2, ',', '');
              $natt = number_format(($nl_cache['energiledd_natt_kr'] ?? 0) * 100, 2, ',', '');
              echo "$periode &nbsp;·&nbsp; dag $dag øre / natt $natt øre";
          } else {
              echo '<span class="feil">Cache mangler – kjør cron_nettleie.php</span>';
          }
        ?></div>
        <div class="<?= $nl_sek !== null && $nl_sek < 90000 ? 'ok' : 'feil' ?>">
          <?= $nl_sek !== null ? alder_tekst($nl_sek) : 'Ikke hentet' ?>
        </div>
      </div>
      <?php if (!empty($nl_cache['neste_tariff_fra'])): ?>
      <div class="status-rad">
        <div>Neste tariffendring</div>
        <div><?php
          $dag_n  = number_format(($nl_cache['neste_energiledd_dag_kr'] ?? 0) * 100, 2, ',', '');
          $natt_n = number_format(($nl_cache['neste_energiledd_natt_kr'] ?? 0) * 100, 2, ',', '');
          echo htmlspecialchars($nl_cache['neste_tariff_fra']) . " &nbsp;·&nbsp; dag $dag_n øre / natt $natt_n øre";
        ?></div>
        <div class="ok">OK</div>
      </div>
      <?php endif; ?>
      <?php if (!empty($nl_cache['elvia_sist_oppdatert'])): ?>
      <div class="status-rad">
        <div>Kilde</div>
        <div>fri-nettleie/github &nbsp;·&nbsp; Elvia sist oppdatert <?= htmlspecialchars($nl_cache['elvia_sist_oppdatert']) ?></div>
        <div class="ok">OK</div>
      </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- ── Varsling ────────────────────────────────────────────────── -->
  <div class="seksjon" id="varsling">
    <div class="section-head">
      <span class="section-kicker">Varsling</span>
      <div class="section-rule"></div>
      <span style="font-size:.68rem;color:<?= $varsling_pauset ? 'var(--amber)' : 'var(--green)' ?>">
        <?= $varsling_pauset ? 'PAUSET' : 'AKTIV' ?>
      </span>
    </div>
    <div>
      <?php
        function _pause_tekst(string $nokkel_rad, int $sek, string $aktiv_tekst): string {
            if (!$sek) return $aktiv_tekst;
            $til = (new DateTimeImmutable($nokkel_rad))->setTimezone(new DateTimeZone('Europe/Oslo'));
            $gj  = (int)round($sek / 60);
            return 'Pauset til ' . $til->format('H:i') . ' (om ' . $gj . ' min)';
        }
      ?>
      <div class="status-rad">
        <div>Pipeline-gap</div>
        <div><?= $varsling_pauset
            ? _pause_tekst($pause_til_rad, $varsling_pause_sek, '')
            : 'Varsler ved &gt; 15 min uten data fra e12b' ?></div>
        <div class="<?= $varsling_pauset ? 'warn' : 'ok' ?>"><?= $varsling_pauset ? 'Pauset' : 'OK' ?></div>
      </div>
      <div class="status-rad">
        <div>Høyt forbruk<br><span style="font-size:.72rem;color:var(--ink-lt)">Elbil / badstu</span></div>
        <div><?php
          if ($varsling_pauset) {
              echo _pause_tekst($pause_til_rad, $varsling_pause_sek, '');
          } elseif ($avvik_pauset) {
              echo _pause_tekst($avvik_pause_rad, $avvik_pause_sek, '');
          } else {
              echo 'Varsler ved &gt; 2,5× snitt siste 7 dager (maks 1 varsel/time)';
          }
        ?></div>
        <div class="<?= ($varsling_pauset || $avvik_pauset) ? 'warn' : 'ok' ?>">
          <?= ($varsling_pauset || $avvik_pauset) ? 'Pauset' : 'OK' ?>
        </div>
      </div>
      <div class="status-rad">
        <div>Effekttrinn</div>
        <div><?= $varsling_pauset
            ? _pause_tekst($pause_til_rad, $varsling_pause_sek, '')
            : 'Varsler når du nærmer deg neste trinngrense' ?></div>
        <div class="<?= $varsling_pauset ? 'warn' : 'ok' ?>"><?= $varsling_pauset ? 'Pauset' : 'OK' ?></div>
      </div>
    </div>

    <div style="margin-top:16px;display:flex;flex-direction:column;gap:14px">

      <!-- Avvik-pause (elbil / badstu) -->
      <form method="POST" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($_SESSION['varsling_csrf']) ?>">
        <?php if ($avvik_pauset && !$varsling_pauset): ?>
          <button name="varsling_handling" value="avvik_aktiver"
                  style="font-size:.8rem;padding:6px 13px;border:1px solid var(--green);background:var(--green);color:#fff;cursor:pointer;border-radius:2px">
            Aktiver høyt-forbruk-varsler nå
          </button>
          <span style="font-size:.78rem;color:var(--ink-lt)">Forleng:</span>
        <?php else: ?>
          <span style="font-size:.78rem;color:var(--ink-lt)">Pause høyt forbruk (elbil/badstu):</span>
        <?php endif; ?>
        <button name="varsling_handling" value="avvik_pause_1t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          1 time
        </button>
        <button name="varsling_handling" value="avvik_pause_4t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          4 timer
        </button>
        <button name="varsling_handling" value="avvik_pause_8t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          8 timer
        </button>
      </form>

      <!-- Global pause (alle varsler) -->
      <form method="POST" style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
        <input type="hidden" name="_csrf" value="<?= htmlspecialchars($_SESSION['varsling_csrf']) ?>">
        <?php if ($varsling_pauset): ?>
          <button name="varsling_handling" value="aktiver"
                  style="font-size:.8rem;padding:6px 13px;border:1px solid var(--green);background:var(--green);color:#fff;cursor:pointer;border-radius:2px">
            Aktiver alle nå
          </button>
          <span style="font-size:.78rem;color:var(--ink-lt)">Forleng alle:</span>
        <?php else: ?>
          <span style="font-size:.78rem;color:var(--ink-lt)">Pause alle varsler:</span>
        <?php endif; ?>
        <button name="varsling_handling" value="pause_1t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          1 time
        </button>
        <button name="varsling_handling" value="pause_2t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          2 timer
        </button>
        <button name="varsling_handling" value="pause_4t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          4 timer
        </button>
        <button name="varsling_handling" value="pause_8t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          8 timer
        </button>
        <button name="varsling_handling" value="pause_24t"
                style="font-size:.8rem;padding:6px 13px;border:1px solid var(--rule);background:#fff;cursor:pointer;border-radius:2px">
          24 timer
        </button>
      </form>
    </div>
  </div>

  <!-- ── Cron-oppsett ─────────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Cron-oppsett</span>
      <div class="section-rule"></div>
    </div>
    <p style="font-size:.85rem;color:var(--ink-mid);margin-bottom:12px">
      Sett opp i <strong>Plesk → Scheduled Tasks</strong> med PHP-binæren (f.eks.
      <code>/opt/plesk/php/8.3/bin/php</code> eller velg fra nedtrekksliste).
    </p>
    <table class="cron-tab">
      <thead><tr><th>Script</th><th>Frekvens</th><th>Kommando</th><th>Status</th></tr></thead>
      <tbody>
        <tr>
          <td><code>cron_pris.php</code></td>
          <td>Hvert 30. min</td>
          <td><code><?= htmlspecialchars($cron_scriptsti) ?>/cron_pris.php</code></td>
          <td class="<?= $pris_i_dag_ant >= 1 ? 'ok' : 'feil' ?>"><?= $pris_i_dag_ant >= 1 ? 'Kjører' : 'Ikke satt opp' ?></td>
        </tr>
        <tr>
          <td><code>cron_temp.php</code></td>
          <td>Hver time</td>
          <td><code><?= htmlspecialchars($cron_scriptsti) ?>/cron_temp.php</code></td>
          <td class="<?= ($temp_rad && (time() - $temp_rad['ts']) < 7200) ? 'ok' : 'feil' ?>"><?= ($temp_rad && (time() - $temp_rad['ts']) < 7200) ? 'Kjører' : 'Ikke satt opp' ?></td>
        </tr>
        <tr>
          <td><code>cron_sjekk.php</code></td>
          <td>Hvert 5. min</td>
          <td><code><?= htmlspecialchars($cron_scriptsti) ?>/cron_sjekk.php</code></td>
          <td class="<?php
            if ($sjekk_kjort_sek !== null && $sjekk_kjort_sek < 600) echo 'ok';
            elseif ($sjekk_varslet_sek !== null && $sjekk_varslet_sek < 7200) echo 'warn';
            elseif ($sjekk_kjort_sek !== null) echo ($sjekk_kjort_sek < 3600 ? 'warn' : 'feil');
            else echo 'warn';
          ?>"><?php
            if ($sjekk_kjort_sek !== null && $sjekk_kjort_sek < 600) echo 'Kjører';
            elseif ($sjekk_varslet_sek !== null) echo 'Varslet (' . alder_tekst($sjekk_varslet_sek) . ')';
            elseif ($sjekk_kjort_sek !== null) echo 'Kjørte (' . alder_tekst($sjekk_kjort_sek) . ')';
            else echo 'Ukjent';
          ?></td>
        </tr>
        <tr>
          <td><code>cron_export.php</code></td>
          <td>Hvert minutt</td>
          <td><code><?= htmlspecialchars($cron_scriptsti) ?>/cron_export.php</code></td>
          <td class="<?= $export_sek !== null && $export_sek < 120 ? 'ok' : ($export_sek !== null ? 'warn' : 'feil') ?>">
            <?php
              if ($export_sek === null)       echo 'Ikke satt opp';
              elseif ($export_sek < 120)      echo 'Kjører';
              else                            echo 'Gammel (' . round($export_sek / 60) . ' min)';
            ?>
          </td>
        </tr>
        <tr>
          <td><code>cron_nettleie.php</code></td>
          <td>Daglig</td>
          <td><code><?= htmlspecialchars($cron_scriptsti) ?>/cron_nettleie.php</code></td>
          <td class="<?php
            if ($nl_sek === null)          echo 'feil';
            elseif ($nl_sek < 90000)       echo 'ok';
            else                           echo 'warn';
          ?>"><?php
            if ($nl_sek === null)          echo 'Cache mangler';
            elseif ($nl_sek < 90000)       echo 'Kjører';
            else                           echo 'Gammel (' . alder_tekst($nl_sek) . ')';
          ?></td>
        </tr>
      </tbody>
    </table>
    <p style="font-size:.78rem;color:var(--ink-lt);margin-top:10px">
      <strong>Merk:</strong> cron-scriptene kjøres utenfor CageFS (faktisk disk-sti).
      Stien ovenfor er riktig for Plesk Task Scheduler og SSH-kall.
      <code>cron_export.php</code> sender data via HTTP POST til <code>api/update_sqlite.php</code> som skriver SQLite inne i CageFS.
      <code>cron_nettleie.php</code> sender tariffer via HTTP POST til <code>api/update_nettleie.php</code> på samme måte.
    </p>
  </div>

</main>
<footer><div class="footer-inner"><span>lak.kvisle.no / strøm</span><span>Oppdateres hvert minutt</span></div></footer>
</body>
</html>
