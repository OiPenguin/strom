<?php
// Engangsscript – patcher CageFS-synlig config.php med STROM_EXPORT_SECRET.
// Autentiseres med DEPLOY_SECRET fra .env.
// Slett etter bruk.

$env_fil = dirname(__DIR__) . '/.env';
$env = file_exists($env_fil) ? parse_ini_file($env_fil) : [];
$deploy_secret = $env['DEPLOY_SECRET'] ?? '';

$auth = $_GET['key'] ?? '';
if (!$auth || !$deploy_secret || !hash_equals($deploy_secret, $auth)) {
    http_response_code(403);
    exit('Autentiseringsfeil');
}

$config = dirname(__DIR__) . '/includes/config.php';
$innhold = @file_get_contents($config);

if ($innhold === false) {
    exit('Kunne ikke lese: ' . $config . ' | perms=' . substr(sprintf('%o', fileperms($config)), -4));
}

echo 'config_len=' . strlen($innhold) . '<br>';
echo 'har_export_secret=' . (strpos($innhold, 'STROM_EXPORT_SECRET') !== false ? 'ja' : 'nei') . '<br>';
echo 'realpath=' . realpath($config) . '<br>';

if (strpos($innhold, 'STROM_EXPORT_SECRET') !== false) {
    exit('Allerede definert – ingen endring.');
}

$strom_secret = '03de46133f3ab12e048610fdd741ff5e17483d5ce2d9af2627461814f35bf894';
$tillegg = "\ndefine('STROM_EXPORT_SECRET', '{$strom_secret}');\n";
$skrevet = file_put_contents($config, $innhold . $tillegg);

if ($skrevet === false) {
    exit('Skriving feilet – config.php er skrivebeskyttet fra web-PHP.');
}

echo 'OK: ' . $skrevet . ' bytes lagt til config.php';
