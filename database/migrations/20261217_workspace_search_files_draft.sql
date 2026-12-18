-- Разрешаем только непубличное поколение Files. Источник и штатная выдача не меняются.
SET @search_files_metadata_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_metadata' AND CONSTRAINT_NAME='ck_workspace_search_metadata_module_v4')=0, 'ALTER TABLE `workspace_search_metadata` DROP CONSTRAINT `ck_workspace_search_metadata_module_v3`, ADD CONSTRAINT `ck_workspace_search_metadata_module_v4` CHECK (`module_id` IN (''calendar'', ''notes'', ''tasks'', ''files''))', 'SELECT 1');
PREPARE search_files_metadata_stmt FROM @search_files_metadata_ddl;
EXECUTE search_files_metadata_stmt;
DEALLOCATE PREPARE search_files_metadata_stmt;

SET @search_files_state_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_generation_state' AND CONSTRAINT_NAME='ck_workspace_search_state_module_v6')=0, 'ALTER TABLE `workspace_search_generation_state` DROP CONSTRAINT `ck_workspace_search_state_module_v5`, ADD CONSTRAINT `ck_workspace_search_state_module_v6` CHECK (`module_id` IN (''calendar'', ''notes'', ''tasks'') OR (`module_id` = ''files'' AND `published_generation` IS NULL AND `published_revision` IS NULL))', 'SELECT 1');
PREPARE search_files_state_stmt FROM @search_files_state_ddl;
EXECUTE search_files_state_stmt;
DEALLOCATE PREPARE search_files_state_stmt;
