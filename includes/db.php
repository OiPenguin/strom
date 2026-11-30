<?php
// Laster strom-konfig og kobler til begge databaser.
// Inkluderes i alle strom-sider og API-endepunkter.

require_once __DIR__ . '/config.php';

// Strom-auth definerer session_start_sikker(), er_innlogget() og krev_innlogging()
// med strom-spesifikk redirect — lastes FØR portal-auth slik at portal-auth
// ikke overskriver funksjonene med portal-redirect.
require_once __DIR__ . '/strom_auth.php';

// Portal-auth lastes bare om session_start_sikker ikke allerede er definert
// (dvs. bare fra CLI-scripts som ikke har lastet strom_auth.php).
if (!function_exists('session_start_sikker')) {
    require_once dirname(dirname(__DIR__)) . '/_auth/funksjoner.php';
}

// Strom-database ($strom_pdo)
// CLI: MariaDB direkte (omgår CageFS-proxy).
// Web: SQLite-speil (CageFS blokkerer MySQL-socket fra LSPHP).
if (php_sapi_name() === 'cli') {
    try {
        $strom_pdo = new PDO(
            'mysql:host=' . STROM_DB_HOST . ';port=' . STROM_DB_PORT
            . ';dbname=' . STROM_DB_NAME . ';charset=utf8mb4',
            STROM_DB_USER,
            STROM_DB_PASS,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ]
        );
        $strom_pdo->exec("SET time_zone = '+00:00'");
    } catch (PDOException $e) {
        fwrite(STDERR, 'Strøm DB-feil: ' . $e->getMessage() . "\n");
        exit(1);
    }
} else {
    $sqlite_sti = dirname(__DIR__) . '/data/strom.sqlite';
    if (!is_file($sqlite_sti)) {
        http_response_code(503);
        die('Strøm-data ikke tilgjengelig ennå – cron_export.php har ikke kjørt.');
    }
    $strom_pdo = new PDO('sqlite:' . $sqlite_sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $strom_pdo->exec('PRAGMA journal_mode=WAL');
}
