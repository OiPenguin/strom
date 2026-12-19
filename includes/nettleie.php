<?php
declare(strict_types=1);

/**
 * Nettleie-hjelper: leser data/nettleie_cache.json (skrevet av scripts/cron_nettleie.php).
 * Faller tilbake til config-konstanter om cache mangler eller er gammel.
 */

function nettleie_hent_cache(): ?array
{
    $fil = __DIR__ . '/../data/nettleie_cache.json';
    if (!file_exists($fil)) return null;
    $data = json_decode((string)file_get_contents($fil), true);
    if (!$data || !isset($data['ts'])) return null;
    if ((time() - (int)$data['ts']) > 86400 * 2) return null; // 2 dagers TTL
    return $data;
}

/** Energiledd for nåværende tidspunkt (dag/natt-bevisst). */
function nettleie_energiledd_naa(?array $cache = null): float
{
    if ($cache === null) $cache = nettleie_hent_cache();
    if ($cache && isset($cache['energiledd_dag_kr'], $cache['energiledd_natt_kr'])) {
        return _nettleie_er_dag() ? (float)$cache['energiledd_dag_kr'] : (float)$cache['energiledd_natt_kr'];
    }
    return defined('NETTLEIE_ENERGILEDD') ? (float)NETTLEIE_ENERGILEDD : 0.4625;
}

/** Energiledd for et historisk tidspunkt (dag/natt-bevisst, brukes i kostnadsløkker). */
function nettleie_energiledd_for_ts(int $ts, ?array $cache = null): float
{
    if ($cache === null) $cache = nettleie_hent_cache();
    if ($cache && isset($cache['energiledd_dag_kr'], $cache['energiledd_natt_kr'])) {
        return _nettleie_er_dag_ts($ts) ? (float)$cache['energiledd_dag_kr'] : (float)$cache['energiledd_natt_kr'];
    }
    return defined('NETTLEIE_ENERGILEDD') ? (float)NETTLEIE_ENERGILEDD : 0.4625;
}

/** Kapasitetsledd-trinn fra cache eller config. */
function nettleie_kapasitetsledd(?array $cache = null): array
{
    if ($cache === null) $cache = nettleie_hent_cache();
    if ($cache && !empty($cache['kapasitetsledd'])) return $cache['kapasitetsledd'];
    return defined('KAPASITETSLEDD_TRINN') ? KAPASITETSLEDD_TRINN : [];
}

/** Er nå en virkedags-peak-time (man–fre 06–21)? */
function _nettleie_er_dag(): bool
{
    $dt   = new DateTimeImmutable('now', new DateTimeZone('Europe/Oslo'));
    $time = (int)$dt->format('G');
    $dag  = (int)$dt->format('N'); // 1=man, 7=søn
    return $dag <= 5 && $time >= 6 && $time < 21;
}

/** Er et Unix-tidspunkt i peak-time? */
function _nettleie_er_dag_ts(int $ts): bool
{
    $dt   = (new DateTimeImmutable('@' . $ts))->setTimezone(new DateTimeZone('Europe/Oslo'));
    $time = (int)$dt->format('G');
    $dag  = (int)$dt->format('N');
    return $dag <= 5 && $time >= 6 && $time < 21;
}
