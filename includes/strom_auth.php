<?php
// Strom-spesifikk autentisering — uavhengig av portal-auth.
// Definerer session_start_sikker(), er_innlogget() og krev_innlogging()
// slik at de støtter både portal-sesjon og strom-eget OTP/cookie.
// Inkluderes av db.php FØR portal-auth sjekkes.

function session_start_sikker(): void {
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

function er_innlogget(): bool {
    return !empty($_SESSION['bruker_id']) || !empty($_SESSION['strom_auth']);
}

function er_superadmin(): bool {
    return !empty($_SESSION['bruker_rolle']) && (int)$_SESSION['bruker_rolle'] >= 2;
}

function krev_innlogging(): void {
    if (!er_innlogget()) {
        strom_husk_meg_sjekk();
        if (!er_innlogget()) {
            $neste = urlencode($_SERVER['REQUEST_URI'] ?? '/strom/');
            header('Location: /strom/logg-inn.php?neste=' . $neste);
            exit;
        }
    }
}

function krev_superadmin(): void {
    krev_innlogging();
    if (!er_superadmin()) {
        http_response_code(403);
        die('Ingen tilgang.');
    }
}

// ── Auth-database (skrivbar SQLite, ikke overskrevet av cron_export) ──────
function strom_auth_pdo(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;
    $sti = dirname(__DIR__) . '/data/strom_auth.sqlite';
    $pdo = new PDO('sqlite:' . $sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("PRAGMA journal_mode=WAL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS strom_tokens (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        type      TEXT    NOT NULL,
        token     TEXT    NOT NULL UNIQUE,
        utloper   INTEGER NOT NULL,
        opprettet INTEGER NOT NULL DEFAULT (strftime('%s','now'))
    )");
    return $pdo;
}

// ── Husk meg (90-dagers cookie) ───────────────────────────────────────────
function strom_husk_meg_sjekk(): void {
    if (empty($_COOKIE['strom_husk_meg'])) return;
    $token = $_COOKIE['strom_husk_meg'];
    $db    = strom_auth_pdo();
    $r     = $db->prepare('SELECT id FROM strom_tokens WHERE type=? AND token=? AND utloper>?');
    $r->execute(['husk_meg', $token, time()]);
    if ($r->fetch()) {
        $_SESSION['strom_auth']  = true;
        $_SESSION['bruker_navn'] = 'Lars';
    } else {
        // Ugyldig eller utgått – slett cookie
        setcookie('strom_husk_meg', '', [
            'expires' => 1, 'path' => '/',
            'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
}

function strom_sett_husk_meg(): void {
    $token   = bin2hex(random_bytes(32));
    $utloper = time() + 90 * 24 * 3600;
    $secure  = isset($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $db      = strom_auth_pdo();
    $db->prepare('DELETE FROM strom_tokens WHERE type=? AND utloper<?')->execute(['husk_meg', time()]);
    $db->prepare('INSERT OR IGNORE INTO strom_tokens (type, token, utloper) VALUES (?,?,?)')->execute(['husk_meg', $token, $utloper]);
    setcookie('strom_husk_meg', $token, [
        'expires'  => $utloper,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// ── OTP ───────────────────────────────────────────────────────────────────
function strom_otp_lag(): void {
    $kode      = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $kode_hash = hash('sha256', $kode);
    $utloper   = time() + 10 * 60;

    $db = strom_auth_pdo();
    $db->prepare('DELETE FROM strom_tokens WHERE type=?')->execute(['otp']);
    $db->prepare('INSERT INTO strom_tokens (type, token, utloper) VALUES (?,?,?)')->execute(['otp', $kode_hash, $utloper]);

    $epost   = defined('STROM_VARSLING_EPOST') ? STROM_VARSLING_EPOST : '';
    $fra     = defined('STROM_FRA_EPOST')      ? STROM_FRA_EPOST      : $epost;
    $emne    = '=?UTF-8?B?' . base64_encode('Strøm E12b – innloggingskode: ' . $kode) . '?=';
    $melding = "Hei Lars,\n\nEngangskoden din for Strøm E12b er:\n\n    $kode\n\nKoden er gyldig i 10 minutter.\n\nHvis du ikke ba om denne koden kan du ignorere e-posten.\n";
    $headers = "From: $fra\r\nContent-Type: text/plain; charset=UTF-8\r\n";

    mail($epost, $emne, $melding, $headers);
}

function strom_otp_verifiser(string $kode_input): bool {
    $kode_input = preg_replace('/\s+/', '', $kode_input);
    if (!preg_match('/^\d{6}$/', $kode_input)) return false;
    $kode_hash = hash('sha256', $kode_input);

    $db = strom_auth_pdo();
    $r  = $db->prepare('SELECT id FROM strom_tokens WHERE type=? AND token=? AND utloper>?');
    $r->execute(['otp', $kode_hash, time()]);
    if (!$r->fetch()) return false;

    $db->prepare('DELETE FROM strom_tokens WHERE type=?')->execute(['otp']);
    return true;
}

// ── Innlogging / utlogging ────────────────────────────────────────────────
function strom_logg_inn(bool $husk_meg = false): void {
    session_regenerate_id(true);
    $_SESSION['strom_auth']  = true;
    $_SESSION['bruker_navn'] = 'Lars';
    if ($husk_meg) strom_sett_husk_meg();
}

function strom_logg_ut(): void {
    unset($_SESSION['strom_auth'], $_SESSION['bruker_navn']);
    setcookie('strom_husk_meg', '', [
        'expires' => 1, 'path' => '/',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    try {
        strom_auth_pdo()->prepare('DELETE FROM strom_tokens WHERE type=?')->execute(['husk_meg']);
    } catch (\Throwable) {}
}
