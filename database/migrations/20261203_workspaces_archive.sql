SET @workspace_archive_ddl = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='project_workspaces' AND COLUMN_NAME='lifecycle_state')=0, 'ALTER TABLE `project_workspaces` ADD COLUMN `lifecycle_state` ENUM(''active'',''archived'') NOT NULL DEFAULT ''active''', 'SELECT 1');
PREPARE workspace_archive_stmt FROM @workspace_archive_ddl;
EXECUTE workspace_archive_stmt;
DEALLOCATE PREPARE workspace_archive_stmt;
