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

define('VERSJON', '0.9.0');

$versjoner = [
    [
        'nr'   => '0.9.0',
        'dato' => '29.11.2026',
        'tittel' => 'Analyse og varsling',
        'nytt' => [
            'B4 — Temperaturkorrelasjon: scatter-plot forbruk vs. utetemperatur med lineær regresjon og R²',
            'B5 — Månedlig sammenligning: forbruk og kostnad denne måneden vs. forrige, vist i prognosetekst',
            'C7 — Sparepotensial-rangering: progressbar-liste over kurser sortert etter kost per mnd',
            'C8 — Prisbevissthet: stolpediagram morgendagens spotpriser med billigste/dyreste time',
            'D9 — Effekttrinn-varsling: e-post når du nærmer deg neste kapasitetstrinn (maks 1/dag)',
            'D10 — Avviksdeteksjon: e-post ved forbruk over 2,5× snitt siste 7 dager (maks 1/time)',
        ],
    ],
    [
        'nr'   => '0.8.0',
        'dato' => '29.11.2026',
        'tittel' => 'Kostnadsanalyse',
        'nytt' => [
            'Månedskostnad splittet i energi (Tibber), nettleie energiledd og kapasitetsledd',
            'Effekttrinn-indikator med progressbar, kW-topp og prognose til månedens slutt',
            'Kost per kurs: kr/time og kr/mnd basert på kursmålinger',
            'Om-side med funksjonsbeskrivelse og versjonslogg',
        ],
    ],
    [
        'nr'   => '0.7.0',
        'dato' => '29.11.2026',
        'tittel' => 'Kursstatus',
        'nytt' => [
            'Merk enkeltindiviuelle kurser som av: Feil/defekt, Strømsparing, El-arbeid, Annet',
            'Farget statusindikator (grønn/rød/gul/grå) per kurs i oversikten',
            'Kurser som er av viser årsak og dato, start-test deaktivert',
            'Vær-fane flyttet til høyre i navigasjonen',
        ],
    ],
    [
        'nr'   => '0.6.0',
        'dato' => '29.11.2026',
        'tittel' => 'Kursmåling',
        'nytt' => [
            'api/kurstest.php: fullstendig backend for kursmåling med analyse',
            'Start/stopp-test med 90-sekunders minimumstid og live-nedtelling',
            'Automatisk analyse via tre tidsvinduer (baseline, av, på) med median',
            'Automatisk faseoppdagelse fra i1/i3-delta, akkumulert estimat over flere tester',
            'Resultatvisning med fall/stigning/akkumulert etter stopp',
        ],
    ],
    [
        'nr'   => '0.5.0',
        'dato' => '28.11.2026',
        'tittel' => 'Fasemåling og kursregister',
        'nytt' => [
            'Sikringer-side med live L1/L3-ampere og progressbar per fase',
            'Kursregister fra kurs_config.php som fallback',
            'cron_export.php eksporterer strom_kurs til SQLite',
        ],
    ],
    [
        'nr'   => '0.4.0',
        'dato' => '28.11.2026',
        'tittel' => 'Visuell identitet',
        'nytt' => [
            'Mørk skoggrønn header (#1a2e1a) med vivid grønn aksent (#16a34a)',
            'Navigasjon med ← Portal-lenke, distinkt fra portalen (hvit/sort)',
            'DM Sans + Playfair Display typografi gjennomgående',
        ],
    ],
    [
        'nr'   => '0.3.0',
        'dato' => '27.11.2026',
        'tittel' => 'Priser og vær',
        'nytt' => [
            'cron_pris.php: spotpriser fra Tibber API, lagres time for time',
            'cron_temp.php: temperatur, nedbør og vind fra Open-Meteo',
            'Vær-side med grafvisning',
            'Strømstøtte-beregning (90% av overskudd over terskel)',
        ],
    ],
    [
        'nr'   => '0.2.0',
        'dato' => '25.11.2026',
        'tittel' => 'SQLite-bro og cron',
        'nytt' => [
            'CageFS-begrensning løst: MariaDB utilgjengelig for web-PHP',
            'cron_export.php eksporterer MariaDB → SQLite hvert minutt via HMAC-signert HTTP POST',
            'db.php velger automatisk MariaDB (CLI) eller SQLite (web) basert på SAPI',
            'cron_sjekk.php overvåker pipeline og sender e-postvarsler',
        ],
    ],
    [
        'nr'   => '0.1.0',
        'dato' => '24.11.2026',
        'tittel' => 'Første versjon',
        'nytt' => [
            'Pipeline: Tibber Pulse → pulse.sqlite på e12b (192.168.1.11)',
            'tibber_til_portal.py SSH-er til server hvert minutt',
            'cli_ingest.php skriver rådata til MariaDB',
            'Dashboard med watt nå, kWh i dag, 24t-graf og 30d-graf',
        ],
    ],
];

$planlagt = [];
?>
<!DOCTYPE html>
<html lang="no">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="robots" content="noindex, nofollow">
<title>Om – lak.kvisle.no/strom</title>
<link rel="icon" type="image/svg+xml" href="/strom/static/favicon.svg">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,400;0,700;1,400&family=DM+Sans:ital,wght@0,300;0,400;0,500;1,300&display=swap" rel="stylesheet">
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
.section-head{display:flex;align-items:center;gap:12px;margin-bottom:24px}
.section-kicker{font-size:.82rem;font-weight:500;letter-spacing:.10em;text-transform:uppercase;color:var(--accent);white-space:nowrap}
.section-rule{flex:1;height:1px;background:var(--rule)}
.seksjon{margin-bottom:52px}

/* Versjonslogg */
.versjon-liste{position:relative;padding-left:24px}
.versjon-liste::before{content:'';position:absolute;left:0;top:6px;bottom:6px;width:1px;background:var(--rule)}
.versjon-rad{position:relative;margin-bottom:32px}
.versjon-rad::before{content:'';position:absolute;left:-28px;top:6px;width:9px;height:9px;border-radius:50%;background:var(--rule);border:2px solid var(--bg)}
.versjon-rad.siste::before{background:var(--green);border-color:var(--bg)}
.versjon-nr{font-family:monospace;font-size:.78rem;font-weight:600;color:var(--accent);letter-spacing:.04em}
.versjon-dato{font-size:.72rem;color:var(--ink-lt);margin-left:8px}
.versjon-tittel{font-weight:600;font-size:.95rem;margin:4px 0 8px}
.versjon-nytt{list-style:none;padding:0}
.versjon-nytt li{font-size:.85rem;color:var(--ink-mid);padding:2px 0 2px 14px;position:relative;line-height:1.5}
.versjon-nytt li::before{content:'·';position:absolute;left:0;color:var(--ink-lt)}

/* Funksjonsoversikt */
.funk-grid{display:grid;grid-template-columns:repeat(2,1fr);gap:20px;margin-bottom:12px}
.funk-kort{border:1px solid var(--rule);padding:20px 20px 16px}
.funk-ikon{font-size:1.4rem;margin-bottom:8px;line-height:1}
.funk-tittel{font-weight:600;font-size:.92rem;margin-bottom:6px}
.funk-tekst{font-size:.82rem;color:var(--ink-lt);line-height:1.6}
.funk-tekst li{margin-left:16px;padding:1px 0}

/* Planlagt */
.plan-liste{list-style:none;padding:0}
.plan-rad{display:flex;gap:16px;padding:10px 0;border-bottom:1px solid var(--rule-lt)}
.plan-rad:last-child{border-bottom:none}
.plan-nr{font-size:.78rem;font-family:monospace;color:var(--accent);flex-shrink:0;padding-top:1px;min-width:140px}
.plan-tekst{}
.plan-tittel{font-weight:500;font-size:.88rem}
.plan-desc{font-size:.78rem;color:var(--ink-lt);line-height:1.5;margin-top:2px}

/* Teknisk */
.tech-rad{display:flex;gap:0;border-bottom:1px solid var(--rule-lt);font-size:.85rem}
.tech-rad:last-child{border:none}
.tech-felt{padding:8px 12px 8px 0;min-width:180px;color:var(--ink-lt);font-size:.78rem;flex-shrink:0}
.tech-verdi{padding:8px 0;font-weight:400;line-height:1.5}
code{font-size:.82rem;background:#f5f5f3;padding:1px 5px;border-radius:2px}

footer{margin-top:auto;border-top:1px solid var(--rule);padding:16px 24px}
.footer-inner{max-width:var(--max);margin:0 auto;display:flex;justify-content:space-between;font-size:.72rem;color:var(--ink-lt);font-weight:300}

@media(max-width:680px){
  .funk-grid{grid-template-columns:1fr}
  .plan-nr{min-width:100px}
  .tech-felt{min-width:120px}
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
    <a href="/strom/om.php" class="aktiv">Om</a>
    <?php if (er_strom_admin()): ?><a href="/strom/brukere.php">Brukere</a><?php endif; ?>
    <a href="/strom/vaer.php">Vær</a>
    <a href="/strom/logg-ut.php" class="logout">Logg ut (<?=htmlspecialchars($_SESSION['bruker_navn'] ?? '')?>)</a>
  </nav>
</header>
<main>

  <!-- ── Funksjoner ───────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Funksjoner</span>
      <div class="section-rule"></div>
      <span style="font-size:.72rem;color:var(--ink-lt)">Versjon <?= VERSJON ?></span>
    </div>

    <div class="funk-grid">
      <div class="funk-kort">
        <div class="funk-ikon">⚡</div>
        <div class="funk-tittel">Strøm — live og historikk</div>
        <div class="funk-tekst">
          <ul>
            <li>Effekt nå (W) fra Tibber Pulse via AMS-grensesnitt</li>
            <li>kWh i dag og siste 24 timer</li>
            <li>Forbruk per time (siste 24t) og per dag (siste 30d)</li>
            <li>Snittforbruk per dag siste 30 dager</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">💰</div>
        <div class="funk-tittel">Månedskostnad</div>
        <div class="funk-tekst">
          <ul>
            <li>Energikostnad (Tibber spotpris time for time)</li>
            <li>Nettleie energiledd (Elvia, inkl. forbruksavgift og mva)</li>
            <li>Kapasitetsledd basert på de 3 høyeste timetopp-dagene</li>
            <li>Strømstøtte (90% av overskudd over terskel) trukket fra</li>
            <li>Prognose til månedens slutt</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">📊</div>
        <div class="funk-tittel">Effekttrinn (kapasitetstariff)</div>
        <div class="funk-tekst">
          <ul>
            <li>Viser gjeldende trinn og fast månedskostnad</li>
            <li>Progressbar: hvor langt du er i trinnet</li>
            <li>kW til neste trinn og hva det koster ekstra</li>
            <li>Teller de 3 nødvendige topp-dagene som bestemmer trinnet</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">🔌</div>
        <div class="funk-tittel">Sikringer — fasemåling</div>
        <div class="funk-tekst">
          <ul>
            <li>Live ampere på L1 og L3 (L2 utilgjengelig fra AMS)</li>
            <li>Progressbar per fase mot sikringsstørrelse</li>
            <li>Effektgraf siste 60 minutter</li>
            <li>Kursregister med faseinformasjon</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">🔬</div>
        <div class="funk-tittel">Kursmåling</div>
        <div class="funk-tekst">
          <ul>
            <li>Mål effektforbruket per kurs ved å slå den av og på</li>
            <li>Automatisk analyse: baseline → av-tilstand → gjeninnkobling</li>
            <li>Akkumulert estimat over gjentatte målinger (vektet snitt)</li>
            <li>Automatisk faseoppdagelse fra strømmåling</li>
            <li>Kvalitetsvurdering: god / usikker / feilet</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">📋</div>
        <div class="funk-tittel">Kursstatus og kost per kurs</div>
        <div class="funk-tekst">
          <ul>
            <li>Merk kurs som permanent av: Feil/defekt, Strømsparing, El-arbeid, Annet</li>
            <li>Statusindikator per kurs (grønn/rød/gul/grå)</li>
            <li>kr/time og kr/mnd for kurser med målt forbruk</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">🌤</div>
        <div class="funk-tittel">Vær</div>
        <div class="funk-tekst">
          <ul>
            <li>Temperatur, nedbør og vind fra Open-Meteo</li>
            <li>Oppdateres hver time</li>
            <li>Korrelasjon med forbruk: scatter-plot med trend og R²</li>
          </ul>
        </div>
      </div>
      <div class="funk-kort">
        <div class="funk-ikon">🛠</div>
        <div class="funk-tittel">Pipeline og status</div>
        <div class="funk-tekst">
          <ul>
            <li>Overvåker ingest-pipeline fra e12b</li>
            <li>Cron-statusoversikt med frekvens og sist kjørt</li>
            <li>Databasestatistikk og SQLite-speilalder</li>
            <li>E-postvarsler ved driftsavbrudd</li>
          </ul>
        </div>
      </div>
    </div>
  </div>

  <!-- ── Teknisk oversikt ─────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Teknisk</span>
      <div class="section-rule"></div>
    </div>
    <div>
      <div class="tech-rad"><div class="tech-felt">Datakilde</div><div class="tech-verdi">Tibber Pulse via AMS-grensesnitt (HAN-port) · Open-Meteo (vær) · Tibber API (priser)</div></div>
      <div class="tech-rad"><div class="tech-felt">Pipeline</div><div class="tech-verdi">Tibber Pulse → <code>pulse.sqlite</code> på e12b (192.168.1.11) → SSH → <code>cli_ingest.php</code> → MariaDB</div></div>
      <div class="tech-rad"><div class="tech-felt">Web-database</div><div class="tech-verdi">MariaDB (CLI) / SQLite-speil (web-PHP) · CageFS-begrensning omgås via HMAC-signert HTTP POST hvert minutt</div></div>
      <div class="tech-rad"><div class="tech-felt">Kursmåling</div><div class="tech-verdi"><code>data/kurstest.sqlite</code> · Separat fra strom.sqlite, aldri overskrevet av cron_export</div></div>
      <div class="tech-rad"><div class="tech-felt">Deploy</div><div class="tech-verdi">GitHub → webhook (<code>deploy/webhook.php</code>) → <code>httpdocs/strom/</code> (cage) · CLI-scripts lastes opp manuelt til real disk</div></div>
      <div class="tech-rad"><div class="tech-felt">Cron-scripts</div><div class="tech-verdi"><code>cron_export.php</code> (1 min) · <code>cron_pris.php</code> (30 min) · <code>cron_temp.php</code> (1 t) · <code>cron_sjekk.php</code> (5 min)</div></div>
      <div class="tech-rad"><div class="tech-felt">Nettleie-config</div><div class="tech-verdi">Elvia · Energiledd: <?= defined('NETTLEIE_ENERGILEDD') ? number_format(NETTLEIE_ENERGILEDD, 4, ',', '') . ' kr/kWh' : '—' ?> (inkl. forbruksavgift + mva) · Kapasitetstrinn i <code>config.php</code></div></div>
    </div>
  </div>

  <?php if (!empty($planlagt)): ?>
  <!-- ── Planlagte funksjoner ─────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Planlagt</span>
      <div class="section-rule"></div>
    </div>
    <ul class="plan-liste">
      <?php foreach ($planlagt as $p): ?>
      <li class="plan-rad">
        <span class="plan-nr"><?= htmlspecialchars($p['tittel']) ?></span>
        <div class="plan-tekst">
          <div class="plan-desc"><?= htmlspecialchars($p['beskrivelse']) ?></div>
        </div>
      </li>
      <?php endforeach; ?>
    </ul>
  </div>
  <?php endif; ?>

  <!-- ── Versjonslogg ─────────────────────────────────────────── -->
  <div class="seksjon">
    <div class="section-head">
      <span class="section-kicker">Versjonslogg</span>
      <div class="section-rule"></div>
    </div>
    <div class="versjon-liste">
      <?php foreach ($versjoner as $i => $v): ?>
      <div class="versjon-rad <?= $i === 0 ? 'siste' : '' ?>">
        <div>
          <span class="versjon-nr">v<?= htmlspecialchars($v['nr']) ?></span>
          <span class="versjon-dato"><?= htmlspecialchars($v['dato']) ?></span>
        </div>
        <div class="versjon-tittel"><?= htmlspecialchars($v['tittel']) ?></div>
        <ul class="versjon-nytt">
          <?php foreach ($v['nytt'] as $linje): ?>
          <li><?= htmlspecialchars($linje) ?></li>
          <?php endforeach; ?>
        </ul>
      </div>
      <?php endforeach; ?>
    </div>
  </div>

</main>
<footer>
  <div class="footer-inner">
    <span>lak.kvisle.no / strøm · v<?= VERSJON ?></span>
    <span>Lars Kvisle · Lars Arnesen Termonuklære Industrier</span>
  </div>
</footer>
</body>
</html>
