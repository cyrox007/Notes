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

CREATE TABLE IF NOT EXISTS `visual_board_members` (
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `user_id` INT NOT NULL,
    `role` ENUM('viewer','commenter','editor') NOT NULL,
    `invite_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `granted_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`board_uid`,`user_id`),
    KEY `idx_visual_board_members_user` (`user_id`,`board_uid`),
    CONSTRAINT `fk_visual_board_members_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_invitations` (
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `user_id` INT NOT NULL,
    `invite_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `role` ENUM('viewer','commenter','editor') NOT NULL,
    `expires_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`board_uid`,`user_id`),
    KEY `idx_visual_board_invitations_user` (`user_id`,`expires_at`,`board_uid`),
    CONSTRAINT `fk_visual_board_invitations_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_invitations_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_objects` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `payload` JSON NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_visual_board_objects_uid` (`board_uid`,`uid`),
    KEY `idx_visual_board_objects_order` (`board_uid`,`id`),
    CONSTRAINT `fk_visual_board_objects_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_presence` (
    `user_id` INT NOT NULL,
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `invite_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
    `cursor_x` INT DEFAULT NULL,
    `cursor_y` INT DEFAULT NULL,
    `selection_json` JSON NOT NULL,
    `expires_at` DATETIME(6) NOT NULL,
    PRIMARY KEY (`user_id`),
    KEY `idx_visual_board_presence_room` (`board_uid`,`expires_at`),
    CONSTRAINT `fk_visual_board_presence_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_presence_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_threads` (
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `anchor_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `author_id` INT DEFAULT NULL,
    `body` VARCHAR(2000) NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `updated_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    `resolved_at` DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (`board_uid`,`uid`),
    KEY `idx_visual_board_threads_recent` (`board_uid`,`updated_at`,`uid`),
    CONSTRAINT `fk_visual_board_threads_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_threads_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_replies` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `thread_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `author_id` INT DEFAULT NULL,
    `body` VARCHAR(2000) NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    KEY `idx_visual_board_replies_thread` (`board_uid`,`thread_uid`,`id`),
    CONSTRAINT `fk_visual_board_replies_thread` FOREIGN KEY (`board_uid`,`thread_uid`)
        REFERENCES `visual_board_threads` (`board_uid`,`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_replies_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_events` (
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `version` BIGINT UNSIGNED NOT NULL,
    `author_id` INT DEFAULT NULL,
    `action` VARCHAR(32) CHARACTER SET ascii NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`board_uid`,`version`),
    CONSTRAINT `fk_visual_board_events_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_events_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `visual_board_checkpoints` (
    `board_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `version` BIGINT UNSIGNED NOT NULL,
    `author_id` INT DEFAULT NULL,
    `title` VARCHAR(160) NOT NULL,
    `payload` MEDIUMTEXT NOT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`board_uid`,`version`),
    CONSTRAINT `fk_visual_board_checkpoints_board` FOREIGN KEY (`board_uid`) REFERENCES `visual_boards` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_visual_board_checkpoints_author` FOREIGN KEY (`author_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
