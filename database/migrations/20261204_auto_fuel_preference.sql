
CREATE TABLE IF NOT EXISTS `auto_fuel_preferences` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `primary_system_id` BIGINT UNSIGNED DEFAULT NULL,
    `secondary_system_id` BIGINT UNSIGNED DEFAULT NULL,
    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_fuel_preference_vehicle` (`vehicle_id`),
    CONSTRAINT `fk_auto_preference_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_preference_primary` FOREIGN KEY (`primary_system_id`) REFERENCES `auto_fuel_systems` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_auto_preference_secondary` FOREIGN KEY (`secondary_system_id`) REFERENCES `auto_fuel_systems` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
