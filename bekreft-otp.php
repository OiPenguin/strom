<?php
// OTP-bekreftelse for strom-innlogging.
require_once __DIR__ . '/includes/strom_auth.php';
require_once __DIR__ . '/includes/config.php';
session_start_sikker();

if (er_innlogget()) {
    header('Location: /strom/');
    exit;
}

$feil  = '';
$neste = preg_replace('/[^a-zA-Z0-9\/_\-\.%?=&]/', '', $_GET['neste'] ?? $_SESSION['strom_otp_neste'] ?? '/strom/');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $kode      = trim($_POST['otp_kode'] ?? '');
    $husk_meg  = !empty($_POST['husk_meg']);
    $bruker_id = (int)($_SESSION['strom_otp_bruker_id'] ?? 0);

    if ($bruker_id && strom_otp_verifiser($kode, $bruker_id)) {
        unset($_SESSION['strom_otp_neste'], $_SESSION['strom_otp_bruker_id']);
        strom_logg_inn($bruker_id, $husk_meg);
        header('Location: ' . $neste);
        exit;
    } else {
        $feil = 'Feil eller utgått kode. Be om ny kode om nødvendig.';
    }
}
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Bekreft innlogging – Strøm E12b</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;--bg:#ffffff;
  --green:#16a34a;--amber:#d97706;--red:#b5262e;
  --header-bg:#1a2e1a;--header-ink:#f0f7f0;
  --topbar:#16a34a;
  --serif:'Playfair Display',Georgia,serif;
  --sans:'DM Sans','Helvetica Neue',Arial,sans-serif;
  --max:1080px;
}
html{font-size:17px;scrollbar-gutter:stable}
body{font-family:var(--sans);background:var(--bg);color:var(--ink);min-height:100vh;display:flex;flex-direction:column}
.top-bar{height:3px;background:var(--topbar)}
header{background:var(--header-bg)}
.header-top{max-width:var(--max);margin:0 auto;padding:22px 24px 16px}
.masthead-logo{height:56px;width:56px;vertical-align:middle;margin-right:10px}
.masthead{font-family:var(--serif);font-size:2rem;font-weight:700;color:var(--header-ink);letter-spacing:-.03em;text-decoration:none;line-height:1}
main{flex:1;display:flex;align-items:center;justify-content:center;padding:48px 24px}
.auth-kort{width:100%;max-width:400px;border:1px solid var(--rule);padding:40px 36px}
.auth-tittel{font-family:var(--serif);font-size:1.6rem;font-weight:700;margin-bottom:8px}
.auth-ingress{font-size:.88rem;color:var(--ink-lt);line-height:1.6;margin-bottom:28px}
.felt-gruppe{margin-bottom:20px}
.felt-gruppe label{display:block;font-size:.78rem;font-weight:500;letter-spacing:.06em;text-transform:uppercase;color:var(--ink-lt);margin-bottom:5px}
.felt-gruppe input[type=text]{width:100%;padding:12px;border:1px solid var(--rule);font-family:monospace;font-size:2rem;letter-spacing:.4em;text-align:center;color:var(--ink)}
.felt-gruppe input[type=text]:focus{outline:none;border-color:var(--green)}
.sjekk-gruppe{display:flex;align-items:center;gap:8px;margin-bottom:24px;font-size:.88rem;color:var(--ink-mid)}
.sjekk-gruppe input[type=checkbox]{width:16px;height:16px;cursor:pointer;accent-color:var(--green)}
.btn-send{width:100%;padding:11px;background:var(--green);color:#fff;border:none;font-family:var(--sans);font-size:.9rem;font-weight:500;cursor:pointer;letter-spacing:.02em}
.btn-send:hover{background:#15803d}
.feil-boks{background:#fde8e8;border:1px solid #fca5a5;padding:10px 14px;font-size:.85rem;color:var(--red);margin-bottom:20px}
.tilbake{margin-top:20px;text-align:center;font-size:.8rem;color:var(--ink-lt)}
.tilbake a{color:var(--green);text-decoration:none}
.tilbake a:hover{text-decoration:underline}
footer{border-top:1px solid var(--rule);padding:16px 24px;font-size:.72rem;color:var(--ink-lt)}
.footer-inner{max-width:var(--max);margin:0 auto}
</style>
</head>
<body>
<div class="top-bar"></div>
<header>
  <div class="header-top">
    <a class="masthead" href="/strom/"><img src="/strom/static/favicon.svg" alt="" class="masthead-logo">Strøm E12b</a>
  </div>
</header>
<main>
  <div class="auth-kort">
    <div class="auth-tittel">Skriv inn koden</div>
    <div class="auth-ingress">En 6-sifret engangskode er sendt til e-postadressen din. Koden er gyldig i 10 minutter.</div>

    <?php if ($feil): ?>
      <div class="feil-boks"><?= htmlspecialchars($feil) ?></div>
    <?php endif; ?>

    <form method="post" action="/strom/bekreft-otp.php?neste=<?= htmlspecialchars(urlencode($neste)) ?>">
      <div class="felt-gruppe">
        <label for="otp_kode">Engangskode</label>
        <input type="text" id="otp_kode" name="otp_kode"
               inputmode="numeric" pattern="\d{6}" maxlength="7"
               autocomplete="one-time-code" placeholder="000000"
               autofocus required>
      </div>

      <div class="sjekk-gruppe">
        <input type="checkbox" id="husk_meg" name="husk_meg"
               <?= !empty($_POST['husk_meg']) ? 'checked' : '' ?>>
        <label for="husk_meg">Husk meg i 90 dager (på denne enheten)</label>
      </div>

      <button type="submit" class="btn-send">Bekreft</button>
    </form>

    <div class="tilbake">
      <a href="/strom/logg-inn.php?neste=<?= htmlspecialchars(urlencode($neste)) ?>">← Be om ny kode</a>
    </div>
  </div>
</main>
<footer><div class="footer-inner">lak.kvisle.no / strøm</div></footer>
</body>
</html>
