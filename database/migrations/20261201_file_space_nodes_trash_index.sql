-- Последние удалённые объекты общего файлового пространства.
SET @file_space_nodes_trash_ddl = IF(
    EXISTS(
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE() AND table_name = 'file_space_nodes'
          AND index_name = 'idx_file_space_nodes_trash'
    ),
    'SELECT 1',
    'ALTER TABLE file_space_nodes ADD INDEX idx_file_space_nodes_trash (space_id, is_deleted, deleted_at, id)'
);
PREPARE file_space_nodes_trash_stmt FROM @file_space_nodes_trash_ddl;
EXECUTE file_space_nodes_trash_stmt;
DEALLOCATE PREPARE file_space_nodes_trash_stmt;
