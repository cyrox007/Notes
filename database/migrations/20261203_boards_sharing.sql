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
