CREATE TABLE IF NOT EXISTS `visual_boards` (
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `owner_user_id` INT NOT NULL,
    `title` VARCHAR(160) NOT NULL,
    `lifecycle_state` ENUM('active','archived','deleted') NOT NULL DEFAULT 'active',
    `pre_delete_state` ENUM('active','archived') DEFAULT NULL,
    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`uid`),
    KEY `idx_visual_boards_owner_state_updated` (`owner_user_id`,`lifecycle_state`,`updated_at`,`uid`),
    CONSTRAINT `fk_visual_boards_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `permissions` (`code`,`module_id`,`description`)
VALUES ('boards.use','boards','Работа со своими визуальными досками');
INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id,p.id FROM `roles` r JOIN `permissions` p ON p.code='boards.use'
WHERE r.code IN ('user','admin','superadmin');
