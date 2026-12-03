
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
