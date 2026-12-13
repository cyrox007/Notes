<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationEvent.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationDeliveryQueue.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationDeliveryChannel.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationDeliveryResult.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationDeliveryWorker.php';
require_once dirname(__DIR__, 2) . '/app/services/notifications/NotificationRetryPolicy.php';

use App\Services\Notifications\NotificationDeliveryChannel;
use App\Services\Notifications\NotificationDeliveryQueue;
use App\Services\Notifications\NotificationDeliveryResult;
use App\Services\Notifications\NotificationDeliveryWorker;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationRetryPolicy;

function notificationDeliveryAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class InMemoryNotificationDeliveryQueue implements NotificationDeliveryQueue
{
    /** @var list<array<string,mixed>> */
    public array $jobs;
    /** @var list<array<string,mixed>> */
    public array $results = [];

    /** @param list<array<string,mixed>> $jobs */
    public function __construct(array $jobs)
    {
        $this->jobs = $jobs;
    }

    public function enqueueForEvent(NotificationEvent $event, array $notificationIdsByUser): array
    {
        return [];
    }

    public function claimBatch(string $workerId, int $limit = 20, int $lockTimeoutSeconds = 300): array
    {
        return array_slice($this->jobs, 0, $limit);
    }

    public function markSent(int $jobId, string $workerId, string $resultCode = 'sent'): void
    {
        $this->results[] = [
            'id' => $jobId,
            'state' => 'sent',
            'code' => $resultCode,
            'retryable' => false,
        ];
    }

    public function markFailed(
        int $jobId,
        string $workerId,
        string $resultCode,
        ?string $errorSummary = null,
        bool $retryable = true
    ): void {
        $this->results[] = [
            'id' => $jobId,
            'state' => $retryable ? 'retry' : 'failed',
            'code' => $resultCode,
            'retryable' => $retryable,
            'error_summary' => $errorSummary,
        ];
    }
}

final class TestEmailNotificationChannel implements NotificationDeliveryChannel
{
    public function name(): string
    {
        return 'email';
    }

    public function deliver(array $job): NotificationDeliveryResult
    {
        if ((int) ($job['id'] ?? 0) === 5) {
            return NotificationDeliveryResult::failed(
                'smtp_temporary',
                'Временная ошибка SMTP',
                true
            );
        }

        return NotificationDeliveryResult::sent('smtp_sent');
    }
}

$policy = new NotificationRetryPolicy(60, 3600);
notificationDeliveryAssert($policy->delaySeconds(1) === 60, 'Первая повторная попытка должна ждать 60 секунд');
notificationDeliveryAssert($policy->delaySeconds(2) === 120, 'Вторая повторная попытка должна удваивать задержку');
notificationDeliveryAssert($policy->delaySeconds(10) === 3600, 'Backoff должен ограничиваться максимальной задержкой');
$fixedNow = new \DateTimeImmutable('2026-10-11 10:00:00', new \DateTimeZone('UTC'));
notificationDeliveryAssert(
    $policy->nextAttemptAt(3, $fixedNow)->format('Y-m-d H:i:s') === '2026-10-11 10:04:00',
    'Время следующей попытки должно рассчитываться детерминированно'
);

$queue = new InMemoryNotificationDeliveryQueue([
    ['id' => 1, 'channel' => 'email', 'recipient_eligible' => true, 'channel_enabled' => true],
    ['id' => 2, 'channel' => 'email', 'recipient_eligible' => false, 'channel_enabled' => true],
    ['id' => 3, 'channel' => 'sms', 'recipient_eligible' => true, 'channel_enabled' => false],
    ['id' => 4, 'channel' => 'webhook', 'recipient_eligible' => true, 'channel_enabled' => true],
    ['id' => 5, 'channel' => 'email', 'recipient_eligible' => true, 'channel_enabled' => true],
]);
$worker = new NotificationDeliveryWorker($queue, [new TestEmailNotificationChannel()]);
$stats = $worker->run('test-worker-01', 20);

notificationDeliveryAssert($stats === [
    'claimed' => 5,
    'sent' => 1,
    'retry' => 2,
    'failed' => 2,
], 'Worker должен корректно разделять успешные, повторные и окончательные результаты');

$resultsById = [];
foreach ($queue->results as $result) {
    $resultsById[(int) $result['id']] = $result;
}
notificationDeliveryAssert(($resultsById[1]['code'] ?? null) === 'smtp_sent', 'Успешная доставка должна сохранять код канала');
notificationDeliveryAssert(($resultsById[2]['code'] ?? null) === 'recipient_ineligible', 'Отключённый получатель не должен доставляться');
notificationDeliveryAssert(($resultsById[2]['retryable'] ?? true) === false, 'Недопустимый получатель не должен уходить в retry');
notificationDeliveryAssert(($resultsById[3]['code'] ?? null) === 'channel_disabled', 'Отключённый канал не должен использоваться');
notificationDeliveryAssert(($resultsById[4]['code'] ?? null) === 'channel_unavailable', 'Отсутствующий адаптер должен давать контролируемый retry');
notificationDeliveryAssert(($resultsById[5]['code'] ?? null) === 'smtp_temporary', 'Временная ошибка канала должна сохранять собственный код');

$root = dirname(__DIR__, 2);
$resolverSource = file_get_contents($root . '/app/services/notifications/DatabaseNotificationRecipientResolver.php');
$queueSource = file_get_contents($root . '/app/services/notifications/DatabaseNotificationDeliveryQueue.php');
$storeSource = file_get_contents($root . '/app/services/notifications/DatabaseNotificationStore.php');
$migration = file_get_contents($root . '/database/migrations/20261010_notifications_foundation.sql');

foreach ([
    'is_active = 1',
    "account_status = \\'active\\'",
    'deletion_requested_at IS NULL',
    'anonymized_at IS NULL',
] as $fragment) {
    notificationDeliveryAssert(
        is_string($resolverSource) && str_contains($resolverSource, $fragment),
        'Resolver получателей обязан проверять: ' . $fragment
    );
}

foreach ([
    'FOR UPDATE',
    'worker_interrupted',
    'attempts = attempts + 1',
    "':recipient_ref' => 'user:' . \$userId",
    'recipient_eligible',
    'channel_enabled',
] as $fragment) {
    notificationDeliveryAssert(
        is_string($queueSource) && str_contains($queueSource, $fragment),
        'Очередь доставки обязана сохранять инвариант: ' . $fragment
    );
}

$enqueuePosition = is_string($storeSource) ? strpos($storeSource, 'enqueueForEvent') : false;
$commitPosition = is_string($storeSource) ? strpos($storeSource, 'endTransaction(true)') : false;
notificationDeliveryAssert(
    is_int($enqueuePosition) && is_int($commitPosition) && $enqueuePosition < $commitPosition,
    'Внешние задания должны ставиться до фиксации транзакции публикации'
);

notificationDeliveryAssert(
    is_string($migration) && str_contains($migration, '`owner_scope` INT NOT NULL DEFAULT 0'),
    'Конфигурация канала должна хранить явную нормализованную область владельца'
);
notificationDeliveryAssert(
    is_string($migration) && !str_contains($migration, '`owner_scope` INT AS ('),
    'Область владельца не должна быть generated-колонкой: это несовместимо с ON DELETE CASCADE в MySQL'
);
notificationDeliveryAssert(
    is_string($migration) && str_contains($migration, '(`channel`, `owner_scope`, `label`)'),
    'Уникальность конфигурации канала должна учитывать нормализованную область владельца'
);
notificationDeliveryAssert(
    is_string($migration) && str_contains($migration, 'FOREIGN KEY (`owner_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE'),
    'Удаление пользователя должно каскадно удалять его конфигурации каналов'
);


require_once $root . '/app/services/notifications/DatabaseNotificationRecipientResolver.php';
$pdo = \Pdo\Sqlite::connect('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
// Продукционный запрос использует время БД; в SQLite фиксируем тот же UTC-контракт.
$pdo->createFunction('UTC_TIMESTAMP', static fn (): string => '2026-10-11 10:00:00', 0);
$db = \Core\DatabaseManager::forConnection($pdo);
$pdo->exec("CREATE TABLE users(id INTEGER,is_active INTEGER,account_status TEXT,deletion_requested_at TEXT,anonymized_at TEXT);
CREATE TABLE roles(id INTEGER,code TEXT);
CREATE TABLE permissions(id INTEGER,code TEXT);
CREATE TABLE user_roles(user_id INTEGER,role_id INTEGER);
CREATE TABLE role_permissions(role_id INTEGER,permission_id INTEGER);
INSERT INTO users VALUES(11,1,'active',NULL,NULL);
INSERT INTO roles VALUES(1,'user');
INSERT INTO permissions VALUES(1,'tasks.use'),(2,'calendar.use'),(3,'messenger.use'),(4,'admin.settings.manage');
INSERT INTO user_roles VALUES(11,1);
INSERT INTO role_permissions VALUES(1,1),(1,2),(1,3),(1,4);
CREATE TABLE task_morning_digest_settings(user_id INTEGER PRIMARY KEY,enabled INTEGER,repeat_interval_days INTEGER);
INSERT INTO task_morning_digest_settings VALUES(11,1,0);
CREATE TABLE tasks(id INTEGER,uid TEXT,user_id INTEGER,is_deleted INTEGER,archived_at TEXT,status TEXT,due_date TEXT);
INSERT INTO tasks VALUES(1,'task',11,0,NULL,'pending','2026-10-10 12:00:00');
CREATE TABLE task_boards(id INTEGER,owner_user_id INTEGER,is_archived INTEGER,audience TEXT);
INSERT INTO task_boards VALUES(1,12,0,'members');
CREATE TABLE task_board_items(id INTEGER,uid TEXT,board_id INTEGER,is_deleted INTEGER,archived_at TEXT,status TEXT,due_date TEXT);
INSERT INTO task_board_items VALUES(1,'board-task',1,0,NULL,'pending','2026-10-10 12:00:00');
CREATE TABLE task_board_assignees(task_id INTEGER,user_id INTEGER);
INSERT INTO task_board_assignees VALUES(1,11);
CREATE TABLE task_board_members(board_id INTEGER,user_id INTEGER);
INSERT INTO task_board_members VALUES(1,11);
CREATE TABLE calendar_events(id INTEGER,uid TEXT,owner_user_id INTEGER,status TEXT,
    starts_at_utc TEXT,timezone TEXT,recurrence_rule TEXT);
INSERT INTO calendar_events VALUES(1,'event',11,'active','2026-10-11 10:10:00','UTC',NULL);
CREATE TABLE calendar_reminders(id INTEGER,event_id INTEGER,state TEXT,occurrence_start_utc TEXT,
    offset_seconds INTEGER,remind_at_utc TEXT);
INSERT INTO calendar_reminders VALUES(7,1,'published','2026-10-11 10:10:00',600,'2026-10-11 10:00:00');
CREATE TABLE calendar_event_reminder_offsets(event_id INTEGER,offset_seconds INTEGER);
INSERT INTO calendar_event_reminder_offsets VALUES(1,600);
CREATE TABLE dialogs(id INTEGER,uid TEXT);
INSERT INTO dialogs VALUES(1,'dialog');
CREATE TABLE user_to_dialogs(dialog_id INTEGER,user_id INTEGER,is_deleted INTEGER,muted_until TEXT);
INSERT INTO user_to_dialogs VALUES(1,11,0,NULL);
CREATE TABLE messages(id INTEGER,uid TEXT,dialog_id INTEGER,is_deleted INTEGER);
INSERT INTO messages VALUES(1,'message',1,0);
CREATE TABLE message_user_deletions(message_id INTEGER,user_id INTEGER)");
$resolver = new \App\Services\Notifications\DatabaseNotificationRecipientResolver($db);
$job = ['id'=>10,'recipient_user_id'=>11,'channel'=>'email','recipient_eligible'=>true,'channel_enabled'=>true,
    'source_name'=>'tasks','event_name'=>'tasks.overdue_repeat','payload_json'=>'{"task_uid":"task","date":"2026-10-11"}'];
$board = array_replace($job,['event_name'=>'tasks.board_overdue_repeat','payload_json'=>'{"task_uid":"board-task","date":"2026-10-11"}']);
$assigned = array_replace($board,['event_name'=>'tasks.board_assigned','payload_json'=>'{"task_uid":"board-task"}']);
$digest = array_replace($job,['event_name'=>'tasks.morning_digest','payload_json'=>'{"date":"2026-10-11","timezone":"UTC","summary":{"total":1}}']);
$calendar = array_replace($job,['source_name'=>'calendar','event_name'=>'calendar.reminder_due','event_version'=>2,
    'payload_json'=>'{"event_uid":"event","reminder_id":7,"occurrence_start_utc":"2026-10-11T10:10:00Z","offset_seconds":600,"timezone":"UTC"}']);
$messenger = array_replace($job,['source_name'=>'messenger','event_name'=>'messenger.message_received',
    'payload_json'=>'{"dialog_uid":"dialog","message_uid":"message"}']);
$core = array_replace($job,['source_name'=>'core','event_name'=>'update.installed','payload_json'=>'{}']);
foreach ([$job,$board,$assigned,$digest,$calendar,$messenger,$core] as $entry) {
    notificationDeliveryAssert($resolver->canDeliver($entry), 'доступное событие отвергнуто: ' . $entry['event_name']);
}
foreach ([
    [$job,'DELETE FROM role_permissions WHERE permission_id=1','INSERT INTO role_permissions VALUES(1,1)'],
    [$job,'UPDATE tasks SET user_id=12','UPDATE tasks SET user_id=11'],
    [$job,"UPDATE tasks SET status='completed'","UPDATE tasks SET status='pending'"],
    [$job,"UPDATE tasks SET status='cancelled'","UPDATE tasks SET status='pending'"],
    [$job,"UPDATE tasks SET due_date='2026-10-11 00:00:00'","UPDATE tasks SET due_date='2026-10-10 12:00:00'"],
    [$job,'UPDATE tasks SET due_date=NULL',"UPDATE tasks SET due_date='2026-10-10 12:00:00'"],
    [$board,'DELETE FROM task_board_members','INSERT INTO task_board_members VALUES(1,11)'],
    [$board,'DELETE FROM task_board_assignees','INSERT INTO task_board_assignees VALUES(1,11)'],
    [$board,'DELETE FROM role_permissions WHERE permission_id=1','INSERT INTO role_permissions VALUES(1,1)'],
    [$board,"UPDATE task_board_items SET status='completed'","UPDATE task_board_items SET status='pending'"],
    [$board,"UPDATE task_board_items SET status='cancelled'","UPDATE task_board_items SET status='pending'"],
    [$board,"UPDATE task_board_items SET due_date='2026-10-11 00:00:00'","UPDATE task_board_items SET due_date='2026-10-10 12:00:00'"],
    [$board,'UPDATE task_board_items SET due_date=NULL',"UPDATE task_board_items SET due_date='2026-10-10 12:00:00'"],
    [$board,'UPDATE task_board_items SET is_deleted=1','UPDATE task_board_items SET is_deleted=0'],
    [$board,"UPDATE task_board_items SET archived_at='2026-10-11 00:00:00'",'UPDATE task_board_items SET archived_at=NULL'],
    [$board,'UPDATE task_boards SET is_archived=1','UPDATE task_boards SET is_archived=0'],
    [$assigned,'DELETE FROM task_board_assignees','INSERT INTO task_board_assignees VALUES(1,11)'],
    [$digest,'UPDATE task_morning_digest_settings SET enabled=0,repeat_interval_days=1','UPDATE task_morning_digest_settings SET enabled=1,repeat_interval_days=0'],
    [$digest,'DELETE FROM task_morning_digest_settings','INSERT INTO task_morning_digest_settings VALUES(11,1,0)'],
    [$digest,'DELETE FROM role_permissions WHERE permission_id=1','INSERT INTO role_permissions VALUES(1,1)'],
    [$calendar,"UPDATE calendar_events SET status='cancelled'","UPDATE calendar_events SET status='active'"],
    [$calendar,'UPDATE calendar_reminders SET id=8','UPDATE calendar_reminders SET id=7'],
    [$calendar,'DELETE FROM calendar_event_reminder_offsets','INSERT INTO calendar_event_reminder_offsets VALUES(1,600)'],
    [$messenger,'UPDATE user_to_dialogs SET is_deleted=1','UPDATE user_to_dialogs SET is_deleted=0'],
    [$messenger,"UPDATE user_to_dialogs SET muted_until='2026-10-11 10:00:01'",'UPDATE user_to_dialogs SET muted_until=NULL'],
    [$messenger,'INSERT INTO message_user_deletions VALUES(1,11)','DELETE FROM message_user_deletions'],
    [$core,'DELETE FROM role_permissions WHERE permission_id=4','INSERT INTO role_permissions VALUES(1,4)'],
    [$job,"UPDATE users SET account_status='blocked'","UPDATE users SET account_status='active'"],
] as [$entry,$change,$restore]) {
    $pdo->exec($change);
    notificationDeliveryAssert(!$resolver->canDeliver($entry), 'отозванный доступ сохранился');
    $freshQueue = new InMemoryNotificationDeliveryQueue([$entry]);
    $freshWorker = new NotificationDeliveryWorker($freshQueue,[new TestEmailNotificationChannel()],null,$resolver->canDeliver(...));
    $result = $freshWorker->run('fresh-check',20);
    notificationDeliveryAssert($result['sent'] === 0 && $result['failed'] === 1
        && $freshQueue->results[0]['code'] === 'recipient_ineligible', 'старый снимок получателя обошёл свежую проверку');
    $pdo->exec($restore);
}
foreach (['{"task_uid":"task"}','{"task_uid":"task","date":"2026-02-31"}','{"task_uid":"task","date":"2026-10-11T00:00:00Z"}'] as $payload) {
    notificationDeliveryAssert(!$resolver->canDeliver(array_replace($job,['payload_json'=>$payload])),
        'Событие просрочки без корректного календарного дня запрещено');
}
foreach (['{"task_uid":"board-task"}','{"task_uid":"board-task","date":"2026-02-31"}','{"task_uid":"board-task","date":"2026-10-11T00:00:00Z"}'] as $payload) {
    notificationDeliveryAssert(!$resolver->canDeliver(array_replace($board,['payload_json'=>$payload])),
        'Командная просрочка без корректного календарного дня запрещена');
}
notificationDeliveryAssert(!$resolver->canDeliver(array_replace($digest,['source_name'=>'calendar'])),
    'сводка не принимается от другого источника');
$pdo->exec("UPDATE task_morning_digest_settings SET enabled=0,repeat_interval_days=1");
notificationDeliveryAssert(!$resolver->canDeliver($digest) && $resolver->canDeliver($job) && $resolver->canDeliver($board),
    'отзыв согласия на сводку не отменяет независимые напоминания');
$pdo->exec("UPDATE task_morning_digest_settings SET enabled=1,repeat_interval_days=0");
$pdo->exec("UPDATE task_board_items SET status='completed',due_date=NULL");
notificationDeliveryAssert($resolver->canDeliver($assigned) && !$resolver->canDeliver($board),
    'Назначение сохраняет прежнюю семантику при изменении срока или статуса');
$pdo->exec("UPDATE task_board_items SET status='pending',due_date='2026-10-10 12:00:00'");
$pdo->exec("UPDATE user_to_dialogs SET muted_until='2026-10-11 10:00:00'");
notificationDeliveryAssert($resolver->canDeliver($messenger), 'истёкшее отключение не должно препятствовать доставке');
$failedQueue = new InMemoryNotificationDeliveryQueue([$job]);
$failedWorker = new NotificationDeliveryWorker($failedQueue,[new TestEmailNotificationChannel()],null,
    static fn (array $unused) => throw new RuntimeException('секрет диагностического исключения'));
$failedStats = $failedWorker->run('failed-check',20);
notificationDeliveryAssert($failedStats['retry'] === 1 && $failedStats['sent'] === 0
    && !str_contains(json_encode($failedQueue->results), 'секрет'), 'ошибка проверки раскрыла данные или разрешила отправку');

fwrite(STDOUT, "[OK] очередь и отказоустойчивость уведомлений 1.1.0\n");
