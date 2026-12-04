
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
