CREATE TABLE IF NOT EXISTS `auto_fuel_systems` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `fuel_type` ENUM('gasoline','lpg','cng') NOT NULL,
    `fuel_unit` ENUM('l','kg','m3') NOT NULL,
    `title` VARCHAR(80) NOT NULL,
    `started_at` DATETIME NOT NULL,
    `ended_at` DATETIME DEFAULT NULL,
    `actor_user_id` INT DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_fuel_uid` (`uid`),
    KEY `idx_auto_fuel_vehicle_id` (`vehicle_id`,`id`),
    CONSTRAINT `fk_auto_fuel_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_fuel_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `ck_auto_fuel_unit` CHECK ((`fuel_type`='cng' AND `fuel_unit` IN ('kg','m3'))
        OR (`fuel_type` IN ('gasoline','lpg') AND `fuel_unit`='l')),
    CONSTRAINT `ck_auto_fuel_period` CHECK (`ended_at` IS NULL OR `ended_at` > `started_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_refuels` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `fuel_system_id` BIGINT UNSIGNED NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `occurred_at` DATETIME NOT NULL,
    `quantity_milli` BIGINT UNSIGNED NOT NULL,
    `fuel_unit` ENUM('l','kg','m3') NOT NULL,
    `cost_amount` DECIMAL(16,4) UNSIGNED DEFAULT NULL,
    `currency_code` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `odometer_m` BIGINT UNSIGNED NOT NULL,
    `trip_m` BIGINT UNSIGNED DEFAULT NULL,
    `distance_basis` ENUM('fuel_only','known_fuel','mostly_fuel','unknown') NOT NULL,
    `reset_confirmed` TINYINT(1) NOT NULL DEFAULT 0,
    `is_full` TINYINT(1) NOT NULL DEFAULT 0,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_refuel_uid` (`uid`),
    UNIQUE KEY `uq_auto_refuel_system_time` (`fuel_system_id`,`occurred_at`),
    CONSTRAINT `fk_auto_refuel_system` FOREIGN KEY (`fuel_system_id`) REFERENCES `auto_fuel_systems` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_refuel_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `ck_auto_refuel_amount` CHECK (`quantity_milli` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
