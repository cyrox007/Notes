-- Разрешаем операторскую публикацию Notes, не меняя источник и штатную выдачу.
-- Общий CHECK пары указателя и ревизии остаётся неизменным.
SET @search_notes_publication_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_generation_state' AND CONSTRAINT_NAME='ck_workspace_search_state_module_v3')=0, 'ALTER TABLE `workspace_search_generation_state` DROP CONSTRAINT `ck_workspace_search_state_module_v2`, ADD CONSTRAINT `ck_workspace_search_state_module_v3` CHECK (`module_id` IN (''calendar'', ''notes''))', 'SELECT 1');
PREPARE search_notes_publication_stmt FROM @search_notes_publication_ddl;
EXECUTE search_notes_publication_stmt;
DEALLOCATE PREPARE search_notes_publication_stmt;
