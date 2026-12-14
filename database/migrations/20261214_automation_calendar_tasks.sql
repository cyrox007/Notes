-- Старые декларации не получают разрешение на изменение задачи автоматически.
SET @automation_scenario_ddl = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='automation_rules' AND COLUMN_NAME='scenario_json')=0, 'ALTER TABLE `automation_rules` ADD COLUMN `scenario_json` JSON DEFAULT NULL', 'SELECT 1');
PREPARE automation_scenario_stmt FROM @automation_scenario_ddl;
EXECUTE automation_scenario_stmt;
DEALLOCATE PREPARE automation_scenario_stmt;
