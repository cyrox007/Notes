CREATE TABLE IF NOT EXISTS `project_workspace_task_watchers` (
    `workspace_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'shared_task',
    `resource_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `user_id` INT NOT NULL,
    PRIMARY KEY (`workspace_uid`,`resource_type`,`resource_uid`,`user_id`),
    CONSTRAINT `chk_project_task_watcher_type` CHECK (`resource_type` = 'shared_task'),
    CONSTRAINT `fk_project_task_watchers_link` FOREIGN KEY (`workspace_uid`,`resource_type`,`resource_uid`)
        REFERENCES `project_workspace_links` (`workspace_uid`,`resource_type`,`resource_uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
