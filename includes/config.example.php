<?php
// Kopier til includes/config.php og fyll inn verdiene.
// config.php er ikke i git og skal aldri committes.

// Strom-database (separat fra portaldatabasen)
define('STROM_DB_HOST', 'localhost');
define('STROM_DB_PORT', 3306);
define('STROM_DB_NAME', 'strom');
define('STROM_DB_USER', 'DB_BRUKER_HER');
define('STROM_DB_PASS', 'DB_PASSORD_HER');

// Nøkkel for ingest-API (Bearer-token fra e12b)
// Generer med: php -r "echo bin2hex(random_bytes(32));"
define('STROM_INGEST_NOKKEL', 'TILFELDIG_LANG_NOKKEL_HER');

// Tibber API-token (for priser og forbruksdata)
define('TIBBER_TOKEN', 'TIBBER_TOKEN_HER');
define('TIBBER_HJEM_ID', '');  // hentes automatisk første gang hvis tomt

// Geografisk posisjon for temperaturdata (open-meteo)
define('STROM_LAT', '59.93');   // Lørenskog sentrum
define('STROM_LON', '10.96');

// E-post for driftvarsler
define('STROM_VARSLING_EPOST', 'lars@kvisle.no');

// Nettleie Elvia (oppdater ved tariffendring)
// Energiledd inkl. forbruksavgift og mva (kr/kWh)
define('NETTLEIE_ENERGILEDD', 0.4625);

// Kapasitetsledd – snittet av de 3 høyeste timene på 3 ulike dager (kr/mnd)
define('KAPASITETSLEDD_TRINN', [
    ['fra_kw' =>  0, 'til_kw' =>  2,  'kr' =>  153.75],
    ['fra_kw' =>  2, 'til_kw' =>  5,  'kr' =>  306.25],
    ['fra_kw' =>  5, 'til_kw' => 10,  'kr' =>  459.25],
    ['fra_kw' => 10, 'til_kw' => 15,  'kr' =>  612.00],
    ['fra_kw' => 15, 'til_kw' => 20,  'kr' =>  765.00],
    ['fra_kw' => 20, 'til_kw' => 25,  'kr' => 1072.00],
]);

// true = kvartersmåling (fremtidig Elvia-standard), false = timemåling (nå)
define('KAPASITET_KVARTERSMALING', false);

// HMAC-nøkkel for eksport cron_export.php → api/update_sqlite.php
// Generer med: php -r "echo bin2hex(random_bytes(32));"
define('STROM_EXPORT_SECRET', 'GENERER_OG_LIMS_INN_HER');

// Strømprisstøtte-terskel (kr/kWh eks. mva) – staten dekker 90% av overskudd
define('STROMSTOTTE_TERSKEL', 0.73);
