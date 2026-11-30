<?php
// Kursregister for sikringsskapet – Eikeveien 12b, 1470 Lørenskog
// Kilde: Kursfortegnelse ajourført 14.04.2024
// Oppdater via Claude Code. Endringer krever kjøring av api/reset_kurs.php for å slå inn i kurstest.sqlite.
//
// nr:       kursnummer fra kursfortegnelse (brukes som sortord)
// type:     verntype (C = kursvern type C)
// A:        sikringsstørrelse i ampere
// fase:     1 = L1, 2 = L2, 3 = L3, null = trefase / ukjent
// aktiv:    false = skjul i oversikten
// merknad:  tilleggsinformasjon om kursens innhold

return [
    ['nr' => 1,  'navn' => 'Spisestue, TV-stue',             'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => 'Ikke lesekrok',                                                                                 'aktiv' => true],
    ['nr' => 2,  'navn' => 'Platetopp kjøkken',              'type' => 'C', 'A' => 20, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 3,  'navn' => 'Lys/stikk fellesarealer',        'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => 'Yttergang, gang, soverom ×3, TV-krok, router, wc yttergang, bad, lys trapp, persienner, markise', 'aktiv' => true],
    ['nr' => 4,  'navn' => 'Oppvaskmaskin',                  'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 5,  'navn' => 'Kjellerstue + boder',            'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => 'Lys og stikk kjellerstue, sykkelbod, hagebod',                                                  'aktiv' => true],
    ['nr' => 6,  'navn' => 'Kontor kjeller / varmepumpe?',   'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => 'Lys kontor kjeller, viftekonvektor?, lys og stikk storbod/arbeidsbod',                          'aktiv' => true],
    ['nr' => 7,  'navn' => 'Vaskemaskin',                    'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 8,  'navn' => 'Vaskerom / kjeller / boder',     'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => 'Vaskerom, gang kjeller, matbod, klesbod, bad kjeller, varmekabler kjellerbad, fryser, kjøleskap i matbod', 'aktiv' => true],
    ['nr' => 9,  'navn' => 'Kloakkpumpe',                    'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => 'Ikke slå av uten grunn',                                                                        'aktiv' => true],
    ['nr' => 10, 'navn' => 'Overvannspumpe',                 'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => 'Ikke slå av uten grunn',                                                                        'aktiv' => true],
    ['nr' => 11, 'navn' => 'Varmekabler kjeller',            'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 12, 'navn' => 'Display kloakk/overvann',        'type' => 'C', 'A' => 10, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => false],
    ['nr' => 13, 'navn' => 'Tom kurs (C25)',                 'type' => 'C', 'A' => 25, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => false],
    ['nr' => 14, 'navn' => 'Tom kurs (C16)',                 'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => false],
    ['nr' => 15, 'navn' => 'Garasje',                        'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => 'Garasje og mer – sjekk innhold',                                                                'aktiv' => true],
    ['nr' => 16, 'navn' => 'Elbillader',                     'type' => 'C', 'A' => 32, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 17, 'navn' => 'Varmepumpe kompressor',          'type' => 'C', 'A' => 16, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 18, 'navn' => 'Varmepumpe tilskuddsvarme',      'type' => 'C', 'A' => 20, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 19, 'navn' => 'Stekeovn',                       'type' => 'C', 'A' => 15, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 20, 'navn' => 'Microbølgeovn',                  'type' => 'C', 'A' => 15, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
    ['nr' => 21, 'navn' => 'Kjøkken stikk/lys, kjøleskap',  'type' => 'C', 'A' => 15, 'fase' => null, 'merknad' => '',                                                                                               'aktiv' => true],
];
