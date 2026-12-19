<?php
declare(strict_types=1);
// Mottaker for cron_nettleie.php – skriver nettleie_cache.json til CageFS-laget.
// Kalles via HTTP POST fra CLI-cron (utenfor CageFS) med HMAC-signert JSON-body.
require_once dirname(__DIR__) . '/includes/config.php';

$body = (string)file_get_contents('php://input');
$sig_innkommende = $_SERVER['HTTP_X_EXPORT_SIG'] ?? '';
if (!hash_equals(hash_hmac('sha256', $body, STROM_EXPORT_SECRET), $sig_innkommende)) {
    http_response_code(403);
    exit('Ugyldig signatur');
}

$cache = json_decode($body, true);
if (!is_array($cache) || !isset($cache['ts'])) {
    http_response_code(400);
    exit('Ugyldig data');
}

$sti = dirname(__DIR__) . '/data/nettleie_cache.json';
file_put_contents($sti, json_encode($cache, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX);
echo 'OK';
