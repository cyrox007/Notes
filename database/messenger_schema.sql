-- ============================================================
-- Legacy full-schema compatibility aggregate.
--
-- New composition-aware installs MUST use database/core_identity_schema.sql
-- plus the Messenger-owned database/messenger_module_schema.sql declared by
-- modules/messenger/module.json. This file remains only for pre-1.0 tooling and
-- test fixtures that historically expected messenger_schema.sql to create users.
-- ============================================================

CREATE TABLE IF NOT EXISTS `users` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `uid` CHAR(36) NOT NULL,
    `username` VARCHAR(50) NOT NULL,
    `email` VARCHAR(190) NOT NULL,
    `password_hash` VARCHAR(255) NOT NULL,
    `firstname` VARCHAR(80) NOT NULL DEFAULT '',
    `patronymic` VARCHAR(80) DEFAULT NULL,
    `lastname` VARCHAR(80) NOT NULL DEFAULT '',
    `phone` VARCHAR(32) DEFAULT NULL,
    `avatar` VARCHAR(255) DEFAULT NULL,
    `property` JSON DEFAULT NULL,
    `role` INT NOT NULL DEFAULT 888,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `account_status` ENUM('active', 'inactive', 'blocked') NOT NULL DEFAULT 'active',
    `auth_session_epoch` INT UNSIGNED NOT NULL DEFAULT 1,
    `deletion_requested_at` DATETIME DEFAULT NULL,
    `purge_after` DATETIME DEFAULT NULL,
    `anonymized_at` DATETIME DEFAULT NULL,
    `totp_enabled` TINYINT(1) NOT NULL DEFAULT 0,
    `totp_secret` TEXT DEFAULT NULL,
    `totp_last_counter` BIGINT UNSIGNED DEFAULT NULL,
    `totp_recovery_codes` JSON DEFAULT NULL,
    `totp_confirmed_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_users_uid` (`uid`),
    UNIQUE KEY `uq_users_username` (`username`),
    UNIQUE KEY `uq_users_email` (`email`),
    KEY `idx_users_active` (`is_active`),
    KEY `idx_users_active_directory` (`is_active`, `account_status`, `firstname`, `lastname`, `username`, `id`),
    KEY `idx_users_purge` (`purge_after`, `anonymized_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `dialogs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `uid` CHAR(36) NOT NULL,
    `type` ENUM('private', 'group', 'saved') NOT NULL DEFAULT 'private',
    `encryption_mode` ENUM('server_encrypted','e2ee') NOT NULL DEFAULT 'server_encrypted',
    `e2ee_membership_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `name` VARCHAR(120) DEFAULT NULL,
    `avatar` VARCHAR(255) DEFAULT NULL,
    `created_by` INT DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_dialogs_uid` (`uid`),
    KEY `idx_dialogs_updated` (`updated_at`),
    KEY `idx_dialogs_creator` (`created_by`),
    CONSTRAINT `fk_dialogs_creator` FOREIGN KEY (`created_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `user_to_dialogs` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `dialog_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `role` ENUM('owner', 'admin', 'member') NOT NULL DEFAULT 'member',
    `joined_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `e2ee_join_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
    `last_delivered_message_id` BIGINT UNSIGNED DEFAULT NULL,
    `last_read_message_id` BIGINT UNSIGNED DEFAULT NULL,
    `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
    `archived_at` DATETIME DEFAULT NULL,
    `muted_until` DATETIME DEFAULT NULL,
    `pinned_at` DATETIME DEFAULT NULL,
    UNIQUE KEY `uq_dialog_member` (`dialog_id`, `user_id`),
    KEY `idx_dialog_member_user` (`user_id`, `is_deleted`),
    KEY `idx_dialog_member_dialog` (`dialog_id`, `is_deleted`),
    CONSTRAINT `fk_dialog_member_dialog` FOREIGN KEY (`dialog_id`) REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_dialog_member_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS `messenger_activity` (
    `dialog_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `activity` VARCHAR(32) NOT NULL,
    `expires_at` DATETIME(3) NOT NULL,
    `updated_at` DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3) ON UPDATE CURRENT_TIMESTAMP(3),
    PRIMARY KEY (`dialog_id`, `user_id`, `activity`),
    KEY `idx_messenger_activity_expiry` (`expires_at`),
    KEY `idx_messenger_activity_user` (`user_id`, `expires_at`),
    CONSTRAINT `fk_messenger_activity_dialog`
        FOREIGN KEY (`dialog_id`) REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messenger_activity_user`
        FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messages` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `uid` CHAR(36) NOT NULL,
    `dialog_id` BIGINT UNSIGNED NOT NULL,
    `from_user_id` INT NOT NULL,
    `reply_to_message_id` BIGINT UNSIGNED DEFAULT NULL,
    `message` LONGTEXT NOT NULL COMMENT 'Encrypted versioned payload for textual content/caption',
    `message_type` ENUM('text', 'image', 'audio', 'video', 'file', 'voice', 'service') NOT NULL DEFAULT 'text',
    `media_url` VARCHAR(512) DEFAULT NULL,
    `meta_data` JSON DEFAULT NULL,
    `message_status` ENUM('sent', 'delivered', 'read', 'deleted') NOT NULL DEFAULT 'sent',
    `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
    `edited_at` DATETIME DEFAULT NULL,
    `deleted_at` DATETIME DEFAULT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_messages_uid` (`uid`),
    KEY `idx_messages_dialog_id` (`dialog_id`, `id`),
    KEY `idx_messages_sender` (`from_user_id`, `created_at`),
    KEY `idx_messages_reply` (`reply_to_message_id`),
    KEY `idx_messages_unread` (`dialog_id`, `is_deleted`, `id`),
    CONSTRAINT `fk_messages_dialog` FOREIGN KEY (`dialog_id`) REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messages_sender` FOREIGN KEY (`from_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messages_reply` FOREIGN KEY (`reply_to_message_id`) REFERENCES `messages` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messenger_attachments` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `uid` CHAR(36) NOT NULL,
    `dialog_id` BIGINT UNSIGNED NOT NULL,
    `uploader_user_id` INT NOT NULL,
    `message_id` BIGINT UNSIGNED DEFAULT NULL,
    `original_name` VARCHAR(255) NOT NULL,
    `stored_path` VARCHAR(768) NOT NULL,
    `mime_type` VARCHAR(128) NOT NULL,
    `extension` VARCHAR(16) NOT NULL,
    `media_kind` ENUM('image', 'audio', 'video', 'file', 'voice') NOT NULL DEFAULT 'file',
    `size` BIGINT UNSIGNED NOT NULL,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `is_deleted` TINYINT(1) NOT NULL DEFAULT 0,
    `deleted_at` DATETIME DEFAULT NULL,
    UNIQUE KEY `uq_messenger_attachment_uid` (`uid`),
    KEY `idx_messenger_attachments_deleted` (`is_deleted`, `deleted_at`),
    KEY `idx_messenger_attachment_dialog` (`dialog_id`, `created_at`),
    KEY `idx_messenger_attachment_message` (`message_id`),
    KEY `idx_messenger_attachment_uploader` (`uploader_user_id`, `created_at`),
    CONSTRAINT `fk_messenger_attachment_dialog` FOREIGN KEY (`dialog_id`) REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messenger_attachment_uploader` FOREIGN KEY (`uploader_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_messenger_attachment_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_reactions` (
    `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `message_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `reaction_code` VARCHAR(24) NOT NULL,
    `is_active` TINYINT(1) NOT NULL DEFAULT 1,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY `uq_message_reaction_user` (`message_id`, `user_id`, `reaction_code`),
    KEY `idx_message_reaction_message` (`message_id`, `reaction_code`, `is_active`),
    KEY `idx_message_reaction_user` (`user_id`, `message_id`, `is_active`),
    CONSTRAINT `fk_message_reaction_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_message_reaction_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `message_user_deletions` (
    `message_id` BIGINT UNSIGNED NOT NULL,
    `user_id` INT NOT NULL,
    `deleted_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`message_id`, `user_id`),
    KEY `idx_message_user_deletions_user` (`user_id`, `message_id`),
    CONSTRAINT `fk_message_user_deletion_message` FOREIGN KEY (`message_id`) REFERENCES `messages` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_message_user_deletion_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- Основа обмена открытыми ключами и непрозрачными пакетами Olm.
-- Секретные ключи и открытые сообщения в этих таблицах не допускаются.
-- Применять штатным механизмом миграций с DBPREFIX.

CREATE TABLE IF NOT EXISTS `messenger_e2ee_devices` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `device_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `signing_key` VARCHAR(128) NOT NULL,
  `agreement_key` VARCHAR(128) NOT NULL,
  `identity_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `revoked_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uq_messenger_e2ee_device` (`user_id`, `device_id`),
  KEY `idx_messenger_e2ee_active` (`user_id`, `revoked_at`),
  CONSTRAINT `fk_messenger_e2ee_devices_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messenger_e2ee_prekeys` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `user_id` INT NOT NULL,
  `device_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `key_id` VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `key_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `claimed_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uq_messenger_e2ee_prekey` (`user_id`, `device_id`, `key_id`),
  KEY `idx_messenger_e2ee_prekey_claim` (`user_id`, `device_id`, `claimed_at`, `id`),
  CONSTRAINT `fk_messenger_e2ee_prekeys_user` FOREIGN KEY (`user_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `messenger_e2ee_mailbox` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `sender_user_id` INT NOT NULL,
  `sender_device_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `recipient_user_id` INT NOT NULL,
  `recipient_device_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `membership_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `transaction_id` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `envelope_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at` DATETIME NOT NULL,
  `acknowledged_at` DATETIME DEFAULT NULL,
  UNIQUE KEY `uq_messenger_e2ee_delivery` (
    `sender_user_id`, `sender_device_id`, `recipient_user_id`, `recipient_device_id`, `transaction_id`
  ),
  KEY `idx_messenger_e2ee_inbox` (`recipient_user_id`, `recipient_device_id`, `id`),
  KEY `idx_messenger_e2ee_expiry` (`expires_at`),
  CONSTRAINT `fk_messenger_e2ee_sender` FOREIGN KEY (`sender_user_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_messenger_e2ee_recipient` FOREIGN KEY (`recipient_user_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_messenger_e2ee_dialog` FOREIGN KEY (`dialog_id`)
    REFERENCES `dialogs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Отдельная хронология: сервер не расшифровывает и не индексирует содержимое.
CREATE TABLE IF NOT EXISTS `messenger_e2ee_events` (
  `id` BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `membership_version` BIGINT UNSIGNED NOT NULL DEFAULT 1,
  `sender_user_id` INT NOT NULL,
  `sender_device_id` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `transaction_id` VARCHAR(80) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `encrypted_json` JSON NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_messenger_e2ee_room_txn` (`dialog_id`, `sender_user_id`, `sender_device_id`, `transaction_id`),
  KEY `idx_messenger_e2ee_room_events` (`dialog_id`, `id`),
  CONSTRAINT `fk_messenger_e2ee_event_dialog` FOREIGN KEY (`dialog_id`)
    REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_messenger_e2ee_event_user` FOREIGN KEY (`sender_user_id`)
    REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Защищённые вложения: сервер хранит исключительно шифротекст, без имени,
-- MIME-описания, секретного ключа и содержимого исходного файла.
CREATE TABLE IF NOT EXISTS `messenger_e2ee_attachments` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  `uid` CHAR(36) NOT NULL,
  `dialog_id` BIGINT UNSIGNED NOT NULL,
  `uploader_user_id` INT NOT NULL,
  `event_id` BIGINT UNSIGNED DEFAULT NULL,
  `stored_path` VARCHAR(768) NOT NULL,
  `size` BIGINT UNSIGNED NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_messenger_e2ee_attachment_uid` (`uid`),
  KEY `idx_messenger_e2ee_attachment_event` (`event_id`),
  KEY `idx_messenger_e2ee_attachment_orphan` (`event_id`, `created_at`),
  CONSTRAINT `fk_messenger_e2ee_attachment_dialog`
    FOREIGN KEY (`dialog_id`) REFERENCES `dialogs` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_messenger_e2ee_attachment_sender`
    FOREIGN KEY (`uploader_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_messenger_e2ee_attachment_event`
    FOREIGN KEY (`event_id`) REFERENCES `messenger_e2ee_events` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- На уровне БД не допускаем ошибочную запись обычного сообщения
-- или незашифрованного вложения в E2EE-диалог. В триггере одно выражение,
-- поэтому он совместим с простым SQL-импортом на обычном хостинге.
DROP TRIGGER IF EXISTS `messenger_reject_plain_e2ee_message`;
CREATE TRIGGER `messenger_reject_plain_e2ee_message`
BEFORE INSERT ON `messages`
FOR EACH ROW
SET NEW.dialog_id = IF(
    (SELECT d.encryption_mode FROM `dialogs` d WHERE d.id = NEW.dialog_id) = 'e2ee',
    NULL, NEW.dialog_id
);

DROP TRIGGER IF EXISTS `messenger_reject_plain_e2ee_attachment`;
CREATE TRIGGER `messenger_reject_plain_e2ee_attachment`
BEFORE INSERT ON `messenger_attachments`
FOR EACH ROW
SET NEW.dialog_id = IF(
    (SELECT d.encryption_mode FROM `dialogs` d WHERE d.id = NEW.dialog_id) = 'e2ee',
    NULL, NEW.dialog_id
);

-- Запрещаем тихое изменение режима существующего диалога.
DROP TRIGGER IF EXISTS `messenger_immutable_encryption_mode`;
CREATE TRIGGER `messenger_immutable_encryption_mode`
BEFORE UPDATE ON `dialogs`
FOR EACH ROW
SET NEW.encryption_mode = IF(
    NEW.encryption_mode <> OLD.encryption_mode, NULL, NEW.encryption_mode
);
