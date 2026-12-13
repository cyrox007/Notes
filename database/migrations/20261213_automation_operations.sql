-- Не запускать правила на событиях, опубликованных до их активации.
SET @automation_floor_ddl = IF((SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='automation_rules' AND COLUMN_NAME='start_after_event_id')=0, 'ALTER TABLE `automation_rules` ADD COLUMN `start_after_event_id` BIGINT UNSIGNED DEFAULT NULL', 'SELECT 1');
PREPARE automation_floor_stmt FROM @automation_floor_ddl;
EXECUTE automation_floor_stmt;
DEALLOCATE PREPARE automation_floor_stmt;
UPDATE `automation_rules` SET `start_after_event_id`=(SELECT COALESCE(MAX(`id`),0) FROM `notification_events`) WHERE `start_after_event_id` IS NULL;

-- Идентичность операции сохраняется даже после очистки исходного уведомления.
CREATE TABLE IF NOT EXISTS `automation_operations` (
    `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    `rule_id` INT UNSIGNED NOT NULL,
    `notification_event_id` BIGINT UNSIGNED NOT NULL,
    `event_key` VARCHAR(190) NOT NULL,
    `state` ENUM('pending','retry','ready','cancelled','failed') NOT NULL DEFAULT 'pending',
    `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    `next_attempt_at` DATETIME NOT NULL,
    UNIQUE KEY `uq_automation_operation` (`rule_id`, `event_key`),
    KEY `idx_automation_operations_due` (`state`, `next_attempt_at`, `id`),
    CONSTRAINT `fk_automation_operation_rule` FOREIGN KEY (`rule_id`) REFERENCES `automation_rules` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
