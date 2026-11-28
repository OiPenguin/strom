<?php
// Midlertidig diagnostikk – slett etter bruk
header('Content-Type: text/plain; charset=utf-8');

echo "=== PHP FILESYSTEM PATHS ===\n";
echo "__FILE__:    " . __FILE__ . "\n";
echo "__DIR__:     " . __DIR__ . "\n";
echo "getcwd():    " . getcwd() . "\n";
echo "realpath(.): " . realpath('.') . "\n";
echo "\n";

echo "=== STROM ROT (dirname(__DIR__)) ===\n";
$rot = __DIR__;
echo "rot: $rot\n";
echo "\n";

echo "=== FILER I ROT ===\n";
foreach (glob($rot . '/*') ?: [] as $f) {
    echo ($f) . (is_dir($f) ? '/' : '') . "\n";
}
echo "\n";

echo "=== FILER I scripts/ ===\n";
foreach (glob($rot . '/scripts/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== FILER I logs/ ===\n";
foreach (glob($rot . '/logs/*') ?: [] as $f) {
    echo basename($f) . "\n";
}
echo "\n";

echo "=== deploy.log ===\n";
$logg = $rot . '/logs/deploy.log';
if (file_exists($logg)) {
    echo file_get_contents($logg);
} else {
    echo "IKKE FUNNET: $logg\n";
}
