CREATE TABLE IF NOT EXISTS `automation_rules` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_user_id` INT NOT NULL,
    `event_id` VARCHAR(160) NOT NULL,
    `condition_id` VARCHAR(160) NULL,
    `action_id` VARCHAR(160) NOT NULL,
    `enabled` TINYINT(1) NOT NULL DEFAULT 1,
    PRIMARY KEY (`id`),
    KEY `idx_automation_rules_owner` (`owner_user_id`, `id`),
    FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
