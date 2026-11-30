<?php
// Midlertidig diagnostikk – slett etter bruk
require_once dirname(__DIR__) . '/includes/config.php';
$key = defined('STROM_EXPORT_SECRET') ? STROM_EXPORT_SECRET : '';
if (!$key || ($_GET['key'] ?? '') !== $key) {
    http_response_code(403); exit('Ingen tilgang');
}
?><!DOCTYPE html>
<html>
<head><meta charset="UTF-8">
<script src="/strom/static/chart.min.js"></script>
<style>
body{font-family:sans-serif;padding:20px}
#status{margin-bottom:20px;padding:10px;background:#f0f0f0}
.wrap{height:200px;position:relative;border:1px solid #ccc;margin-bottom:20px}
</style>
</head>
<body>
<div id="status">Laster...</div>

<h3>Test 1: Enkel bar-chart</h3>
<div class="wrap"><canvas id="c1"></canvas></div>

<h3>Test 2: Line-chart</h3>
<div class="wrap"><canvas id="c2"></canvas></div>

<h3>Test 3: PHP-data (siste strom_time fra SQLite)</h3>
<div class="wrap"><canvas id="c3"></canvas></div>

<pre id="debug"></pre>

<script>
var dbg = document.getElementById('debug');
var status = document.getElementById('status');

// Sjekk om Chart er definert
if (typeof Chart === 'undefined') {
    status.textContent = 'FEIL: Chart er ikke definert – chart.min.js lastet ikke?';
    status.style.background = '#fcc';
} else {
    status.textContent = 'Chart.js v' + Chart.version + ' er lastet.';
    status.style.background = '#cfc';

    try {
        new Chart(document.getElementById('c1'), {
            type: 'bar',
            data: {
                labels: ['Jan','Feb','Mar','Apr','Mai'],
                datasets: [{ data: [10, 25, 15, 30, 20], backgroundColor: '#1a2e1a' }]
            },
            options: { responsive: true, maintainAspectRatio: false }
        });
        dbg.textContent += 'Test 1: OK\n';
    } catch(e) { dbg.textContent += 'Test 1 FEIL: ' + e.message + '\n'; }

    try {
        new Chart(document.getElementById('c2'), {
            type: 'line',
            data: {
                labels: ['10:00','10:01','10:02','10:03','10:04'],
                datasets: [{ data: [3000, 3500, 2800, 4000, 3200], borderColor: '#1a2e1a', pointRadius: 0, fill: false }]
            },
            options: { responsive: true, maintainAspectRatio: false }
        });
        dbg.textContent += 'Test 2: OK\n';
    } catch(e) { dbg.textContent += 'Test 2 FEIL: ' + e.message + '\n'; }

    // Test 3: Real data from PHP
    var phpData = <?php
        $sq_sti = dirname(__DIR__) . '/data/strom.sqlite';
        $pdo2 = file_exists($sq_sti) ? new PDO('sqlite:'.$sq_sti, null, null, [PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]) : null;
        $rows = [];
        if ($pdo2) {
            $fra = time() - 86400;
            $r = $pdo2->prepare('SELECT ts, kwh FROM strom_time WHERE ts >= ? ORDER BY ts');
            $r->execute([$fra]);
            $rows = $r->fetchAll();
        }
        $labels = array_map(fn($r) => date('H:i', (int)$r['ts']), $rows);
        $vals   = array_map(fn($r) => round((float)$r['kwh']/1000, 3), $rows);
        echo json_encode(['labels' => $labels, 'vals' => $vals, 'count' => count($rows)]);
    ?>;
    dbg.textContent += 'PHP-data: ' + phpData.count + ' rader\n';
    if (phpData.count > 0) {
        dbg.textContent += 'Første verdi: ' + phpData.vals[0] + ' kWh\n';
        try {
            new Chart(document.getElementById('c3'), {
                type: 'bar',
                data: { labels: phpData.labels, datasets: [{ data: phpData.vals, backgroundColor: '#16a34a' }] },
                options: { responsive: true, maintainAspectRatio: false, scales: { y: { beginAtZero: true } } }
            });
            dbg.textContent += 'Test 3: OK\n';
        } catch(e) { dbg.textContent += 'Test 3 FEIL: ' + e.message + '\n'; }
    }
}
</script>
</body>
</html>
