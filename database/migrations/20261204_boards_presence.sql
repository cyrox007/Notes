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
