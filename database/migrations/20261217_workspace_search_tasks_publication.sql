-- Разрешаем операторскую публикацию Tasks, не меняя источник и штатную выдачу.
-- Общий CHECK пары указателя и ревизии остаётся неизменным.
SET @search_tasks_publication_ddl = IF((SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workspace_search_generation_state' AND CONSTRAINT_NAME='ck_workspace_search_state_module_v5')=0, 'ALTER TABLE `workspace_search_generation_state` DROP CONSTRAINT `ck_workspace_search_state_module_v4`, ADD CONSTRAINT `ck_workspace_search_state_module_v5` CHECK (`module_id` IN (''calendar'', ''notes'', ''tasks''))', 'SELECT 1');
PREPARE search_tasks_publication_stmt FROM @search_tasks_publication_ddl;
EXECUTE search_tasks_publication_stmt;
DEALLOCATE PREPARE search_tasks_publication_stmt;
