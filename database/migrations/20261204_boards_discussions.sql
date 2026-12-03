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
