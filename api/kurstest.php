<?php
// API for kursmåling: start/stopp test, kurs-CRUD, analyse.
// Returnerer JSON. Kalles fra kurs.php via fetch().

require_once dirname(__DIR__) . '/includes/db.php';
session_start_sikker();
krev_innlogging();

header('Content-Type: application/json; charset=utf-8');

try {
    $ksq = ksq_init();
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode(['feil' => 'Databasefeil: ' . $e->getMessage()]);
    exit;
}

$action = $_REQUEST['action'] ?? '';

// --- GET-endepunkter ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    switch ($action) {
        case 'live':
            echo json_encode(live_data($strom_pdo));
            break;
        case 'status':
            echo json_encode(hent_status($ksq, $strom_pdo));
            break;
        default:
            http_response_code(400);
            echo json_encode(['feil' => 'Ukjent action']);
    }
    exit;
}

// --- POST-endepunkter ---
$inn = json_decode(file_get_contents('php://input'), true) ?: $_POST;
$action = $inn['action'] ?? $action;

$admin_actions = ['kurs_add', 'kurs_update', 'kurs_delete'];
if (in_array($action, $admin_actions) && !er_strom_admin()) {
    http_response_code(403);
    echo json_encode(['feil' => 'Ingen tilgang – krever admin.']);
    exit;
}

switch ($action) {
    case 'kurs_add':
        echo json_encode(kurs_add($ksq, $inn));
        break;
    case 'kurs_update':
        echo json_encode(kurs_update($ksq, $inn));
        break;
    case 'kurs_delete':
        echo json_encode(kurs_delete($ksq, (int)($inn['id'] ?? 0)));
        break;
    case 'test_start':
        echo json_encode(test_start($ksq, $strom_pdo, (int)($inn['kurs_id'] ?? 0)));
        break;
    case 'test_stopp':
        echo json_encode(test_stopp($ksq, $strom_pdo, (int)($inn['test_id'] ?? 0)));
        break;
    case 'test_slett':
        echo json_encode(test_slett($ksq, (int)($inn['test_id'] ?? 0)));
        break;
    case 'test_avbryt':
        echo json_encode(test_avbryt($ksq, (int)($inn['test_id'] ?? 0)));
        break;
    case 'kurs_merk_av':
        echo json_encode(kurs_merk_av($ksq, (int)($inn['id'] ?? 0), $inn['grunn'] ?? 'annet'));
        break;
    case 'kurs_merk_paa':
        echo json_encode(kurs_merk_paa($ksq, (int)($inn['id'] ?? 0)));
        break;
    default:
        http_response_code(400);
        echo json_encode(['feil' => 'Ukjent action']);
}

// ═══════════════════════════════════════════════════════
// Databaseinitalisering
// ═══════════════════════════════════════════════════════

function ksq_init(): PDO
{
    $data_dir = dirname(__DIR__) . '/data';
    if (!is_dir($data_dir)) {
        mkdir($data_dir, 0755, true);
    }
    $sti = $data_dir . '/kurstest.sqlite';
    $db  = new PDO('sqlite:' . $sti, null, null, [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db->exec('PRAGMA journal_mode=WAL');

    $db->exec('CREATE TABLE IF NOT EXISTS kurs (
        id       INTEGER PRIMARY KEY AUTOINCREMENT,
        navn     TEXT    NOT NULL,
        sikring  TEXT    NOT NULL DEFAULT "B16",
        fase     INTEGER,
        merknad  TEXT,
        aktiv    INTEGER NOT NULL DEFAULT 1,
        sortord  INTEGER NOT NULL DEFAULT 99
    )');

    // Legg til status-kolonner om de mangler (migrering av eksisterende DB)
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

    // Frø fra kurs_config.php om tabellen er tom
    $n = (int)$db->query('SELECT COUNT(*) FROM kurs')->fetchColumn();
    if ($n === 0) {
        try {
            $konf = require dirname(__DIR__) . '/includes/kurs_config.php';
            $ins  = $db->prepare('INSERT INTO kurs (navn, sikring, fase, merknad, aktiv, sortord) VALUES (?,?,?,?,?,?)');
            foreach ($konf as $i => $k) {
                $ins->execute([
                    $k['navn'],
                    ($k['type'] ?? 'C') . (int)$k['A'],
                    $k['fase'] ?: null,
                    $k['merknad'] ?? '',
                    ($k['aktiv'] ?? true) ? 1 : 0,
                    $k['nr'] ?? ($i + 1),
                ]);
            }
        } catch (\Throwable) {}
    }

    return $db;
}

// ═══════════════════════════════════════════════════════
// Hjelpere
// ═══════════════════════════════════════════════════════

function median(array $arr): ?float
{
    $arr = array_values(array_filter($arr, fn($v) => $v !== null && is_numeric($v)));
    if (empty($arr)) return null;
    sort($arr);
    $n = count($arr);
    return $n % 2 === 0
        ? ($arr[$n / 2 - 1] + $arr[$n / 2]) / 2.0
        : (float)$arr[intdiv($n, 2)];
}

function minutt_vindu(PDO $strom_pdo, int $fra, int $til): array
{
    $s = $strom_pdo->prepare(
        'SELECT watt_snitt, i1_snitt, i3_snitt FROM strom_minutt WHERE ts >= ? AND ts <= ? ORDER BY ts'
    );
    $s->execute([$fra, $til]);
    $rader = $s->fetchAll();
    if (!empty($rader)) return $rader;

    // Fallback: strom_raa (ts i millisekunder)
    $s = $strom_pdo->prepare(
        'SELECT watt AS watt_snitt, i1 AS i1_snitt, i3 AS i3_snitt
         FROM strom_raa WHERE ts/1000 >= ? AND ts/1000 <= ? ORDER BY ts'
    );
    $s->execute([$fra, $til]);
    return $s->fetchAll();
}

function beste_estimat(PDO $ksq, int $kurs_id): ?array
{
    $rader = $ksq->prepare(
        'SELECT estimat_w, kvalitet FROM kurstest
         WHERE kurs_id = ? AND ignorert = 0 AND estimat_w > 0
         ORDER BY ts_reg DESC'
    );
    $rader->execute([$kurs_id]);
    $data = $rader->fetchAll();
    if (empty($data)) return null;

    $vektet_sum = $vekt_sum = 0.0;
    $n_god = 0;
    $verdier = [];
    foreach ($data as $r) {
        $v = (float)$r['estimat_w'];
        $w = $r['kvalitet'] === 'god' ? 1.0 : 0.5;
        $vektet_sum += $v * $w;
        $vekt_sum   += $w;
        if ($r['kvalitet'] === 'god') $n_god++;
        $verdier[] = $v;
    }
    $snitt = $vekt_sum > 0 ? (int)round($vektet_sum / $vekt_sum) : null;

    // Standardavvik
    $std = null;
    if (count($verdier) > 1) {
        $m   = array_sum($verdier) / count($verdier);
        $var = array_sum(array_map(fn($x) => ($x - $m) ** 2, $verdier)) / count($verdier);
        $std = (int)round(sqrt($var));
    }

    return [
        'estimat_w' => $snitt,
        'std_w'     => $std,
        'n_tester'  => count($data),
        'n_god'     => $n_god,
    ];
}

// ═══════════════════════════════════════════════════════
// GET-handlere
// ═══════════════════════════════════════════════════════

function live_data(PDO $strom_pdo): array
{
    $r = $strom_pdo->query(
        'SELECT ts, watt, i1, i3, u1, u3 FROM strom_raa ORDER BY ts DESC LIMIT 1'
    )->fetch();
    if (!$r) return ['ts' => null, 'watt' => null];

    $i1 = $r['i1'];
    $i3 = $r['i3'];
    if ($i1 === null) {
        // Siste rad er et kortformat-telegram uten fasedata – bruk siste utvidede
        $rp = $strom_pdo->query(
            'SELECT i1, i3 FROM strom_raa WHERE i1 IS NOT NULL ORDER BY ts DESC LIMIT 1'
        )->fetch();
        if ($rp) { $i1 = $rp['i1']; $i3 = $rp['i3']; }
    }

    return [
        'ts'   => (int)($r['ts'] / 1000),
        'watt' => (int)$r['watt'],
        'i1'   => $i1 !== null ? round((float)$i1, 2) : null,
        'i3'   => $i3 !== null ? round((float)$i3, 2) : null,
    ];
}

function hent_status(PDO $ksq, PDO $strom_pdo): array
{
    $live     = live_data($strom_pdo);
    $aktiv    = $ksq->query(
        'SELECT kt.*, k.navn, k.sikring, k.fase
         FROM kurstest kt JOIN kurs k ON k.id = kt.kurs_id
         WHERE kt.ts_paa IS NULL AND kt.ignorert = 0
         ORDER BY kt.ts_av DESC LIMIT 1'
    )->fetch() ?: null;

    $kursliste = $ksq->query(
        'SELECT *, sortord AS nr FROM kurs WHERE aktiv = 1 ORDER BY sortord, id'
    )->fetchAll();

    foreach ($kursliste as &$k) {
        $k['estimat'] = beste_estimat($ksq, (int)$k['id']);
        $k['siste_tester'] = $ksq->prepare(
            'SELECT id, ts_av, ts_paa, estimat_w, kvalitet, ignorert
             FROM kurstest WHERE kurs_id = ? ORDER BY ts_reg DESC LIMIT 5'
        );
        $k['siste_tester']->execute([$k['id']]);
        $k['siste_tester'] = $k['siste_tester']->fetchAll();
    }
    unset($k);

    return ['live' => $live, 'aktiv_test' => $aktiv, 'kurser' => $kursliste];
}

// ═══════════════════════════════════════════════════════
// Kurs-CRUD
// ═══════════════════════════════════════════════════════

function kurs_add(PDO $ksq, array $inn): array
{
    $navn    = trim($inn['navn'] ?? '');
    $sikring = trim($inn['sikring'] ?? 'B16');
    $fase    = ($inn['fase'] !== '' && $inn['fase'] !== null) ? (int)$inn['fase'] : null;
    $merknad = trim($inn['merknad'] ?? '');
    if (!$navn) return ['feil' => 'Navn mangler'];

    $sortord = (int)($ksq->query('SELECT COALESCE(MAX(sortord),0)+1 FROM kurs')->fetchColumn());
    $ksq->prepare('INSERT INTO kurs (navn, sikring, fase, merknad, sortord) VALUES (?,?,?,?,?)')
        ->execute([$navn, $sikring, $fase, $merknad ?: null, $sortord]);
    return ['ok' => true, 'id' => (int)$ksq->lastInsertId()];
}

function kurs_update(PDO $ksq, array $inn): array
{
    $id = (int)($inn['id'] ?? 0);
    if (!$id) return ['feil' => 'ID mangler'];
    $navn    = trim($inn['navn'] ?? '');
    $sikring = trim($inn['sikring'] ?? 'B16');
    $fase    = ($inn['fase'] !== '' && $inn['fase'] !== null) ? (int)$inn['fase'] : null;
    $merknad = trim($inn['merknad'] ?? '');
    if (!$navn) return ['feil' => 'Navn mangler'];
    $ksq->prepare('UPDATE kurs SET navn=?, sikring=?, fase=?, merknad=? WHERE id=?')
        ->execute([$navn, $sikring, $fase, $merknad ?: null, $id]);
    return ['ok' => true];
}

function kurs_delete(PDO $ksq, int $id): array
{
    if (!$id) return ['feil' => 'ID mangler'];
    $ksq->prepare('DELETE FROM kurstest WHERE kurs_id = ?')->execute([$id]);
    $ksq->prepare('DELETE FROM kurs WHERE id = ?')->execute([$id]);
    return ['ok' => true];
}

// ═══════════════════════════════════════════════════════
// Testarbeidsflyt
// ═══════════════════════════════════════════════════════

function test_start(PDO $ksq, PDO $strom_pdo, int $kurs_id): array
{
    if (!$kurs_id) return ['feil' => 'Kurs-ID mangler'];

    // Avbryt evt. eksisterende åpen test
    $ksq->prepare('UPDATE kurstest SET ignorert=1 WHERE ts_paa IS NULL AND ignorert=0')
        ->execute();

    $ts_av = time();
    $ksq->prepare('INSERT INTO kurstest (kurs_id, ts_av, ts_reg) VALUES (?,?,?)')
        ->execute([$kurs_id, $ts_av, $ts_av]);

    $test_id = (int)$ksq->lastInsertId();
    $live    = live_data($strom_pdo);

    return ['ok' => true, 'test_id' => $test_id, 'ts_av' => $ts_av, 'watt_naa' => $live['watt']];
}

function test_stopp(PDO $ksq, PDO $strom_pdo, int $test_id): array
{
    if (!$test_id) return ['feil' => 'Test-ID mangler'];
    $test = $ksq->query("SELECT * FROM kurstest WHERE id = $test_id")->fetch();
    if (!$test) return ['feil' => 'Test ikke funnet'];
    if ($test['ts_paa']) return ['feil' => 'Test allerede fullført'];

    $ts_paa = time();
    $ts_av  = (int)$test['ts_av'];
    $varighet = $ts_paa - $ts_av;

    if ($varighet < 90) {
        return ['feil' => 'For kort test – vent minst 90 sekunder etter utkobling'];
    }

    $ksq->prepare('UPDATE kurstest SET ts_paa = ? WHERE id = ?')
        ->execute([$ts_paa, $test_id]);

    return analyser_test($ksq, $strom_pdo, $test_id, $ts_av, $ts_paa);
}

function test_avbryt(PDO $ksq, int $test_id): array
{
    $ksq->prepare('UPDATE kurstest SET ignorert=1 WHERE id=?')->execute([$test_id]);
    return ['ok' => true];
}

function test_slett(PDO $ksq, int $test_id): array
{
    $ksq->prepare('UPDATE kurstest SET ignorert=1 WHERE id=?')->execute([$test_id]);
    return ['ok' => true];
}

function kurs_merk_av(PDO $ksq, int $id, string $grunn): array
{
    if (!$id) return ['feil' => 'ID mangler'];
    $gyldige = ['feil', 'sparing', 'arbeid', 'annet'];
    if (!in_array($grunn, $gyldige)) $grunn = 'annet';
    // Avbryt eventuel aktiv test for denne kursen
    $ksq->prepare("UPDATE kurstest SET ignorert=1 WHERE kurs_id=? AND ts_paa IS NULL AND ignorert=0")
        ->execute([$id]);
    $ksq->prepare("UPDATE kurs SET status='av', av_grunn=?, av_siden=? WHERE id=?")
        ->execute([$grunn, time(), $id]);
    return ['ok' => true];
}

function kurs_merk_paa(PDO $ksq, int $id): array
{
    if (!$id) return ['feil' => 'ID mangler'];
    $ksq->prepare("UPDATE kurs SET status='på', av_grunn=NULL, av_siden=NULL WHERE id=?")
        ->execute([$id]);
    return ['ok' => true];
}

// ═══════════════════════════════════════════════════════
// Analysealgoritme
// ═══════════════════════════════════════════════════════

function analyser_test(PDO $ksq, PDO $strom_pdo, int $test_id, int $ts_av, int $ts_paa): array
{
    // Vindu 1: Baseline – 10 min til 1 min FØR utkobling
    $basis_rader = minutt_vindu($strom_pdo, $ts_av - 600, $ts_av - 60);

    // Vindu 2: Ute-tilstand – 2 min etter utkobling til 1 min før innkobling
    $off_eom   = min($ts_paa - 60, $ts_av + 900);
    $av_rader  = minutt_vindu($strom_pdo, $ts_av + 120, $off_eom);

    // Vindu 3: Etter innkobling – 1 min til 8 min etter innkobling
    $paa_rader = minutt_vindu($strom_pdo, $ts_paa + 60, $ts_paa + 480);

    if (empty($basis_rader) || empty($av_rader)) {
        $ksq->prepare('UPDATE kurstest SET kvalitet="feilet" WHERE id=?')->execute([$test_id]);
        return ['ok' => false, 'kvalitet' => 'feilet', 'grunn' => 'Ikke nok måledata i tidsvinduet'];
    }

    $watt_baseline = median(array_column($basis_rader, 'watt_snitt'));
    $watt_av       = median(array_column($av_rader,    'watt_snitt'));
    $fall_w        = (int)round($watt_baseline - $watt_av);

    // Fasemåling
    $i1_b = median(array_column($basis_rader, 'i1_snitt'));
    $i3_b = median(array_column($basis_rader, 'i3_snitt'));
    $i1_a = median(array_column($av_rader,    'i1_snitt'));
    $i3_a = median(array_column($av_rader,    'i3_snitt'));

    $i1_delta = ($i1_b !== null && $i1_a !== null) ? round($i1_b - $i1_a, 2) : null;
    $i3_delta = ($i3_b !== null && $i3_a !== null) ? round($i3_b - $i3_a, 2) : null;

    // Stigning ved innkobling
    $stigning_w = null;
    if (!empty($paa_rader)) {
        $watt_paa   = median(array_column($paa_rader, 'watt_snitt'));
        $stigning_w = (int)round($watt_paa - $watt_av);
    }

    // Beste estimat og kvalitet
    $støy = $fall_w <= 0; // negativt fall = annen last overdøvet målingen
    if (!$støy && $stigning_w !== null && $stigning_w > 0) {
        // Både fall og stigning positive – kombiner
        $diff_rel  = abs($fall_w - $stigning_w) / max(1, ($fall_w + $stigning_w) / 2.0);
        $estimat_w = (int)round($fall_w * 0.6 + $stigning_w * 0.4);
        $n_ok      = count($basis_rader) >= 3 && count($av_rader) >= 2;
        $kvalitet  = ($diff_rel < 0.20 && $n_ok) ? 'god' : 'usikker';
    } elseif ($støy && $stigning_w !== null && $stigning_w > 30) {
        // Fall forurenset av støy, men stigning ved innkobling er pålitelig
        $estimat_w = $stigning_w;
        $kvalitet  = count($paa_rader) >= 2 ? 'usikker' : 'feilet';
    } elseif (!$støy && $fall_w > 30 && count($basis_rader) >= 2 && count($av_rader) >= 1) {
        $estimat_w = $fall_w;
        $kvalitet  = 'usikker';
    } else {
        $estimat_w = 0;
        $kvalitet  = 'feilet';
    }

    if ($estimat_w <= 0) { $estimat_w = 0; $kvalitet = 'feilet'; }

    $ksq->prepare(
        'UPDATE kurstest SET watt_baseline=?, watt_av=?, fall_w=?, stigning_w=?,
         estimat_w=?, i1_delta=?, i3_delta=?, kvalitet=? WHERE id=?'
    )->execute([
        $watt_baseline, $watt_av, $fall_w, $stigning_w,
        $estimat_w, $i1_delta, $i3_delta, $kvalitet, $test_id,
    ]);

    // Oppdater fasemonster på kursen om ny info
    if ($i1_delta !== null || $i3_delta !== null) {
        oppdater_fasemonster($ksq, $strom_pdo, $test_id, $i1_delta, $i3_delta);
    }

    // Hent akkumulert estimat
    $kurs_id = (int)$ksq->query("SELECT kurs_id FROM kurstest WHERE id = $test_id")->fetchColumn();
    $akk     = beste_estimat($ksq, $kurs_id);

    $grunn = null;
    if ($kvalitet === 'feilet') {
        if ($støy && ($stigning_w === null || $stigning_w <= 30)) {
            $grunn = 'Annen last overdøvet målingen (fall: ' . $fall_w . ' W). Gjør testen på nytt uten at andre store apparater starter samtidig.';
        } elseif ($estimat_w === 0 && $fall_w <= 0) {
            $grunn = 'Ingen målbar endring i forbruket. Sjekk at riktig sikring ble slått av.';
        }
    }

    return [
        'ok'          => true,
        'fall_w'      => $fall_w,
        'stigning_w'  => $stigning_w,
        'estimat_w'   => $estimat_w,
        'kvalitet'    => $kvalitet,
        'grunn'       => $grunn,
        'akkumulert'  => $akk,
        'n_basis'     => count($basis_rader),
        'n_av'        => count($av_rader),
    ];
}

function oppdater_fasemonster(PDO $ksq, PDO $strom_pdo, int $test_id, ?float $i1d, ?float $i3d): void
{
    $terskel = 0.3;
    $i1_aktiv = $i1d !== null && abs($i1d) > $terskel;
    $i3_aktiv = $i3d !== null && abs($i3d) > $terskel;
    if (!$i1_aktiv && !$i3_aktiv) return;

    $fase = match(true) {
        $i1_aktiv && !$i3_aktiv  => 1,
        !$i1_aktiv && $i3_aktiv  => 3,
        default                  => null,
    };
    if ($fase === null) return;

    $kurs_id = (int)$ksq->query("SELECT kurs_id FROM kurstest WHERE id = $test_id")->fetchColumn();
    $ksq->prepare('UPDATE kurs SET fase = ? WHERE id = ? AND (fase IS NULL OR fase != ?)')
        ->execute([$fase, $kurs_id, $fase]);
}
