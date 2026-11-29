<?php
// GitHub webhook – laster ned filer fra raw.githubusercontent.com.
// Erstatter git pull (shell_exec er deaktivert på denne serveren).
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$rot      = dirname(__DIR__);
$logg_fil = $rot . '/logs/deploy.log';

function logg(string $melding, string $fil): void {
    file_put_contents($fil, date('[Y-m-d H:i:s]') . ' ' . $melding . PHP_EOL, FILE_APPEND);
}

function wh_hent(string $url, array $ekstra_headers = []): string|false {
    $headers = array_merge(['User-Agent: PHP/strom-webhook'], $ekstra_headers);

    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'method'        => 'GET',
            'header'        => implode("\r\n", $headers),
            'timeout'       => 20,
            'ignore_errors' => true,
        ]]);
        $res = @file_get_contents($url, false, $ctx);
        if ($res !== false) {
            if (isset($http_response_header[0])) {
                preg_match('#HTTP/\d\S* (\d+)#', $http_response_header[0], $m);
                if ((int)($m[1] ?? 200) >= 400) return false;
            }
            return $res;
        }
    }

    if (function_exists('curl_exec')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $res  = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res !== false && $code < 400) return $res;
    }

    return false;
}

logg('Webhook mottatt', $logg_fil);

$env_fil = $rot . '/.env';
if (!file_exists($env_fil)) {
    logg('FEIL: .env ikke funnet på ' . $env_fil, $logg_fil);
    http_response_code(500);
    exit('.env ikke funnet');
}
foreach (file($env_fil, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $linje) {
    if ($linje[0] === '#' || !str_contains($linje, '=')) continue;
    [$nokkel, $verdi] = explode('=', $linje, 2);
    putenv(trim($nokkel) . '=' . trim($verdi));
}

$secret = getenv('DEPLOY_SECRET');
if (!$secret) {
    logg('FEIL: DEPLOY_SECRET ikke satt i .env', $logg_fil);
    http_response_code(500);
    exit('DEPLOY_SECRET ikke satt');
}

$github_token = getenv('GITHUB_TOKEN') ?: '';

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
    logg('Ikke main-branch – hopper over', $logg_fil);
    http_response_code(200);
    exit('Ikke main-branch');
}

$sha  = $data['after'] ?? 'main';
$repo = 'OiPenguin/strom';
$skip = ['includes/config.php', '.env'];

// Valgfri sekundær sti for CLI-scripts (real disk, utenfor CageFS).
// Sett CLI_ROT i .env til full disk-sti, f.eks.:
//   CLI_ROT=/var/www/vhosts/100791.webspace.stwcp.net/lak.kvisle.no/strom
$cli_rot = getenv('CLI_ROT') ?: '';

logg("Deployer SHA: {$sha}", $logg_fil);

$auth_headers = $github_token
    ? ['Accept: application/vnd.github+json', 'Authorization: Bearer ' . $github_token]
    : ['Accept: application/vnd.github+json'];

$tree_url  = "https://api.github.com/repos/{$repo}/git/trees/{$sha}?recursive=1";
$tree_json = wh_hent($tree_url, $auth_headers);

if ($tree_json === false) {
    logg('FEIL: Kunne ikke hente GitHub-tre', $logg_fil);
    http_response_code(500);
    exit('GitHub API-feil');
}

$tree_data = json_decode($tree_json, true);
if (!isset($tree_data['tree'])) {
    logg('FEIL: Ugyldig svar fra GitHub: ' . ($tree_data['message'] ?? ''), $logg_fil);
    http_response_code(500);
    exit('GitHub API-feil');
}

$ok_ant   = 0;
$feil_ant = 0;
$cli_ok   = 0;
$cli_feil = 0;

// CLI-prefixer som også skal skrives til real disk-sti (utenfor CageFS)
$cli_prefixer = ['scripts/', 'e12b/', 'includes/db.php', 'includes/config.example.php', 'includes/kurs_config.php', '_setup/'];

foreach ($tree_data['tree'] as $item) {
    if ($item['type'] !== 'blob') continue;
    if (in_array($item['path'], $skip, true)) continue;

    $full   = $rot . '/' . $item['path'];
    $parent = dirname($full);
    if (!is_dir($parent)) mkdir($parent, 0755, true);

    $raw     = "https://raw.githubusercontent.com/{$repo}/{$sha}/{$item['path']}";
    $innhold = wh_hent($raw, $github_token ? ['Authorization: Bearer ' . $github_token] : []);

    if ($innhold === false) {
        logg("FEIL nedlasting: {$item['path']}", $logg_fil);
        $feil_ant++;
        continue;
    }

    if (file_put_contents($full, $innhold) !== false) {
        $ok_ant++;
    } else {
        logg("FEIL skriving: {$item['path']}", $logg_fil);
        $feil_ant++;
    }

    // Skriv også til CLI-sti om satt og filen er et CLI-script
    if ($cli_rot) {
        $er_cli = false;
        foreach ($cli_prefixer as $prefix) {
            if (str_starts_with($item['path'], $prefix) || $item['path'] === $prefix) {
                $er_cli = true;
                break;
            }
        }
        if ($er_cli) {
            $cli_full   = $cli_rot . '/' . $item['path'];
            $cli_parent = dirname($cli_full);
            if (!is_dir($cli_parent)) mkdir($cli_parent, 0755, true);
            if (file_put_contents($cli_full, $innhold) !== false) {
                $cli_ok++;
            } else {
                logg("FEIL CLI-skriving: {$item['path']}", $logg_fil);
                $cli_feil++;
            }
        }
    }
}

$cli_melding = $cli_rot
    ? " · CLI: {$cli_ok} OK, {$cli_feil} feil"
    : ' · CLI_ROT ikke satt';

logg("Deploy ferdig: {$ok_ant} filer OK, {$feil_ant} feil{$cli_melding}", $logg_fil);

http_response_code(200);
echo "Deploy OK: {$ok_ant} filer · {$feil_ant} feil{$cli_melding}";
