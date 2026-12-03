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
