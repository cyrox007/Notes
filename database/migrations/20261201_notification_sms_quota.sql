-- Общая суточная квота попыток SMS для всех worker одной установки.
CREATE TABLE IF NOT EXISTS `notification_sms_quota` (
    `id` TINYINT UNSIGNED NOT NULL,
    `quota_day` DATE NOT NULL,
    `attempts` INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
