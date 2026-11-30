<?php
// Engangsscript – nullstiller og re-seeder kurstest.sqlite fra kurs_config.php.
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

$sti = dirname(__DIR__) . '/data/kurstest.sqlite';
$db  = new PDO('sqlite:' . $sti, null, null, [
    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db->exec('PRAGMA journal_mode=WAL');

// Opprett tabeller om de ikke finnes
$db->exec('CREATE TABLE IF NOT EXISTS kurs (
    id       INTEGER PRIMARY KEY AUTOINCREMENT,
    navn     TEXT    NOT NULL,
    sikring  TEXT    NOT NULL DEFAULT "C16",
    fase     INTEGER,
    merknad  TEXT,
    aktiv    INTEGER NOT NULL DEFAULT 1,
    sortord  INTEGER NOT NULL DEFAULT 99
)');

$cols = array_column($db->query('PRAGMA table_info(kurs)')->fetchAll(), 'name');
if (!in_array('status',   $cols)) $db->exec("ALTER TABLE kurs ADD COLUMN status TEXT NOT NULL DEFAULT 'på'");
if (!in_array('av_grunn', $cols)) $db->exec('ALTER TABLE kurs ADD COLUMN av_grunn TEXT');
if (!in_array('av_siden', $cols)) $db->exec('ALTER TABLE kurs ADD COLUMN av_siden INTEGER');

$db->exec('CREATE TABLE IF NOT EXISTS kurstest (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    kurs_id       INTEGER NOT NULL,
    ts_av         INTEGER NOT NULL,
    ts_paa        INTEGER,
    watt_baseline REAL,
    watt_av       REAL,
    fall_w        INTEGER,
    stigning_w    INTEGER,
    estimat_w     INTEGER,
    i1_delta      REAL,
    i3_delta      REAL,
    kvalitet      TEXT NOT NULL DEFAULT "usikker",
    kommentar     TEXT,
    ignorert      INTEGER NOT NULL DEFAULT 0,
    ts_reg        INTEGER NOT NULL DEFAULT 0
)');

// Tøm eksisterende data
$db->exec('DELETE FROM kurstest');
$db->exec('DELETE FROM kurs');
$db->exec('DELETE FROM sqlite_sequence WHERE name IN ("kurs","kurstest")');

// Re-seed fra kurs_config.php (bypass opcache ved å lese fil direkte)
$konf_sti = dirname(__DIR__) . '/includes/kurs_config.php';
if (function_exists('opcache_invalidate')) opcache_invalidate($konf_sti, true);
$konf = require $konf_sti;
$ins  = $db->prepare('INSERT INTO kurs (navn, sikring, fase, merknad, aktiv, sortord) VALUES (?,?,?,?,?,?)');
$n = 0;
foreach ($konf as $k) {
    $ins->execute([
        $k['navn'],
        ($k['type'] ?? 'C') . (int)$k['A'],
        $k['fase'] ?: null,
        $k['merknad'] ?? '',
        ($k['aktiv'] ?? true) ? 1 : 0,
        $k['nr'] ?? 99,
    ]);
    $n++;
}

echo "OK: $n kurser skrevet til kurstest.sqlite<br>";
foreach ($konf as $k) {
    echo htmlspecialchars(sprintf('  Nr %2d: %s (%s%d A)%s',
        $k['nr'] ?? 0, $k['navn'], $k['type'] ?? 'C', $k['A'],
        ($k['aktiv'] ?? true) ? '' : ' [skjult]'
    )) . '<br>';
}
