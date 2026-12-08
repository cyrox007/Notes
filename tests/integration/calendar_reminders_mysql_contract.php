<?php

declare(strict_types=1);

use Core\DatabaseManager;
use Modules\Calendar\Services\CalendarReminderPublisher;
use Modules\Calendar\Services\CalendarReminderScheduler;

$root = dirname(__DIR__, 2);
$dbHost = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('TEST_DB_PORT') ?: 3306);
$dbName = getenv('TEST_DB_NAME') ?: 'workspace_test';
$dbUser = getenv('TEST_DB_USER') ?: 'workspace';
$dbPass = getenv('TEST_DB_PASS') ?: 'workspace';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$mysqli = new mysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$mysqli->set_charset('utf8mb4');

function calendarMysqlAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function calendarMysqlApplySql(mysqli $db, string $path): void
{
    $sql = file_get_contents($path);
    if (!is_string($sql)) {
        throw new RuntimeException('Не удалось прочитать SQL: ' . $path);
    }

    $statements = preg_split('/;\s*(?:\R|$)/', $sql) ?: [];
    foreach ($statements as $index => $statement) {
        $statement = trim($statement);
        if ($statement === '' || str_starts_with($statement, '--')) {
            $statement = preg_replace('/^(?:--[^\r\n]*(?:\R|$))+/', '', $statement) ?? '';
            $statement = trim($statement);
        }
        if ($statement === '') {
            continue;
        }
        try {
            $db->query($statement);
        } catch (mysqli_sql_exception $e) {
            throw new RuntimeException(
                'Ошибка SQL #' . ($index + 1) . ' в ' . basename($path) . ': ' . $e->getMessage(),
                0,
                $e
            );
        }
    }
}

function calendarMysqlInsertUser(mysqli $db, string $uid, string $username, string $email, int $active): int
{
    $stmt = $db->prepare(
        "INSERT INTO users (uid, username, email, password_hash, firstname, lastname, role, is_active, account_status)\n"
        . "VALUES (?, ?, ?, 'hash', 'Тест', 'Calendar', 888, ?, 'active')"
    );
    $stmt->bind_param('sssi', $uid, $username, $email, $active);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
}

function calendarMysqlInsertEvent(
    mysqli $db,
    string $uid,
    int $userId,
    string $title,
    string $timezone,
    string $startsAt,
    ?string $recurrence = null
): int {
    $stmt = $db->prepare(
        'INSERT INTO calendar_events '
        . '(uid, owner_user_id, title, timezone, starts_at_utc, recurrence_rule, status) '
        . "VALUES (?, ?, ?, ?, ?, ?, 'active')"
    );
    $stmt->bind_param('sissss', $uid, $userId, $title, $timezone, $startsAt, $recurrence);
    $stmt->execute();
    $id = (int) $db->insert_id;
    $stmt->close();
    return $id;
}

calendarMysqlApplySql($mysqli, $root . '/database/core_identity_schema.sql');
calendarMysqlApplySql($mysqli, $root . '/database/notifications_schema.sql');
$admin = new mysqli($dbHost, 'root', getenv('TEST_DB_ROOT_PASS') ?: 'root', $dbName, $dbPort);
$admin->set_charset('utf8mb4');
calendarMysqlApplySql($admin, $root . '/database/access_control_schema.sql');
$admin->close();
calendarMysqlApplySql($mysqli, $root . '/database/calendar_schema.sql');
calendarMysqlApplySql($mysqli, $root . '/database/migrations/20261208_workspace_search_generation_state.sql');

$mysqli->query('SET FOREIGN_KEY_CHECKS=0');
foreach ([
    'notification_delivery_attempts',
    'notification_delivery_jobs',
    'notifications',
    'notification_events',
    'notification_subscriptions',
    'notification_channel_configs',
    'calendar_reminders',
    'calendar_event_reminder_offsets',
    'calendar_events',
    'workspace_search_generation_state',
] as $table) {
    $mysqli->query('DELETE FROM `' . $table . '`');
}
$mysqli->query("DELETE FROM users WHERE username LIKE 'calendar-reminder-test-%'");
$mysqli->query("UPDATE calendar_runtime_state SET last_http_run_at = NULL WHERE state_key = 'reminder_http_fallback'");
$mysqli->query('SET FOREIGN_KEY_CHECKS=1');

$activeUser = calendarMysqlInsertUser(
    $mysqli,
    '30000000-0000-4000-8000-000000000001',
    'calendar-reminder-test-active',
    'calendar-active@example.test',
    1
);
$inactiveUser = calendarMysqlInsertUser(
    $mysqli,
    '30000000-0000-4000-8000-000000000002',
    'calendar-reminder-test-inactive',
    'calendar-inactive@example.test',
    0
);

$mysqli->query(
    "INSERT INTO notification_channel_configs "
    . "(channel, owner_user_id, owner_scope, label, enabled, config_json, secret_ref) VALUES "
    . "('email', NULL, 0, 'Calendar test SMTP', 1, "
    . "JSON_OBJECT('host', 'smtp.calendar.test', 'port', 587, 'encryption', 'starttls', "
    . "'sender_email', 'no-reply@example.test'), 'env:CALENDAR_TEST_SMTP_SECRET')"
);
$stmt = $mysqli->prepare(
    "INSERT INTO notification_subscriptions "
    . "(user_id, category, enabled, in_app_enabled, email_enabled) VALUES (?, 'calendar.reminders', 1, 1, 1)"
);
$stmt->bind_param('i', $activeUser);
$stmt->execute();
$stmt->close();

putenv('DBDRIVER=mysql');
putenv('DBHOST=' . $dbHost);
putenv('DBPORT=' . $dbPort);
putenv('DBNAME=' . $dbName);
putenv('DBUSER=' . $dbUser);
putenv('DBPASS=' . $dbPass);

require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/notifications/NotificationService.php';
require_once $root . '/modules/calendar/services/CalendarReminderScheduler.php';
require_once $root . '/modules/calendar/services/CalendarReminderPublisher.php';
require_once $root . '/core/Uuid.php';
require_once $root . '/modules/calendar/services/CalendarRecurrence.php';
require_once $root . '/modules/calendar/services/CalendarReminderPlanner.php';
require_once $root . '/core/RuntimeAutoloader.php';
Core\RuntimeAutoloader::register($root);
require $root . '/modules/calendar/runtime.php';
require_once $root . '/app/services/notifications/NotificationDeliveryWorker.php';

DatabaseManager::resetInstance();
$db = DatabaseManager::getInstance();
$scheduler = new CalendarReminderScheduler($db);
$publisher = new CalendarReminderPublisher($db);

$singleUid = '40000000-0000-4000-8000-000000000001';
$singleEvent = calendarMysqlInsertEvent(
    $mysqli,
    $singleUid,
    $activeUser,
    'Проверка одиночного напоминания',
    'Europe/Stockholm',
    '2026-10-11 10:00:00'
);
$singleIds = $scheduler->scheduleOccurrence(
    $singleEvent,
    new DateTimeImmutable('2026-10-11T10:00:00Z'),
    [600]
);
calendarMysqlAssert(count($singleIds) === 1, 'Одиночный экземпляр должен создать одно напоминание');

$duplicateIds = $scheduler->scheduleOccurrence(
    $singleEvent,
    new DateTimeImmutable('2026-10-11T10:00:00Z'),
    [600, 600]
);
calendarMysqlAssert($duplicateIds === $singleIds, 'Повторное планирование должно вернуть тот же reminder id');
$singleRowCount = (int) $db->fetchValue(
    'SELECT COUNT(*) FROM calendar_reminders WHERE event_id = :event_id',
    [':event_id' => $singleEvent]
);
calendarMysqlAssert($singleRowCount === 1, 'Повторное планирование не должно создавать дубликат строки');

$firstRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-11T09:50:00Z'));
calendarMysqlAssert($firstRun['published'] === 1 && $firstRun['failed'] === 0, 'Due-напоминание должно быть опубликовано');
$eventRow = $db->fetchOne(
    'SELECT id, idempotency_key, source_name, category, payload_json FROM notification_events '
    . 'WHERE idempotency_key LIKE :key LIMIT 1',
    [':key' => 'calendar.reminder:' . $singleUid . ':%']
);
calendarMysqlAssert(is_array($eventRow), 'NotificationService должен сохранить семантическое событие Calendar');
calendarMysqlAssert(($eventRow['source_name'] ?? null) === 'calendar', 'Источник уведомления должен быть calendar');
calendarMysqlAssert(($eventRow['category'] ?? null) === 'calendar.reminders', 'Категория должна совпадать с настройками UI');
calendarMysqlAssert(
    str_contains((string) $eventRow['idempotency_key'], ':20261011T100000Z:600'),
    'Ключ идемпотентности должен включать конкретный экземпляр серии и offset'
);
$payload = json_decode((string) $eventRow['payload_json'], true, 16, JSON_THROW_ON_ERROR);
$payloadKeys = array_keys($payload);
sort($payloadKeys, SORT_STRING);
$expectedPayloadKeys = ['event_uid', 'reminder_id', 'occurrence_start_utc', 'offset_seconds', 'timezone'];
sort($expectedPayloadKeys, SORT_STRING);
calendarMysqlAssert($payloadKeys === $expectedPayloadKeys, 'Payload Calendar должен оставаться минимальным независимо от порядка ключей MySQL JSON');

$notification = $db->fetchOne(
    'SELECT title, body, target_path FROM notifications WHERE event_id = :event_id AND recipient_user_id = :user_id LIMIT 1',
    [':event_id' => (int) $eventRow['id'], ':user_id' => $activeUser]
);
calendarMysqlAssert(is_array($notification), 'Активный владелец должен получить встроенное уведомление');
calendarMysqlAssert(str_contains((string) $notification['body'], '12:00'), 'Локальное время Europe/Stockholm должно учитывать IANA timezone');
calendarMysqlAssert(str_contains((string) $notification['body'], 'Europe/Stockholm'), 'Текст должен явно показывать timezone события');
calendarMysqlAssert(($notification['target_path'] ?? null) === '/calendar?event=' . $singleUid, 'Уведомление должно вести к событию Calendar');
$deliveryJobs = (int) $db->fetchValue(
    'SELECT COUNT(*) FROM notification_delivery_jobs WHERE notification_id = ('
    . 'SELECT id FROM notifications WHERE event_id = :event_id AND recipient_user_id = :user_id LIMIT 1) '
    . "AND channel = 'email'",
    [':event_id' => (int) $eventRow['id'], ':user_id' => $activeUser]
);
calendarMysqlAssert($deliveryJobs === 1, 'Подписка E-mail должна создать одно задание общей очереди');

$secondRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-11T09:51:00Z'));
calendarMysqlAssert($secondRun['selected'] === 0, 'Уже опубликованное напоминание не должно выбираться повторно');

$db->execute(
    "UPDATE calendar_reminders SET state = 'pending', published_at = NULL WHERE id = :id",
    [':id' => $singleIds[0]]
);
$retryRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-11T09:52:00Z'));
calendarMysqlAssert($retryRun['published'] === 1, 'Повтор после сбоя между publish и фиксацией Calendar должен завершиться успешно');
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notification_events WHERE idempotency_key = :key', [':key' => $eventRow['idempotency_key']]) === 1,
    'Повтор publisher не должен дублировать notification_event'
);
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id = :event_id', [':event_id' => (int) $eventRow['id']]) === 1,
    'Повтор publisher не должен дублировать встроенное уведомление'
);
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notification_delivery_jobs WHERE notification_id = (SELECT id FROM notifications WHERE event_id = :event_id LIMIT 1)', [':event_id' => (int) $eventRow['id']]) === 1,
    'Повтор publisher не должен дублировать внешнее задание'
);

$recurringUid = '40000000-0000-4000-8000-000000000002';
$recurringEvent = calendarMysqlInsertEvent(
    $mysqli,
    $recurringUid,
    $activeUser,
    'Еженедельная встреча',
    'Europe/Stockholm',
    '2026-10-12 10:00:00',
    'FREQ=WEEKLY'
);
$recurringIds = $scheduler->scheduleOccurrences(
    $recurringEvent,
    [
        new DateTimeImmutable('2026-10-12T10:00:00Z'),
        new DateTimeImmutable('2026-10-19T10:00:00Z'),
    ],
    [0]
);
calendarMysqlAssert(count($recurringIds) === 2, 'Два экземпляра повторяющейся серии должны иметь два reminder id');
$recurringRun = $publisher->run(20, 1209600, new DateTimeImmutable('2026-10-19T10:00:00Z'));
calendarMysqlAssert($recurringRun['published'] === 2, 'Catch-up должен опубликовать оба конкретных экземпляра серии без дубликатов');
$recurringEvents = $db->fetchAll(
    'SELECT idempotency_key FROM notification_events WHERE idempotency_key LIKE :key ORDER BY idempotency_key',
    [':key' => 'calendar.reminder:' . $recurringUid . ':%']
);
calendarMysqlAssert(count($recurringEvents) === 2, 'Каждый экземпляр серии должен иметь отдельный idempotency key');
calendarMysqlAssert($recurringEvents[0]['idempotency_key'] !== $recurringEvents[1]['idempotency_key'], 'Ключи экземпляров серии не должны совпадать');

$staleUid = '40000000-0000-4000-8000-000000000003';
$staleEvent = calendarMysqlInsertEvent(
    $mysqli,
    $staleUid,
    $activeUser,
    'Слишком старое напоминание',
    'UTC',
    '2026-09-01 10:00:00'
);
$staleId = $scheduler->scheduleOccurrence($staleEvent, new DateTimeImmutable('2026-09-01T10:00:00Z'), [0])[0];
$staleRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-19T10:01:00Z'));
calendarMysqlAssert($staleRun['expired'] >= 1, 'Напоминание за пределами catch-up окна должно стать expired');
calendarMysqlAssert(
    $db->fetchValue('SELECT state FROM calendar_reminders WHERE id = :id', [':id' => $staleId]) === 'expired',
    'Старое напоминание не должно оставаться pending'
);
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notification_events WHERE idempotency_key LIKE :key', [':key' => 'calendar.reminder:' . $staleUid . ':%']) === 0,
    'Слишком старое напоминание не должно публиковаться'
);

$cancelledUid = '40000000-0000-4000-8000-000000000004';
$cancelledEvent = calendarMysqlInsertEvent(
    $mysqli,
    $cancelledUid,
    $activeUser,
    'Отменённое событие',
    'UTC',
    '2026-10-20 10:00:00'
);
$cancelledId = $scheduler->scheduleOccurrence($cancelledEvent, new DateTimeImmutable('2026-10-20T10:00:00Z'), [0])[0];
$db->execute("UPDATE calendar_events SET status = 'cancelled' WHERE id = :id", [':id' => $cancelledEvent]);
$publisher->run(20, 604800, new DateTimeImmutable('2026-10-20T10:00:00Z'));
calendarMysqlAssert(
    $db->fetchValue('SELECT state FROM calendar_reminders WHERE id = :id', [':id' => $cancelledId]) === 'expired',
    'Напоминание отменённого события должно безопасно истечь'
);
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notification_events WHERE idempotency_key LIKE :key', [':key' => 'calendar.reminder:' . $cancelledUid . ':%']) === 0,
    'Отменённое событие не должно создавать уведомление'
);

$inactiveUid = '40000000-0000-4000-8000-000000000005';
$inactiveEvent = calendarMysqlInsertEvent(
    $mysqli,
    $inactiveUid,
    $inactiveUser,
    'Напоминание неактивного пользователя',
    'UTC',
    '2026-10-20 11:00:00'
);
$inactiveReminder = $scheduler->scheduleOccurrence($inactiveEvent, new DateTimeImmutable('2026-10-20T11:00:00Z'), [0])[0];
$inactiveRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-20T11:00:00Z'));
calendarMysqlAssert($inactiveRun['published'] === 1, 'Семантическое событие должно считаться обработанным даже без допустимого получателя');
$inactiveEventId = (int) $db->fetchValue(
    'SELECT id FROM notification_events WHERE idempotency_key LIKE :key LIMIT 1',
    [':key' => 'calendar.reminder:' . $inactiveUid . ':%']
);
calendarMysqlAssert($inactiveEventId > 0, 'Событие неактивного владельца должно сохраняться для идемпотентности');
calendarMysqlAssert(
    (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id = :event_id', [':event_id' => $inactiveEventId]) === 0,
    'Неактивный получатель не должен получить встроенное уведомление'
);
calendarMysqlAssert(
    $db->fetchValue('SELECT state FROM calendar_reminders WHERE id = :id', [':id' => $inactiveReminder]) === 'published',
    'Напоминание не должно бесконечно повторяться для недоступного получателя'
);

$lockResult = $mysqli->query("SELECT GET_LOCK('workspace.calendar.reminders.publisher', 0) AS locked")->fetch_assoc();
calendarMysqlAssert((int) ($lockResult['locked'] ?? 0) === 1, 'Тест должен захватить именованную блокировку');
$lockedRun = $publisher->run(20, 604800, new DateTimeImmutable('2026-10-20T12:00:00Z'));
calendarMysqlAssert($lockedRun['locked'] === true && $lockedRun['selected'] === 0, 'Второй publisher не должен обрабатывать очередь параллельно');
$mysqli->query("SELECT RELEASE_LOCK('workspace.calendar.reminders.publisher')");

$db->execute(
    'UPDATE calendar_runtime_state SET last_http_run_at = NULL WHERE state_key = :state_key',
    [':state_key' => 'reminder_http_fallback']
);
$httpFirst = $publisher->runHttpFallback(new DateTimeImmutable('2026-10-20T12:10:00Z'));
$httpSecond = $publisher->runHttpFallback(new DateTimeImmutable('2026-10-20T12:10:00Z'));
calendarMysqlAssert($httpFirst['throttled'] === false, 'Первый HTTP fallback должен выполнить bounded-проход');
calendarMysqlAssert($httpSecond['throttled'] === true, 'Повторный HTTP fallback в ту же минуту должен быть подавлен');

// Редактирование и внешняя очередь: проверяем через реальные сервисы, а не только SQL.
$service = new \Modules\Calendar\Services\CalendarEventService($db);
$resolver = new \App\Services\Notifications\DatabaseNotificationRecipientResolver($db);
$start = new DateTimeImmutable(gmdate('Y-m-d H:i:00', time() + 2 * 86400), new DateTimeZone('UTC'));
$input = ['title' => 'Проверка отзыва напоминания', 'timezone' => 'UTC',
    'starts_at' => $start->format('Y-m-d\\TH:i'), 'reminder_offsets' => [0, 600]];
$event = $service->createForUser($activeUser, $input);
$uid = $event['uid'];
$eventId = (int) $db->fetchValue('SELECT id FROM calendar_events WHERE uid=:uid', [':uid' => $uid]);
$jobs = static function () use ($db, $uid): array {
    $rows = $db->fetchAll("SELECT j.id, j.state, n.recipient_user_id, e.event_name,e.event_version,e.source_name,e.payload_json
        FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
        JOIN notification_events e ON e.id=n.event_id WHERE e.idempotency_key LIKE :key ORDER BY j.id",
        [':key' => 'calendar.reminder:' . $uid . ':%']);
    return $rows;
};
$byOffset = static function (array $rows, int $offset): array {
    foreach (array_reverse($rows) as $row) {
        if ((json_decode($row['payload_json'], true)['offset_seconds'] ?? null) === $offset) return $row;
    }
    throw new RuntimeException('Не найдено задание напоминания');
};
$publisher->run(20, 604800, $start);
$initialJobs = $jobs();
calendarMysqlAssert(count($initialJobs) === 2, 'Оба напоминания должны иметь задания');
$oldZero = $byOffset($initialJobs, 0);
$oldTen = $byOffset($initialJobs, 600);
calendarMysqlAssert($resolver->canDeliver($oldZero) && $resolver->canDeliver($oldTen), 'Действующие экземпляры должны доставляться');
calendarMysqlAssert(!$resolver->canDeliver(array_replace($oldZero, ['recipient_user_id' => $inactiveUser])), 'Чужой получатель не должен получить событие');
$input['description'] = 'Редактирование без изменения расписания';
$service->updateForUser($activeUser, $uid, $input);
$publisher->run(20, 604800, $start);
calendarMysqlAssert(count($jobs()) === 2 && $resolver->canDeliver($oldZero) && $resolver->canDeliver($oldTen),
    'Редактирование описания не должно размножать или отзывать напоминания');
$input['reminder_offsets'] = [0];
$service->updateForUser($activeUser, $uid, $input);
calendarMysqlAssert($resolver->canDeliver($oldZero) && !$resolver->canDeliver($oldTen),
    'Удаление одного смещения отзывает только соответствующее задание');
$input['reminder_offsets'] = [0, 600];
$service->updateForUser($activeUser, $uid, $input);
$publisher->run(20, 604800, $start);
$newTen = $byOffset($jobs(), 600);
calendarMysqlAssert(count($jobs()) === 3 && $newTen['id'] !== $oldTen['id']
    && !$resolver->canDeliver($oldTen) && $resolver->canDeliver($newTen),
    'Повторное добавление того же смещения создаёт новую запись, не оживляя старую');
$input['starts_at'] = $start->modify('+1 day')->format('Y-m-d\\TH:i');
$service->updateForUser($activeUser, $uid, $input);
calendarMysqlAssert(!$resolver->canDeliver($oldZero) && !$resolver->canDeliver($newTen),
    'Перенос события отзывает все задания старого расписания');
$publisher->run(20, 604800, $start->modify('+1 day'));
$newZero = $byOffset($jobs(), 0);
calendarMysqlAssert($newZero['id'] !== $oldZero['id'] && $resolver->canDeliver($newZero),
    'Новое расписание должно публиковаться и доставляться');
$transport = new class implements \App\Services\Notifications\NotificationDeliveryChannel {
    public int $calls = 0;
    public function name(): string { return 'email'; }
    public function deliver(array $job): \App\Services\Notifications\NotificationDeliveryResult {
        ++$this->calls;
        return \App\Services\Notifications\NotificationDeliveryResult::sent('test_transport');
    }
};
$worker = new \App\Services\Notifications\NotificationDeliveryWorker(
    new \App\Services\Notifications\DatabaseNotificationDeliveryQueue($db),
    [$transport], null, $resolver->canDeliver(...)
);
$refused = $worker->runJob('calendar-stale', (int) $oldZero['id']);
calendarMysqlAssert($refused['failed'] === 1 && $transport->calls === 0, 'Устаревшее задание не должно вызывать транспорт');
$delivered = $worker->runJob('calendar-current', (int) $newZero['id']);
calendarMysqlAssert($delivered['sent'] === 1 && $transport->calls === 1, 'Актуальное задание должно доходить до транспорта');
$service->cancelForUser($activeUser, $uid);
calendarMysqlAssert(!$resolver->canDeliver($newZero) && !$resolver->canDeliver($byOffset($jobs(), 600)),
    'Отмена события отзывает в том числе опубликованные напоминания');

// Старое событие v1 проверяется по точному экземпляру и текущему смещению.
$legacyInput = ['title' => 'Совместимость v1', 'timezone' => 'UTC',
    'starts_at' => $start->modify('+3 days')->format('Y-m-d\\TH:i'), 'reminder_offsets' => [0]];
$legacyEvent = $service->createForUser($activeUser, $legacyInput);
$legacyUid = $legacyEvent['uid'];
$legacyId = (int) $db->fetchValue('SELECT r.id FROM calendar_reminders r JOIN calendar_events e ON e.id=r.event_id WHERE e.uid=:uid',
    [':uid' => $legacyUid]);
$legacyStart = $start->modify('+3 days');
$db->execute("UPDATE calendar_reminders SET state='published' WHERE id=:id", [':id' => $legacyId]);
$legacyJob = ['recipient_user_id' => $activeUser, 'event_name' => 'calendar.reminder_due',
    'event_version' => 1, 'source_name' => 'calendar', 'payload_json' => json_encode([
        'event_uid' => $legacyUid, 'occurrence_start_utc' => $legacyStart->format('Y-m-d\\TH:i:s\\Z'),
        'offset_seconds' => 0, 'timezone' => 'UTC'], JSON_THROW_ON_ERROR)];
calendarMysqlAssert($resolver->canDeliver($legacyJob), 'Актуальное ранее созданное событие v1 не должно теряться');
$legacyInput['reminder_offsets'] = [];
$service->updateForUser($activeUser, $legacyUid, $legacyInput);
calendarMysqlAssert(!$resolver->canDeliver($legacyJob), 'Удаление смещения блокирует старое событие v1');
$legacyInput['reminder_offsets'] = [0];
$service->updateForUser($activeUser, $legacyUid, $legacyInput);
$publisher->run(20, 604800, $legacyStart);
calendarMysqlAssert(!$resolver->canDeliver($legacyJob), 'Новая публикация того же времени не оживляет старую v1');

// Два экземпляра серии проходят объектную проверку.
$db->execute('INSERT INTO calendar_event_reminder_offsets(event_id,offset_seconds) VALUES(:event,0)', [':event' => $recurringEvent]);
$seriesJobs = $db->fetchAll("SELECT n.recipient_user_id,e.event_name,e.event_version,e.source_name,e.payload_json
    FROM notifications n JOIN notification_events e ON e.id=n.event_id WHERE e.idempotency_key LIKE :key",
    [':key' => 'calendar.reminder:' . $recurringUid . ':%']);
calendarMysqlAssert(count($seriesJobs) === 2 && $resolver->canDeliver($seriesJobs[0]) && $resolver->canDeliver($seriesJobs[1]),
    'Оба конкретных экземпляра действующей серии должны оставаться доступными');
$db->execute("UPDATE calendar_events SET recurrence_rule='FREQ=WEEKLY;UNTIL=20261013T000000Z' WHERE id=:event", [':event' => $recurringEvent]);
calendarMysqlAssert(count(array_filter($seriesJobs, $resolver->canDeliver(...))) === 1,
    'Старый экземпляр за новой границей серии блокируется даже при наличии опубликованной строки');

// Редактирование границы будущей серии сохраняет уже опубликованный общий экземпляр.
$seriesStart = $start->modify('+5 days');
$seriesInput = ['title' => 'Серия с изменяемой границей', 'timezone' => 'UTC',
    'starts_at' => $seriesStart->format('Y-m-d\\TH:i'), 'reminder_offsets' => [0],
    'recurrence' => ['frequency' => 'daily', 'interval' => 1, 'until' => $seriesStart->modify('+3 days')->format('Y-m-d')]];
$series = $service->createForUser($activeUser, $seriesInput);
$seriesUid = $series['uid'];
$seriesId = (int) $db->fetchValue('SELECT id FROM calendar_events WHERE uid=:uid', [':uid' => $seriesUid]);
$publisher->run(20, 604800, $seriesStart);
$firstSeriesReminder = (int) $db->fetchValue('SELECT id FROM calendar_reminders WHERE event_id=:event AND occurrence_start_utc=:time',
    [':event' => $seriesId, ':time' => $seriesStart->format('Y-m-d H:i:s')]);
$seriesInput['recurrence']['until'] = $seriesStart->modify('+1 day')->format('Y-m-d');
$service->updateForUser($activeUser, $seriesUid, $seriesInput);
calendarMysqlAssert((int) $db->fetchValue('SELECT id FROM calendar_reminders WHERE event_id=:event AND occurrence_start_utc=:time AND state=\'published\'',
    [':event' => $seriesId, ':time' => $seriesStart->format('Y-m-d H:i:s')]) === $firstSeriesReminder,
    'Общий экземпляр изменённой серии сохраняет исходный ID и состояние');
calendarMysqlAssert((int) $db->fetchValue('SELECT COUNT(*) FROM calendar_reminders WHERE event_id=:event',
    [':event' => $seriesId]) === 2, 'Отозванные экземпляры серии удаляются');
$publisher->run(20, 604800, $seriesStart);
calendarMysqlAssert((int) $db->fetchValue('SELECT COUNT(*) FROM notification_events WHERE idempotency_key LIKE :key',
    [':key' => 'calendar.reminder:' . $seriesUid . ':%']) === 1,
    'Изменение серии не повторяет публикацию сохранившегося экземпляра');

$mysqli->close();
DatabaseManager::resetInstance();

echo "[OK] MySQL-контракт напоминаний Calendar 1.1.0\n";
