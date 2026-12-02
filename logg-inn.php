<?php
// Strom-spesifikk innlogging via OTP – uavhengig av portal-auth.
require_once __DIR__ . '/includes/strom_auth.php';
require_once __DIR__ . '/includes/config.php';
session_start_sikker();

if (er_innlogget()) {
    header('Location: /strom/');
    exit;
}

$feil    = '';
$sendt   = false;
$neste   = preg_replace('/[^a-zA-Z0-9\/_\-\.%?=&]/', '', $_GET['neste'] ?? '/strom/');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $epost = strtolower(trim($_POST['epost'] ?? ''));
    if ($epost === '' || !filter_var($epost, FILTER_VALIDATE_EMAIL)) {
        $feil = 'Skriv inn en gyldig e-postadresse.';
    } else {
        strom_otp_lag($epost);
        $bruker_id = strom_bruker_id_fra_epost($epost);
        if ($bruker_id) {
            $_SESSION['strom_otp_bruker_id'] = $bruker_id;
        }
        $_SESSION['strom_otp_neste'] = $neste;
        $sendt = true;
    }
}

$tz  = new DateTimeZone('Europe/Oslo');
$naa = new DateTimeImmutable('now', $tz);
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Logg inn – Strøm E12b</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{
  --ink:#111111;--ink-mid:#333;--ink-lt:#555555;
  --rule:#d8d8d4;--rule-lt:#e8e8e4;--bg:#ffffff;
  --green:#16a34a;--amber:#d97706;--red:#b5262e;
  --header-bg:#1a2e1a;--header-ink:#f0f7f0;--header-ink-lt:#8fb88f;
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
.felt-gruppe input{width:100%;padding:10px 12px;border:1px solid var(--rule);font-family:var(--sans);font-size:.95rem;color:var(--ink);background:#fff}
.felt-gruppe input:focus{outline:none;border-color:var(--green)}
.btn-send{width:100%;padding:11px;background:var(--green);color:#fff;border:none;font-family:var(--sans);font-size:.9rem;font-weight:500;cursor:pointer;letter-spacing:.02em}
.btn-send:hover{background:#15803d}
.feil-boks{background:#fde8e8;border:1px solid #fca5a5;padding:10px 14px;font-size:.85rem;color:var(--red);margin-bottom:20px}
.suksess-boks{background:#f0f7f0;border:1px solid #86efac;padding:14px 18px;font-size:.88rem;color:#166534;line-height:1.6}
.suksess-boks strong{display:block;margin-bottom:4px;font-size:.95rem}
.portal-lenke{margin-top:20px;text-align:center;font-size:.8rem;color:var(--ink-lt)}
.portal-lenke a{color:var(--green);text-decoration:none}
.portal-lenke a:hover{text-decoration:underline}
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

    <?php if ($sendt): ?>
      <div class="auth-tittel">Sjekk e-posten</div>
      <div class="suksess-boks">
        <strong>Engangskode sendt</strong>
        Hvis e-postadressen er registrert, er en 6-sifret engangskode på vei til innboksen.
        Koden er gyldig i 10 minutter.
      </div>
      <div class="portal-lenke" style="margin-top:16px">
        <a href="/strom/bekreft-otp.php?neste=<?= htmlspecialchars(urlencode($neste)) ?>">→ Skriv inn koden</a>
      </div>

    <?php else: ?>
      <div class="auth-tittel">Logg inn</div>
      <div class="auth-ingress">Skriv inn e-postadressen din, så sender vi en engangskode.</div>

      <?php if ($feil): ?>
        <div class="feil-boks"><?= htmlspecialchars($feil) ?></div>
      <?php endif; ?>

      <form method="post" action="/strom/logg-inn.php?neste=<?= htmlspecialchars(urlencode($neste)) ?>">
        <div class="felt-gruppe">
          <label for="epost">E-postadresse</label>
          <input type="email" id="epost" name="epost"
                 value="<?= htmlspecialchars($_POST['epost'] ?? '') ?>"
                 autocomplete="email" required autofocus>
        </div>
        <button type="submit" class="btn-send">Send engangskode</button>
      </form>

      <div class="portal-lenke" style="margin-top:20px">
        Har du portal-konto? <a href="/logg-inn.php?neste=<?= htmlspecialchars(urlencode($neste)) ?>">Logg inn via portal</a>
      </div>
    <?php endif; ?>

  </div>
</main>
<footer><div class="footer-inner">lak.kvisle.no / strøm</div></footer>
</body>
</html>
