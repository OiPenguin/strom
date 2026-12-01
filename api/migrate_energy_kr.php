<?php
// Engangsscript: legger til energy_kr-kolonne i strom_pris (MariaDB).
// Kall én gang: https://lak.kvisle.no/strom/api/migrate_energy_kr.php?key=<DEPLOY_SECRET>
// Slett deretter scriptet fra repo.

$env = parse_ini_file(dirname(__DIR__) . '/.env') ?: [];
$secret = $env['DEPLOY_SECRET'] ?? '';
if (!$secret || ($_GET['key'] ?? '') !== $secret) {
    http_response_code(403);
    exit('Ugyldig nøkkel');
}

require_once dirname(__DIR__) . '/includes/config.php';

try {
    $pdo = new PDO(
        'mysql:host=' . STROM_DB_HOST . ';port=' . STROM_DB_PORT
        . ';dbname=' . STROM_DB_NAME . ';charset=utf8mb4',
        STROM_DB_USER, STROM_DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (PDOException $e) {
    http_response_code(500);
    exit('DB-feil: ' . $e->getMessage());
}

$cols = $pdo->query("SHOW COLUMNS FROM strom_pris LIKE 'energy_kr'")->fetchAll();
if (!empty($cols)) {
    echo "energy_kr finnes allerede – ingen endring nødvendig.\n";
    exit;
}

$pdo->exec('ALTER TABLE strom_pris ADD COLUMN energy_kr FLOAT NULL');
echo "OK: energy_kr-kolonne lagt til i strom_pris.\n";
