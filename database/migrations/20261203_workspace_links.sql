CREATE TABLE IF NOT EXISTS `project_workspace_links` (
    `workspace_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (`workspace_uid`,`resource_type`,`resource_uid`),
    CONSTRAINT `fk_project_workspace_links_space` FOREIGN KEY (`workspace_uid`) REFERENCES `project_workspaces` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
