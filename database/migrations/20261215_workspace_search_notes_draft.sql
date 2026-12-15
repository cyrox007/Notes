-- Расширяем только непубличную проекцию Notes; прежние SQL и строки сохранены.
-- DROP CONSTRAINT совместим с MySQL 8.4 и MariaDB 10.11. Повтор безопасен.
SET @search_notes_metadata_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_metadata' AND CONSTRAINT_NAME='ck_workspace_search_metadata_module_v2')=0, 'ALTER TABLE `workspace_search_metadata` MODIFY COLUMN `title` VARCHAR(255) NOT NULL, DROP CONSTRAINT `ck_workspace_search_metadata_module`, ADD CONSTRAINT `ck_workspace_search_metadata_module_v2` CHECK (`module_id` IN (''calendar'', ''notes''))', 'SELECT 1');
PREPARE search_notes_metadata_stmt FROM @search_notes_metadata_ddl;
EXECUTE search_notes_metadata_stmt;
DEALLOCATE PREPARE search_notes_metadata_stmt;

SET @search_notes_state_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_generation_state' AND CONSTRAINT_NAME='ck_workspace_search_state_module_v2')=0, 'ALTER TABLE `workspace_search_generation_state` DROP CONSTRAINT `ck_workspace_search_state_module`, ADD CONSTRAINT `ck_workspace_search_state_module_v2` CHECK (`module_id` = ''calendar'' OR (`module_id` = ''notes'' AND `published_generation` IS NULL AND `published_revision` IS NULL))', 'SELECT 1');
PREPARE search_notes_state_stmt FROM @search_notes_state_ddl;
EXECUTE search_notes_state_stmt;
DEALLOCATE PREPARE search_notes_state_stmt;
