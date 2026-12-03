-- Атомарный снимок адресатов нового сообщения; содержимое переписки не хранится.
CREATE TABLE IF NOT EXISTS `messenger_notification_outbox` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `message_id` BIGINT UNSIGNED NOT NULL,
    `recipient_user_id` INT NOT NULL,
    `occurred_at` DATETIME NOT NULL,
    `next_attempt_at` DATETIME NOT NULL,
    `attempts` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    UNIQUE KEY `uq_messenger_notice_recipient` (`message_id`, `recipient_user_id`),
    KEY `idx_messenger_notice_due` (`next_attempt_at`, `id`),
    KEY `idx_messenger_notice_user` (`recipient_user_id`),
    CONSTRAINT `fk_messenger_notice_message`
        FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messenger_notice_user`
        FOREIGN KEY (`recipient_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
