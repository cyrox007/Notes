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
