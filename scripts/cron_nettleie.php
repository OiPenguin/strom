<?php
declare(strict_types=1);
/**
 * Henter Elvia nettleietariff fra fri-nettleie-prosjektet (GitHub) og lagrer cache.
 * Kjøres én gang daglig fra Plesk Scheduled Tasks:
 *   /opt/plesk/php/8.3/bin/php /var/www/.../strom/scripts/cron_nettleie.php
 */
require_once dirname(__DIR__) . '/includes/config.php';

$cache_fil = dirname(__DIR__) . '/data/nettleie_cache.json';
$debug_fil = dirname(__DIR__) . '/data/nettleie_debug.txt';
$yaml_url  = 'https://raw.githubusercontent.com/kraftsystemet/fri-nettleie/main/tariffer/elvia.yml';

// El-avgift + Enova-avgift, excl. mva (øre/kWh) – oppdater ved statsbudsjettet
// Beregnet slik at: (yaml_nettleie + EL_AVGIFT_ORE) × 1,25 = faktisk totalpris inkl. mva
// Verifisert mot Elvia.no (dag 46,40 øre / natt 31,40 øre) for perioden 2026-07-01
$el_avgift_ore = defined('EL_AVGIFT_ORE_EXCL_MVA') ? (float)EL_AVGIFT_ORE_EXCL_MVA : 8.13;

echo date('d.m.Y H:i:s') . " – cron_nettleie: henter Elvia tariff\n";

$ch = curl_init($yaml_url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_USERAGENT      => 'strom-nettleie/1.0',
]);
$raw  = (string)curl_exec($ch);
$kode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err  = curl_error($ch);
curl_close($ch);

file_put_contents($debug_fil, date('d.m.Y H:i:s') . " HTTP $kode\n$raw\n", LOCK_EX);

if ($kode !== 200 || !$raw) {
    echo "FEIL: HTTP $kode – $err\n";
    exit(1);
}

// Hent sist_oppdatert fra YAML-headeren
preg_match("/sist_oppdatert:\s*'([\d-]+)'/", $raw, $m_oppdatert);
$sist_oppdatert = $m_oppdatert[1] ?? 'ukjent';

// Del inn i tariff-blokker (separert av "  - kundegrupper: ")
$blokker = explode("\n  - kundegrupper:\n", $raw);
array_shift($blokker); // fjern header

$dato_naa = date('Y-m-d');
$gjeldende_blokk = $neste_blokk = null;
$gjeldende_fra = $gjeldende_til = $neste_fra = null;

foreach ($blokker as $blokk) {
    // Første linje er kundegrupper-listen
    $eol = (int)strpos($blokk, "\n");
    $kg  = substr($blokk, 0, $eol);
    if (!str_contains($kg, 'husholdning')) continue;

    preg_match("/gyldig_fra:\s*'([\d-]+)'/", $blokk, $m_fra);
    preg_match("/gyldig_til:\s*'([\d-]+)'/", $blokk, $m_til);
    $fra = $m_fra[1] ?? null;
    $til = $m_til[1] ?? null;
    if (!$fra) continue;

    $er_gjeldende = $fra <= $dato_naa && ($til === null || $til > $dato_naa);
    $er_neste     = $fra > $dato_naa && ($neste_fra === null || $fra < $neste_fra);

    if ($er_gjeldende) {
        $gjeldende_blokk = $blokk;
        $gjeldende_fra   = $fra;
        $gjeldende_til   = $til;
    } elseif ($er_neste) {
        $neste_blokk = $blokk;
        $neste_fra   = $fra;
    }
}

if (!$gjeldende_blokk) {
    echo "FEIL: Fant ikke gjeldende husholdning-tariff for $dato_naa\n";
    exit(1);
}

function parse_tariff(string $blokk, float $el_avgift_ore): array
{
    // Energiledd: grunnpris (natt) og virkedag-topp (dag) – begge i øre/kWh excl. alle avgifter
    preg_match('/grunnpris:\s*([\d.]+)/', $blokk, $m_e);
    $natt_ore = isset($m_e[1]) ? (float)$m_e[1] : 0.0;
    preg_match('/unntak:.*?pris:\s*([\d.]+)/s', $blokk, $m_u);
    $dag_ore = isset($m_u[1]) ? (float)$m_u[1] : $natt_ore;

    // Totalpris inkl. el-avgift+Enova og mva
    $dag_kr  = round(($dag_ore  + $el_avgift_ore) * 1.25 / 100, 4);
    $natt_kr = round(($natt_ore + $el_avgift_ore) * 1.25 / 100, 4);

    // Fastledd (kapasitetsledd): pris i NOK/år excl. mva → kr/mnd = pris * 1.25 / 12
    preg_match_all('/- terskel:\s*(\d+)\s*\n\s*pris:\s*(\d+)/', $blokk, $m_t);
    $kapasitetsledd = [];
    $terskler = $m_t[1] ?? [];
    $priser   = $m_t[2] ?? [];
    for ($i = 0; $i < count($terskler); $i++) {
        $kapasitetsledd[] = [
            'fra_kw' => (int)$terskler[$i],
            'til_kw' => isset($terskler[$i + 1]) ? (int)$terskler[$i + 1] : 999,
            'kr'     => round((int)$priser[$i] * 1.25 / 12, 2),
        ];
    }

    return compact('dag_kr', 'natt_kr', 'kapasitetsledd');
}

$g = parse_tariff($gjeldende_blokk, $el_avgift_ore);

$cache = [
    'ts'                   => time(),
    'elvia_sist_oppdatert' => $sist_oppdatert,
    'periode_fra'          => $gjeldende_fra,
    'periode_til'          => $gjeldende_til,
    'energiledd_dag_kr'    => $g['dag_kr'],
    'energiledd_natt_kr'   => $g['natt_kr'],
    'kapasitetsledd'       => $g['kapasitetsledd'],
    'kilde'                => 'fri-nettleie/github',
];

if ($neste_blokk) {
    $n = parse_tariff($neste_blokk, $el_avgift_ore);
    $cache['neste_tariff_fra']         = $neste_fra;
    $cache['neste_energiledd_dag_kr']  = $n['dag_kr'];
    $cache['neste_energiledd_natt_kr'] = $n['natt_kr'];
    $cache['neste_kapasitetsledd']     = $n['kapasitetsledd'];
}

file_put_contents($cache_fil, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);

// POST cache til web-endepunkt slik at web-PHP (CageFS-laget) også får oppdatert fil
if (defined('STROM_EXPORT_SECRET') && STROM_EXPORT_SECRET) {
    $json_cache = json_encode($cache, JSON_UNESCAPED_UNICODE);
    $sig = hash_hmac('sha256', $json_cache, STROM_EXPORT_SECRET);
    $nl_url = defined('STROM_WEB_URL')
        ? STROM_WEB_URL . '/api/update_nettleie.php'
        : 'https://lak.kvisle.no/strom/api/update_nettleie.php';
    $ch = curl_init($nl_url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $json_cache,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Export-Sig: ' . $sig,
        ],
    ]);
    $nl_svar = (string)curl_exec($ch);
    $nl_kode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($nl_kode !== 200) {
        echo "ADVARSEL: Klarte ikke oppdatere CageFS-cache (HTTP $nl_kode): $nl_svar\n";
    }
}

// Utskrift
echo "Periode:  $gjeldende_fra" . ($gjeldende_til ? " – $gjeldende_til" : '+') . "\n";
printf("Dag:      %.2f øre/kWh\n", $g['dag_kr'] * 100);
printf("Natt:     %.2f øre/kWh\n", $g['natt_kr'] * 100);
echo "Trinn:\n";
foreach ($g['kapasitetsledd'] as $t) {
    printf("  %3d–%3d kW → %7.2f kr/mnd\n", $t['fra_kw'], $t['til_kw'], $t['kr']);
}
if ($neste_blokk) {
    echo "\nNeste tariff fra: $neste_fra\n";
    printf("  Dag: %.2f øre/kWh  Natt: %.2f øre/kWh\n",
        $cache['neste_energiledd_dag_kr'] * 100,
        $cache['neste_energiledd_natt_kr'] * 100);
}
echo "\nFerdig – cache skrevet til data/nettleie_cache.json\n";
