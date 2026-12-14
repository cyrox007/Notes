-- Причина фиксируется вместе с переходом состояния; старые записи остаются без причины.
SET @automation_reason_ddl = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='automation_operations' AND COLUMN_NAME='reason_code')=0, 'ALTER TABLE `automation_operations` ADD COLUMN `reason_code` VARCHAR(40) DEFAULT NULL', 'SELECT 1');
PREPARE automation_reason_stmt FROM @automation_reason_ddl;
EXECUTE automation_reason_stmt;
DEALLOCATE PREPARE automation_reason_stmt;
