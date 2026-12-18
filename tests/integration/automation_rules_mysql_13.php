<?php

declare(strict_types=1);

use App\Services\AutomationRuleService;
use Core\DatabaseManager;
use Core\DatabaseOwnership;
use Core\InstallerDatabaseService;
use Core\ModuleRegistry;
use Core\ModuleRuntimeLoader;
use Core\Version;

$root = dirname(__DIR__, 2);
$name = (string) getenv('DBNAME');
if ($name !== 'notes_automation_test') {
    throw new RuntimeException('An isolated notes_automation_test database is required');
}
define('SITEPATH', $root);
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);

function ruleAssert(bool $passed, string $message): void
{
    if (!$passed) {
        throw new RuntimeException($message);
    }
}

function ruleReject(callable $run, int $status): void
{
    try {
        $run();
    } catch (DomainException $error) {
        ruleAssert($error->getCode() === $status, 'Unexpected domain status');
        return;
    } catch (InvalidArgumentException $error) {
        ruleAssert($status === 422, 'Unexpected input rejection');
        return;
    }
    throw new RuntimeException('Expected an exception');
}

$installer = new InstallerDatabaseService();
$host = (string) getenv('DBHOST');
$port = (int) (getenv('DBPORT') ?: 3306);
$user = (string) getenv('DBUSER');
$pass = (string) getenv('DBPASS');
$pdo = $installer->connect($host, $port, $name, $user, $pass);
ruleAssert($installer->existingTables($pdo) === [], 'Use a fresh namespace');
$files = DatabaseOwnership::fromPackageRoot($root)->schemaFiles();
$installer->importSchemas($host, $port, $name, $user, $pass, array_map(fn ($path) => "$root/$path", $files));
$schema = 'database/migrations/20261213_automation_rules.sql';
ruleAssert(in_array($schema, DatabaseOwnership::fromPackageRoot($root)->migrationFiles(), true), 'Upgrade must own rules migration');
$installer->importSchemas($host, $port, $name, $user, $pass, ["$root/$schema", "$root/database/migrations/20261213_automation_operations.sql", "$root/database/migrations/20261214_automation_execution_guard.sql", "$root/database/migrations/20261214_automation_calendar_tasks.sql", "$root/database/migrations/20261214_automation_operation_reasons.sql"]); // Безопасный повтор.
ruleAssert(in_array('automation_rules', $installer->existingTables($pdo), true), 'Installer creates the rule table');

$fixture = $pdo->prepare("INSERT INTO users (uid, username, email, password_hash) VALUES (UUID(), ?, ?, 'fixture')");
$ids = [];
foreach (['owner', 'other', 'narrow', 'blocked'] as $label) {
    $fixture->execute([$label . '-automation', $label . '@automation.example.test']);
    $ids[$label] = (int) $pdo->lastInsertId();
}
$pdo->exec("DELETE FROM user_roles WHERE user_id IN (" . implode(",", $ids) . ")");
$role = $pdo->prepare('INSERT INTO user_roles (user_id, role_id) SELECT ?, id FROM roles WHERE code = ?');
$role->execute([$ids['owner'], 'user']);
$role->execute([$ids['other'], 'superadmin']);
$role->execute([$ids['blocked'], 'user']);
$pdo->exec("UPDATE users SET is_active = 0, account_status = 'blocked' WHERE id = " . $ids['blocked']);

$registry = ModuleRegistry::discover($root . '/modules', Version::VERSION);
$db = DatabaseManager::forConnection($pdo);
$service = new AutomationRuleService($db, ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks']));
$definition = ['event' => 'calendar.reminder_due', 'condition' => 'tasks.status_is', 'action' => 'tasks.complete_personal'];
$owner = $ids['owner'];
$other = $ids['other'];
$rule = $service->create($owner, $definition);
$id = $rule['id'];
$historyRuleId = $id;
ruleAssert($rule['owner_user_id'] === $owner && $rule['scope'] === 'personal' && $rule['valid'], 'Owner and scope are server-bound');
ruleAssert(array_key_exists('invalid_reason', $rule) && $rule['invalid_reason'] === null, 'Доступное правило не имеет причины недоступности');
ruleAssert($service->check($owner, $id) === $rule, 'Validation must read the stored rule without executing it');
ruleAssert($service->listing($owner)['rules'] === [$rule] && $service->listing($other)['rules'] === [], 'Lists are owner scoped');
ruleReject(fn () => $service->check($other, $id), 404);
ruleReject(fn () => $service->disable($other, $id), 404);
ruleReject(fn () => $service->create($other, $definition + ['owner_user_id' => $owner]), 422);
ruleReject(fn () => $service->create($owner, $definition + ['scope' => 'shared']), 422);
ruleReject(fn () => $service->create($owner, $definition + ['callable' => 'test']), 422);
ruleReject(fn () => $service->create($owner, array_replace($definition, ['action' => 'calendar.reminder_due'])), 403);
ruleReject(fn () => $service->create($ids['narrow'], $definition), 403);
ruleReject(fn () => $service->listing($ids['blocked']), 401);
ruleReject(fn () => $service->create(0, $definition), 401);
ruleAssert($service->check($owner, $id)['enabled'], 'Rejected operations must not change the original rule');
$createdHistory = $service->history($owner, $id);
ruleAssert(count($createdHistory['history']) === 1 && $createdHistory['next_before'] === null
    && $createdHistory['history'][0]['change'] === 'created'
    && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}(?:\.\d{1,6})?$/D', $createdHistory['history'][0]['occurred_at']) === 1
    && array_keys($createdHistory['history'][0]) === ['id', 'change', 'occurred_at'],
    'История создания содержит только разрешённые поля');
ruleReject(fn () => $service->history($other, $id), 404);
ruleReject(fn () => $service->history($ids['blocked'], $id), 401);
ruleReject(fn () => $service->history($owner, $id, 0), 422);
$historyTrigger = $pdo->namespace->name('automation_history_probe');
$auditTable = $pdo->namespace->name('user_action_log');
$pdo->exec("CREATE TRIGGER `{$historyTrigger}` BEFORE INSERT ON `{$auditTable}` FOR EACH ROW
    BEGIN IF NEW.action IN ('automation.rule.created','automation.rule.disabled') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='history probe';
    END IF; END");
try {
    foreach ([fn () => $service->create($owner, $definition), fn () => $service->disable($owner, $id)] as $mutation) {
        try {
            $mutation();
            throw new RuntimeException('Изменение без аудита не должно фиксироваться');
        } catch (PDOException $error) {
            ruleAssert($error->getCode() === '45000', 'Отказ вызван записью аудита');
        }
    }
    ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM automation_rules')->fetchColumn() === 1
        && $service->check($owner, $id)['enabled'] && $service->history($owner, $id) === $createdHistory
        && !$db->inTransaction(), 'Создание и отключение откатываются при отказе аудита');
} finally {
    $pdo->exec("DROP TRIGGER `{$historyTrigger}`");
}

// Историческая запись после удаления условия из реестра: создать её через API уже нельзя.
$accounts = new \App\Services\AccountStateTransaction($db);
$setStoredCondition = static function (string $condition) use ($db, $accounts, $owner, $id): void {
    $accounts->run([$owner], static function () use ($db, $owner, $id, $condition): void {
        \Core\ORM::fromTable($db, 'automation_rules', 'rule')
            ->where('rule.owner_user_id', '=', $owner)->where('rule.id', '=', $id)
            ->updateMatchingRows(['condition_id' => $condition]);
    });
};
$setStoredCondition('tasks.retired_condition');
try {
    $withoutCondition = $service->check($owner, $id);
    ruleAssert(!$withoutCondition['valid'] && $withoutCondition['invalid_reason'] === 'condition_unavailable',
        'Событие и действие доступны, но прежнее условие больше не входит в реестр');
} finally {
    $setStoredCondition($definition['condition']);
}

$calendarOnly = new AutomationRuleService($db, ModuleRuntimeLoader::boot($registry, ['calendar']));
$withoutTasks = $calendarOnly->check($owner, $id);
ruleAssert(!$withoutTasks['valid'] && $withoutTasks['invalid_reason'] === 'action_unavailable',
    'Правило сообщает о недоступном действии, когда модуль Tasks выключен');
ruleReject(fn () => $calendarOnly->create($owner, $definition), 403);
$pdo->exec('DELETE FROM user_roles WHERE user_id = ' . $owner);
$withoutModules = $service->check($owner, $id);
ruleAssert(!$withoutModules['valid'] && $withoutModules['invalid_reason'] === 'event_unavailable',
    'При недоступности нескольких компонентов сообщается о первом');
ruleAssert($service->listing($owner)['catalog'] === ['events' => [], 'conditions' => [], 'actions' => []],
    'Revocation also removes all descriptors from the owner catalogue');
$disabled = $service->disable($owner, $id);
ruleAssert(!$disabled['enabled'] && !$disabled['valid'] && $disabled['invalid_reason'] === 'disabled'
    && $service->disable($owner, $id) === $disabled,
    'Owner can stop a now-invalid rule; repeat is harmless');
ruleAssert(array_column($service->history($owner, $id)['history'], 'change') === ['disabled', 'created'],
    'История личного правила доступна и при отозванном праве на модуль');
$role->execute([$owner, 'user']);
ruleAssert(!$service->check($owner, $id)['valid'], 'Returning permissions does not reactivate the rule');
$changed = $service->history($owner, $id);
ruleAssert(array_column($changed['history'], 'change') === ['disabled', 'created']
    && $changed['history'][1] === $createdHistory['history'][0],
    'Повторное отключение не создаёт дубль, история доступна после отзыва прав');
ruleAssert($service->history($owner, $id, (int) $changed['history'][0]['id'])['history'] === $createdHistory['history'],
    'Курсор исключает уже прочитанную запись');

for ($i = 0; $i < 50; $i++) {
    $service->create($owner, array_replace($definition, ['condition' => null]));
}
$page = $service->listing($owner);
ruleAssert(count($page['rules']) === 50 && $page['next_before'] !== null, 'A full page has a cursor when more exist');
$last = $service->listing($owner, $page['next_before']);
ruleAssert($last['rules'] === [$disabled] && $last['next_before'] === null, 'Cursor does not repeat rows');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM automation_rules')->fetchColumn() === 51, 'Only accepted rules were inserted');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'No action executed');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM notification_events')->fetchColumn() === 0, 'No event emitted');
$runtime = ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks']);
$service = new AutomationRuleService($db, $runtime);
$queue = new \App\Services\AutomationOperationQueue($db, $runtime);
$publisher = new \App\Services\Notifications\NotificationService(new \App\Services\Notifications\DatabaseNotificationStore($db));
$publishReminder = static function (int $serial, ?int $recipient = null, bool $publish = true) use ($pdo, $other, $publisher): \App\Services\Notifications\NotificationEvent {
    $recipient ??= $other;
    $uid = sprintf('00000000-0000-4000-8000-%012d', $serial);
    $pdo->prepare("INSERT INTO calendar_events (uid,owner_user_id,title,starts_at_utc) VALUES (?,?,'Проверка','2026-12-13 12:00:00')")
        ->execute([$uid, $recipient]);
    $eventId = (int) $pdo->lastInsertId();
    $pdo->prepare('INSERT INTO calendar_event_reminder_offsets (event_id,offset_seconds) VALUES (?,0)')->execute([$eventId]);
    $pdo->prepare("INSERT INTO calendar_reminders (event_id,occurrence_start_utc,remind_at_utc,offset_seconds,state)
        VALUES (?,'2026-12-13 12:00:00','2026-12-13 12:00:00',0,'published')")->execute([$eventId]);
    $reminderId = (int) $pdo->lastInsertId();
    $event = new \App\Services\Notifications\NotificationEvent('calendar.reminder_due', 2,
        'calendar.reminder:' . $uid . ':20261213T120000Z:0:r' . $reminderId, 'calendar', 'calendar.reminders', 'normal',
        'Проверка', 'Напоминание', [$recipient], ['event_uid' => $uid, 'reminder_id' => $reminderId,
            'occurrence_start_utc' => '2026-12-13T12:00:00Z', 'timezone' => 'UTC', 'offset_seconds' => 0]);
    if ($publish) $publisher->publish($event);
    return $event;
};
$clock = new DateTimeImmutable('2026-12-13 13:00:00', new DateTimeZone('UTC'));
$publishReminder(100);
$queueRule = $service->create($other, $definition);
ruleAssert($queue->run(20, $clock)['queued'] === 0, 'Событие до активации правила не обрабатывается');
$event = $publishReminder(101);
$first = $queue->run(20, $clock);
ruleAssert($first['queued'] === 1 && $first['ready'] === 1, 'Доступное событие готовит одну операцию владельца');
$publisher->publish($event);
ruleAssert($queue->run(20, $clock)['queued'] === 0, 'Повтор публикации не создаёт операцию');
$publishReminder(102);
$trigger = $pdo->namespace->name('automation_retry_probe');
$table = $pdo->namespace->name('automation_operations');
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
    BEGIN IF NEW.state='ready' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='retry probe'; END IF; END");
try {
    $retry = $queue->run(20, $clock);
    ruleAssert($retry['queued'] === 1 && $retry['retry'] === 1, 'Временный отказ откатывает подготовку и назначает повтор');
    $operation = $pdo->query("SELECT id,attempts FROM automation_operations WHERE state='retry'")->fetch();
    ruleAssert((int) $operation['attempts'] === 1, 'Номер попытки сохраняется');
    $retryHistory = $service->operations($other, $queueRule['id'])['operations'][0];
    ruleAssert($retryHistory['reason_code'] === 'temporary_failure' && $retryHistory['retry_at_utc'] !== null,
        'Повтор содержит безопасный код причины и срок, без текста SQL-исключения');
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
ruleAssert($queue->run(20, $clock->modify('+59 seconds'))['ready'] === 0, 'До срока повтор не выполняется');
ruleAssert($queue->run(20, $clock->modify('+60 seconds'))['ready'] === 1, 'Повтор готовит ту же операцию');
$attempt = $pdo->query('SELECT attempts,state FROM automation_operations WHERE id=' . (int) $operation['id'])->fetch();
ruleAssert((int) $attempt['attempts'] === 2 && $attempt['state'] === 'ready', 'Идентификатор сохранён после повтора');
$operationHistory = $service->operations($other, $queueRule['id']);
ruleAssert(count($operationHistory['operations']) === 2 && $operationHistory['next_before'] === null
    && $operationHistory['operations'][0] === [
        'id' => (string) $operation['id'], 'state' => 'ready', 'attempts' => 2, 'retry_at_utc' => null, 'reason_code' => null,
    ], 'Журнал показывает состояние и число попыток без данных события');
ruleAssert(count($service->operations($other, $queueRule['id'], (int) $operation['id'])['operations']) === 1,
    'Курсор исключает уже прочитанную операцию');
try {
    $service->operations($owner, $queueRule['id']);
    throw new RuntimeException('Чужой журнал доступен');
} catch (DomainException $error) {
    ruleAssert($error->getCode() === 404, 'Чужой журнал не существует для пользователя');
}
$queueBeforeDisable = $service->operations($other, $queueRule['id']);
$pdo->exec("CREATE TRIGGER `{$historyTrigger}` BEFORE INSERT ON `{$auditTable}` FOR EACH ROW
    BEGIN IF NEW.action='automation.rule.disabled' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='history probe'; END IF; END");
try {
    try {
        $service->disable($other, $queueRule['id']);
        throw new RuntimeException('Отключение без аудита');
    } catch (PDOException $error) {
        ruleAssert($error->getCode() === '45000', 'Отказ аудита отключения');
    }
    ruleAssert($service->check($other, $queueRule['id'])['enabled']
        && $service->operations($other, $queueRule['id']) === $queueBeforeDisable,
        'Отмена операций откатывается вместе с правилом');
} finally {
    $pdo->exec("DROP TRIGGER `{$historyTrigger}`");
}
$service->disable($other, $queueRule['id']);
ruleAssert(array_column($service->operations($other, $queueRule['id'])['operations'], 'state') === ['cancelled', 'cancelled'],
    'Отменённые операции остаются в личном журнале');
ruleAssert(array_column($service->operations($other, $queueRule['id'])['operations'], 'reason_code') === ['rule_disabled', 'rule_disabled'],
    'Отключение записывает причину отмены обеих активных операций');
ruleAssert((int) $pdo->query("SELECT COUNT(*) FROM automation_operations WHERE state='cancelled'")->fetchColumn() === 2,
    'Отключение отзывает подготовленные операции');
$service->create($other, $definition);
$publishReminder(103);
$pdo->exec('DELETE FROM user_roles WHERE user_id=' . $other);
ruleAssert($queue->run(20, $clock)['cancelled'] === 1, 'Отозванные права не позволяют подготовить операцию');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM automation_operations')->fetchColumn() === 3, 'Нет дублей и чужих операций');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'Предметные действия не выполняются');
// На стенде заполняем лимит действующих записей одного владельца,
// не генерируя сотни напоминаний и не запуская предметные действия.
$role->execute([$other, 'superadmin']);
$peer = $ids['narrow'];
$role->execute([$peer, 'superadmin']);
foreach ($service->listing($other)['rules'] as $previousRule) {
    $service->disable($other, $previousRule['id']);
}
$otherRuleA = $service->create($other, $definition);
$otherRuleB = $service->create($other, $definition);
$peerRule = $service->create($peer, $definition);
$insert = $pdo->prepare("INSERT INTO automation_operations
    (rule_id,notification_event_id,event_key,state,next_attempt_at) VALUES (?,1,?,?,'2026-12-14 00:00:00')");
for ($i = 0; $i < 100; ++$i) {
    $id = $i < 50 ? $otherRuleA['id'] : $otherRuleB['id'];
    $insert->execute([$id, 'quota-fixture-' . $i, ['pending', 'retry', 'ready'][$i % 3]]);
}
$firstDeferred = $publishReminder(104);
$accepted = $publishReminder(105, $peer);
$forEvent = $pdo->prepare('SELECT rule_id,state FROM automation_operations WHERE event_key=? ORDER BY rule_id');
$queue->run(1, $clock);
$forEvent->execute([$firstDeferred->idempotencyKey]);
ruleAssert($forEvent->fetchAll() === [], 'Достигший квоты владелец не получает новую операцию');
$forEvent->execute([$accepted->idempotencyKey]);
$acceptedRows = $forEvent->fetchAll();
ruleAssert(count($acceptedRows) === 1 && (int) $acceptedRows[0]['rule_id'] === $peerRule['id']
    && $acceptedRows[0]['state'] === 'ready', 'Переполненный владелец не блокирует другого');
$pdo->exec("UPDATE automation_operations SET state='cancelled' WHERE event_key='quota-fixture-0'");
$queue->run(20, $clock);
$forEvent->execute([$firstDeferred->idempotencyKey]);
ruleAssert(count($forEvent->fetchAll()) === 1, 'Один освобождённый слот не превышается несколькими правилами');
$pdo->exec("UPDATE automation_operations SET state='failed' WHERE event_key='quota-fixture-1'");
$queue->run(20, $clock);
$forEvent->execute([$firstDeferred->idempotencyKey]);
ruleAssert(count($forEvent->fetchAll()) === 2, 'После освобождения слотов источник не теряется и не порождает дубли');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'Квота не включает исполнитель');
// У владельца остаётся 50 включённых правил из сценария пагинации.
for ($i = 0; $i < 50; ++$i) {
    $lastActive = $service->create($owner, $definition);
}
$activeCount = $pdo->prepare('SELECT COUNT(*) FROM automation_rules WHERE owner_user_id=? AND enabled=1');
$activeCount->execute([$owner]);
ruleAssert((int) $activeCount->fetchColumn() === 100, 'Ровно 100 включённых правил допустимы');
ruleReject(fn () => $service->create($owner, $definition), 409);
$activeCount->execute([$owner]);
ruleAssert((int) $activeCount->fetchColumn() === 100, 'Отклонение не создаёт лишнюю запись');
ruleAssert($service->create($peer, $definition)['enabled'], 'Квота владельца не применяется к другому');
$service->disable($owner, $lastActive['id']);
$replacement = $service->create($owner, $definition);
ruleAssert($replacement['enabled'] && $replacement['id'] !== $lastActive['id']
    && !$service->check($owner, $lastActive['id'])['enabled'], 'Отключение освобождает место и оставляет историю');
ruleReject(fn () => $service->create($owner, $definition), 409);

// Профиль исчерпания повторов: изолируем одно правило и повторно используем Calendar-фикстуру.
foreach ([$other, $peer] as $actor) {
    foreach ($service->listing($actor)['rules'] as $old) {
        $service->disable($actor, $old['id']);
    }
}
$bounded = $service->create($peer, $definition);
$origin = $publishReminder(207, $peer);
$query = $pdo->prepare('SELECT id, state, attempts, next_attempt_at, reason_code FROM automation_operations WHERE rule_id=? AND event_key=?');
$read = static function () use ($query, $bounded, $origin): array {
    $query->execute([$bounded['id'], $origin->idempotencyKey]);
    $rows = $query->fetchAll();
    ruleAssert(count($rows) === 1, 'Для правила и напоминания хранится ровно одна операция');
    return $rows[0];
};
$due = $clock->modify('+3 hours');
$ref = null;
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
    BEGIN IF NEW.state='ready' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='bounded retry fixture'; END IF; END");
try {
    foreach ([60, 120, 240, 480, null] as $index => $delay) {
        $attempt = $index + 1;
        if ($attempt > 1) {
            $early = $queue->run(20, $due->modify('-1 second'));
            ruleAssert($early['retry'] === 0 && $early['failed'] === 0 && (int) $read()['attempts'] === $index,
                'За секунду до назначенного срока счётчик попыток не меняется');
        }
        $stats = $queue->run(20, $due);
        $row = $read();
        $ref ??= $row['id'];
        ruleAssert($row['id'] === $ref && (int) $row['attempts'] === $attempt, 'В срок выполняется одна попытка, ID операции не меняется');
        if ($delay !== null) {
            ruleAssert($row['state'] === 'retry' && $stats['retry'] === 1 && $row['reason_code'] === 'temporary_failure', 'До лимита операция ожидает следующего повтора');
            $due = $due->modify("+$delay seconds");
            ruleAssert($row['next_attempt_at'] === $due->format('Y-m-d H:i:s'), 'Интервал повтора должен совпадать с ожидаемым');
        } else {
            ruleAssert($row['state'] === 'failed' && $stats['failed'] === 1 && $row['reason_code'] === 'retry_exhausted', 'После пятой ошибки состояние становится терминальным');
        }
    }
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
$publisher->publish($origin);
$stats = $queue->run(20, $due->modify('+2 days'));
$after = $read();
ruleAssert($after['id'] === $ref && $after['state'] === 'failed' && (int) $after['attempts'] === 5 && $stats['queued'] === 0, 'Повтор события и устранение отказа не оживляют остановленную операцию');
$next = $publishReminder(208, $peer);
$stats = $queue->run(20, $due->modify('+2 days'));
ruleAssert($stats['queued'] === 1 && $stats['ready'] === 1, 'Новое напоминание готовится независимо от остановленной операции');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'Подготовка не меняет задачи');

require_once $root . '/modules/admin/services/RoleManagementService.php';
$admin = new \App\Services\RoleManagementService($db);
$calendarRole = $admin->createRole($other, 'automation.calendar-fixture', 'Только календарь', '');
$calendarPermission = \Core\ORM::fromTable($db, 'permissions', 'p', 'p.id')
    ->where('p.code', '=', 'calendar.use')->firstRow();
ruleAssert($calendarPermission !== null, 'Calendar permission is part of the installed schema');
(new \App\Services\AccountStateTransaction($db))->run([$peer], static function () use ($db, $calendarRole, $calendarPermission): void {
    \Core\ORM::insertRow($db, 'role_permissions', [
        'role_id' => $calendarRole, 'permission_id' => (int) $calendarPermission['id'],
    ]);
});
$probeAt = $due->modify('+3 days');
$probe = $publishReminder(209, $peer);
$admin->assignRoles($other, $peer, [$calendarRole]);
$permissions = new \App\Services\PermissionService($db);
ruleAssert($permissions->hasPermission($peer, 'calendar.use') && !$permissions->hasPermission($peer, 'tasks.use'), 'Admin removed only Tasks access, not event access');
$afterAdmin = $service->check($peer, $bounded['id']);
ruleAssert($afterAdmin['enabled'] && !$afterAdmin['valid'] && $afterAdmin['invalid_reason'] === 'action_unavailable',
    'Адресный отзыв прав не выключает правило и объясняет недоступность действия');
$catalogAfter = $service->listing($peer)['catalog'];
ruleAssert(in_array('calendar.reminder_due', $catalogAfter['events'], true) && $catalogAfter['actions'] === [] && $catalogAfter['conditions'] === [], 'Service preserves event access but hides unavailable actions and conditions');
$afterQueue = $queue->run(20, $probeAt);
ruleAssert($afterQueue['cancelled'] === 1 && $afterQueue['ready'] === 0, 'No operation becomes ready after targeted admin role reassignment');
$forEvent->execute([$probe->idempotencyKey]);
$records = $forEvent->fetchAll();
ruleAssert(count($records) === 1 && $records[0]['state'] === 'cancelled', 'Exactly one cancelled record for the affected rule and event');
$ownerRole = \Core\ORM::fromTable($db, 'roles', 'r', 'r.id')
    ->where('r.code', '=', 'superadmin')->firstRow();
ruleAssert($ownerRole !== null, 'Superadmin role is part of the installed schema');
$admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
$afterRestore = $service->check($peer, $bounded['id']);
ruleAssert($afterRestore['valid'] && $afterRestore['invalid_reason'] === null, 'Причина исчезает после возврата права');
$publisher->publish($probe);
ruleAssert($queue->run(20, $probeAt)['queued'] === 0, 'Restoring access and replaying the source does not revive the cancelled operation');
$forEvent->execute([$probe->idempotencyKey]);
ruleAssert($forEvent->fetchAll() === $records, 'The same event still has only its cancelled record');
ruleAssert($service->operations($peer, $bounded['id'])['operations'][0]['reason_code'] === 'access_revoked',
    'Возврат права не изменяет ранее сохранённую причину отмены');
$publishReminder(210, $peer);
ruleAssert($queue->run(20, $probeAt)['ready'] === 1, 'A subsequent new event is prepared after access returns');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'No task mutation introduced');
// Проверка границы после подготовки, без предметного исполнителя.
foreach (['calendar', 'tasks'] as $module) {
    $pdo->prepare("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
        VALUES (?,'1.3.0',REPEAT('a',64),'enabled','enabled') ON DUPLICATE KEY UPDATE effective_state='enabled'")->execute([$module]);
}
$findOperation = static function (\App\Services\Notifications\NotificationEvent $event) use ($pdo, $bounded): int {
    $stmt = $pdo->prepare('SELECT id FROM automation_operations WHERE rule_id=? AND event_key=?');
    $stmt->execute([$bounded['id'], $event->idempotencyKey]);
    $id = (int) $stmt->fetchColumn();
    ruleAssert($id > 0, 'Операция существует');
    return $id;
};
$unexpected = static function (): void { throw new RuntimeException('Обработчик не должен запускаться'); };
$guardEvent = $publishReminder(301, $peer);
$queue->run(20, $probeAt);
$guardId = $findOperation($guardEvent);
ruleAssert($queue->executeReady($other, $guardId, $unexpected) === 'skipped', 'Чужая операция недоступна');
$admin->assignRoles($other, $peer, [$calendarRole]);
ruleAssert($queue->executeReady($peer, $guardId, $unexpected) === 'cancelled', 'Отзыв Tasks после подготовки отменяет операцию');
$admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
ruleAssert($queue->executeReady($peer, $guardId, $unexpected) === 'skipped', 'Возврат права не оживляет отменённую операцию');

$guardEvent = $publishReminder(302, $peer);
$queue->run(20, $probeAt);
$guardId = $findOperation($guardEvent);
$pdo->exec("UPDATE module_lifecycle SET effective_state='disabled' WHERE module_id='tasks'");
ruleAssert($queue->executeReady($peer, $guardId, $unexpected) === 'cancelled', 'Даже загруженный поставщик не обходит отключение модуля');
ruleAssert($service->operations($peer, $bounded['id'])['operations'][0]['reason_code'] === 'module_unavailable',
    'Отключённый модуль отличается от отзыва права');
$pdo->exec("UPDATE module_lifecycle SET effective_state='enabled' WHERE module_id='tasks'");

// Изменение состава существующей роли, а не только переназначение.
$taskPermission = (int) $pdo->query("SELECT id FROM permissions WHERE code='tasks.use'")->fetchColumn();
ruleAssert($taskPermission > 0, 'Право Tasks зарегистрировано');
$pdo->prepare('INSERT INTO role_permissions (role_id,permission_id) VALUES (?,?)')->execute([$calendarRole, $taskPermission]);
$admin->assignRoles($other, $peer, [$calendarRole]);
$guardEvent = $publishReminder(306, $peer);
$queue->run(20, $probeAt);
$guardId = $findOperation($guardEvent);
$revoker = $installer->connect($host, $port, $name, $user, $pass);
$revoker->exec('SET SESSION innodb_lock_wait_timeout=1');
try {
    $queue->executeReady($peer, $guardId, static function () use ($revoker, $calendarRole, $taskPermission): void {
        try {
            $revoker->prepare('DELETE FROM role_permissions WHERE role_id=? AND permission_id=?')->execute([$calendarRole, $taskPermission]);
            throw new RuntimeException('Конкурентный отзыв не встретил блокировку выдачи');
        } catch (PDOException $error) {
            ruleAssert((int) ($error->errorInfo[1] ?? 0) === 1205, 'Выдача права защищена до завершения действия');
        }
        throw new RuntimeException('Проверочный откат замка');
    });
    throw new RuntimeException('Ожидался проверочный откат замка');
} catch (RuntimeException $error) {
    ruleAssert($error->getMessage() === 'Проверочный откат замка', 'После проверки замка операция остаётся готовой');
} finally {
    $revoker = null;
}
$admin->updateRole($other, $calendarRole, 'Только календарь', '', []);
ruleAssert($permissions->hasPermission($peer, 'calendar.use') && !$permissions->hasPermission($peer, 'tasks.use'),
    'Штатное изменение роли отозвало Tasks без переназначения');
ruleAssert($queue->executeReady($peer, $guardId, $unexpected) === 'cancelled', 'После изменения выдач права проверяются снова');
$admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);

$guardEvent = $publishReminder(303, $peer);
$queue->run(20, $probeAt);
$guardId = $findOperation($guardEvent);
$derived = null;
$invoked = 0;
try {
    $queue->executeReady($peer, $guardId, static function () use ($queue, $peer, $guardId): void {
        $queue->executeReady($peer, $guardId, static fn () => null);
    });
    throw new RuntimeException('Вложенный вызов не отклонён');
} catch (LogicException) {
    ruleAssert(\App\Services\AutomationOperationQueue::currentOperationId() === null, 'Контекст очищен при откате');
}
try {
    $queue->executeReady($peer, $guardId, static function () use ($publisher, $guardEvent): void {
        $publisher->publish($guardEvent);
    });
    throw new RuntimeException('Повтор корневого события из действия не отклонён');
} catch (LogicException) {
    ruleAssert(\App\Services\AutomationOperationQueue::currentOperationId() === null, 'Коллизия ключа откатывается');
}
try {
    $queue->executeReady($peer, $guardId, static function () use ($peer, $publishReminder): void {
        $publishReminder(305, $peer);
        throw new RuntimeException('Проверочный откат');
    });
    throw new RuntimeException('Ожидалось исключение обработчика');
} catch (RuntimeException $error) {
    ruleAssert($error->getMessage() === 'Проверочный откат', 'Исключение обработчика не подменяется');
}
ruleAssert((int) $pdo->query("SELECT COUNT(*) FROM calendar_events WHERE uid='00000000-0000-4000-8000-000000000305'")->fetchColumn() === 0,
    'Предметная запись и публикация откатываются вместе с операцией');
ruleAssert($queue->executeReady($peer, $guardId, static function (array $context) use (&$invoked, &$derived, $guardId, $peer, $publishReminder, $db): void {
    ruleAssert($db->inTransaction() && $context['command_id'] === 'automation:' . $guardId
        && $context['rule']['owner_user_id'] === $peer, 'Обработчик получает стабильный ID в общей транзакции');
    ++$invoked;
    $derived = $publishReminder(304, $peer);
}) === 'completed', 'Успешная транзакционная заглушка завершает операцию');
ruleAssert($queue->executeReady($peer, $guardId, $unexpected) === 'skipped' && $invoked === 1,
    'Терминальная операция не запускает обработчик повторно');
$payload = $pdo->prepare('SELECT payload_json FROM notification_events WHERE idempotency_key=?');
$payload->execute([$derived->idempotencyKey]);
ruleAssert(json_decode((string) $payload->fetchColumn(), true)[\App\Services\AutomationOperationQueue::ORIGIN_KEY] === (string) $guardId,
    'Событие, опубликованное из обработчика, автоматически получает происхождение');
$forEvent->execute([$derived->idempotencyKey]);
ruleAssert($queue->run(20, $probeAt)['queued'] === 0 && $forEvent->fetchAll() === [],
    'Производное событие не создаёт второе поколение операций');
ruleAssert((int) $pdo->query('SELECT COUNT(*) FROM tasks')->fetchColumn() === 0, 'Предметный обработчик ещё не подключён');

// Первое реальное действие: только явное личное правило и указанное событие.
$service->disable($peer, $bounded['id']);
$scenarioEvent = $publishReminder(401, $peer, false);
$foreignEvent = $publishReminder(402, $other, false);
$taskUid = str_repeat('a', 32);
$foreignUid = str_repeat('b', 32);
$makeTask = $pdo->prepare("INSERT INTO tasks (uid,user_id,title,status) VALUES (?,?,'Автоматизация','pending')");
$makeTask->execute([$taskUid, $peer]);
$makeTask->execute([$foreignUid, $other]);
$configured = ['event' => 'calendar.reminder_due', 'action' => 'tasks.complete_personal', 'scenario' => [
    'calendar_event_uid' => $scenarioEvent->payload['event_uid'], 'task_uid' => $taskUid, 'expected_version' => 1,
]];
$bad = $configured;
$bad['scenario']['task_uid'] = $foreignUid;
ruleReject(fn () => $service->create($peer, $bad), 404);
$bad = $configured;
$bad['scenario']['calendar_event_uid'] = $foreignEvent->payload['event_uid'];
ruleReject(fn () => $service->create($peer, $bad), 404);
$bad = $configured;
$bad['scenario']['expected_version'] = 2;
ruleReject(fn () => $service->create($peer, $bad), 409);
ruleReject(fn () => $service->create($peer, $configured + ['condition' => 'tasks.status_is']), 422);
$real = $service->create($peer, $configured);
ruleAssert($real['scenario'] === $configured['scenario'], 'Явная цель сохранена без неявного повышения версии');
$legacy = $service->create($peer, $definition);

// Снимок значений всех предметных таблиц, а не только счётчиков.
$previewSnapshot = static function () use ($pdo): array {
    $snapshot = [];
    foreach (['tasks', 'automation_rules', 'automation_operations', 'mutation_commands',
        'notification_events', 'notifications', 'calendar_events', 'calendar_reminders', 'user_action_log'] as $tableName) {
        $snapshot[$tableName] = $pdo->query('SELECT * FROM ' . $tableName . ' ORDER BY id')->fetchAll();
    }
    return $snapshot;
};
$preview = static function (int $actor, int $ruleId, ?int $eventId = null) use ($service, $previewSnapshot, $db, $probeAt): array {
    $before = $previewSnapshot();
    try {
        return $service->preview($actor, $ruleId, $eventId, $probeAt);
    } finally {
        ruleAssert(!$db->inTransaction() && $previewSnapshot() === $before,
            'Тестовый прогон не изменяет предметные таблицы и завершает снимок');
    }
};
$sourceId = static function (\App\Services\Notifications\NotificationEvent $event) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT id FROM notification_events WHERE event_name=? AND idempotency_key=?');
    $stmt->execute([$event->name, $event->idempotencyKey]);
    $id = (int) $stmt->fetchColumn();
    ruleAssert($id > 0, 'Опубликованный источник существует');
    return $id;
};
ruleAssert($preview($peer, $real['id']) === [
    'would_execute' => false, 'reason_code' => 'source_unavailable', 'event_id' => null, 'occurred_at_utc' => null,
], 'До публикации конкретного напоминания прогноз не допускает действие');
ruleAssert($preview($peer, $legacy['id'])['reason_code'] === 'scenario_invalid', 'Декларация без сценария не исполняется');
ruleReject(fn () => $preview($other, $real['id']), 404);
ruleReject(fn () => $preview($ids['blocked'], $real['id']), 401);
ruleReject(fn () => $preview($peer, $real['id'], 0), 422);
$foreignSource = $preview($peer, $real['id'], $sourceId($event));
ruleAssert($foreignSource['reason_code'] === 'source_unavailable' && $foreignSource['event_id'] === null
    && $foreignSource['occurred_at_utc'] === null, 'Чужой источник не раскрывается');

$otherReminder = $publishReminder(403, $peer);
$queue->run(20, $probeAt);
ruleAssert($queue->runConfigured(20, $probeAt)['completed'] === 0, 'Другое напоминание и старое правило не запускают действие');

$publisher->publish($scenarioEvent);
$scenarioSourceId = $sourceId($scenarioEvent);
$forecast = $preview($peer, $real['id']);
ruleAssert($forecast['would_execute'] && $forecast['reason_code'] === null
    && $forecast['event_id'] === (string) $scenarioSourceId && $forecast['occurred_at_utc'] !== null,
    'Выбран конкретный опубликованный источник до постановки операции');
ruleAssert($preview($peer, $real['id'], $scenarioSourceId) === $forecast,
    'Явный идентификатор и выбранный сервером источник совпадают');
ruleAssert($preview($peer, $real['id'], $sourceId($otherReminder))['reason_code'] === 'source_mismatch',
    'Другое собственное напоминание не запускает сценарий');
$lateRule = $service->create($peer, $configured);
ruleAssert($preview($peer, $lateRule['id'], $scenarioSourceId)['reason_code'] === 'event_before_rule',
    'Не допускается событие до создания правила');
$service->disable($peer, $lateRule['id']);
$pdo->exec("UPDATE module_lifecycle SET effective_state='disabled' WHERE module_id='tasks'");
ruleAssert($preview($peer, $real['id'])['reason_code'] === 'module_unavailable', 'Проверяется фактическое состояние модуля');
$pdo->exec("UPDATE module_lifecycle SET effective_state='enabled' WHERE module_id='tasks'");
$queue->run(20, $probeAt);
$operationFor = static function (int $ruleId, \App\Services\Notifications\NotificationEvent $event) use ($pdo): array {
    $stmt = $pdo->prepare('SELECT id,state,attempts,reason_code FROM automation_operations WHERE rule_id=? AND event_key=?');
    $stmt->execute([$ruleId, $event->idempotencyKey]);
    $rows = $stmt->fetchAll();
    ruleAssert(count($rows) === 1, 'Одна операция на событие и правило');
    return $rows[0];
};
ruleAssert($operationFor($real['id'], $otherReminder)['reason_code'] === 'source_mismatch', 'Отличаем другое напоминание от недоступного источника');
$prepared = $operationFor($real['id'], $scenarioEvent);
ruleAssert($prepared['state'] === 'ready' && $prepared['reason_code'] === null, 'Действие подготовлено до выполнения');
ruleAssert($preview($peer, $real['id']) === $forecast, 'Подготовка не меняет прогноз и не исполняется тестовым прогоном');
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
    BEGIN IF NEW.state='completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='action rollback fixture'; END IF; END");
try {
    ruleAssert($queue->runConfigured(20, $probeAt)['retry'] === 1, 'Ошибка завершения назначает повтор');
    ruleAssert($operationFor($real['id'], $scenarioEvent)['reason_code'] === 'temporary_failure', 'Причина временного сбоя действия');
    ruleAssert($preview($peer, $real['id'])['reason_code'] === 'retry_deferred', 'До срока повтора прогноз сообщает об отсрочке');
    ruleAssert((int) $pdo->query("SELECT version FROM tasks WHERE uid='$taskUid'")->fetchColumn() === 1, 'Версия не изменилась после отката');
    ruleAssert((int) $pdo->query("SELECT COUNT(*) FROM mutation_commands WHERE actor_key='automation:user:$peer'")->fetchColumn() === 0,
        'Квитанция откатывается вместе с задачей');
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
$nextAt = $probeAt->modify('+60 seconds');
$queue->run(20, $nextAt);
ruleAssert($queue->runConfigured(20, $nextAt)['completed'] === 1, 'Повтор завершает задачу');
$row = $pdo->query("SELECT status,version,completed_at FROM tasks WHERE uid='$taskUid'")->fetch();
ruleAssert($row['status'] === 'completed' && (int) $row['version'] === 2 && $row['completed_at'] !== null,
    'Штатная версионная команда завершила только указанную задачу');
$done = $operationFor($real['id'], $scenarioEvent);
ruleAssert($done['id'] === $prepared['id'] && $done['state'] === 'completed' && $done['reason_code'] === null, 'Операция завершена атомарно с той же идентичностью');
ruleAssert($preview($peer, $real['id'])['reason_code'] === 'already_processed', 'Завершённое событие не прогнозирует повторное выполнение');
$publisher->publish($scenarioEvent);
$queue->run(20, $nextAt);
ruleAssert($queue->runConfigured(20, $nextAt)['completed'] === 0 && $operationFor($real['id'], $scenarioEvent) === $done
    && (int) $pdo->query("SELECT version FROM tasks WHERE uid='$taskUid'")->fetchColumn() === 2,
    'Повтор источника не меняет задачу второй раз');
ruleAssert((int) $pdo->query("SELECT COUNT(*) FROM mutation_commands WHERE actor_key='automation:user:$peer' AND status='applied'")->fetchColumn() === 1,
    'Одна квитанция команды автоматизации в отдельном пространстве идентичности');
$service->disable($peer, $legacy['id']);
$service->disable($peer, $real['id']);

$staleUid = str_repeat('c', 32);
$makeTask->execute([$staleUid, $peer]);
$staleEvent = $publishReminder(404, $peer, false);
$stale = $configured;
$stale['scenario'] = ['calendar_event_uid' => $staleEvent->payload['event_uid'], 'task_uid' => $staleUid, 'expected_version' => 1];
$staleRule = $service->create($peer, $stale);
(new \App\Services\Tasks\TaskVersionMutationService($db))->mutateOwned($peer, $staleUid, 1, 'manual-edit-404', 'task.api.update', ['title' => 'Изменено вручную']);
$publisher->publish($staleEvent);
ruleAssert($preview($peer, $staleRule['id'])['reason_code'] === 'version_conflict', 'Тестовый прогон использует штатную проверку версии');
$queue->run(20, $nextAt);
ruleAssert($queue->runConfigured(20, $nextAt)['cancelled'] === 1
    && $operationFor($staleRule['id'], $staleEvent)['reason_code'] === 'version_conflict', 'Конфликт версии отменяет действие');
ruleAssert($pdo->query("SELECT status FROM tasks WHERE uid='$staleUid'")->fetchColumn() === 'pending', 'Новая версия не перезаписана');
$service->disable($peer, $staleRule['id']);

$revokeEvent = $publishReminder(405, $peer, false);
$revoke = $stale;
$revoke['scenario']['calendar_event_uid'] = $revokeEvent->payload['event_uid'];
$revoke['scenario']['expected_version'] = 2;
$revokeRule = $service->create($peer, $revoke);
$publisher->publish($revokeEvent);
$queue->run(20, $nextAt);
$admin->assignRoles($other, $peer, [$calendarRole]);
ruleAssert($preview($peer, $revokeRule['id'])['reason_code'] === 'access_revoked', 'Тестовый прогон не обходит отзыв полномочий');
ruleAssert($queue->runConfigured(20, $nextAt)['cancelled'] === 1
    && $operationFor($revokeRule['id'], $revokeEvent)['reason_code'] === 'access_revoked', 'Отзыв Tasks после подготовки блокирует реальное действие');
$admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
$service->disable($peer, $revokeRule['id']);

$stopEvent = $publishReminder(406, $peer, false);
$stop = $revoke;
$stop['scenario']['calendar_event_uid'] = $stopEvent->payload['event_uid'];
$stopRule = $service->create($peer, $stop);
$publisher->publish($stopEvent);
$queue->run(20, $nextAt);
$service->disable($peer, $stopRule['id']);
ruleAssert($preview($peer, $stopRule['id'])['reason_code'] === 'rule_disabled', 'Отключённое правило не прогнозирует действие');
ruleAssert($queue->runConfigured(20, $nextAt)['completed'] === 0
    && $operationFor($stopRule['id'], $stopEvent)['reason_code'] === 'rule_disabled'
    && $pdo->query("SELECT status FROM tasks WHERE uid='$staleUid'")->fetchColumn() === 'pending',
    'Отключение после подготовки не меняет задачу');
ruleAssert($pdo->query("SELECT status FROM tasks WHERE uid='$foreignUid'")->fetchColumn() === 'pending',
    'Чужая задача осталась неизменной');


// Недоступность цели после подготовки отличается от конфликта версии.
$missingEvent = $publishReminder(407, $peer, false);
$missing = $stop;
$missing['scenario']['calendar_event_uid'] = $missingEvent->payload['event_uid'];
$missingRule = $service->create($peer, $missing);
$publisher->publish($missingEvent);
$queue->run(20, $nextAt);
$pdo->prepare('UPDATE tasks SET is_deleted=1 WHERE uid=?')->execute([$staleUid]);
ruleAssert($preview($peer, $missingRule['id'])['reason_code'] === 'target_unavailable', 'Удалённая цель недоступна прогнозу');
ruleAssert($queue->runConfigured(20, $nextAt)['cancelled'] === 1
    && $operationFor($missingRule['id'], $missingEvent)['reason_code'] === 'target_unavailable',
    'Недоступная задача получает отдельный безопасный код');
$service->disable($peer, $missingRule['id']);
// Отмена источника после подготовки не меняет личную задачу.
$sourceTask = str_repeat('d', 32);
$makeTask->execute([$sourceTask, $peer]);
$sourceEvent = $publishReminder(408, $peer, false);
$sourceConfig = $configured;
$sourceConfig['scenario'] = ['calendar_event_uid' => $sourceEvent->payload['event_uid'], 'task_uid' => $sourceTask, 'expected_version' => 1];
$sourceRule = $service->create($peer, $sourceConfig);
$publisher->publish($sourceEvent);
$queue->run(20, $nextAt);
$pdo->prepare("UPDATE calendar_events SET status='cancelled' WHERE uid=?")->execute([$sourceEvent->payload['event_uid']]);
ruleAssert($preview($peer, $sourceRule['id'])['reason_code'] === 'source_unavailable', 'Отменённый источник недоступен прогнозу');
ruleAssert($queue->runConfigured(20, $nextAt)['cancelled'] === 1
    && $operationFor($sourceRule['id'], $sourceEvent)['reason_code'] === 'source_unavailable',
    'Отменённое напоминание получает отдельный безопасный код');
$service->disable($peer, $sourceRule['id']);

// Второе действие: создание личной задачи из явного шаблона.
$createEvent = $publishReminder(409, $peer, false);
$createDefinition = ['event' => 'calendar.reminder_due', 'action' => 'tasks.create_personal', 'scenario' => [
    'calendar_event_uid' => $createEvent->payload['event_uid'],
    'task_template' => ['title' => 'Проверить резервную копию', 'description' => 'По календарю', 'priority' => 'high'],
]];
ruleReject(fn () => $service->create($peer, ['event' => 'calendar.reminder_due', 'action' => 'tasks.create_personal']), 422);
$bad = $createDefinition;
$bad['scenario']['task_template']['owner_user_id'] = $other;
ruleReject(fn () => $service->create($peer, $bad), 422);
$bad = $createDefinition;
$bad['scenario']['task_template']['title'] = ' ';
ruleReject(fn () => $service->create($peer, $bad), 422);
$bad = $createDefinition;
$bad['scenario']['calendar_event_uid'] = $foreignEvent->payload['event_uid'];
ruleReject(fn () => $service->create($peer, $bad), 404);
ruleReject(fn () => $service->create($peer, $createDefinition + ['condition' => 'tasks.status_is']), 422);
$createRule = $service->create($peer, $createDefinition);
ruleAssert($createRule['scenario'] === $createDefinition['scenario'], 'Явный шаблон сохраняется');
ruleAssert(in_array('tasks.create_personal', $service->listing($peer)['catalog']['actions'], true), 'Действие опубликовано в каталоге');
ruleAssert($preview($peer, $createRule['id'])['reason_code'] === 'source_unavailable', 'До публикации новая задача не прогнозируется');
$publisher->publish($createEvent);
ruleAssert($preview($peer, $createRule['id'])['would_execute'], 'Прогноз создания задачи доступен без записи');
$queue->run(20, $nextAt);
$createdRows = $pdo->prepare("SELECT user_id,title,description,priority,status,version FROM tasks WHERE title=?");
$createdRows->execute([$createDefinition['scenario']['task_template']['title']]);
ruleAssert($createdRows->fetchAll() === [], 'Подготовка не создаёт задачу');
$receiptCount = $pdo->prepare("SELECT COUNT(*) FROM mutation_commands WHERE actor_key=? AND action='task.automation.create'");
$receiptCount->execute(['automation:user:' . $peer]);
ruleAssert((int) $receiptCount->fetchColumn() === 0, 'До исполнения нет квитанции создания');
$taskSearchRevision = static fn (): int => (int) $db->fetchValue(
    "SELECT revision FROM workspace_search_generation_state WHERE owner_user_id=:owner AND module_id='tasks'",
    [':owner' => $peer]);
$beforeTaskCreateRevision = $taskSearchRevision();
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
    BEGIN IF NEW.state='completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='create rollback fixture'; END IF; END");
try {
    ruleAssert($queue->runConfigured(20, $nextAt)['retry'] === 1, 'Отказ завершения откатывает создание задачи');
    $createdRows->execute([$createDefinition['scenario']['task_template']['title']]);
    $receiptCount->execute(['automation:user:' . $peer]);
    ruleAssert($createdRows->fetchAll() === [] && (int) $receiptCount->fetchColumn() === 0
        && $taskSearchRevision() === $beforeTaskCreateRevision, 'Задача, квитанция и поисковая ревизия откатились вместе');
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
$createAt = $nextAt->modify('+60 seconds');
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 1, 'Повтор создаёт одну задачу');
$createdRows->execute([$createDefinition['scenario']['task_template']['title']]);
$created = $createdRows->fetchAll();
ruleAssert(count($created) === 1 && (int) $created[0]['user_id'] === $peer
    && $created[0]['description'] === 'По календарю' && $created[0]['priority'] === 'high'
    && $created[0]['status'] === 'pending' && (int) $created[0]['version'] === 1, 'Создана личная незавершённая задача по шаблону');
$receiptCount->execute(['automation:user:' . $peer]);
ruleAssert((int) $receiptCount->fetchColumn() === 1, 'Одна квитанция новой команды');
ruleAssert($taskSearchRevision() === $beforeTaskCreateRevision + 1, 'Создание автоматизацией повышает поисковую ревизию один раз');
$publisher->publish($createEvent);
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 0
    && $operationFor($createRule['id'], $createEvent)['state'] === 'completed', 'Повтор публикации не создаёт новую задачу');
$createdRows->execute([$createDefinition['scenario']['task_template']['title']]);
ruleAssert($createdRows->fetchAll() === $created && $taskSearchRevision() === $beforeTaskCreateRevision + 1,
    'Повтор автоматизации не создаёт дубликаты и не повышает ревизию');
$service->disable($peer, $createRule['id']);

$createRevoked = $publishReminder(410, $peer, false);
$createDefinition['scenario']['calendar_event_uid'] = $createRevoked->payload['event_uid'];
$createRevokedRule = $service->create($peer, $createDefinition);
$publisher->publish($createRevoked);
$queue->run(20, $createAt);
$admin->assignRoles($other, $peer, [$calendarRole]);
try {
    ruleAssert($preview($peer, $createRevokedRule['id'])['reason_code'] === 'access_revoked', 'Прогноз учитывает отзыв Tasks');
    ruleAssert($queue->runConfigured(20, $createAt)['cancelled'] === 1
        && $operationFor($createRevokedRule['id'], $createRevoked)['reason_code'] === 'access_revoked', 'Отзыв после подготовки останавливает создание');
    $createdRows->execute([$createDefinition['scenario']['task_template']['title']]);
    ruleAssert($createdRows->fetchAll() === $created && $taskSearchRevision() === $beforeTaskCreateRevision + 1,
        'Отозванное право не создаёт задачу и не повышает ревизию');
} finally {
    $admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
}
$service->disable($peer, $createRevokedRule['id']);

// Событие фактического завершения личной задачи, а не повторного сохранения.
$firstUid = str_repeat('e', 32);
$derivedTaskUid = str_repeat('f', 32);
$makeTask->execute([$firstUid, $peer]);
$makeTask->execute([$derivedTaskUid, $peer]);
$nextDefinition = ['event' => 'tasks.personal_completed', 'action' => 'tasks.create_personal', 'scenario' => [
    'source_task_uid' => $firstUid,
    'task_template' => ['title' => 'Следующий этап проекта'],
]];
$bad = $nextDefinition;
$bad['scenario']['source_task_uid'] = $foreignUid;
ruleReject(fn () => $service->create($peer, $bad), 404);
ruleReject(fn () => $service->create($peer, ['event' => 'tasks.personal_completed', 'action' => 'tasks.complete_personal']), 422);
$nextRule = $service->create($peer, $nextDefinition);
ruleAssert($nextRule['scenario']['task_template']['priority'] === 'medium', 'Шаблон нормализован');
ruleAssert($preview($peer, $nextRule['id'])['reason_code'] === 'source_unavailable', 'До завершения источник отсутствует');
$mutator = new \App\Services\Tasks\TaskVersionMutationService($db);
$completionEvents = $pdo->prepare("SELECT id,idempotency_key,payload_json FROM notification_events
    WHERE event_name='tasks.personal_completed' AND idempotency_key LIKE ? ORDER BY id");
$readCompletions = static function (string $uid) use ($completionEvents): array {
    $completionEvents->execute(['tasks.personal_completed:' . $uid . ':v%']);
    return $completionEvents->fetchAll();
};
$conflict = $mutator->mutateOwned($peer, $firstUid, 2, 'next-conflict-001', 'task.api.update', ['status' => 'completed']);
ruleAssert(!$conflict['success'] && $readCompletions($firstUid) === [], 'Конфликт не публикует событие');
$completionTrigger = $pdo->namespace->name('task_completion_publish_probe');
$eventTable = $pdo->namespace->name('notification_events');
$pdo->exec("CREATE TRIGGER `{$completionTrigger}` BEFORE INSERT ON `{$eventTable}` FOR EACH ROW
    BEGIN IF NEW.event_name='tasks.personal_completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='completion publish probe'; END IF; END");
try {
    try {
        $mutator->mutateOwned($peer, $firstUid, 1, 'next-finish-001', 'task.api.update', ['status' => 'completed']);
        throw new RuntimeException('Завершение без публикации не должно фиксироваться');
    } catch (PDOException $error) {
        ruleAssert($error->getCode() === '45000', 'Отказ вызван публикацией события');
    }
    ruleAssert(!$db->inTransaction() && $readCompletions($firstUid) === []
        && $pdo->query("SELECT status FROM tasks WHERE uid='$firstUid'")->fetchColumn() === 'pending'
        && (int) $pdo->query("SELECT version FROM tasks WHERE uid='$firstUid'")->fetchColumn() === 1,
        'Отказ публикации откатывает переход и позволяет повторить команду');
} finally {
    $pdo->exec("DROP TRIGGER `{$completionTrigger}`");
}
$finish = $mutator->mutateOwned($peer, $firstUid, 1, 'next-finish-001', 'task.api.update', ['status' => 'completed']);
ruleAssert($finish['success'], 'Выбранная задача завершена штатной командой');
$completion = $readCompletions($firstUid);
ruleAssert(count($completion) === 1 && $completion[0]['idempotency_key'] === 'tasks.personal_completed:' . $firstUid . ':v2',
    'Событие имеет стабильный ключ перехода');
$delivery = $pdo->prepare('SELECT COUNT(*) FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id WHERE n.event_id=?');
$delivery->execute([(int) $completion[0]['id']]);
ruleAssert((int) $delivery->fetchColumn() === 0, 'Служебное событие не создаёт внешнюю доставку');
$mutator->mutateOwned($peer, $firstUid, 1, 'next-finish-001', 'task.api.update', ['status' => 'completed']);
$mutator->mutateOwned($peer, $firstUid, 2, 'next-finish-002', 'task.api.update', ['status' => 'completed']);
ruleAssert($readCompletions($firstUid) === $completion, 'Повтор команды и сохранение completed не создают событие');
ruleAssert($preview($peer, $nextRule['id'])['would_execute'], 'Прогноз использует завершение исходной задачи');
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 1, 'Выполнено одно действие следующего этапа');
$nextRows = $pdo->prepare("SELECT user_id,status,version FROM tasks WHERE title='Следующий этап проекта'");
$nextRows->execute();
$nextTasks = $nextRows->fetchAll();
ruleAssert(count($nextTasks) === 1 && (int) $nextTasks[0]['user_id'] === $peer
    && $nextTasks[0]['status'] === 'pending' && (int) $nextTasks[0]['version'] === 1, 'Следующая задача принадлежит владельцу правила');
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 0, 'Повтор прохода не создаёт дубликат');
$nextRows->execute();
ruleAssert($nextRows->fetchAll() === $nextTasks, 'Количество созданных задач не меняется');
$service->disable($peer, $nextRule['id']);

// Завершение, вызванное другим правилом, не запускает цепочку.
$nextDefinition['scenario']['source_task_uid'] = $derivedTaskUid;
$derivedRule = $service->create($peer, $nextDefinition);
$derivedReminder = $publishReminder(411, $peer, false);
$derivedConfig = $configured;
$derivedConfig['scenario'] = [
    'calendar_event_uid' => $derivedReminder->payload['event_uid'],
    'task_uid' => $derivedTaskUid, 'expected_version' => 1,
];
$derivedCalendarRule = $service->create($peer, $derivedConfig);
$publisher->publish($derivedReminder);
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 1, 'Календарное правило завершило источник');
$derivedEvents = $readCompletions($derivedTaskUid);
ruleAssert(count($derivedEvents) === 1 && isset(json_decode($derivedEvents[0]['payload_json'], true)[\App\Services\AutomationOperationQueue::ORIGIN_KEY]),
    'Событие завершения автоматически помечено производным');
ruleAssert($preview($peer, $derivedRule['id'])['reason_code'] === 'cycle_blocked', 'Прогноз не допускает производное событие');
$queue->run(20, $createAt);
ruleAssert($queue->runConfigured(20, $createAt)['completed'] === 0, 'Производное событие не запускает следующее правило');
$nextRows->execute();
ruleAssert($nextRows->fetchAll() === $nextTasks, 'Цепочка не создала дополнительных задач');
$service->disable($peer, $derivedRule['id']);
$service->disable($peer, $derivedCalendarRule['id']);

// Общая задача: владелец настраивает уведомление другому участнику.
$boardUid = str_repeat('1', 32);
$boardTaskUid = str_repeat('2', 32);
$removedTaskUid = str_repeat('3', 32);
$revokedTaskUid = str_repeat('4', 32);
$pdo->prepare("INSERT INTO task_boards (uid,owner_user_id,name,audience) VALUES (?,?,'Автоматизация','members')")
    ->execute([$boardUid, $other]);
$boardId = (int) $pdo->lastInsertId();
$memberInsert = $pdo->prepare("INSERT INTO task_board_members (board_id,user_id,role) VALUES (?,?,'member')");
$memberInsert->execute([$boardId, $peer]);
$boardItemInsert = $pdo->prepare("INSERT INTO task_board_items (uid,board_id,creator_user_id,title,status)
    VALUES (?,?,?,'Закрытый заголовок общей задачи','pending')");
foreach ([$boardTaskUid, $removedTaskUid, $revokedTaskUid] as $boardItemUid) {
    $boardItemInsert->execute([$boardItemUid, $boardId, $other]);
}
$boardDefinition = ['event' => 'tasks.board_completed', 'action' => 'tasks.notify_board_member', 'scenario' => [
    'source_task_uid' => $boardTaskUid, 'recipient_user_id' => $peer,
]];
$bad = $boardDefinition;
$bad['scenario']['recipient_user_id'] = $owner;
ruleReject(fn () => $service->create($other, $bad), 404);
$bad['scenario']['recipient_user_id'] = $other;
ruleReject(fn () => $service->create($peer, $bad), 404);
$bad = $boardDefinition;
$bad['scenario']['recipient_user_id'] = (string) $peer;
ruleReject(fn () => $service->create($other, $bad), 422);
$boardRule = $service->create($other, $boardDefinition);
ruleAssert($boardRule['scenario'] === $boardDefinition['scenario'], 'Выбранный адресат сохранён');
ruleAssert($preview($other, $boardRule['id'])['reason_code'] === 'source_unavailable', 'До завершения источник отсутствует');
$boardMutator = new \App\Services\Tasks\TaskBoardVersionMutationService($db);
$boardEvents = $pdo->prepare("SELECT id,idempotency_key FROM notification_events
    WHERE event_name='tasks.board_completed' AND idempotency_key LIKE ? ORDER BY id");
$readBoardEvents = static function (string $uid) use ($boardEvents): array {
    $boardEvents->execute(['tasks.board_completed:' . $uid . ':v%']);
    return $boardEvents->fetchAll();
};
$notices = $pdo->prepare("SELECT n.id,n.recipient_user_id,n.title,n.body,n.target_path,e.payload_json
    FROM notifications n JOIN notification_events e ON e.id=n.event_id
    WHERE e.event_name='tasks.board_completion_notice' ORDER BY n.id");
$readBoardNotices = static function () use ($notices): array {
    $notices->execute();
    return $notices->fetchAll();
};
$conflict = $boardMutator->mutate($peer, $boardTaskUid, 2, 'board-auto-conflict', 'task.board.update', ['status' => 'completed']);
ruleAssert(!$conflict['success'] && $readBoardEvents($boardTaskUid) === [], 'Конфликт не публикует завершение');
$boardMutator->mutate($peer, $boardTaskUid, 1, 'board-auto-finish', 'task.board.update', ['status' => 'completed']);
$boardCompletion = $readBoardEvents($boardTaskUid);
ruleAssert(count($boardCompletion) === 1 && $boardCompletion[0]['idempotency_key'] === 'tasks.board_completed:' . $boardTaskUid . ':v2',
    'Фактическое завершение участником публикует событие владельцу');
$boardMutator->mutate($peer, $boardTaskUid, 1, 'board-auto-finish', 'task.board.update', ['status' => 'completed']);
$boardMutator->mutate($peer, $boardTaskUid, 2, 'board-auto-save', 'task.board.update', ['status' => 'completed']);
ruleAssert($readBoardEvents($boardTaskUid) === $boardCompletion, 'Повтор сохранения не публикует новое событие');
ruleAssert($preview($other, $boardRule['id'])['would_execute'], 'Прогноз проверяет доступ адресата');
$queue->run(20, $createAt);
ruleAssert($readBoardNotices() === [], 'Подготовка не создаёт уведомление адресату');
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE UPDATE ON `{$table}` FOR EACH ROW
    BEGIN IF NEW.state='completed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='board notice rollback'; END IF; END");
try {
    ruleAssert($queue->runConfigured(20, $createAt)['retry'] === 1 && $readBoardNotices() === [],
        'Отказ фиксации откатывает уведомление');
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
$boardAt = $createAt->modify('+60 seconds');
$queue->run(20, $boardAt);
ruleAssert($queue->runConfigured(20, $boardAt)['completed'] === 1, 'После повтора уведомление доставлено внутри приложения');
$boardNotices = $readBoardNotices();
ruleAssert(count($boardNotices) === 1 && (int) $boardNotices[0]['recipient_user_id'] === $peer
    && !str_contains($boardNotices[0]['body'], 'Закрытый заголовок')
    && $boardNotices[0]['target_path'] === '/tasks/boards?board=' . $boardUid . '&task=' . $boardTaskUid,
    'Только выбранный участник получает нейтральное сообщение и защищённую ссылку');
ruleAssert(isset(json_decode($boardNotices[0]['payload_json'], true)[\App\Services\AutomationOperationQueue::ORIGIN_KEY]),
    'Уведомление помечено производным событием');
$queue->run(20, $boardAt);
ruleAssert($queue->runConfigured(20, $boardAt)['completed'] === 0 && $readBoardNotices() === $boardNotices,
    'Повтор прохода не дублирует уведомление');
$service->disable($other, $boardRule['id']);

$boardDefinition['scenario']['source_task_uid'] = $removedTaskUid;
$removedRule = $service->create($other, $boardDefinition);
$boardMutator->mutate($peer, $removedTaskUid, 1, 'board-auto-remove', 'task.board.update', ['status' => 'completed']);
$queue->run(20, $boardAt);
$pdo->prepare('DELETE FROM task_board_members WHERE board_id=? AND user_id=?')->execute([$boardId, $peer]);
ruleAssert($preview($other, $removedRule['id'])['reason_code'] === 'target_unavailable', 'Удаление участника учитывается прогнозом');
ruleAssert($queue->runConfigured(20, $boardAt)['cancelled'] === 1 && $readBoardNotices() === $boardNotices,
    'Удалённый участник не получает уведомление');
$service->disable($other, $removedRule['id']);
$memberInsert->execute([$boardId, $peer]);

$boardDefinition['scenario']['source_task_uid'] = $revokedTaskUid;
$revokedBoardRule = $service->create($other, $boardDefinition);
$boardMutator->mutate($other, $revokedTaskUid, 1, 'board-auto-revoke', 'task.board.update', ['status' => 'completed']);
$queue->run(20, $boardAt);
$admin->assignRoles($other, $peer, [$calendarRole]);
try {
    ruleAssert($preview($other, $revokedBoardRule['id'])['reason_code'] === 'target_unavailable', 'Отзыв права адресата учитывается прогнозом');
    ruleAssert($queue->runConfigured(20, $boardAt)['cancelled'] === 1 && $readBoardNotices() === $boardNotices,
        'Отзыв права адресата до исполнения отменяет доставку');
} finally {
    $admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
}
$service->disable($other, $revokedBoardRule['id']);

// Files: проверяем реальное содержимое и транзакционную регистрацию личной загрузки.
$pdo->prepare("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
    VALUES ('files','1.3.0',REPEAT('a',64),'enabled','enabled') ON DUPLICATE KEY UPDATE effective_state='enabled'")->execute();
$runtime = ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks', 'files']);
$service = new AutomationRuleService($db, $runtime);
$queue = new \App\Services\AutomationOperationQueue($db, $runtime);
$files = new \App\Services\FileLifecycleService($db);
$folderUid = str_repeat('5', 64);
$otherFolderUid = str_repeat('6', 64);
$foreignFolderUid = str_repeat('7', 64);
$folderInsert = $pdo->prepare("INSERT INTO user_files (uid,user_id,name,type) VALUES (?,?,'Автоматизация','folder')");
$folderInsert->execute([$folderUid, $peer]);
$folderId = (int) $pdo->lastInsertId();
$folderInsert->execute([$otherFolderUid, $peer]);
$otherFolderId = (int) $pdo->lastInsertId();
$folderInsert->execute([$foreignFolderUid, $other]);
$fileDefinition = ['event' => 'files.personal_uploaded', 'action' => 'tasks.create_personal', 'scenario' => [
    'source_folder_uid' => $folderUid, 'task_template' => ['title' => 'Проверить новый документ'],
]];
$bad = $fileDefinition;
$bad['scenario']['source_folder_uid'] = $foreignFolderUid;
ruleReject(fn () => $service->create($peer, $bad), 404);
$bad = $fileDefinition;
$bad['scenario']['source_folder_uid'] = 'root';
ruleReject(fn () => $service->create($peer, $bad), 422);
$fileRule = $service->create($peer, $fileDefinition);
ruleAssert($fileRule['scenario']['source_folder_uid'] === $folderUid, 'Правило хранит UID выбранной папки');

$privateRoot = sys_get_temp_dir() . '/notes-automation-files-' . bin2hex(random_bytes(6));
mkdir($privateRoot, 0700);
$previousRoot = getenv('PRIVATE_STORAGE_PATH');
putenv('PRIVATE_STORAGE_PATH=' . $privateRoot);
$makeUpload = static function (string $uid, ?int $parent, string $contents = 'document') use ($privateRoot, $peer): array {
    $path = $privateRoot . '/' . bin2hex(random_bytes(8)) . '.txt';
    file_put_contents($path, $contents);
    return ['uid' => $uid, 'user_id' => $peer, 'parent_id' => $parent, 'name' => 'Документ',
        'type' => 'document', 'mime_type' => 'text/plain', 'size' => strlen($contents), 'path' => $path, 'extension' => 'txt'];
};
$readUploads = static fn (): array => $pdo->query("SELECT id,idempotency_key,payload_json FROM notification_events
    WHERE event_name='files.personal_uploaded' ORDER BY id")->fetchAll();
$readFileTasks = static fn (): array => $pdo->query("SELECT user_id,status,version FROM tasks
    WHERE title='Проверить новый документ' ORDER BY id")->fetchAll();
$fileRevision = static fn (int $actor): int => (int) $db->fetchValue(
    "SELECT revision FROM workspace_search_generation_state WHERE owner_user_id=:owner AND module_id='files'",
    [':owner' => $actor]);
$revisionBeforeFiles = $fileRevision($peer);
$otherFilesRevision = $fileRevision($other);
try {
    $files->registerUploadedFile($makeUpload(str_repeat('8', 64), $otherFolderId));
    $files->registerUploadedFile($makeUpload(str_repeat('9', 64), null));
    ruleAssert($readUploads() === [], 'Другая папка и корень не публикуют событие правила');
    ruleAssert($fileRevision($peer) === $revisionBeforeFiles + 2, 'Две загрузки без правила увеличивают ревизию Files');
    $fileUid = str_repeat('a', 64);
    $file = $makeUpload($fileUid, $folderId);
    $fileCommand = 'file-upload:' . str_repeat('a', 32);
    $invalid = $file;
    $invalid['size']++;
    try {
        $files->registerUploadedFile($invalid, $fileCommand);
        throw new RuntimeException('Неполная загрузка должна быть отклонена');
    } catch (RuntimeException $error) {
        ruleAssert(str_contains($error->getMessage(), 'не полностью'), 'Неполная загрузка отклонена до транзакции');
    }
    ruleAssert($readUploads() === [], 'Неполная загрузка не публикует событие');
    $pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON `{$eventTable}` FOR EACH ROW
        BEGIN IF NEW.event_name='files.personal_uploaded' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='file upload rollback'; END IF; END");
    try {
        try {
            $files->registerUploadedFile($file, $fileCommand);
            throw new RuntimeException('Запись файла без события не должна фиксироваться');
        } catch (PDOException $error) {
            ruleAssert($error->getCode() === '45000', 'Отказ вызван публикацией файла');
        }
        $fileExists = $pdo->prepare('SELECT COUNT(*) FROM user_files WHERE uid=?');
        $fileExists->execute([$fileUid]);
        ruleAssert((int) $fileExists->fetchColumn() === 0 && $readUploads() === []
            && $fileRevision($peer) === $revisionBeforeFiles + 2, 'Событие, файл, квитанция и ревизия откатились');
    } finally {
        $pdo->exec("DROP TRIGGER `{$trigger}`");
    }
    $registered = $files->registerUploadedFile($file, $fileCommand);
    $uploads = $readUploads();
    ruleAssert(!$registered['replayed'] && count($uploads) === 1 && $uploads[0]['idempotency_key'] === 'files.personal_uploaded:' . $fileUid,
        'Успешная загрузка публикует одно событие по UID файла');
    $repeated = $files->registerUploadedFile($makeUpload(str_repeat('b', 64), $folderId), $fileCommand);
    ruleAssert($repeated['replayed'] && $repeated['id'] === $registered['id'] && $repeated['uid'] === $fileUid && $readUploads() === $uploads,
        'Повтор команды возвращает исходный файл без нового события');
    ruleAssert($fileRevision($peer) === $revisionBeforeFiles + 3, 'Повтор загрузки не увеличил ревизию Files');
    ruleReject(fn () => $files->registerUploadedFile($makeUpload(str_repeat('c', 64), $folderId, 'different'), $fileCommand), 422);
    ruleAssert($service->preview($peer, $fileRule['id'])['would_execute'], 'Прогноз проверяет загруженный файл и выбранную папку');
    $queue->run(20, $boardAt);
    ruleAssert($queue->runConfigured(20, $boardAt)['completed'] === 1, 'Загрузка запускает создание задачи');
    $fileTasks = $readFileTasks();
    ruleAssert(count($fileTasks) === 1 && (int) $fileTasks[0]['user_id'] === $peer
        && $fileTasks[0]['status'] === 'pending', 'Создана личная задача по шаблону');
    $queue->run(20, $boardAt);
    ruleAssert($queue->runConfigured(20, $boardAt)['completed'] === 0 && $readFileTasks() === $fileTasks, 'Повтор прохода не дублирует задачу');

    $deletedUid = str_repeat('d', 64);
    $files->registerUploadedFile($makeUpload($deletedUid, $folderId), 'file-upload:' . str_repeat('d', 32));
    $queue->run(20, $boardAt);
    $pdo->prepare('UPDATE user_files SET is_deleted=1 WHERE uid=?')->execute([$deletedUid]);
    ruleAssert($service->preview($peer, $fileRule['id'])['reason_code'] === 'source_unavailable', 'Удаление файла отменяет прогноз');
    ruleAssert($queue->runConfigured(20, $boardAt)['cancelled'] === 1 && $readFileTasks() === $fileTasks, 'Удалённый файл не создаёт задачу');

    $files->registerUploadedFile($makeUpload(str_repeat('e', 64), $folderId), 'file-upload:' . str_repeat('e', 32));
    $queue->run(20, $boardAt);
    $admin->assignRoles($other, $peer, [$calendarRole]);
    try {
        ruleAssert($service->preview($peer, $fileRule['id'])['reason_code'] === 'access_revoked', 'Отзыв прав отменяет прогноз');
        ruleAssert($queue->runConfigured(20, $boardAt)['cancelled'] === 1 && $readFileTasks() === $fileTasks,
            'Отзыв полномочий после подготовки не создаёт задачу');
    } finally {
        $admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
    }
    $service->disable($peer, $fileRule['id']);

    // Штатные переименование и удаление, включая атомарный отказ ревизии.
    $storedFile = $db->fetchOne('SELECT id,path FROM user_files WHERE uid=:uid AND user_id=:owner',
        [':uid' => str_repeat('8', 64), ':owner' => $peer]);
    $renameId = (int) $storedFile['id'];
    $beforeRename = $fileRevision($peer);
    $files->renamePersonalItem($peer, $renameId, 'Новое имя');
    $files->renamePersonalItem($peer, $renameId, 'Новое имя');
    $files->renamePersonalItem($peer, $otherFolderId, 'Новое имя папки');
    ruleReject(fn () => $files->renamePersonalItem($other, $renameId, 'Чужое имя'), 404);
    ruleAssert($fileRevision($peer) === $beforeRename + 1
        && $db->fetchValue('SELECT name FROM user_files WHERE id=:id', [':id' => $renameId]) === 'Новое имя',
        'Имя файла и ревизия изменяются один раз; повтор и имя папки не влияют на поиск');
    $another = $files->registerUploadedFile($makeUpload(bin2hex(random_bytes(32)), $otherFolderId));
    $beforeDelete = $fileRevision($peer);
    $revisionTrigger = $pdo->namespace->name('files_revision_rollback_probe');
    $stateTable = $pdo->namespace->name('workspace_search_generation_state');
    $pdo->exec("CREATE TRIGGER `{$revisionTrigger}` BEFORE UPDATE ON `{$stateTable}` FOR EACH ROW
        BEGIN IF NEW.module_id='files' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='files revision rollback'; END IF; END");
    try {
        foreach ([fn () => $files->renamePersonalItem($peer, $renameId, 'Не сохранять'),
            fn () => $files->softDeleteTree($peer, $otherFolderId)] as $mutation) {
            try {
                $mutation();
                throw new RuntimeException('Изменение без ревизии не должно фиксироваться');
            } catch (PDOException $error) {
                ruleAssert($error->getCode() === '45000', 'Отказ вызван изменением ревизии Files');
            }
        }
        ruleAssert($fileRevision($peer) === $beforeDelete && !$db->inTransaction()
            && $db->fetchValue('SELECT name FROM user_files WHERE id=:id', [':id' => $renameId]) === 'Новое имя'
            && (int) $db->fetchValue('SELECT is_deleted FROM user_files WHERE id=:id', [':id' => $otherFolderId]) === 0
            && (int) $db->fetchValue('SELECT is_deleted FROM user_files WHERE id=:id', [':id' => $another['id']]) === 0
            && is_file($storedFile['path']), 'Отказ ревизии откатывает имя, дерево и сохраняет физический файл');
    } finally {
        $pdo->exec("DROP TRIGGER `{$revisionTrigger}`");
    }
    $deletedTree = $files->softDeleteTree($peer, $otherFolderId);
    ruleAssert($deletedTree['deleted_records'] === 3 && $fileRevision($peer) === $beforeDelete + 1
        && !is_file($storedFile['path']), 'Удаление двух файлов дерева повышает ревизию один раз после барьера');
    ruleReject(fn () => $files->softDeleteTree($peer, $otherFolderId), 404);
    $folderInsert->execute([bin2hex(random_bytes(32)), $peer]);
    $emptyFolder = (int) $pdo->lastInsertId();
    $files->softDeleteTree($peer, $emptyFolder);
    ruleAssert($fileRevision($peer) === $beforeDelete + 1 && $fileRevision($other) === $otherFilesRevision,
        'Повтор удаления и пустая папка не изменяют ревизию, чужой владелец изолирован');
} finally {
    foreach (glob($privateRoot . '/*') ?: [] as $path) unlink($path);
    rmdir($privateRoot);
    putenv($previousRoot === false ? 'PRIVATE_STORAGE_PATH' : 'PRIVATE_STORAGE_PATH=' . $previousRoot);
}

// Auto: штатное напоминание о ТО запускает личную задачу без второго планировщика.
$pdo->exec("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
    VALUES ('auto','1.3.0',REPEAT('a',64),'enabled','enabled') ON DUPLICATE KEY UPDATE effective_state='enabled'");
$runtime = ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks', 'files', 'auto']);
$service = new AutomationRuleService($db, $runtime);
$queue = new \App\Services\AutomationOperationQueue($db, $runtime);
$vehicles = new \Modules\Auto\Services\VehicleService($db);
$maintenance = new \Modules\Auto\Services\MaintenanceJournalService($db);
$reminders = new \Modules\Auto\Services\MaintenanceReminderService($db, $publisher);
$vehicleUid = str_repeat('a', 32);
$anotherVehicle = str_repeat('b', 32);
$foreignVehicle = str_repeat('c', 32);
$fleetVehicle = str_repeat('d', 32);
foreach ([[$vehicleUid, $peer, 'personal'], [$anotherVehicle, $peer, 'personal'],
    [$foreignVehicle, $other, 'personal'], [$fleetVehicle, $peer, 'fleet']] as [$uid, $actor, $mode]) {
    $vehicles->command($actor, $uid, ['action' => 'create', 'command_id' => 'auto-rule-create:' . $uid,
        'expected_version' => 0, 'title' => 'Машина для автоматизации', 'usage_mode' => $mode,
        'time_zone' => 'Europe/Moscow', 'currency_code' => 'RUB']);
}
$autoDefinition = ['event' => 'auto.maintenance_due', 'action' => 'tasks.create_personal', 'scenario' => [
    'source_vehicle_uid' => $vehicleUid, 'task_template' => ['title' => 'Провести ТО автомобиля'],
]];
foreach ([$foreignVehicle, $fleetVehicle] as $uid) {
    $bad = $autoDefinition;
    $bad['scenario']['source_vehicle_uid'] = $uid;
    ruleReject(fn () => $service->create($peer, $bad), 404);
}
$bad = $autoDefinition;
$bad['scenario']['source_vehicle_uid'] = 'all';
ruleReject(fn () => $service->create($peer, $bad), 422);
$autoRule = $service->create($peer, $autoDefinition);
ruleAssert($autoRule['scenario']['source_vehicle_uid'] === $vehicleUid, 'Правило хранит UID личной машины');
$addMaintenance = static function (string $uid, string $vehicle, string $at, string $km,
    ?string $date = null, string $dueKm = '') use ($maintenance, $peer): void {
    $maintenance->record($peer, $vehicle, ['uid' => $uid, 'command_id' => 'auto-rule-maint:' . $uid,
        'kind' => 'service', 'title' => 'Проверка', 'at' => $at, 'odometer_km' => $km,
        'due_on' => $date, 'due_odometer_km' => $dueKm]);
};
$dateEntry = str_repeat('1', 32);
$distanceEntry = str_repeat('2', 32);
$addMaintenance($dateEntry, $vehicleUid, '2026-12-01T09:00', '1000', '2026-12-20');
$addMaintenance($distanceEntry, $vehicleUid, '2026-12-01T10:00', '1000', '2026-12-21', '1100');
$readAutoEvents = static fn (): array => $pdo->query("SELECT id,idempotency_key,payload_json FROM notification_events
    WHERE event_name='auto.maintenance_due' ORDER BY id")->fetchAll();
$readAutoTasks = static fn (): array => $pdo->query("SELECT user_id,status,version FROM tasks
    WHERE title='Провести ТО автомобиля' ORDER BY id")->fetchAll();
$autoAt = new DateTimeImmutable('2026-12-19T21:00:00Z');
ruleAssert($reminders->run(20, $autoAt->modify('-1 minute')) === 0 && $readAutoEvents() === [],
    'До местного срока и порога пробега нет события');
ruleAssert($service->preview($peer, $autoRule['id'])['reason_code'] === 'source_unavailable', 'До публикации прогноз не создаёт задачу');
ruleAssert($reminders->run(20, $autoAt) === 1 && $reminders->run(20, $autoAt) === 0, 'Местная дата публикует напоминание один раз');
$autoEvents = $readAutoEvents();
ruleAssert(count($autoEvents) === 1 && $autoEvents[0]['idempotency_key'] === 'auto:maintenance:' . $dateEntry
    && json_decode($autoEvents[0]['payload_json'], true) === ['vehicle_uid' => $vehicleUid, 'maintenance_uid' => $dateEntry],
    'Штатное событие содержит только идентификаторы источника');
$beforeAutoPreview = $previewSnapshot();
ruleAssert($service->preview($peer, $autoRule['id'])['would_execute'] && $previewSnapshot() === $beforeAutoPreview,
    'Прогноз проверяет срок без записи');
// Обе ветви предметной проверки используют одинаковые фильтры, но прогноз не блокирует строки.
$autoSentAt = $autoAt->format('Y-m-d H:i:s');
$reminders->assertPublishedSource($peer, $vehicleUid, $dateEntry, $autoSentAt, false);
ruleReject(fn () => $reminders->assertPublishedSource($peer, $vehicleUid, $distanceEntry, $autoSentAt, false), 404);
(new \App\Services\AccountStateTransaction($db))->run([$peer], static function () use (
    $reminders, $peer, $vehicleUid, $dateEntry, $distanceEntry, $autoSentAt
): void {
    $reminders->assertPublishedSource($peer, $vehicleUid, $dateEntry, $autoSentAt);
    ruleReject(fn () => $reminders->assertPublishedSource($peer, $vehicleUid, $distanceEntry, $autoSentAt), 404);
});
$queue->run(20, $autoAt);
ruleAssert($queue->runConfigured(20, $autoAt)['completed'] === 1, 'Дата запускает одно действие');
$autoTasks = $readAutoTasks();
ruleAssert(count($autoTasks) === 1 && (int) $autoTasks[0]['user_id'] === $peer
    && $autoTasks[0]['status'] === 'pending', 'Создана личная задача на ТО');

$addMaintenance(str_repeat('3', 32), $vehicleUid, '2026-12-02T09:00', '1100');
$autoAt = $autoAt->modify('+1 minute');
ruleAssert($reminders->run(20, $autoAt) === 1 && $reminders->run(20, $autoAt) === 0,
    'Достижение пробега до календарного срока публикует одно событие');
$queue->run(20, $autoAt);
ruleAssert($queue->runConfigured(20, $autoAt)['completed'] === 1 && count($readAutoTasks()) === 2, 'Порог пробега создаёт вторую задачу');
$autoAt = $autoAt->modify('+1 day');
ruleAssert($reminders->run(20, $autoAt) === 0, 'Наступление даты уже отправленного ТО не дублирует событие');
$queue->run(20, $autoAt);
ruleAssert($queue->runConfigured(20, $autoAt)['completed'] === 0 && count($readAutoTasks()) === 2, 'Повтор очереди не дублирует задачу');

$addMaintenance(str_repeat('4', 32), $anotherVehicle, '2026-12-01T09:00', '1000', '2026-12-22');
$addMaintenance(str_repeat('5', 32), $fleetVehicle, '2026-12-01T09:00', '1000', '2026-12-22');
$autoAt = $autoAt->modify('+1 day');
ruleAssert($reminders->run(20, $autoAt) === 2, 'Штатные напоминания другой машины и автопарка сохранены');
$queue->run(20, $autoAt);
ruleAssert($queue->runConfigured(20, $autoAt)['completed'] === 0 && count($readAutoTasks()) === 2,
    'Правило не создаёт задачи для другой машины или автопарка');

$addMaintenance(str_repeat('6', 32), $vehicleUid, '2026-12-03T09:00', '1100', null, '1150');
$sampleUid = str_repeat('7', 32);
$addMaintenance($sampleUid, $vehicleUid, '2026-12-04T09:00', '1200');
ruleAssert($reminders->run(20, $autoAt) === 1, 'Новый порог наступил');
$queue->run(20, $autoAt);
$vehicles->changeOdometer($peer, $vehicleUid, ['action' => 'correct_maintenance', 'expected_version' => 1,
    'command_id' => 'auto-rule-correct', 'reason' => 'Исправление показания', 'entry_uid' => $sampleUid, 'odometer_km' => '1140']);
ruleAssert($service->preview($peer, $autoRule['id'])['reason_code'] === 'source_unavailable', 'Исправление пробега отменяет прогноз');
ruleAssert($queue->runConfigured(20, $autoAt)['cancelled'] === 1 && count($readAutoTasks()) === 2,
    'Исправленный до исполнения пробег не создаёт ложную задачу');

$addMaintenance(str_repeat('8', 32), $vehicleUid, '2026-12-05T09:00', '1140', '2026-12-23');
$autoAt = $autoAt->modify('+1 day');
ruleAssert($reminders->run(20, $autoAt) === 1, 'Подготовлено очередное напоминание');
$queue->run(20, $autoAt);
$admin->assignRoles($other, $peer, [$calendarRole]);
try {
    ruleAssert($service->preview($peer, $autoRule['id'])['reason_code'] === 'access_revoked', 'Отзыв права учитывается прогнозом');
    ruleAssert($queue->runConfigured(20, $autoAt)['cancelled'] === 1 && count($readAutoTasks()) === 2, 'Отзыв прав отменяет создание');
} finally {
    $admin->assignRoles($other, $peer, [(int) $ownerRole['id']]);
}
$addMaintenance(str_repeat('9', 32), $vehicleUid, '2026-12-06T09:00', '1140', '2026-12-24');
$autoAt = $autoAt->modify('+1 day');
ruleAssert($reminders->run(20, $autoAt) === 1, 'Ещё один срок подготовлен');
$queue->run(20, $autoAt);
$vehicles->command($peer, $vehicleUid, ['action' => 'archive', 'expected_version' => 2, 'command_id' => 'auto-rule-archive']);
ruleAssert($service->preview($peer, $autoRule['id'])['reason_code'] === 'source_unavailable', 'Архивирование исключает источник');
ruleAssert($queue->runConfigured(20, $autoAt)['cancelled'] === 1 && count($readAutoTasks()) === 2, 'Архивная машина не создаёт задачу');
ruleReject(fn () => $service->create($peer, $autoDefinition), 404);
$service->disable($peer, $autoRule['id']);

// Boards: переход выбранной карточки в настроенный цвет завершает связанную личную задачу.
$pdo->exec("INSERT INTO module_lifecycle (module_id,installed_version,manifest_hash,configured_state,effective_state)
    VALUES ('boards','1.3.0',REPEAT('a',64),'enabled','enabled') ON DUPLICATE KEY UPDATE effective_state='enabled'");
$runtime = ModuleRuntimeLoader::boot($registry, ['calendar', 'tasks', 'files', 'auto', 'boards']);
$service = new AutomationRuleService($db, $runtime);
$queue = new \App\Services\AutomationOperationQueue($db, $runtime);
$visualLinks = new \Core\ModuleCapabilityRegistry();
$visualLinks->register('tasks', 'workspace.tasks.calendar-links', new \Modules\Tasks\TasksCalendarLinkProvider($db));
$visual = new \Modules\Boards\Services\BoardMetadataService($db, $visualLinks);
$visualUid = str_repeat('ac', 16);
$cardUid = str_repeat('bc', 16);
$visualTask = str_repeat('cd', 16);
$visualOtherTask = str_repeat('de', 16);
$makeTask->execute([$visualTask, $peer]);
$makeTask->execute([$visualOtherTask, $peer]);
$visual->change($peer, $visualUid, 'create', 'visual-auto-create', title:'Автоматизация');
$card = ['uid'=>$cardUid,'type'=>'resource','color'=>'yellow','x'=>0,'y'=>0,'width'=>240,'height'=>76,
    'resource_kind'=>'task','resource_uid'=>$visualTask];
$visual->change($peer, $visualUid, 'object_save', 'visual-auto-card', 1, object:$card);
$visualDefinition = ['event'=>'boards.task_card_color_changed','action'=>'tasks.complete_personal','scenario'=>[
    'source_board_uid'=>$visualUid,'source_object_uid'=>$cardUid,'task_uid'=>$visualTask,'color'=>'green','expected_version'=>1,
]];
$bad = $visualDefinition;
$bad['scenario']['task_uid'] = $visualOtherTask;
ruleReject(fn () => $service->create($peer,$bad), 404);
$bad = $visualDefinition;
$bad['scenario']['color'] = 'done';
ruleReject(fn () => $service->create($peer,$bad), 422);
ruleReject(fn () => $service->create($other,$visualDefinition), 404);
$visualRule = $service->create($peer,$visualDefinition);
ruleAssert($visualRule['scenario'] === $visualDefinition['scenario'], 'Сохранена конкретная связь и цвет');
$readVisualEvents = static fn (): array => $pdo->query("SELECT id,idempotency_key,payload_json FROM notification_events
    WHERE event_name='boards.task_card_color_changed' ORDER BY id")->fetchAll();
$readVisualTask = $pdo->prepare('SELECT status,version FROM tasks WHERE uid=?');
$visualTaskState = static function (string $uid) use ($readVisualTask): array {
    $readVisualTask->execute([$uid]);
    return $readVisualTask->fetch();
};
$card['x'] = 10;
$visual->change($peer,$visualUid,'object_save','visual-auto-move',2,object:$card);
ruleAssert($readVisualEvents() === [], 'Перемещение без изменения цвета не публикует событие');
$card['color'] = 'blue';
$visual->change($peer,$visualUid,'object_save','visual-auto-blue',3,object:$card);
ruleAssert($readVisualEvents() === [], 'Ненастроенный цвет не публикует событие');
$card['color'] = 'green';
$conflict = $visual->change($peer,$visualUid,'object_save','visual-auto-conflict',3,object:$card);
ruleAssert(!$conflict['success'] && $readVisualEvents() === [], 'Конфликт версии не публикует событие');
$pdo->exec("CREATE TRIGGER `{$trigger}` BEFORE INSERT ON `{$eventTable}` FOR EACH ROW
    BEGIN IF NEW.event_name='boards.task_card_color_changed' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='board color rollback'; END IF; END");
try {
    try {
        $visual->change($peer,$visualUid,'object_save','visual-auto-green',4,object:$card);
        throw new RuntimeException('Изменение без события не должно фиксироваться');
    } catch (PDOException $error) {
        ruleAssert($error->getCode() === '45000', 'Отказ вызван публикацией события');
    }
    ruleAssert($readVisualEvents() === [] && (int)$pdo->query("SELECT version FROM visual_boards WHERE uid='$visualUid'")->fetchColumn() === 4,
        'Версия доски и событие откатились вместе');
} finally {
    $pdo->exec("DROP TRIGGER `{$trigger}`");
}
$visual->change($peer,$visualUid,'object_save','visual-auto-green',4,object:$card);
$visualEvents = $readVisualEvents();
ruleAssert(count($visualEvents) === 1 && $visualEvents[0]['idempotency_key'] === 'boards:task-color:' . $visualUid . ':' . $cardUid . ':v5',
    'Событие фактической смены цвета имеет ключ доски, карточки и версии');
$visual->change($peer,$visualUid,'object_save','visual-auto-green',4,object:$card);
$visual->change($peer,$visualUid,'object_save','visual-auto-save',5,object:$card);
ruleAssert($readVisualEvents() === $visualEvents, 'Повтор команды и сохранение цвета не публикуют событие');
ruleAssert($service->preview($peer,$visualRule['id'])['would_execute'], 'Прогноз проверяет доску, карточку и задачу');
$queue->run(20,$autoAt);
ruleAssert($visualTaskState($visualTask)['status'] === 'pending', 'Подготовка не изменяет задачу');
ruleAssert($queue->runConfigured(20,$autoAt)['completed'] === 1
    && $visualTaskState($visualTask)['status'] === 'completed'
    && (int)$visualTaskState($visualTask)['version'] === 2, 'Связанная задача завершена штатной командой');
ruleAssert($visualTaskState($visualOtherTask)['status'] === 'pending', 'Посторонняя задача не изменена');
$queue->run(20,$autoAt);
ruleAssert($queue->runConfigured(20,$autoAt)['completed'] === 0 && $readVisualEvents() === $visualEvents, 'Повтор не создаёт действие или цепочку');
$service->disable($peer,$visualRule['id']);

// После смены связи или отзыва права подготовленная операция не исполняется.
$card['resource_uid'] = $visualOtherTask;
$card['color'] = 'yellow';
$visual->change($peer,$visualUid,'object_save','visual-auto-relink',6,object:$card);
$visualDefinition['scenario']['task_uid'] = $visualOtherTask;
$visualRule = $service->create($peer,$visualDefinition);
$card['color'] = 'green';
$visual->change($peer,$visualUid,'object_save','visual-auto-green2',7,object:$card);
$queue->run(20,$autoAt);
$card['color'] = 'blue';
$visual->change($peer,$visualUid,'object_save','visual-auto-blue2',8,object:$card);
ruleAssert($service->preview($peer,$visualRule['id'])['reason_code'] === 'source_unavailable', 'Текущий цвет уже не соответствует правилу');
ruleAssert($queue->runConfigured(20,$autoAt)['cancelled'] === 1 && $visualTaskState($visualOtherTask)['status'] === 'pending',
    'Устаревший источник не завершает задачу');
$card['color'] = 'green';
$visual->change($peer,$visualUid,'object_save','visual-auto-green3',9,object:$card);
$queue->run(20,$autoAt);
$admin->assignRoles($other,$peer,[$calendarRole]);
try {
    ruleAssert($service->preview($peer,$visualRule['id'])['reason_code'] === 'access_revoked', 'Отзыв права учитывается прогнозом');
    ruleAssert($queue->runConfigured(20,$autoAt)['cancelled'] === 1 && $visualTaskState($visualOtherTask)['status'] === 'pending',
        'Отзыв полномочий отменяет действие');
} finally {
    $admin->assignRoles($other,$peer,[(int)$ownerRole['id']]);
}
$service->disable($peer,$visualRule['id']);

// Конструктор: все списки читаются через те же границы модулей, что и настройка.
$choiceIds = static fn (array $page): array => array_column($page['items'],'id');
$beforeChoices = $previewSnapshot();
$eventChoices = $choiceIds($service->choices($peer,'events','',0));
ruleAssert(in_array($createEvent->payload['event_uid'],$eventChoices,true)
    && !in_array($foreignEvent->payload['event_uid'],$eventChoices,true), 'Только свои календарные события');
$taskChoices = $choiceIds($service->choices($peer,'tasks','',0));
ruleAssert(in_array($visualOtherTask,$taskChoices,true) && !in_array($foreignUid,$taskChoices,true),'Только личные задачи');
ruleAssert(in_array($boardTaskUid,$choiceIds($service->choices($other,'shared_tasks','',0)),true)
    && !in_array($boardTaskUid,$choiceIds($service->choices($peer,'shared_tasks','',0)),true),'Только задачи досок владельца');
ruleAssert($choiceIds($service->choices($other,'recipients','',0,$boardTaskUid)) === [(string)$peer], 'Только явный доступный участник');
ruleReject(fn () => $service->choices($peer,'recipients','',0,$boardTaskUid),404);
$folderChoices = $choiceIds($service->choices($peer,'folders','',0));
ruleAssert(in_array($folderUid,$folderChoices,true) && !in_array($foreignFolderUid,$folderChoices,true),'Только действующие личные папки');
$vehicleChoices = $choiceIds($service->choices($peer,'vehicles','',0));
ruleAssert(in_array($anotherVehicle,$vehicleChoices,true) && !in_array($foreignVehicle,$vehicleChoices,true)
    && !in_array($vehicleUid,$vehicleChoices,true) && !in_array($fleetVehicle,$vehicleChoices,true),'Только активные личные машины');
ruleAssert(in_array($visualUid,$choiceIds($service->choices($peer,'boards','',0)),true),'Собственная визуальная доска');
$cards = $service->choices($peer,'cards','',0,$visualUid)['items'];
ruleAssert(count($cards) === 1 && $cards[0]['id'] === $cardUid && $cards[0]['task_uid'] === $visualOtherTask
    && $cards[0]['version'] === 1,'Карточка содержит UID и актуальную версию доступной задачи');
ruleReject(fn () => $service->choices($other,'cards','',0,$visualUid),404);
ruleReject(fn () => $service->choices($peer,'tasks','',1),422);
ruleReject(fn () => $service->choices($peer,'unknown','',0),422);
ruleAssert($service->choices($peer,'tasks','нет такого названия',0) === ['items'=>[],'next_offset'=>null],'Пустой поиск');
ruleAssert($previewSnapshot() === $beforeChoices,'Подбор не создаёт операции и не меняет задачи');
$admin->assignRoles($other,$peer,[$calendarRole]);
try {
    ruleReject(fn () => $service->choices($peer,'tasks','',0),403);
    ruleReject(fn () => $service->choices($peer,'folders','',0),403);
    ruleReject(fn () => $service->choices($peer,'vehicles','',0),403);
    ruleReject(fn () => $service->choices($peer,'boards','',0),403);
} finally {
    $admin->assignRoles($other,$peer,[(int)$ownerRole['id']]);
}

// Для граничной страницы используем отключённое правило с двумя отменёнными операциями.
for ($i = 0; $i < 51; ++$i) {
    $insert->execute([$queueRule['id'], 'history-fixture-' . $i, 'retry']);
}
$pdo->exec("UPDATE automation_operations SET reason_code='private-sql-marker' WHERE event_key='history-fixture-50'");
$page = $service->operations($other, $queueRule['id']);
ruleAssert($page['operations'][0]['reason_code'] === null && $page['operations'][1]['reason_code'] === null
    && !str_contains(json_encode($page, JSON_THROW_ON_ERROR), 'private-sql-marker'),
    'Старые и неизвестные причины не реконструируются и не выдаются');
ruleAssert(count($page['operations']) === 50 && $page['next_before'] === $page['operations'][49]['id']
    && $page['operations'][0]['retry_at_utc'] === '2026-12-14T00:00:00Z', 'Граница журнала и UTC повтора');
$tail = $service->operations($other, $queueRule['id'], (int) $page['next_before']);
ruleAssert(count($tail['operations']) === 3 && $tail['next_before'] === null
    && array_intersect(array_column($page['operations'], 'id'), array_column($tail['operations'], 'id')) === [],
    'Следующая страница не повторяет операции');

// Изолированная проверка пагинации и фильтров старого аудита, не создающая новые правила.
$audit = new \Core\UserActionLog($db);
$audit->record($other, 'automation.rule.created', 'core', 'system', 'success', null, ['rule_id' => $historyRuleId]);
$audit->record($owner, 'http.automation_rule_disable', 'core', 'http', 'success', 200, ['rule_id' => $historyRuleId]);
$audit->record($owner, 'automation.rule.created', 'core', 'system', 'failure', null, ['rule_id' => $historyRuleId]);
$audit->record($owner, 'automation.rule.created', 'core', 'system', 'success', null, ['rule_id' => (int) ($historyRuleId . '0')]);
ruleAssert($service->history($owner, $historyRuleId) === $changed, 'Фильтры исключают чужой, HTTP, неуспешный и соседний аудит');
for ($i = 0; $i < 51; ++$i) {
    $audit->record($owner, 'automation.rule.created', 'core', 'system', 'success', null, ['rule_id' => $historyRuleId]);
}
$historyPage = $service->history($owner, $historyRuleId);
$historyTail = $service->history($owner, $historyRuleId, (int) $historyPage['next_before']);
ruleAssert(count($historyPage['history']) === 50 && count($historyTail['history']) === 3
    && $historyTail['next_before'] === null && array_intersect(array_column($historyPage['history'], 'id'),
        array_column($historyTail['history'], 'id')) === [], 'История имеет устойчивую пагинацию по ID');

// Правило из прежней версии без аудита не получает вымышленную историю.
$legacyHistoryId = $accounts->run([$owner], static function () use ($db, $owner, $definition): int {
    \Core\ORM::insertRow($db, 'automation_rules', [
        'owner_user_id' => $owner, 'event_id' => $definition['event'], 'action_id' => $definition['action'],
        'enabled' => 0,
    ]);
    return (int) $db->lastInsertId();
});
ruleAssert($service->history($owner, $legacyHistoryId) === ['history' => [], 'next_before' => null],
    'У старых правил отсутствующая история не реконструируется');

echo "Адресный отзыв Tasks штатным Admin при сохранении доступа Calendar: пройден (DBPREFIX=" . (getenv('DBPREFIX') ?: 'пустой') . ")\n";
echo "Проверки правил и очереди автоматизации пройдены (DBPREFIX=" . (getenv('DBPREFIX') ?: 'пустой') . ")\n";
