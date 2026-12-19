-- strom-database: alle tabeller
-- Kjøres én gang mot strom-databasen.
-- All tid lagres i UTC. Datoer vises i Europe/Oslo i UI.

CREATE TABLE IF NOT EXISTS `strom_raa` (
  `ts`        BIGINT        NOT NULL,
  `watt`      SMALLINT      NOT NULL,
  `kwh_i_dag` FLOAT         NOT NULL,
  `i1`        FLOAT         NULL,
  `i3`        FLOAT         NULL,
  `u1`        FLOAT         NULL,
  `u2`        FLOAT         NULL,
  `u3`        FLOAT         NULL,
  PRIMARY KEY (`ts`),
  KEY `idx_ts` (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_minutt` (
  `ts`         INT UNSIGNED  NOT NULL,
  `n`          SMALLINT      NOT NULL,
  `watt_snitt` SMALLINT      NOT NULL,
  `watt_min`   SMALLINT      NOT NULL,
  `watt_maks`  SMALLINT      NOT NULL,
  `i1_snitt`   FLOAT         NULL,
  `i1_maks`    FLOAT         NULL,
  `i3_snitt`   FLOAT         NULL,
  `i3_maks`    FLOAT         NULL,
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_time` (
  `ts`         INT UNSIGNED  NOT NULL,
  `kwh`        FLOAT         NOT NULL,
  `watt_snitt` SMALLINT      NOT NULL,
  `watt_lav`   SMALLINT      NOT NULL,
  `watt_topp`  SMALLINT      NOT NULL,
  `i1_snitt`   FLOAT         NULL,
  `i3_snitt`   FLOAT         NULL,
  `n_min`      TINYINT       NOT NULL,
  `kilde`      ENUM('pulse','nettselskap','tibber') NOT NULL DEFAULT 'pulse',
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_dogn` (
  `dato`      DATE          NOT NULL,
  `kwh`       FLOAT         NOT NULL,
  `grunnlast` SMALLINT      NULL,
  `topp`      SMALLINT      NULL,
  `utetemp`   FLOAT         NULL,
  `kostnad`   FLOAT         NULL,
  PRIMARY KEY (`dato`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_trinn` (
  `ts`         BIGINT        NOT NULL,
  `endring_w`  SMALLINT      NOT NULL,
  `watt_for`   SMALLINT      NOT NULL,
  `watt_etter` SMALLINT      NOT NULL,
  `endring_i1` FLOAT         NULL,
  `endring_i3` FLOAT         NULL,
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_pris` (
  `ts`        INT UNSIGNED  NOT NULL,
  `kr`        FLOAT         NOT NULL,
  `nivaa`     VARCHAR(20)   NULL,
  `energy_kr` FLOAT         NULL,
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_temp` (
  `ts`      INT UNSIGNED  NOT NULL,
  `temp`    FLOAT         NOT NULL,
  `nedbor`  DOUBLE        NULL,
  `vind_ms` DOUBLE        NULL,
  PRIMARY KEY (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_notat` (
  `id`        INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  `ts`        INT UNSIGNED  NOT NULL,
  `tekst`     TEXT          NOT NULL,
  `opprettet` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_ts` (`ts`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `strom_kurs` (
  `nr`           TINYINT UNSIGNED  NOT NULL,
  `navn`         VARCHAR(100)      NOT NULL,
  `sikring`      VARCHAR(20)       NOT NULL,
  `type_vern`    VARCHAR(50)       NOT NULL DEFAULT '',
  `poler`        TINYINT           NOT NULL DEFAULT 2,
  `spenning`     SMALLINT          NOT NULL DEFAULT 230,
  `fasemonster`  ENUM('I1','I3','I1+I3','ukjent') NOT NULL DEFAULT 'ukjent',
  `merknad`      TEXT              NULL,
  `prioritet`    TINYINT           NOT NULL DEFAULT 3,
  `type_last`    ENUM('fast','termostat','automatikk','sjelden') NOT NULL DEFAULT 'fast',
  `test_ikke`    TINYINT(1)        NOT NULL DEFAULT 0,
  PRIMARY KEY (`nr`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `strom_kurstest` (
  `id`             INT UNSIGNED        NOT NULL AUTO_INCREMENT,
  `kurs_nr`        TINYINT UNSIGNED    NOT NULL,
  `ts_av`          INT UNSIGNED        NULL,
  `ts_paa`         INT UNSIGNED        NULL,
  `ts_av_funnet`   INT UNSIGNED        NULL,
  `ts_paa_funnet`  INT UNSIGNED        NULL,
  `fall_w`         SMALLINT            NULL,
  `stigning_w`     SMALLINT            NULL,
  `estimat_w`      SMALLINT            NULL,
  `fasemonster`    ENUM('I1','I3','I1+I3','ukjent') NULL,
  `kvalitet`       ENUM('god','usikker','feilet') NOT NULL DEFAULT 'usikker',
  `flagg`          SET('oppstartstopp','energitest','utdrag_mangler') NOT NULL DEFAULT '',
  `utetemp`        FLOAT               NULL,
  `kommentar`      TEXT                NULL,
  `ignorert`       TINYINT(1)          NOT NULL DEFAULT 0,
  `registrert`     DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_kurs` (`kurs_nr`),
  KEY `idx_tid`  (`ts_av`),
  CONSTRAINT `fk_kurstest_kurs`
    FOREIGN KEY (`kurs_nr`) REFERENCES `strom_kurs` (`nr`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `strom_kurstest_utdrag` (
  `kurstest_id`  INT UNSIGNED  NOT NULL,
  `ts`           BIGINT        NOT NULL,
  `watt`         SMALLINT      NOT NULL,
  `i1`           FLOAT         NULL,
  `i3`           FLOAT         NULL,
  PRIMARY KEY (`kurstest_id`, `ts`),
  CONSTRAINT `fk_utdrag_test`
    FOREIGN KEY (`kurstest_id`) REFERENCES `strom_kurstest` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `strom_status` (
  `nokkel`    VARCHAR(50)   NOT NULL,
  `verdi`     TEXT          NOT NULL,
  `oppdatert` DATETIME      NOT NULL DEFAULT CURRENT_TIMESTAMP
                            ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`nokkel`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
