<?php
// Strom-spesifikk autentisering — uavhengig av portal-auth.
// Støtter flere brukere med OTP til brukerens egen e-post og 90-dagers cookie.
// Definerer session_start_sikker(), er_innlogget() og krev_innlogging()
// slik at portal-auth ikke overskriver disse med portal-redirect.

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

function er_strom_admin(): bool {
    // Strom-admin: logget inn via strom med rolle >= 1, ELLER via portal som superadmin
    if (!empty($_SESSION['strom_auth']) && !empty($_SESSION['strom_rolle']) && (int)$_SESSION['strom_rolle'] >= 1) return true;
    if (!empty($_SESSION['bruker_id']) && er_superadmin()) return true;
    return false;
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

function krev_strom_admin(): void {
    krev_innlogging();
    if (!er_strom_admin()) {
        http_response_code(403);
        die('Ingen tilgang – krever strom-administratorrolle.');
    }
}

// ── Auth-database ─────────────────────────────────────────────────────────
function strom_auth_pdo(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $sti = dirname(__DIR__) . '/data/strom_auth.sqlite';
    $pdo = new PDO('sqlite:' . $sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->exec("PRAGMA journal_mode=WAL");

    $pdo->exec("CREATE TABLE IF NOT EXISTS strom_brukere (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        navn      TEXT    NOT NULL,
        epost     TEXT    NOT NULL UNIQUE COLLATE NOCASE,
        aktiv     INTEGER NOT NULL DEFAULT 1,
        rolle     INTEGER NOT NULL DEFAULT 0,
        opprettet INTEGER NOT NULL DEFAULT (strftime('%s','now'))
    )");

    $pdo->exec("CREATE TABLE IF NOT EXISTS strom_tokens (
        id        INTEGER PRIMARY KEY AUTOINCREMENT,
        bruker_id INTEGER NOT NULL,
        type      TEXT    NOT NULL,
        token     TEXT    NOT NULL UNIQUE,
        utloper   INTEGER NOT NULL,
        opprettet INTEGER NOT NULL DEFAULT (strftime('%s','now'))
    )");

    // Migrering: gamle tokens uten bruker_id (fra v1 uten brukertabell)
    $cols = array_column($pdo->query('PRAGMA table_info(strom_tokens)')->fetchAll(), 'name');
    if (!in_array('bruker_id', $cols)) {
        $pdo->exec('ALTER TABLE strom_tokens ADD COLUMN bruker_id INTEGER NOT NULL DEFAULT 0');
    }

    // Seed første admin fra config om brukertabellen er tom
    $n = (int)$pdo->query('SELECT COUNT(*) FROM strom_brukere')->fetchColumn();
    if ($n === 0 && defined('STROM_VARSLING_EPOST') && STROM_VARSLING_EPOST !== '') {
        $pdo->prepare('INSERT OR IGNORE INTO strom_brukere (navn, epost, rolle) VALUES (?,?,1)')
            ->execute(['Lars', STROM_VARSLING_EPOST]);
    }

    return $pdo;
}

// ── Husk meg (90-dagers cookie) ───────────────────────────────────────────
function strom_husk_meg_sjekk(): void {
    if (empty($_COOKIE['strom_husk_meg'])) return;
    $token = $_COOKIE['strom_husk_meg'];
    $db    = strom_auth_pdo();

    $r = $db->prepare(
        'SELECT t.bruker_id, b.navn, b.rolle
         FROM strom_tokens t
         JOIN strom_brukere b ON b.id = t.bruker_id
         WHERE t.type=? AND t.token=? AND t.utloper>? AND b.aktiv=1'
    );
    $r->execute(['husk_meg', $token, time()]);
    $rad = $r->fetch();

    if ($rad) {
        $_SESSION['strom_auth']     = true;
        $_SESSION['strom_bruker_id'] = (int)$rad['bruker_id'];
        $_SESSION['strom_rolle']    = (int)$rad['rolle'];
        $_SESSION['bruker_navn']    = $rad['navn'];
    } else {
        setcookie('strom_husk_meg', '', [
            'expires' => 1, 'path' => '/',
            'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
        ]);
    }
}

function strom_sett_husk_meg(int $bruker_id): void {
    $token   = bin2hex(random_bytes(32));
    $utloper = time() + 90 * 24 * 3600;
    $secure  = isset($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $db      = strom_auth_pdo();
    $db->prepare('DELETE FROM strom_tokens WHERE bruker_id=? AND type=? AND utloper<?')
       ->execute([$bruker_id, 'husk_meg', time()]);
    $db->prepare('INSERT OR IGNORE INTO strom_tokens (bruker_id, type, token, utloper) VALUES (?,?,?,?)')
       ->execute([$bruker_id, 'husk_meg', $token, $utloper]);
    setcookie('strom_husk_meg', $token, [
        'expires'  => $utloper,
        'path'     => '/',
        'secure'   => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

// ── OTP ───────────────────────────────────────────────────────────────────
function strom_otp_lag(string $epost): bool {
    $db  = strom_auth_pdo();
    $r   = $db->prepare('SELECT id, navn FROM strom_brukere WHERE epost=? AND aktiv=1 COLLATE NOCASE LIMIT 1');
    $r->execute([trim($epost)]);
    $bruker = $r->fetch();
    if (!$bruker) return false;

    $kode      = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $kode_hash = hash('sha256', $kode);
    $utloper   = time() + 10 * 60;

    $db->prepare('DELETE FROM strom_tokens WHERE bruker_id=? AND type=?')
       ->execute([$bruker['id'], 'otp']);
    $db->prepare('INSERT INTO strom_tokens (bruker_id, type, token, utloper) VALUES (?,?,?,?)')
       ->execute([$bruker['id'], 'otp', $kode_hash, $utloper]);

    $fra     = defined('STROM_FRA_EPOST') ? STROM_FRA_EPOST : (defined('STROM_VARSLING_EPOST') ? STROM_VARSLING_EPOST : '');
    $emne    = '=?UTF-8?B?' . base64_encode('Strøm E12b – innloggingskode: ' . $kode) . '?=';
    $navn    = $bruker['navn'];
    $melding = "Hei $navn,\n\nEngangskoden din for Strøm E12b er:\n\n    $kode\n\nKoden er gyldig i 10 minutter.\n\nHvis du ikke ba om denne koden kan du ignorere e-posten.\n";
    $headers = "From: $fra\r\nContent-Type: text/plain; charset=UTF-8\r\n";

    mail(trim($epost), $emne, $melding, $headers);
    return true;
}

function strom_otp_verifiser(string $kode_input, int $bruker_id): bool {
    $kode_input = preg_replace('/\s+/', '', $kode_input);
    if (!preg_match('/^\d{6}$/', $kode_input)) return false;
    $kode_hash = hash('sha256', $kode_input);

    $db = strom_auth_pdo();
    $r  = $db->prepare('SELECT id FROM strom_tokens WHERE bruker_id=? AND type=? AND token=? AND utloper>?');
    $r->execute([$bruker_id, 'otp', $kode_hash, time()]);
    if (!$r->fetch()) return false;

    $db->prepare('DELETE FROM strom_tokens WHERE bruker_id=? AND type=?')
       ->execute([$bruker_id, 'otp']);
    return true;
}

// ── Innlogging / utlogging ────────────────────────────────────────────────
function strom_logg_inn(int $bruker_id, bool $husk_meg = false): void {
    $db  = strom_auth_pdo();
    $r   = $db->prepare('SELECT navn, rolle FROM strom_brukere WHERE id=? AND aktiv=1 LIMIT 1');
    $r->execute([$bruker_id]);
    $bruker = $r->fetch();
    if (!$bruker) return;

    session_regenerate_id(true);
    $_SESSION['strom_auth']      = true;
    $_SESSION['strom_bruker_id'] = $bruker_id;
    $_SESSION['strom_rolle']     = (int)$bruker['rolle'];
    $_SESSION['bruker_navn']     = $bruker['navn'];
    if ($husk_meg) strom_sett_husk_meg($bruker_id);
}

function strom_logg_ut(): void {
    $bruker_id = $_SESSION['strom_bruker_id'] ?? null;
    unset($_SESSION['strom_auth'], $_SESSION['strom_bruker_id'], $_SESSION['strom_rolle'], $_SESSION['bruker_navn']);
    setcookie('strom_husk_meg', '', [
        'expires' => 1, 'path' => '/',
        'secure' => true, 'httponly' => true, 'samesite' => 'Lax',
    ]);
    if ($bruker_id) {
        try {
            strom_auth_pdo()->prepare('DELETE FROM strom_tokens WHERE bruker_id=? AND type=?')
                ->execute([$bruker_id, 'husk_meg']);
        } catch (\Throwable) {}
    }
}

// ── Brukeradministrasjon (admin-bruk) ─────────────────────────────────────
function strom_bruker_id_fra_epost(string $epost): ?int {
    $db = strom_auth_pdo();
    $r  = $db->prepare('SELECT id FROM strom_brukere WHERE epost=? AND aktiv=1 COLLATE NOCASE LIMIT 1');
    $r->execute([trim($epost)]);
    $id = $r->fetchColumn();
    return $id !== false ? (int)$id : null;
}

function strom_legg_til_bruker(string $navn, string $epost, int $rolle = 0): array {
    $navn  = trim($navn);
    $epost = strtolower(trim($epost));
    if (!$navn || !filter_var($epost, FILTER_VALIDATE_EMAIL)) {
        return ['feil' => 'Navn og gyldig e-postadresse er påkrevd.'];
    }
    $db = strom_auth_pdo();
    try {
        $db->prepare('INSERT INTO strom_brukere (navn, epost, rolle) VALUES (?,?,?)')
           ->execute([$navn, $epost, min(1, max(0, $rolle))]);
        return ['ok' => true, 'id' => (int)$db->lastInsertId()];
    } catch (\PDOException $e) {
        if (str_contains($e->getMessage(), 'UNIQUE')) return ['feil' => 'E-postadressen er allerede registrert.'];
        return ['feil' => 'Databasefeil.'];
    }
}

function strom_slett_bruker(int $id): void {
    $db = strom_auth_pdo();
    $db->prepare('DELETE FROM strom_tokens WHERE bruker_id=?')->execute([$id]);
    $db->prepare('DELETE FROM strom_brukere WHERE id=?')->execute([$id]);
}

function strom_toggle_aktiv(int $id): void {
    strom_auth_pdo()->prepare('UPDATE strom_brukere SET aktiv = 1 - aktiv WHERE id=?')->execute([$id]);
}
