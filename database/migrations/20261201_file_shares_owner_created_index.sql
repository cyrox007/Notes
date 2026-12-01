-- Порядок личного реестра публичных ссылок.
SET @file_shares_owner_created_ddl = IF(
    EXISTS(
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'file_shares'
          AND index_name = 'idx_file_shares_owner_created'
    ),
    'SELECT 1',
    'ALTER TABLE file_shares ADD INDEX idx_file_shares_owner_created (owner_user_id, created_at, id)'
);
PREPARE file_shares_owner_created_stmt FROM @file_shares_owner_created_ddl;
EXECUTE file_shares_owner_created_stmt;
DEALLOCATE PREPARE file_shares_owner_created_stmt;
