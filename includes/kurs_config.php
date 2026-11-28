<?php
// Kursregister for sikringsskapet.
// Oppdater via Claude Code eller Plesk-editor.
//
// fase: 1 = L1, 2 = L2, 3 = L3, null = trefase / ukjent
// A: sikringsstørrelse i ampere
// aktiv: false = ikke vis i oversikten

return [
    ['navn' => 'Lys 1',               'fase' => 1,    'A' => 10, 'info' => '',              'aktiv' => true],
    ['navn' => 'Lys 2',               'fase' => 2,    'A' => 10, 'info' => '',              'aktiv' => true],
    ['navn' => 'Lys 3',               'fase' => 3,    'A' => 10, 'info' => '',              'aktiv' => true],
    ['navn' => 'Stikkontakter 1',     'fase' => 1,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Stikkontakter 2',     'fase' => 2,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Stikkontakter 3',     'fase' => 3,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Kjøkken',             'fase' => 1,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Komfyr',              'fase' => null, 'A' => 20, 'info' => '3-fase',        'aktiv' => true],
    ['navn' => 'Varmtvannsbereder',   'fase' => 2,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Vaskemaskin/tørk',    'fase' => 3,    'A' => 16, 'info' => '',              'aktiv' => true],
    ['navn' => 'Varmepumpe',          'fase' => null, 'A' => 16, 'info' => '3-fase',        'aktiv' => true],
    ['navn' => 'EL-bil lader',        'fase' => null, 'A' => 32, 'info' => 'Juster ved behov', 'aktiv' => true],
];
