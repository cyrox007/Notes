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
