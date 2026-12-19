<?php
// Logg ut fra strom (sletter strom-sesjon og 90-dagers cookie).
require_once __DIR__ . '/includes/strom_auth.php';
session_start_sikker();
strom_logg_ut();
header('Location: /strom/logg-inn.php');
exit;
