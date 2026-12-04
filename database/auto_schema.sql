CREATE TABLE IF NOT EXISTS `auto_vehicles` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `owner_user_id` INT DEFAULT NULL,
    `title` VARCHAR(120) NOT NULL,
    `usage_mode` ENUM('personal','fleet') NOT NULL,
    `time_zone` VARCHAR(64) CHARACTER SET ascii NOT NULL,
    `currency_code` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `archived` TINYINT(1) NOT NULL DEFAULT 0,
    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_vehicle_uid` (`uid`),
    KEY `idx_auto_vehicles_owner_archived_id` (`owner_user_id`,`archived`,`id`),
    CONSTRAINT `fk_auto_vehicles_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_vehicle_assignments` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT DEFAULT NULL,
    `role` ENUM('family','manager','driver') NOT NULL,
    `can_view_finance` TINYINT(1) NOT NULL DEFAULT 0,
    `assigned_by` INT DEFAULT NULL,
    `started_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `ended_at` DATETIME(6) DEFAULT NULL,
    `active_marker` TINYINT DEFAULT 1,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_active_assignment` (`vehicle_id`,`user_id`,`active_marker`),
    KEY `idx_auto_assignment_account` (`user_id`,`active_marker`,`vehicle_id`),
    CONSTRAINT `ck_auto_assignment_timing` CHECK (
        (`ended_at` IS NULL AND `active_marker` IS NOT NULL AND `active_marker`=1)
        OR (`ended_at` IS NOT NULL AND `active_marker` IS NULL)
    ),
    CONSTRAINT `fk_auto_assignments_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_assignments_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_auto_assignments_actor` FOREIGN KEY (`assigned_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_vehicle_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `event_type` ENUM('created','renamed','assigned','revoked','archived','restored') NOT NULL,
    `subject_user_id` INT DEFAULT NULL,
    `version` BIGINT UNSIGNED NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_vehicle_event_version` (`vehicle_id`,`version`),
    CONSTRAINT `fk_auto_events_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_events_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_auto_events_subject` FOREIGN KEY (`subject_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `permissions` (`code`,`module_id`,`description`)
VALUES ('auto.use','auto','Доступ к автомобильному журналу по текущим правам');
INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id,p.id FROM `roles` r JOIN `permissions` p ON p.code='auto.use'
WHERE r.code IN ('user','admin','superadmin');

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
CREATE TABLE IF NOT EXISTS `auto_maintenance` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `kind` ENUM('service','repair','part','expense','lpg_install','lpg_tune','lpg_service','lpg_repair','lpg_inspection') NOT NULL,
    `title` VARCHAR(160) NOT NULL,
    `occurred_at` DATETIME NOT NULL,
    `odometer_m` BIGINT UNSIGNED NOT NULL,
    `due_on` DATE DEFAULT NULL,
    `due_odometer_m` BIGINT UNSIGNED DEFAULT NULL,
    `cost_amount` DECIMAL(16,4) UNSIGNED DEFAULT NULL,
    `currency_code` CHAR(3) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_maintenance_uid` (`uid`),
    KEY `idx_auto_maintenance_vehicle_time` (`vehicle_id`,`occurred_at`,`id`),
    CONSTRAINT `fk_auto_maintenance_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_maintenance_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
    CONSTRAINT `ck_auto_maintenance_odometer` CHECK (`due_odometer_m` IS NULL OR `due_odometer_m` > `odometer_m`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS `auto_maintenance_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `maintenance_id` BIGINT UNSIGNED NOT NULL,
    `link_kind` ENUM('file','event') NOT NULL,
    `target_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_maintenance_link` (`maintenance_id`,`link_kind`,`target_uid`),
    CONSTRAINT `fk_auto_maintenance_link_entry` FOREIGN KEY (`maintenance_id`) REFERENCES `auto_maintenance` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_maintenance_link_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `auto_maintenance_reminders` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `maintenance_id` BIGINT UNSIGNED NOT NULL,
    `sent_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_maintenance_reminder` (`maintenance_id`),
    KEY `idx_auto_maintenance_unsent` (`sent_at`,`id`),
    CONSTRAINT `fk_auto_maintenance_reminder_entry` FOREIGN KEY (`maintenance_id`) REFERENCES `auto_maintenance` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `auto_maintenance_reminders` (`maintenance_id`)
SELECT `id` FROM `auto_maintenance` WHERE `due_on` IS NOT NULL OR `due_odometer_m` IS NOT NULL;

CREATE TABLE IF NOT EXISTS `auto_odometer_events` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `vehicle_id` BIGINT UNSIGNED NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `vehicle_version` BIGINT UNSIGNED NOT NULL,
    `event_type` ENUM('refuel_corrected','maintenance_corrected','replaced') NOT NULL,
    `entry_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `occurred_at` DATETIME NOT NULL,
    `old_odometer_m` BIGINT UNSIGNED NOT NULL,
    `new_odometer_m` BIGINT UNSIGNED NOT NULL,
    `reason` VARCHAR(240) NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_odometer_version` (`vehicle_id`,`vehicle_version`),
    KEY `idx_auto_odometer_type_at` (`vehicle_id`,`event_type`,`occurred_at`),
    CONSTRAINT `ck_auto_odometer_entry` CHECK (
        (`event_type`='replaced' AND `entry_uid` IS NULL)
        OR (`event_type`<>'replaced' AND `entry_uid` IS NOT NULL AND `old_odometer_m`<>`new_odometer_m`)
    ),
    CONSTRAINT `fk_auto_odometer_vehicle` FOREIGN KEY (`vehicle_id`) REFERENCES `auto_vehicles` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_odometer_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

CREATE TABLE IF NOT EXISTS `auto_refuel_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `refuel_id` BIGINT UNSIGNED NOT NULL,
    `target_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_refuel_link` (`refuel_id`,`target_uid`),
    CONSTRAINT `fk_auto_refuel_links_entry` FOREIGN KEY (`refuel_id`) REFERENCES `auto_refuels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_refuel_links_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
