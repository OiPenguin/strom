<?php
// Laster strom-konfig og kobler til begge databaser.
// Inkluderes i alle strom-sider og API-endepunkter.

require_once __DIR__ . '/config.php';

// Portaldatabase ($pdo) – for lak_brukere og auth.
// Hoppes over om portal/index.php allerede lastet den (servermigrasjon-ruting).
if (!function_exists('session_start_sikker')) {
    require_once dirname(dirname(__DIR__)) . '/_auth/funksjoner.php';
}

// Strom-database ($strom_pdo) – for alle strom_*-tabeller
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
    http_response_code(500);
    error_log('Strøm DB-feil: ' . $e->getMessage());
    if (session_status() !== PHP_SESSION_ACTIVE) { @session_start(); }
    $detalj = (isset($_SESSION['bruker_rolle']) && $_SESSION['bruker_rolle'] === 'superadmin')
        ? ' ' . htmlspecialchars($e->getMessage())
        : '';
    die('Strom-databasefeil – sjekk includes/config.php.' . $detalj);
}
