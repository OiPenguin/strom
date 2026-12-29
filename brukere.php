<?php
require_once __DIR__ . '/includes/strom_auth.php';
require_once __DIR__ . '/includes/config.php';
session_start_sikker();
krev_strom_admin();

$db  = strom_auth_pdo();
$feil = '';
$ok   = '';

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);
$_dager_no = ['Monday'=>'Mandag','Tuesday'=>'Tirsdag','Wednesday'=>'Onsdag','Thursday'=>'Torsdag','Friday'=>'Fredag','Saturday'=>'Lørdag','Sunday'=>'Søndag'];
$_mnd_no   = ['January'=>'januar','February'=>'februar','March'=>'mars','April'=>'april','May'=>'mai','June'=>'juni','July'=>'juli','August'=>'august','September'=>'september','October'=>'oktober','November'=>'november','December'=>'desember'];
$dag_no    = $_dager_no[$naa->format('l')] ?? $naa->format('l');
$dato_no   = $naa->format('j') . '. ' . ($_mnd_no[$naa->format('F')] ?? $naa->format('F')) . ' ' . $naa->format('Y');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $handling = $_POST['handling'] ?? '';

    if ($handling === 'legg_til') {
        $res = strom_legg_til_bruker(
            $_POST['navn']  ?? '',
            $_POST['epost'] ?? '',
            (int)($_POST['rolle'] ?? 0)
        );
        if (isset($res['feil'])) $feil = $res['feil'];
        else $ok = 'Bruker lagt til.';

    } elseif ($handling === 'toggle_aktiv') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id && $id !== ($_SESSION['strom_bruker_id'] ?? null)) {
            strom_toggle_aktiv($id);
        }

    } elseif ($handling === 'slett') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id && $id !== ($_SESSION['strom_bruker_id'] ?? null)) {
            strom_slett_bruker($id);
            $ok = 'Bruker slettet.';
        }

    } elseif ($handling === 'endre_rolle') {
        $id    = (int)($_POST['id'] ?? 0);
        $rolle = min(1, max(0, (int)($_POST['rolle'] ?? 0)));
        if ($id && $id !== ($_SESSION['strom_bruker_id'] ?? null)) {
            $db->prepare('UPDATE strom_brukere SET rolle=? WHERE id=?')->execute([$rolle, $id]);
        }
    }
    header('Location: /strom/brukere.php' . ($ok ? '?ok=1' : ($feil ? '?feil=' . urlencode($feil) : '')));
    exit;
}

if (!empty($_GET['ok']))   $ok   = 'Endring lagret.';
if (!empty($_GET['feil'])) $feil = htmlspecialchars($_GET['feil']);

$brukere = $db->query('SELECT id, navn, epost, aktiv, rolle, opprettet FROM strom_brukere ORDER BY id')->fetchAll();
$meg = (int)($_SESSION['strom_bruker_id'] ?? 0);
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Brukere – Strøm E12b</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;--bg:#ffffff;
  --green:#16a34a;--amber:#d97706;--red:#b5262e;
  --header-bg:#1a2e1a;--header-ink:#f0f7f0;--header-ink-lt:#8fb88f;--header-rule:#2d4a2d;
  --topbar:#16a34a;
  --serif:'Playfair Display',Georgia,serif;
  --sans:'DM Sans','Helvetica Neue',Arial,sans-serif;
  --max:1080px;
}
html{font-size:17px;scrollbar-gutter:stable}
body{font-family:var(--sans);background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column}
.top-bar{height:3px;background:var(--topbar)}
header{background:var(--header-bg)}
.header-top{max-width:var(--max);margin:0 auto;padding:22px 24px 16px;display:flex;align-items:center;justify-content:space-between;gap:16px}
.masthead-logo{height:56px;width:56px;vertical-align:middle;margin-right:10px}
.masthead{font-family:var(--serif);font-size:2rem;font-weight:700;color:var(--header-ink);letter-spacing:-.03em;text-decoration:none;line-height:1}
.portal-lenke{font-size:.72rem;color:var(--header-ink-lt);text-decoration:none;display:block;text-align:right;letter-spacing:.02em}
.portal-lenke:hover{color:var(--header-ink)}
.header-dateline{font-size:.8rem;color:var(--header-ink-lt);letter-spacing:.06em;text-transform:uppercase;text-align:right;line-height:1.6}
.header-nav{max-width:var(--max);margin:0 auto;padding:0 24px;background:var(--header-bg);border-top:1px solid var(--header-rule);display:flex;overflow-x:auto}
.header-nav a{font-size:.8rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--header-ink-lt);text-decoration:none;padding:9px 16px 8px;border-bottom:2px solid transparent;white-space:nowrap}
.header-nav a:hover,.header-nav a.aktiv{color:var(--header-ink);border-color:var(--topbar)}
.header-nav a.logout{margin-left:auto;color:var(--header-ink-lt)}
main{flex:1;max-width:var(--max);margin:0 auto;padding:32px 24px;width:100%}
h1{font-family:var(--serif);font-size:1.8rem;font-weight:700;margin-bottom:24px}
table{width:100%;border-collapse:collapse;font-size:.9rem}
th{text-align:left;font-size:.72rem;font-weight:500;letter-spacing:.08em;text-transform:uppercase;color:var(--ink-lt);padding:8px 12px;border-bottom:1px solid var(--rule)}
td{padding:10px 12px;border-bottom:1px solid var(--rule-lt);vertical-align:middle}
tr:last-child td{border-bottom:none}
.rolle-badge{display:inline-block;font-size:.7rem;font-weight:500;padding:2px 7px;letter-spacing:.04em}
.rolle-admin{background:#f0f7f0;color:#166534}
.rolle-bruker{background:#f5f5f4;color:var(--ink-lt)}
.inaktiv{color:var(--ink-lt)}
.btn-liten{font-size:.78rem;padding:4px 10px;border:1px solid var(--rule);background:#fff;cursor:pointer;font-family:var(--sans)}
.btn-liten:hover{background:#f5f5f4}
.btn-farlig{color:var(--red);border-color:#fca5a5}
.btn-farlig:hover{background:#fde8e8}
.form-rad{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-end;margin-top:24px;padding:20px;border:1px solid var(--rule);background:#fafaf9}
.form-rad h2{width:100%;font-size:1rem;font-weight:600;margin-bottom:4px}
.felt{display:flex;flex-direction:column;gap:4px}
.felt label{font-size:.72rem;font-weight:500;letter-spacing:.06em;text-transform:uppercase;color:var(--ink-lt)}
.felt input[type=text],.felt input[type=email],.felt select{padding:7px 10px;border:1px solid var(--rule);font-family:var(--sans);font-size:.9rem;min-width:160px}
.felt input:focus,.felt select:focus{outline:none;border-color:var(--green)}
.btn-prim{background:var(--green);color:#fff;border:none;padding:8px 18px;font-family:var(--sans);font-size:.9rem;font-weight:500;cursor:pointer}
.btn-prim:hover{background:#15803d}
.melding-ok{background:#f0f7f0;border:1px solid #86efac;padding:10px 14px;font-size:.88rem;color:#166534;margin-bottom:16px}
.melding-feil{background:#fde8e8;border:1px solid #fca5a5;padding:10px 14px;font-size:.88rem;color:var(--red);margin-bottom:16px}
footer{border-top:1px solid var(--rule);padding:16px 24px;font-size:.72rem;color:var(--ink-lt)}
.footer-inner{max-width:var(--max);margin:0 auto}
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
    <a href="/strom/brukere.php" class="aktiv">Brukere</a>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>
  <h1>Brukere</h1>

  <?php if ($ok): ?><div class="melding-ok"><?= htmlspecialchars($ok) ?></div><?php endif; ?>
  <?php if ($feil): ?><div class="melding-feil"><?= htmlspecialchars($feil) ?></div><?php endif; ?>

  <table>
    <thead>
      <tr>
        <th>Navn</th>
        <th>E-post</th>
        <th>Rolle</th>
        <th>Status</th>
        <th>Opprettet</th>
        <th></th>
      </tr>
    </thead>
    <tbody>
      <?php foreach ($brukere as $b): ?>
      <tr class="<?= !$b['aktiv'] ? 'inaktiv' : '' ?>">
        <td><?= htmlspecialchars($b['navn']) ?><?= $b['id'] === $meg ? ' <em style="font-size:.75rem;color:var(--ink-lt)">(deg)</em>' : '' ?></td>
        <td><?= htmlspecialchars($b['epost']) ?></td>
        <td>
          <?php if ($b['id'] !== $meg): ?>
          <form method="post" style="display:inline">
            <input type="hidden" name="handling" value="endre_rolle">
            <input type="hidden" name="id" value="<?= $b['id'] ?>">
            <select name="rolle" onchange="this.form.submit()" style="font-size:.78rem;padding:2px 4px;border:1px solid var(--rule)">
              <option value="0" <?= $b['rolle'] == 0 ? 'selected' : '' ?>>Bruker</option>
              <option value="1" <?= $b['rolle'] >= 1 ? 'selected' : '' ?>>Admin</option>
            </select>
          </form>
          <?php else: ?>
          <span class="rolle-badge rolle-admin">Admin</span>
          <?php endif; ?>
        </td>
        <td><?= $b['aktiv'] ? 'Aktiv' : 'Inaktiv' ?></td>
        <td style="font-size:.8rem;color:var(--ink-lt)"><?= date('d.m.Y', (int)$b['opprettet']) ?></td>
        <td>
          <?php if ($b['id'] !== $meg): ?>
          <form method="post" style="display:inline">
            <input type="hidden" name="handling" value="toggle_aktiv">
            <input type="hidden" name="id" value="<?= $b['id'] ?>">
            <button type="submit" class="btn-liten"><?= $b['aktiv'] ? 'Deaktiver' : 'Aktiver' ?></button>
          </form>
          <form method="post" style="display:inline;margin-left:4px" onsubmit="return confirm('Slett <?= htmlspecialchars(addslashes($b['navn'])) ?>?')">
            <input type="hidden" name="handling" value="slett">
            <input type="hidden" name="id" value="<?= $b['id'] ?>">
            <button type="submit" class="btn-liten btn-farlig">Slett</button>
          </form>
          <?php endif; ?>
        </td>
      </tr>
      <?php endforeach; ?>
    </tbody>
  </table>

  <div class="form-rad">
    <h2>Legg til bruker</h2>
    <form method="post" style="display:contents">
      <input type="hidden" name="handling" value="legg_til">
      <div class="felt">
        <label>Navn</label>
        <input type="text" name="navn" required placeholder="Fornavn Etternavn">
      </div>
      <div class="felt">
        <label>E-postadresse</label>
        <input type="email" name="epost" required placeholder="navn@eksempel.no">
      </div>
      <div class="felt">
        <label>Rolle</label>
        <select name="rolle">
          <option value="0">Bruker</option>
          <option value="1">Admin</option>
        </select>
      </div>
      <button type="submit" class="btn-prim">Legg til</button>
    </form>
  </div>
</main>
<footer><div class="footer-inner">lak.kvisle.no / strøm</div></footer>
</body>
</html>
