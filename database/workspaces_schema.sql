CREATE TABLE IF NOT EXISTS `project_workspaces` (
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    `owner_user_id` INT NOT NULL,
    `name` VARCHAR(160) NOT NULL,
    `version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `lifecycle_state` ENUM('active','archived','deleted') NOT NULL DEFAULT 'active',
    `pre_delete_state` ENUM('active','archived') DEFAULT NULL,
    KEY `idx_project_workspaces_owner` (`owner_user_id`),
    CONSTRAINT `fk_project_workspaces_owner` FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_workspace_members` (
    `workspace_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `user_id` INT NOT NULL,
    `role` ENUM('manager','member','viewer') NOT NULL,
    PRIMARY KEY (`workspace_uid`,`user_id`),
    KEY `idx_project_workspace_members_user` (`user_id`,`workspace_uid`),
    CONSTRAINT `fk_project_workspace_members_space` FOREIGN KEY (`workspace_uid`) REFERENCES `project_workspaces` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_project_workspace_members_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `permissions` (`code`,`module_id`,`description`)
VALUES ('workspaces.use','workspaces','Использование рабочих пространств')
ON DUPLICATE KEY UPDATE `description`=VALUES(`description`);

INSERT IGNORE INTO `role_permissions` (`role_id`,`permission_id`)
SELECT r.id,p.id FROM `roles` r JOIN `permissions` p ON p.code='workspaces.use'
WHERE r.code IN ('user','admin','superadmin');
CREATE TABLE IF NOT EXISTS `project_workspace_links` (
    `workspace_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_type` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `resource_uid` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    PRIMARY KEY (`workspace_uid`,`resource_type`,`resource_uid`),
    CONSTRAINT `fk_project_workspace_links_space` FOREIGN KEY (`workspace_uid`) REFERENCES `project_workspaces` (`uid`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `project_workspace_invitations` (
    `workspace_uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `uid` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `recipient_id` INT NOT NULL,
    `inviter_id` INT NOT NULL,
    `role` ENUM('manager','member','viewer') NOT NULL,
    `state` ENUM('pending','accepted','revoked') NOT NULL,
    `expires_at` DATETIME NOT NULL,
    PRIMARY KEY (`workspace_uid`, `uid`),
    KEY `idx_project_invitation_recipient` (`workspace_uid`, `recipient_id`, `state`, `expires_at`),
    KEY `idx_project_invitation_inviter` (`workspace_uid`, `inviter_id`, `state`),
    CONSTRAINT `fk_project_invitation_space` FOREIGN KEY (`workspace_uid`) REFERENCES `project_workspaces` (`uid`) ON DELETE CASCADE,
    CONSTRAINT `fk_project_invitation_recipient` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_project_invitation_inviter` FOREIGN KEY (`inviter_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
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
