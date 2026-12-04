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
