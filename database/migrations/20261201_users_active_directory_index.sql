-- Справочник активных пользователей Profile и Tasks.
SET @users_directory_ddl = IF(
    EXISTS(
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'users'
          AND index_name = 'idx_users_active_directory'
    ),
    'SELECT 1',
    'ALTER TABLE users ADD INDEX idx_users_active_directory (is_active, account_status, firstname, lastname, username, id)'
);
PREPARE users_directory_stmt FROM @users_directory_ddl;
EXECUTE users_directory_stmt;
DEALLOCATE PREPARE users_directory_stmt;
