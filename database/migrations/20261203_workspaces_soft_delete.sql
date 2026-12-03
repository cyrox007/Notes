SET @workspace_state_ddl = IF((SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='project_workspaces' AND COLUMN_NAME='lifecycle_state')='enum(''active'',''archived'',''deleted'')', 'SELECT 1', 'ALTER TABLE `project_workspaces` MODIFY `lifecycle_state` ENUM(''active'',''archived'',''deleted'') NOT NULL DEFAULT ''active''');
PREPARE workspace_state_stmt FROM @workspace_state_ddl;
EXECUTE workspace_state_stmt;
DEALLOCATE PREPARE workspace_state_stmt;
SET @workspace_delete_ddl = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='project_workspaces' AND COLUMN_NAME='pre_delete_state')=0, 'ALTER TABLE `project_workspaces` ADD COLUMN `pre_delete_state` ENUM(''active'',''archived'') DEFAULT NULL', 'SELECT 1');
PREPARE workspace_delete_stmt FROM @workspace_delete_ddl;
EXECUTE workspace_delete_stmt;
DEALLOCATE PREPARE workspace_delete_stmt;
