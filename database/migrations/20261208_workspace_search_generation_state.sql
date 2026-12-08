-- Состояние поколений непубличной поисковой проекции Calendar.
-- Пустая таблица не активирует индекс и не меняет исходные события.
CREATE TABLE IF NOT EXISTS `workspace_search_generation_state` (
    `owner_user_id` INT NOT NULL,
    `module_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `revision` BIGINT UNSIGNED NOT NULL DEFAULT 0,
    `published_generation` BIGINT UNSIGNED NULL,
    `published_revision` BIGINT UNSIGNED NULL,
    PRIMARY KEY (`owner_user_id`, `module_id`),
    CONSTRAINT `fk_workspace_search_state_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `ck_workspace_search_state_module` CHECK (`module_id` = 'calendar'),
    CONSTRAINT `ck_workspace_search_state_publication` CHECK (
        (`published_generation` IS NULL AND `published_revision` IS NULL)
        OR (`published_generation` IS NOT NULL AND `published_generation` > 0
            AND `published_revision` IS NOT NULL AND `published_revision` <= `revision`)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
