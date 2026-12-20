<?php

declare(strict_types=1);

$live = getenv('E2E_APP_ROOT');
$target = realpath($argv[1] ?? '');
if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || getenv('DBNAME') !== 'workspace_upgrade_13_test'
    || $live !== '/tmp/workspace-1200-1300/live'
    || $target !== '/tmp/workspace-1200-1300/workspace-organizer-v1.3.0-alpha.1'
    || getenv('UPGRADE_TRANSITION') !== 'add') {
    throw new RuntimeException('Проверка моста разрешена только в одноразовом стенде.');
}
require_once $live . '/core/PrefixMysqli.php';
require_once $live . '/core/UpdateMigrationPreflight.php';

function bridgeAssert(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}
function bridgeReject(callable $check, string $expected): void
{
    try {
        $check();
    } catch (RuntimeException $error) {
        bridgeAssert(str_contains($error->getMessage(), $expected), 'Неожиданная причина отказа: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Не получен обязательный отказ: ' . $expected);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$args = [(string) getenv('DBHOST'), (string) getenv('DBUSER'), (string) getenv('DBPASS'),
    (string) getenv('DBNAME'), (int) getenv('DBPORT')];
$db = new Core\PrefixMysqli(...$args);
$raw = new mysqli(...$args);
$db->set_charset('utf8mb4');
$raw->set_charset('utf8mb4');
$check = static fn (): array => (new Core\UpdateMigrationPreflight($target))->check($db, 12000);
$migration = '20261130_composition_probe.sql';
$path = $target . '/database/migrations/' . $migration;
$physical = $db->namespace->name('composition_probe_items');
$quoted = chr(96) . $physical . chr(96);
try {
    bridgeAssert(!$db->physicalTableExists($physical), 'Имя новой таблицы уже занято');
    $initial = $db->query('SELECT migration,checksum FROM schema_migrations ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $positive = $check();
    // Проверяем точный состав всех миграций 1.3 и добавленного модуля,
    // включая платформенные SQL, которые исходный r2 ещё не знает.
    $expectedPending = [
        '20261201_file_shares_owner_created_index.sql',
        '20261201_users_active_directory_index.sql',
        '20261201_file_space_nodes_trash_index.sql',
        '20261201_notification_sms_quota.sql',
        '20261201_messenger_notification_outbox.sql',
        '20261031_messenger_e2ee_relay.sql',
        '20261107_messenger_e2ee_dialog_mode.sql',
        '20261108_messenger_e2ee_membership_epochs.sql',
        '20261108_auth_session_epoch.sql',
        '20261205_workspace_search_metadata.sql',
        '20261208_workspace_search_generation_state.sql',
        '20261213_work_permits_draft_plan.sql',
        '20261213_automation_rules.sql',
        '20261213_automation_operations.sql',
        '20261214_automation_execution_guard.sql',
        '20261214_automation_calendar_tasks.sql',
        '20261214_automation_operation_reasons.sql',
        '20261215_workspace_search_notes_draft.sql',
        '20261216_workspace_search_notes_publication.sql',
        '20261216_workspace_search_tasks_draft.sql',
        '20261217_workspace_search_tasks_publication.sql',
        '20261217_workspace_search_files_draft.sql',
        '20261220_work_permits_issued_crew.sql',
        $migration,
    ];
    $actualPending = array_column($positive['pending_migrations'], 'name');
    bridgeAssert($positive['pending'] === count($expectedPending) && $actualPending === $expectedPending,
        'Мост не выделил точный список новых миграций: ' . implode(', ', $actualPending));
    foreach ($positive['pending_migrations'] as $entry) {
        bridgeAssert(hash_equals((string) hash_file('sha256', $target . '/database/migrations/' . $entry['name']),
            (string) $entry['sha256']), 'Не совпадает контрольная сумма новой миграции: ' . $entry['name']);
    }

    $raw->query('CREATE TABLE ' . $quoted . ' (id INT PRIMARY KEY) ENGINE=InnoDB');
    try {
        $raw->query('INSERT INTO ' . $quoted . ' VALUES (42)');
        bridgeReject($check, 'Добавление модуля затрагивает существующий объект БД');
        bridgeAssert((int) $raw->query('SELECT id FROM ' . $quoted)->fetch_row()[0] === 42,
            'Отказ изменил чужую таблицу');
    } finally {
        $raw->query('DROP TABLE ' . $quoted);
    }

    $db->begin_transaction();
    try {
        $first = $initial[0]['migration'];
        $stmt = $db->prepare('DELETE FROM schema_migrations WHERE migration=?');
        $stmt->bind_param('s', $first);
        $stmt->execute();
        $stmt->close();
        bridgeReject($check, 'Мост r2 требует точный полный исходный журнал миграций');
    } finally {
        $db->rollback();
    }

    $bytes = file_get_contents($path);
    bridgeAssert(is_string($bytes), 'Не прочитан контрольный SQL');
    try {
        bridgeAssert(file_put_contents($path, $bytes . "\n-- Контроль подмены\n") !== false, 'Не подготовлена подмена');
        bridgeReject($check, 'Файл кандидата отличается от подготовленного перехода r2');
    } finally {
        bridgeAssert(file_put_contents($path, $bytes) !== false, 'Не восстановлен контрольный SQL');
    }
    bridgeAssert($check() === $positive, 'Не восстановлено исходное состояние кандидата');
    bridgeAssert($db->query('SELECT migration,checksum FROM schema_migrations ORDER BY id')->fetch_all(MYSQLI_ASSOC) === $initial
        && !$db->physicalTableExists($physical), 'Проверка моста изменила исходную БД');
    echo 'Мост r2: принят точный кандидат, отклонены конфликт таблицы, неполный журнал и подмена SQL.' . PHP_EOL;
} finally {
    $db->close();
    $raw->close();
}
