-- Производная проекция для первого, пока не подключённого, поставщика общего поиска.
-- Создание таблицы не копирует пользовательские данные и не меняет исходные события.
CREATE TABLE IF NOT EXISTS `workspace_search_metadata` (
    `owner_user_id` INT NOT NULL,
    `module_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `generation` BIGINT UNSIGNED NOT NULL,
    `resource_uid` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `title` VARCHAR(190) NOT NULL,
    `source_fingerprint` BINARY(32) NOT NULL,
    PRIMARY KEY (`owner_user_id`, `module_id`, `generation`, `resource_uid`),
    CONSTRAINT `fk_workspace_search_metadata_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `ck_workspace_search_metadata_module` CHECK (`module_id` = 'calendar'),
    CONSTRAINT `ck_workspace_search_metadata_generation` CHECK (`generation` > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
