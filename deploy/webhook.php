<?php
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$rot      = realpath(__DIR__ . '/..');
$logg_fil = $rot . '/logs/deploy.log';

function logg(string $melding, string $fil): void {
    file_put_contents($fil, date('[Y-m-d H:i:s]') . ' ' . $melding . PHP_EOL, FILE_APPEND);
}

logg('Webhook mottatt', $logg_fil);

$env_fil = $rot . '/.env';
if (file_exists($env_fil)) {
    foreach (file($env_fil, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linje) {
        if ($linje[0] === '#' || !str_contains($linje, '=')) continue;
        [$nokkel, $verdi] = explode('=', $linje, 2);
        putenv(trim($nokkel) . '=' . trim($verdi));
    }
    logg('.env lastet fra ' . $env_fil, $logg_fil);
} else {
    logg('FEIL: .env ikke funnet på ' . $env_fil, $logg_fil);
    http_response_code(500);
    exit('.env ikke funnet');
}

$secret = getenv('DEPLOY_SECRET');
if (!$secret) {
    logg('FEIL: DEPLOY_SECRET ikke satt', $logg_fil);
    http_response_code(500);
    exit('DEPLOY_SECRET ikke satt');
}

$signatur  = $_SERVER['HTTP_X_HUB_SIGNATURE_256'] ?? '';
$kropp     = file_get_contents('php://input');
$forventet = 'sha256=' . hash_hmac('sha256', $kropp, $secret);

if (!hash_equals($forventet, $signatur)) {
    logg('FEIL: Ugyldig signatur', $logg_fil);
    http_response_code(403);
    exit('Ugyldig signatur');
}

$data = json_decode($kropp, true);
if (($data['ref'] ?? '') !== 'refs/heads/main') {
    logg('Ikke main-branch, hopper over', $logg_fil);
    http_response_code(200);
    exit('Ikke main-branch, ingen deploy');
}

logg('Kjører git pull...', $logg_fil);

$kommando = 'cd ' . escapeshellarg($rot) . ' && git pull origin main 2>&1';
if (function_exists('shell_exec') && !in_array('shell_exec', array_map('trim', explode(',', ini_get('disable_functions'))))) {
    $utdata = shell_exec($kommando);
} elseif (function_exists('exec')) {
    exec($kommando, $linjer);
    $utdata = implode("\n", $linjer);
} else {
    $utdata = 'Feil: shell_exec og exec er deaktivert på denne serveren';
}

logg('git pull: ' . trim((string)$utdata), $logg_fil);

http_response_code(200);
echo 'Deploy OK';
