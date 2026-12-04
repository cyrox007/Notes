
CREATE TABLE IF NOT EXISTS `auto_refuel_links` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `refuel_id` BIGINT UNSIGNED NOT NULL,
    `target_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `actor_user_id` INT DEFAULT NULL,
    `created_at` DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_auto_refuel_link` (`refuel_id`,`target_uid`),
    CONSTRAINT `fk_auto_refuel_links_entry` FOREIGN KEY (`refuel_id`) REFERENCES `auto_refuels` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_auto_refuel_links_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
