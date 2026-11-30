<?php
// Engangsscript – slett etter bruk
if (function_exists('opcache_reset')) {
    opcache_reset();
    echo 'OPcache tømt';
} else {
    echo 'OPcache ikke tilgjengelig';
}
