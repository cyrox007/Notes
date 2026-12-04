
CREATE TABLE IF NOT EXISTS `auto_fuel_forecast` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `fuel_system_id` BIGINT UNSIGNED NOT NULL,
    `capacity_milli` BIGINT UNSIGNED DEFAULT NULL,
    `rate_low_milli` BIGINT UNSIGNED DEFAULT NULL,
    `rate_high_milli` BIGINT UNSIGNED DEFAULT NULL,
    `level_refuel_id` BIGINT UNSIGNED DEFAULT NULL,
    `level_low_milli` BIGINT UNSIGNED DEFAULT NULL,
    `level_high_milli` BIGINT UNSIGNED DEFAULT NULL,
    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_forecast_system` (`fuel_system_id`),
    CONSTRAINT `ck_auto_forecast_capacity` CHECK (`capacity_milli` IS NULL OR `capacity_milli` > 0),
    CONSTRAINT `ck_auto_forecast_rate` CHECK (
        (`rate_low_milli` IS NULL AND `rate_high_milli` IS NULL)
        OR (`rate_low_milli` IS NOT NULL AND `rate_high_milli` IS NOT NULL AND `rate_low_milli` > 0
            AND `rate_low_milli` < `rate_high_milli`)
    ),
    CONSTRAINT `ck_auto_forecast_level` CHECK (
        (`level_low_milli` IS NULL AND `level_high_milli` IS NULL)
        OR (`capacity_milli` IS NOT NULL AND `level_low_milli` IS NOT NULL AND `level_high_milli` IS NOT NULL
            AND `level_low_milli` <= `level_high_milli` AND `level_high_milli` <= `capacity_milli`)
    ),
    CONSTRAINT `fk_auto_forecast_system` FOREIGN KEY (`fuel_system_id`) REFERENCES `auto_fuel_systems` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_forecast_refuel` FOREIGN KEY (`level_refuel_id`) REFERENCES `auto_refuels` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
