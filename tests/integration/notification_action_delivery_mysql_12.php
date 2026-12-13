<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('TEST_DB_PORT') ?: 3306);
$name = getenv('TEST_DB_NAME') ?: 'workspace_test';
$user = getenv('TEST_DB_USER') ?: 'workspace';
$pass = getenv('TEST_DB_PASS') ?: 'workspace';

if (!str_contains(strtolower($name), 'test')) {
    throw new RuntimeException('Проверка доставки разрешена только на тестовой базе');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once $root . '/core/PrefixMysqli.php';
$mysql = new \Core\PrefixMysqli($host, $user, $pass, $name, $port);
$mysql->set_charset('utf8mb4');

function deliveryActionAssert(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException('Сквозная доставка действий: ' . $message);
    }
}

function deliveryActionSchema(\Core\PrefixMysqli $mysql, string $file): void
{
    $source = file_get_contents($file);
    if (!is_string($source)) {
        throw new RuntimeException('Не прочитана схема');
    }
    $source = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $source) ?? '';
    foreach (explode(';', $source) as $sql) {
        if (trim($sql) !== '') {
            $mysql->schemaQuery($sql);
        }
    }
}

deliveryActionSchema($mysql, $root . '/database/core_identity_schema.sql');
deliveryActionSchema($mysql, $root . '/database/notifications_schema.sql');
deliveryActionSchema($mysql, $root . '/database/tasks_schema.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20260915_rbac_foundation.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20260915_role_module_policies.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261017_mutation_commands.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261020_notifications_max_channel.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261021_notification_action_tokens.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261201_notification_sms_quota.sql');

$suffix = bin2hex(random_bytes(5));
$uid = sprintf('eeeeeeee-eeee-4eee-8eee-%012d', random_int(1, 999999999999));
$username = 'delivery-action-' . $suffix;
$email = $username . '@example.test';
$insert = $mysql->prepare(
    "INSERT INTO users(uid, username, email, password_hash, firstname, lastname, role, is_active, account_status)
     VALUES (?, ?, ?, 'test', 'Доставка', 'Испытание', 888, 1, 'active')"
);
$insert->bind_param('sss', $uid, $username, $email);
$insert->execute();
$userId = (int) $mysql->insert_id;
$insert->close();

putenv('DBDRIVER=mysql');
putenv('DBHOST=' . $host);
putenv('DBPORT=' . $port);
putenv('DBNAME=' . $name);
putenv('DBUSER=' . $user);
putenv('DBPASS=' . $pass);

require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/ORM.php';
require_once $root . '/core/MutationCommandStore.php';
require_once $root . '/app/services/PermissionService.php';
require_once $root . '/app/services/RolePolicyService.php';
require_once $root . '/modules/tasks/services/TaskBoardService.php';
require_once $root . '/modules/tasks/services/TaskBoardVersionMutationService.php';
require_once $root . '/modules/tasks/services/TaskVersionMutationService.php';
require_once $root . '/modules/tasks/services/TaskOverdueReminderPublisher.php';
require_once $root . '/modules/tasks/services/TaskNotificationActionService.php';
require_once $root . '/app/services/notifications/NotificationService.php';
require_once $root . '/app/services/notifications/DatabaseNotificationStore.php';
require_once $root . '/app/services/notifications/NotificationDeliveryActionLinks.php';
require_once $root . '/app/services/notifications/NotificationDeliveryWorker.php';

use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\NotificationActionTokenStore;
use App\Services\Notifications\NotificationDeliveryActionLinks;
use App\Services\Notifications\DatabaseNotificationDeliveryQueue;
use App\Services\Notifications\NotificationDeliveryWorker;
use App\Services\Notifications\NotificationDeliveryChannel;
use App\Services\Notifications\NotificationDeliveryResult;
use App\Services\Tasks\TaskNotificationActionService;

final class DeliveryActionCaptureChannel implements NotificationDeliveryChannel
{
    /** @var list<array<string,mixed>> */
    public array $received = [];
    public bool $failOnce = false;

    public function __construct(private string $channel)
    {
    }

    public function name(): string
    {
        return $this->channel;
    }

    public function deliver(array $job): NotificationDeliveryResult
    {
        $this->received[] = $job;
        if ($this->failOnce) {
            $this->failOnce = false;
            return NotificationDeliveryResult::failed('test_retry', 'Искусственный временный отказ', true);
        }
        return NotificationDeliveryResult::sent('test_accepted');
    }
}

\Core\DatabaseManager::resetInstance();
$db = \Core\DatabaseManager::getInstance();
$eventId = null;
$boardEventId = null;
$ownerId = null;
$assignedUid = null;
$scheduledUid = null;
$scheduledEventPrefix = null;
$configLabel = 'smoke-' . $suffix;
$personalChannels = ['email', 'browser', 'telegram', 'max', 'sms'];
$channelNames = [...$personalChannels, 'webhook'];
$previousSmsLimit = getenv('NOTIFICATION_SMS_DAILY_LIMIT');
putenv('NOTIFICATION_SMS_DAILY_LIMIT=100000');
try {
    $db->execute(
        "INSERT IGNORE INTO user_roles (user_id, role_id)
         SELECT :user, id FROM roles WHERE code = 'user'",
        [':user' => $userId]
    );
    $taskUid = bin2hex(random_bytes(16));
    $db->execute(
        'INSERT INTO tasks (uid, user_id, title, version) VALUES (:uid, :user, :title, 7)',
        [':uid' => $taskUid, ':user' => $userId, ':title' => 'Версионная задача']
    );
    foreach ($channelNames as $channel) {
        $db->execute(
            'INSERT INTO notification_channel_configs
             (channel, owner_user_id, owner_scope, label, enabled, config_json)
             VALUES (:channel, :user, :scope, :label, 1, :config)',
            [
                ':channel' => $channel,
                ':user' => $channel === 'webhook' ? null : $userId,
                ':scope' => $channel === 'webhook' ? 0 : $userId,
                ':label' => $configLabel,
                ':config' => json_encode(['recipient' => 'test'], JSON_THROW_ON_ERROR),
            ]
        );
    }
    $db->execute(
        'INSERT INTO notification_subscriptions
         (user_id, category, enabled, email_enabled, browser_enabled, telegram_enabled, max_enabled, sms_enabled, webhook_enabled)
         VALUES (:user, :category, 1, 1, 1, 1, 1, 1, 1)',
        [':user' => $userId, ':category' => 'tasks.action_smoke']
    );

    $publisher = new NotificationService(new DatabaseNotificationStore($db));
    $result = $publisher->publish(new NotificationEvent(
        name: 'tasks.action_delivery_smoke',
        version: 1,
        idempotencyKey: 'action-delivery:' . $suffix,
        source: 'tasks',
        category: 'tasks.action_smoke',
        importance: 'normal',
        title: 'Заголовок закрыт',
        body: 'Текст закрыт',
        recipientUserIds: [$userId],
        payload: ['task_uid' => $taskUid],
        targetPath: '/tasks'
    ));
    $eventId = (int) $result['event_id'];
    $rows = $db->fetchAll(
        'SELECT j.id, j.channel, j.notification_id
         FROM notification_delivery_jobs j
         JOIN notifications n ON n.id = j.notification_id
         WHERE n.event_id = :event ORDER BY j.id',
        [':event' => $eventId]
    );
    deliveryActionAssert(count($rows) === count($channelNames), 'для каждого канала нужно одно задание');

    $captures = [];
    foreach ($channelNames as $channel) {
        $captures[$channel] = new DeliveryActionCaptureChannel($channel);
    }
    $telegram = $captures['telegram'];
    $telegram->failOnce = true;
    $tokens = new NotificationActionTokenStore($db);
    $recipientResolver = new \App\Services\Notifications\DatabaseNotificationRecipientResolver($db);
    $worker = new NotificationDeliveryWorker(
        new DatabaseNotificationDeliveryQueue($db),
        array_values($captures),
        new NotificationDeliveryActionLinks($tokens, 'https://notes.example.test'),
        $recipientResolver->canDeliver(...)
    );

    $ids = [];
    foreach ($rows as $row) {
        $ids[$row['channel']] = (int) $row['id'];
        deliveryActionAssert((int) $row['notification_id'] > 0, 'пустой идентификатор уведомления');
    }

    // Профиль захвата пачки: один SELECT с блокировкой и один UPDATE вместо N UPDATE.
    $queue = new DatabaseNotificationDeliveryQueue($db);
    $noticeId = (int) $rows[0]['notification_id'];
    $db->execute("UPDATE notification_delivery_jobs SET next_attempt_at='2000-01-01 00:00:00' WHERE notification_id=:notice",
        [':notice' => $noticeId]);
    $before = $db->getQueryStats()['total_queries'];
    $claimed = $queue->claimBatch('batch-profile', count($rows));
    $queries = $db->getQueryStats()['total_queries'] - $before;
    deliveryActionAssert(array_map('intval', array_column($claimed, 'id')) === array_values($ids)
        && $queries === 2, 'захват пачки должен выполнять два SQL и сохранять порядок заданий');
    foreach ($claimed as $job) {
        deliveryActionAssert($job['state'] === 'processing' && $job['attempt_no'] === 1
            && $job['locked_by'] === 'batch-profile' && $job['recipient_eligible'] === true
            && $job['channel_enabled'] === true, 'возвращённые данные захвата не соответствуют прежнему контракту');
    }
    $stored = $db->fetchAll('SELECT state,attempts,locked_by,locked_at,updated_at FROM notification_delivery_jobs WHERE notification_id=:notice',
        [':notice' => $noticeId]);
    deliveryActionAssert(count($stored) === count($rows), 'состав пачки изменился');
    foreach ($stored as $job) {
        deliveryActionAssert($job['state'] === 'processing' && (int) $job['attempts'] === 1
            && $job['locked_by'] === 'batch-profile' && $job['locked_at'] !== null
            && $job['locked_at'] === $job['updated_at'], 'захват не сохранён в БД');
    }
    $staleId = $ids['telegram'];
    $before = $db->getQueryStats()['total_queries'];
    deliveryActionAssert($queue->claimJob('other-worker', $staleId) === []
        && $db->getQueryStats()['total_queries'] - $before === 1, 'активный захват нельзя повторить');
    $db->execute("UPDATE notification_delivery_jobs SET locked_at='2000-01-01 00:00:00' WHERE id=:id", [':id' => $staleId]);
    $before = $db->getQueryStats()['total_queries'];
    $reclaimed = $queue->claimJob('recovery-worker', $staleId);
    deliveryActionAssert(count($reclaimed) === 1 && $reclaimed[0]['attempt_no'] === 2
        && $reclaimed[0]['locked_by'] === 'recovery-worker'
        && $db->getQueryStats()['total_queries'] - $before === 3, 'прерванная попытка должна сохраняться при повторном захвате');
    $history = $db->fetchAll('SELECT attempt_no,result_code FROM notification_delivery_attempts WHERE job_id=:id', [':id' => $staleId]);
    deliveryActionAssert(count($history) === 1 && (int) $history[0]['attempt_no'] === 1
        && $history[0]['result_code'] === 'worker_interrupted', 'утрачена история прерванной попытки');
    echo 'Профиль SQL захвата ' . count($rows) . ' заданий: ' . $queries . " запроса, активная блокировка и восстановление подтверждены\n";
    // Возвращаем только синтетическую пачку к исходному состоянию для штатного теста доставки.
    $db->execute('DELETE FROM notification_delivery_attempts WHERE job_id=:id', [':id' => $staleId]);
    $db->execute("UPDATE notification_delivery_jobs SET state='pending',attempts=0,locked_by=NULL,locked_at=NULL,next_attempt_at=UTC_TIMESTAMP() WHERE notification_id=:notice",
        [':notice' => $noticeId]);

    $first = $worker->runJob('smoke-telegram', $ids['telegram']);
    deliveryActionAssert($first['retry'] === 1, 'первый временный отказ должен дать повтор');
    foreach ($channelNames as $channel) {
        if ($channel === 'telegram') {
            continue;
        }
        deliveryActionAssert(isset($ids[$channel]), 'очередь не создала задание для ' . $channel);
        $sent = $worker->runJob('smoke-' . $channel, $ids[$channel]);
        deliveryActionAssert($sent['sent'] === 1, 'тестовый транспорт не принял задание ' . $channel);
    }

    // Отдельно проверяем, что очередь захватывает и возвращает notification_id,
    // а адаптер получает именно URL подтверждения для того же уведомления.
    $db->execute(
        "UPDATE notification_delivery_jobs SET next_attempt_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND
         WHERE id = :id",
        [':id' => $ids['telegram']]
    );
    $retry = $worker->runJob('smoke-telegram-retry', $ids['telegram']);
    deliveryActionAssert($retry['sent'] === 1, 'повторная отправка должна завершиться');

    $expectedNotice = (int) $rows[0]['notification_id'];
    $webhookJob = $captures['webhook']->received[0] ?? [];
    deliveryActionAssert((int) ($webhookJob['notification_id'] ?? 0) === $expectedNotice
        && !array_key_exists('action_url', $webhookJob)
        && !array_key_exists('open_url', $webhookJob)
        && ($webhookJob['target_path'] ?? null) === '/tasks',
        'общий Webhook не получает персональных ссылок и сохраняет общий путь');
    $personalJobs = [];
    foreach ($personalChannels as $channel) {
        deliveryActionAssert(count($captures[$channel]->received) === ($channel === 'telegram' ? 2 : 1),
            'неверное количество попыток для ' . $channel);
        array_push($personalJobs, ...$captures[$channel]->received);
    }
    $urls = [];
    foreach ($personalJobs as $job) {
        deliveryActionAssert((int) ($job['notification_id'] ?? 0) === $expectedNotice,
            'канал получил неверный идентификатор уведомления');
        deliveryActionAssert(($job['open_url'] ?? null)
            === 'https://notes.example.test/tasks/notification/' . $expectedNotice . '/preview?open=1',
            'персональный канал не получил ссылку просмотра');
        $url = (string) ($job['action_url'] ?? '');
        deliveryActionAssert(str_starts_with(
            $url, 'https://notes.example.test/tasks/notification/' . $expectedNotice . '/preview#token='
        ), 'адаптер не получил рабочую ссылку');
        $secret = substr($url, strrpos($url, '=') + 1);
        deliveryActionAssert($tokens->inspect($userId, $secret, NotificationActionTokenStore::TASK_ACTIONS, 7) === $expectedNotice,
            'выданная ссылка не открывается для получателя');
        $urls[] = $secret;
    }
    deliveryActionAssert(count(array_unique($urls)) === count($personalChannels) + 1,
        'пять персональных каналов и повтор должны иметь независимые ссылки');
    deliveryActionAssert($tokens->inspect($userId + 1, $urls[0], NotificationActionTokenStore::TASK_ACTIONS, 7) === null,
        'ссылка недоступна другому пользователю');
    deliveryActionAssert($tokens->consume($userId, $expectedNotice, $urls[0], NotificationActionTokenStore::TASK_ACTIONS, 7),
        'разрешение не удалось погасить');
    deliveryActionAssert(!$tokens->consume($userId, $expectedNotice, $urls[0], NotificationActionTokenStore::TASK_ACTIONS, 7),
        'разрешение допускает повторное погашение');

    deliveryActionAssert($tokens->inspect($userId, $urls[1], NotificationActionTokenStore::TASK_ACTIONS) === null,
        'внешний токен нельзя проверить без версии задачи');
    $legacy = $tokens->issue($userId, $expectedNotice, 'complete_task');
    deliveryActionAssert($tokens->inspect($userId, $legacy, 'complete_task', 7) === null,
        'старый токен без версии не должен проходить внешнюю проверку');
    $legacyVersioned = $tokens->issue($userId, $expectedNotice, 'complete_task', 7);
    deliveryActionAssert($tokens->inspect($userId, $legacyVersioned, 'complete_task', 7) === $expectedNotice
        && $tokens->inspect($userId, $legacyVersioned, NotificationActionTokenStore::TASK_ACTIONS, 7) === null
        && !$tokens->consume($userId, $expectedNotice, $legacyVersioned, NotificationActionTokenStore::TASK_ACTIONS, 7),
        'старый версионный токен разрешает только завершение');
    $db->execute(
        'UPDATE tasks SET version = version + 1 WHERE uid = :uid AND user_id = :user',
        [':uid' => $taskUid, ':user' => $userId]
    );
    foreach (array_slice($urls, 1) as $secret) {
        deliveryActionAssert($tokens->inspect($userId, $secret, NotificationActionTokenStore::TASK_ACTIONS, 8) === null
            && !$tokens->consume($userId, $expectedNotice, $secret, NotificationActionTokenStore::TASK_ACTIONS, 8),
            'любая выданная ссылка должна устареть после изменения задачи');
    }
    $fresh = $tokens->issueForTask($userId, $expectedNotice, $taskUid);
    deliveryActionAssert(is_string($fresh) && $tokens->inspect($userId, $fresh, NotificationActionTokenStore::TASK_ACTIONS, 8) === $expectedNotice
        && $tokens->consume($userId, $expectedNotice, $fresh, NotificationActionTokenStore::TASK_ACTIONS, 8)
        && !$tokens->consume($userId, $expectedNotice, $fresh, NotificationActionTokenStore::TASK_ACTIONS, 8),
        'новая ссылка работает только для актуальной версии и погашается один раз');
    // Выполняем реальную штатную версионную команду после погашения ссылки.
    $actions = new TaskNotificationActionService($db);
    deliveryActionAssert($actions->currentVersion($userId, $expectedNotice) === 8,
        'версия доступной личной задачи должна совпадать');
    $later = date('Y-m-d H:i:s', time() + 86400);
    $laterAgain = date('Y-m-d H:i:s', time() + 172800);
    $result = $actions->postpone($userId, $expectedNotice, 8, $later);
    $task = $db->fetchOne(
        'SELECT due_date, version, status FROM tasks WHERE uid = :uid AND user_id = :user',
        [':uid' => $taskUid, ':user' => $userId]
    );
    deliveryActionAssert(($result['success'] ?? false) === true && $task !== null
        && $task['due_date'] === $later && (int) $task['version'] === 9 && $task['status'] === 'pending',
        'перенос должен изменить только срок и версию, не статус');
    foreach ([$later, '2000-01-01 00:00:00', '2027-02-31 00:00:00'] as $invalidDate) {
        $rejected = false;
        try {
            $actions->postpone($userId, $expectedNotice, 9, $invalidDate);
        } catch (InvalidArgumentException) {
            $rejected = true;
        }
        deliveryActionAssert($rejected, 'некорректный, прошедший или не более поздний срок запрещён');
    }
    $staleRejected = false;
    try {
        $actions->postpone($userId, $expectedNotice, 8, $laterAgain);
    } catch (DomainException $error) {
        $staleRejected = $error->getCode() === 409;
    }
    deliveryActionAssert($staleRejected, 'изменение между проверкой токена и командой должно отклоняться');
    $db->execute('DELETE FROM user_roles WHERE user_id = :user', [':user' => $userId]);
    $denied = false;
    try {
        $actions->postpone($userId, $expectedNotice, 9, $laterAgain);
    } catch (DomainException $error) {
        $denied = $error->getCode() === 403;
    }
    deliveryActionAssert($denied, 'после отзыва права перенос запрещён');
    deliveryActionAssert($tokens->issueForTask($userId, $expectedNotice, $taskUid) === null,
        'после отзыва права нельзя выдать новую ссылку даже для активной личной задачи');
    $db->execute(
        "UPDATE tasks SET status = 'completed', version = version + 1 WHERE uid = :uid AND user_id = :user",
        [':uid' => $taskUid, ':user' => $userId]
    );
    deliveryActionAssert($tokens->issueForTask($userId, $expectedNotice, $taskUid) === null
        && $tokens->issueForTask($userId, $expectedNotice, str_repeat('f', 32)) === null,
        'для завершённой или отсутствующей задачи новая ссылка не выдаётся');

    $attempts = $db->fetchAll(
        'SELECT a.result_code, a.error_summary
         FROM notification_delivery_attempts a
         JOIN notification_delivery_jobs j ON j.id=a.job_id
         WHERE j.notification_id=:notification',
        [':notification' => $expectedNotice]
    );
    deliveryActionAssert(count($attempts) === count($channelNames) + 1, 'нужна история всех семи попыток');
    foreach ($attempts as $attempt) {
        $logged = json_encode($attempt, JSON_THROW_ON_ERROR);
        foreach ($urls as $secret) {
            deliveryActionAssert(!str_contains($logged, $secret), 'секрет попал в журнал доставки');
        }
    }
    echo "Пять персональных каналов и Webhook: выдача, устаревание и журнал проверены без внешней доставки\n";
    // Командное уведомление с тем же UID, что и у личной задачи:
    // область действия должна определяться событием, а не наличием UID в таблице tasks.
    $db->execute(
        "INSERT INTO users(uid,username,email,password_hash,firstname,lastname,role,is_active,account_status)
         VALUES (:uid,:username,:email,'test','Владелец','Доски',888,1,'active')",
        [':uid' => sprintf('eeeeeeee-eeee-4eee-8eee-%012d', random_int(1, 999999999999)),
         ':username' => 'board-owner-' . $suffix, ':email' => 'board-owner-' . $suffix . '@example.test']
    );
    $ownerId = (int) $db->fetchValue('SELECT id FROM users WHERE username=:name', [':name' => 'board-owner-' . $suffix]);
    $db->execute("INSERT IGNORE INTO user_roles (user_id,role_id) SELECT :user,id FROM roles WHERE code='user'",
        [':user' => $ownerId]);
    $db->execute("INSERT IGNORE INTO user_roles (user_id,role_id) SELECT :user,id FROM roles WHERE code='user'",
        [':user' => $userId]);
    $db->execute("UPDATE tasks SET status='pending',version=version+1 WHERE uid=:uid", [':uid' => $taskUid]);
    $boardUid = bin2hex(random_bytes(16));
    $db->execute('INSERT INTO task_boards (uid,owner_user_id,name) VALUES (:uid,:owner,:name)',
        [':uid' => $boardUid, ':owner' => $ownerId, ':name' => 'Командная доска']);
    $boardId = (int) $db->fetchValue('SELECT id FROM task_boards WHERE uid=:uid', [':uid' => $boardUid]);
    $db->execute("INSERT INTO task_board_members (board_id,user_id,role) VALUES (:board,:user,'member')",
        [':board' => $boardId, ':user' => $userId]);
    $db->execute('INSERT INTO task_board_items (uid,board_id,creator_user_id,title,version,due_date) VALUES (:uid,:board,:owner,:title,7,:due)',
        [':uid' => $taskUid, ':board' => $boardId, ':owner' => $ownerId, ':title' => 'Назначенная задача',
         ':due' => '2026-10-20 12:00:00']);
    $itemId = (int) $db->fetchValue('SELECT id FROM task_board_items WHERE uid=:uid', [':uid' => $taskUid]);
    $db->execute('INSERT INTO task_board_assignees (task_id,user_id) VALUES (:item,:user)',
        [':item' => $itemId, ':user' => $userId]);
    $boardEvent = $publisher->publish(new NotificationEvent(
        name: 'tasks.board_overdue_repeat', version: 1, idempotencyKey: 'board-accept:' . $suffix,
        source: 'tasks', category: 'tasks.action_smoke', importance: 'normal',
        title: 'Командная задача', body: 'Назначена задача', recipientUserIds: [$userId],
        payload: ['task_uid' => $taskUid, 'date' => '2026-10-22'], targetPath: '/tasks/boards'
    ));
    $boardEventId = (int) $boardEvent['event_id'];
    $boardJobs = $db->fetchAll(
        "SELECT j.id,j.notification_id,j.channel FROM notification_delivery_jobs j
         JOIN notifications n ON n.id=j.notification_id WHERE n.event_id=:event",
        [':event' => $boardEventId]
    );
    deliveryActionAssert(count($boardJobs) === count($channelNames), 'командное событие должно попасть во все каналы');
    $boardNotice = (int) $boardJobs[0]['notification_id'];
    $scope = NotificationActionTokenStore::BOARD_ACCEPT;
    $boardTokens = [];
    foreach ($boardJobs as $boardJob) {
        $channel = $boardJob['channel'];
        $sentBoard = $worker->runJob('board-accept-' . $channel, (int) $boardJob['id']);
        $outbound = end($captures[$channel]->received);
        deliveryActionAssert($sentBoard['sent'] === 1 && (int) $outbound['notification_id'] === $boardNotice,
            'командная доставка не завершена: ' . $channel);
        if ($channel === 'webhook') {
            deliveryActionAssert(!array_key_exists('action_url', $outbound) && !array_key_exists('open_url', $outbound),
                'общий Webhook не получает командные ссылки');
            continue;
        }
        $link = (string) ($outbound['action_url'] ?? '');
        $secret = substr($link, strrpos($link, '=') + 1);
        deliveryActionAssert(strlen($secret) === 64
            && $actions->boardVersion($userId, $boardNotice) === 7
            && $tokens->inspect($userId, $secret, $scope, 7) === $boardNotice
            && $tokens->inspect($ownerId, $secret, $scope, 7) === null,
            'командная ссылка привязана к получателю и версии: ' . $channel);
        $boardTokens[$channel] = $secret;
    }
    deliveryActionAssert(count($boardTokens) === count($personalChannels)
        && count(array_unique($boardTokens)) === count($personalChannels),
        'каждый персональный канал получает отдельный командный токен');
    $outbound = end($telegram->received);
    $boardToken = $boardTokens['telegram'];
    deliveryActionAssert($recipientResolver->canDeliver($outbound), 'актуальная командная просрочка доступна');
    $assignmentOnly = array_replace($outbound, ['event_name'=>'tasks.board_assigned',
        'payload_json'=>json_encode(['task_uid'=>$taskUid], JSON_THROW_ON_ERROR)]);
    foreach ([
        "status='completed'",
        "status='cancelled'",
        "due_date='2026-10-22 00:00:00'",
        "due_date=NULL",
    ] as $change) {
        $db->execute('UPDATE task_board_items SET ' . $change . ' WHERE id=:id', [':id'=>$itemId]);
        deliveryActionAssert(!$recipientResolver->canDeliver($outbound)
            && $recipientResolver->canDeliver($assignmentOnly), 'просрочка и назначение должны проверяться отдельно: ' . $change);
        $db->execute("UPDATE task_board_items SET status='pending',due_date='2026-10-20 12:00:00' WHERE id=:id",
            [':id'=>$itemId]);
    }
    deliveryActionAssert($recipientResolver->canDeliver($outbound), 'действующая просрочка снова доступна');
    echo "Командная просрочка: статус и срок проверены, назначение не зависит от срока\n";
    deliveryActionAssert($tokens->inspect($ownerId, $boardToken, $scope, 7) === null
        && !$tokens->consume($userId, $expectedNotice, $boardToken, $scope, 7)
        && !$tokens->consume($userId, $boardNotice, $boardToken, NotificationActionTokenStore::TASK_ACTIONS, 7)
        && !$tokens->consume($userId, $boardNotice, $boardToken, 'complete_task', 7),
        'чужой пользователь, уведомление и личные области не допускаются');
    $deniedPersonal = false;
    try { $actions->currentVersion($userId, $boardNotice); }
    catch (DomainException $error) { $deniedPersonal = $error->getCode() === 422; }
    deliveryActionAssert($deniedPersonal && $actions->boardVersion($userId, $expectedNotice) === null
        && $tokens->issueForTask($userId, $boardNotice, $taskUid) === null
        && $tokens->issueForTask($userId, $expectedNotice, str_repeat('f', 32)) === null,
        'совпадение UID не смешивает личные и командные задачи при выдаче и исполнении');

    $membership = [':board' => $boardId, ':user' => $userId];
    $db->execute("UPDATE task_board_members SET role='viewer' WHERE board_id=:board AND user_id=:user", $membership);
    deliveryActionAssert($tokens->issueForBoardTask($userId, $boardNotice) === null,
        'наблюдателю не выдаётся ссылка принятия');
    $db->execute('DELETE FROM task_board_members WHERE board_id=:board AND user_id=:user', $membership);
    deliveryActionAssert($tokens->issueForBoardTask($userId, $boardNotice) === null,
        'отозванное членство запрещает выдачу ссылки');
    $db->execute("INSERT INTO task_board_members (board_id,user_id,role) VALUES (:board,:user,'member')", $membership);
    $assignment = [':item' => $itemId, ':user' => $userId];
    $db->execute('DELETE FROM task_board_assignees WHERE task_id=:item AND user_id=:user', $assignment);
    $deniedAssigned = false;
    try { $actions->boardVersion($userId, $boardNotice); }
    catch (DomainException $error) { $deniedAssigned = $error->getCode() === 403; }
    deliveryActionAssert($deniedAssigned && $tokens->issueForBoardTask($userId, $boardNotice) === null,
        'отзыв назначения блокирует предпросмотр и выдачу');
    $db->execute('INSERT INTO task_board_assignees (task_id,user_id) VALUES (:item,:user)', $assignment);
    $db->execute('UPDATE task_board_items SET version=8 WHERE id=:id', [':id' => $itemId]);
    foreach ($boardTokens as $channel => $secret) {
        deliveryActionAssert($tokens->inspect($userId, $secret, $scope, 8) === null
            && !$tokens->consume($userId, $boardNotice, $secret, $scope, 8),
            'командная ссылка предыдущей версии отклоняется: ' . $channel);
    }
    $racingToken = $tokens->issueForBoardTask($userId, $boardNotice);
    deliveryActionAssert(is_string($racingToken) && $tokens->consume($userId, $boardNotice, $racingToken, $scope, 8),
        'актуальный токен погашается');
    $db->execute('UPDATE task_board_items SET version=9 WHERE id=:id', [':id' => $itemId]);
    $conflict = $actions->acceptBoardTask($userId, $boardNotice, 8);
    deliveryActionAssert(($conflict['error'] ?? '') === 'version_conflict',
        'гонка после погашения токена не изменяет задачу');
    $acceptToken = $tokens->issueForBoardTask($userId, $boardNotice);
    deliveryActionAssert(is_string($acceptToken) && $tokens->consume($userId, $boardNotice, $acceptToken, $scope, 9),
        'новое разрешение связано с версией 9');
    $accepted = $actions->acceptBoardTask($userId, $boardNotice, 9);
    $boardTask = $db->fetchOne('SELECT status,version,accepted_by_user_id,accepted_at FROM task_board_items WHERE id=:id',
        [':id' => $itemId]);
    deliveryActionAssert(($accepted['success'] ?? false) === true && $boardTask['status'] === 'in_progress'
        && (int) $boardTask['version'] === 10 && (int) $boardTask['accepted_by_user_id'] === $userId
        && $boardTask['accepted_at'] !== null && $tokens->issueForBoardTask($userId, $boardNotice) === null
        && !$tokens->consume($userId, $boardNotice, $acceptToken, $scope, 9),
        'штатная команда приняла задачу один раз; повтор и новые ссылки запрещены');
    deliveryActionAssert($db->fetchValue('SELECT status FROM tasks WHERE uid=:uid', [':uid' => $taskUid]) === 'pending',
        'командное принятие не изменило личную задачу');
    // Просмотр независим от токенов, назначения и версии изменяющей команды.
    $personalToken = $tokens->issueForTask($userId, $expectedNotice, $taskUid);
    $personalVersion = (int) $db->fetchValue('SELECT version FROM tasks WHERE uid=:uid', [':uid' => $taskUid]);
    deliveryActionAssert(is_string($personalToken)
        && $actions->openTarget($userId, $expectedNotice) === ['route' => 'tasks', 'query' => ['task' => $taskUid]]
        && $tokens->inspect($userId, $personalToken, NotificationActionTokenStore::TASK_ACTIONS, $personalVersion) === $expectedNotice,
        'открытие личной задачи не расходует токен');
    deliveryActionAssert($actions->openTarget($userId, $boardNotice)
        === ['route' => 'task_boards', 'query' => ['board' => $boardUid, 'task' => $taskUid]],
        'открытие принятой командной задачи не зависит от токена, совпадение UID безопасно');
    $deniedForeign = false;
    try { $actions->openTarget($ownerId, $boardNotice); }
    catch (DomainException $error) { $deniedForeign = $error->getCode() === 404; }
    deliveryActionAssert($deniedForeign, 'чужое уведомление недоступно даже владельцу доски');
    $db->execute('UPDATE tasks SET archived_at=UTC_TIMESTAMP() WHERE uid=:uid', [':uid' => $taskUid]);
    deliveryActionAssert($actions->openTarget($userId, $expectedNotice)['query']['task'] === $taskUid,
        'собственную архивную задачу можно открыть без изменения');
    $db->execute("UPDATE task_board_members SET role='viewer' WHERE board_id=:board AND user_id=:user", $membership);
    $db->execute('DELETE FROM task_board_assignees WHERE task_id=:item AND user_id=:user', $assignment);
    deliveryActionAssert($actions->openTarget($userId, $boardNotice)['query']['board'] === $boardUid,
        'наблюдатель с правом чтения может открыть доску даже без назначения');
    $boardService = new \App\Services\TaskBoardService($db);
    $otherUid = bin2hex(random_bytes(16));
    $db->execute('INSERT INTO task_board_items (uid,board_id,creator_user_id,title) VALUES (:uid,:board,:owner,:title)',
        [':uid' => $otherUid, ':board' => $boardId, ':owner' => $ownerId, ':title' => 'Другая задача']);
    $focused = $boardService->listTasks($userId, $boardUid, $taskUid);
    deliveryActionAssert(count($focused) === 1 && $focused[0]['uid'] === $taskUid
        && count($boardService->listTasks($userId, $boardUid)) === 2
        && $boardService->listTasks($userId, $boardUid, str_repeat('f', 32)) === [],
        'точный UID не подменяется соседней задачей и не меняет общий список');
    $decorator = new NotificationDeliveryActionLinks($tokens, 'https://notes.example.test/workspace');
    // Повторно декорируем чистое задание, как это делает worker.
    unset($outbound['action_url'], $outbound['open_url']);
    $readOnlyJob = $decorator->decorate($outbound + ['recipient_eligible' => true, 'channel_enabled' => true]);
    deliveryActionAssert(!isset($readOnlyJob['action_url'])
        && ($readOnlyJob['target_path'] ?? '') === '/tasks/notification/' . $boardNotice . '/preview?open=1'
        && ($readOnlyJob['open_url'] ?? '') === 'https://notes.example.test/workspace/tasks/notification/' . $boardNotice . '/preview?open=1',
        'даже без разрешения на изменение персональное уведомление содержит ссылку просмотра с BASE_PATH');
    $db->execute('DELETE FROM task_board_members WHERE board_id=:board AND user_id=:user', $membership);
    $deniedBoard = false;
    try { $actions->openTarget($userId, $boardNotice); }
    catch (DomainException $error) { $deniedBoard = $error->getCode() === 404; }
    deliveryActionAssert($deniedBoard, 'после отзыва членства ссылка просмотра недоступна');
    $db->execute('UPDATE tasks SET is_deleted=1 WHERE uid=:uid', [':uid' => $taskUid]);
    $deniedDeleted = false;
    try { $actions->openTarget($userId, $expectedNotice); }
    catch (DomainException $error) { $deniedDeleted = $error->getCode() === 404; }
    deliveryActionAssert($deniedDeleted, 'удалённая задача не открывается');
    deliveryActionAssert((int) $db->fetchValue('SELECT version FROM task_board_items WHERE id=:id', [':id' => $itemId]) === 10
        && (int) $db->fetchValue('SELECT version FROM tasks WHERE uid=:uid', [':uid' => $taskUid]) === $personalVersion,
        'просмотр не создаёт версионных изменений');
    // Реальные операции назначения: событие и очередь сохраняются в транзакции задачи.
    $db->execute("INSERT INTO task_board_members (board_id,user_id,role) VALUES (:board,:user,'member')", $membership);
    $db->execute("INSERT INTO notification_subscriptions (user_id,category,enabled,telegram_enabled)
        VALUES (:user,'tasks.reminders',1,1)", [':user' => $userId]);
    $assignedUid = $boardService->createTask($ownerId, $boardUid, 'Назначение при создании', '', 'pending', 'medium', null, [$userId]);
    $assignmentKey = 'tasks:board-assigned:' . $assignedUid . ':';
    $countAssigned = static fn (): int => (int) $db->fetchValue(
        "SELECT COUNT(*) FROM notification_events WHERE idempotency_key LIKE :key AND event_name='tasks.board_assigned'",
        [':key' => $assignmentKey . '%']
    );
    deliveryActionAssert($countAssigned() === 1, 'создание с исполнителем публикует одно событие');
    $assignmentJob = $db->fetchOne(
        "SELECT j.id,n.id AS notice_id,n.recipient_user_id FROM notification_delivery_jobs j
         JOIN notifications n ON n.id=j.notification_id
         JOIN notification_events e ON e.id=n.event_id
         WHERE e.idempotency_key=:key AND j.channel='telegram'",
        [':key' => $assignmentKey . '1']
    );
    deliveryActionAssert($assignmentJob !== null && (int) $assignmentJob['recipient_user_id'] === $userId,
        'подписанный исполнитель получает персональное задание доставки');
    $assignedNotice = (int) $assignmentJob['notice_id'];
    $assignmentSent = $worker->runJob('assigned-telegram', (int) $assignmentJob['id']);
    $assignmentOutbound = end($telegram->received);
    $assignmentLink = (string) ($assignmentOutbound['action_url'] ?? '');
    $assignmentToken = substr($assignmentLink, strrpos($assignmentLink, '=') + 1);
    deliveryActionAssert($assignmentSent['sent'] === 1
        && $tokens->inspect($userId, $assignmentToken, NotificationActionTokenStore::BOARD_ACCEPT, 1) === $assignedNotice
        && $actions->openTarget($userId, $assignedNotice)['query']['task'] === $assignedUid,
        'новое событие поддерживает штатные действия принятия и открытия');
    deliveryActionAssert($recipientResolver->canDeliver($assignmentOutbound), 'актуальное назначение допускает отправку');

    $mutation = new \App\Services\Tasks\TaskBoardVersionMutationService($db);
    $command = $mutation->mutate($ownerId, $assignedUid, 1, 'assign-same-' . $suffix, 'board.task.update',
        ['assignee_ids' => [$userId]]);
    deliveryActionAssert($command['version'] === 2 && $countAssigned() === 1,
        'неизменный состав не создаёт повторное уведомление');
    $removed = $mutation->mutate($ownerId, $assignedUid, 2, 'assign-remove-' . $suffix, 'board.task.update',
        ['assignee_ids' => []]);
    deliveryActionAssert($removed['version'] === 3 && $countAssigned() === 1
        && !$recipientResolver->canDeliver($assignmentOutbound),
        'удаление назначения не создаёт событие и блокирует отложенную отправку');
    $assignmentTaskId = (int) $db->fetchValue('SELECT id FROM task_board_items WHERE uid=:uid', [':uid' => $assignedUid]);
    $db->beginTransaction();
    try {
        \App\Services\TaskBoardService::replaceTaskAssigneesById($db, $assignmentTaskId, $assignedUid, $boardUid, 4, [$userId]);
        deliveryActionAssert($db->inTransaction() && $countAssigned() === 2,
            'событие не завершает внешнюю транзакцию');
    } finally {
        $db->endTransaction(false);
    }
    deliveryActionAssert($countAssigned() === 1
        && (int) $db->fetchValue('SELECT COUNT(*) FROM task_board_assignees WHERE task_id=:task', [':task' => $assignmentTaskId]) === 0,
        'откат назначения удаляет событие вместе с очередью');
    $reassigned = $mutation->mutate($ownerId, $assignedUid, 3, 'assign-again-' . $suffix, 'board.task.update',
        ['assignee_ids' => [$userId]]);
    $replay = $mutation->mutate($ownerId, $assignedUid, 3, 'assign-again-' . $suffix, 'board.task.update',
        ['assignee_ids' => [$userId]]);
    deliveryActionAssert($reassigned['version'] === 4 && $replay['replayed'] === true && $countAssigned() === 2,
        'повторное назначение после удаления публикуется ровно один раз');
    $newNotice = (int) $db->fetchValue(
        'SELECT n.id FROM notifications n JOIN notification_events e ON e.id=n.event_id WHERE e.idempotency_key=:key',
        [':key' => $assignmentKey . '4']
    );
    $newToken = $tokens->issueForBoardTask($userId, $newNotice);
    deliveryActionAssert(is_string($newToken) && $tokens->consume($userId, $newNotice, $newToken, NotificationActionTokenStore::BOARD_ACCEPT, 4)
        && $actions->acceptBoardTask($userId, $newNotice, 4)['success'] === true,
        'исполнитель принимает именно вновь назначенную задачу через штатную команду');
    // Запланированное напоминание должно работать даже без утренней сводки
    // и независимо от календарного окна повторов просрочки.
    $scheduledUid = bin2hex(random_bytes(16));
    $scheduledEventPrefix = 'tasks:reminder:' . $scheduledUid . ':';
    $db->execute("INSERT INTO tasks (uid,user_id,title,status,version) VALUES (:uid,:user,'Закрытый текст задачи','pending',1)",
        [':uid' => $scheduledUid, ':user' => $userId]);
    $scheduledTaskId = (int) $db->fetchValue('SELECT id FROM tasks WHERE uid=:uid', [':uid' => $scheduledUid]);
    $localNow = new DateTimeImmutable('2026-10-22 14:15:00', new DateTimeZone(date_default_timezone_get()));
    $due = $localNow->modify('-1 minute')->format('Y-m-d H:i:s');
    $future = $localNow->modify('+1 day')->format('Y-m-d H:i:s');
    $db->execute('INSERT INTO task_reminders (task_id,reminder_time) VALUES (:task,:time)', [':task' => $scheduledTaskId, ':time' => $due]);
    $scheduledId = (int) $db->lastInsertId();
    $db->execute('INSERT INTO task_reminders (task_id,reminder_time) VALUES (:task,:time)', [':task' => $scheduledTaskId, ':time' => $future]);
    $futureId = (int) $db->lastInsertId();
    $countScheduled = static fn (): int => (int) $db->fetchValue(
        'SELECT COUNT(*) FROM notification_events WHERE idempotency_key LIKE :key', [':key' => $scheduledEventPrefix . '%']);
    $scheduledPublisher = new \Modules\Tasks\TaskOverdueReminderPublisher($db, $publisher);
    $db->execute('DELETE FROM user_roles WHERE user_id=:user', [':user' => $userId]);
    $scheduledPublisher->run($localNow, 1);
    deliveryActionAssert($countScheduled() === 0 && (int) $db->fetchValue('SELECT is_sent FROM task_reminders WHERE id=:id', [':id' => $scheduledId]) === 0,
        'без tasks.use напоминание не публикуется и остаётся ожидающим');
    $db->execute("INSERT IGNORE INTO user_roles (user_id,role_id) SELECT :user,id FROM roles WHERE code='user'", [':user' => $userId]);
    // Искусственный сбой публикации не должен погасить расписание.
    $failingStore = new class implements \App\Services\Notifications\NotificationStore {
        public function persist(NotificationEvent $event): array
        {
            throw new RuntimeException('test_scheduled_failure');
        }
    };
    $failedPublisher = new \Modules\Tasks\TaskOverdueReminderPublisher($db, new NotificationService($failingStore));
    $failed = false;
    try { $failedPublisher->run($localNow, 1); }
    catch (RuntimeException $error) { $failed = $error->getMessage() === 'test_scheduled_failure'; }
    deliveryActionAssert($failed && !$db->inTransaction() && $countScheduled() === 0
        && (int) $db->fetchValue('SELECT is_sent FROM task_reminders WHERE id=:id', [':id' => $scheduledId]) === 0,
        'сбой оставляет запланированное напоминание доступным для повтора');
    $scheduledPublisher->run($localNow, 1);
    $scheduledPublisher->run($localNow, 1);
    deliveryActionAssert($countScheduled() === 1 && (int) $db->fetchValue('SELECT is_sent FROM task_reminders WHERE id=:id', [':id' => $scheduledId]) === 1
        && (int) $db->fetchValue('SELECT is_sent FROM task_reminders WHERE id=:id', [':id' => $futureId]) === 0,
        'наступившее напоминание публикуется однократно, будущее не затронуто');
    $scheduledJob = $db->fetchOne(
        "SELECT j.id,n.id AS notice_id,n.recipient_user_id,n.title,n.body,e.payload_json,e.event_name,e.source_name
         FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
         JOIN notification_events e ON e.id=n.event_id
         WHERE e.idempotency_key LIKE :key AND j.channel='telegram'",
        [':key' => $scheduledEventPrefix . '%']);
    deliveryActionAssert($scheduledJob !== null && (int) $scheduledJob['recipient_user_id'] === $userId
        && $scheduledJob['event_name'] === 'tasks.reminder_due'
        && !str_contains($scheduledJob['title'] . $scheduledJob['body'] . $scheduledJob['payload_json'], 'Закрытый текст задачи'),
        'уведомление и внешнее задание принадлежат владельцу, не содержат закрытого текста');
    $scheduledNotice = (int) $scheduledJob['notice_id'];
    deliveryActionAssert($recipientResolver->canDeliver($scheduledJob)
        && $actions->openTarget($userId, $scheduledNotice)['query']['task'] === $scheduledUid,
        'переход и доставка используют существующие объектные права');
    $db->execute('UPDATE task_reminders SET reminder_time=:time WHERE id=:id', [':time' => $future, ':id' => $scheduledId]);
    deliveryActionAssert(!$recipientResolver->canDeliver($scheduledJob), 'изменённое напоминание нельзя доставить по старому событию');
    $db->execute('UPDATE task_reminders SET reminder_time=:time WHERE id=:id', [':time' => $due, ':id' => $scheduledId]);
    $db->execute("UPDATE tasks SET status='completed' WHERE id=:id", [':id' => $scheduledTaskId]);
    $scheduledPublisher->run($localNow->modify('+2 days'), 1);
    deliveryActionAssert(!$recipientResolver->canDeliver($scheduledJob) && $countScheduled() === 1
        && (int) $db->fetchValue('SELECT is_sent FROM task_reminders WHERE id=:id', [':id' => $futureId]) === 0,
        'завершённая задача не порождает и не доставляет напоминания');
    $db->execute("UPDATE tasks SET status='pending' WHERE id=:id", [':id' => $scheduledTaskId]);
    $sentReminder = $worker->runJob('scheduled-reminder', (int) $scheduledJob['id']);
    $reminderOutbound = end($telegram->received);
    $reminderLink = (string) ($reminderOutbound['action_url'] ?? '');
    $reminderToken = substr($reminderLink, strrpos($reminderLink, '=') + 1);
    deliveryActionAssert($sentReminder['sent'] === 1
        && $tokens->inspect($userId, $reminderToken, NotificationActionTokenStore::TASK_ACTIONS, 1) === $scheduledNotice,
        'персональное напоминание поддерживает существующие действия');
    echo "Сквозная MySQL-проверка: назначение и запланированные напоминания, очередь и действия успешно\n";
} finally {
    putenv($previousSmsLimit === false ? 'NOTIFICATION_SMS_DAILY_LIMIT' : 'NOTIFICATION_SMS_DAILY_LIMIT=' . $previousSmsLimit);
    if ($eventId !== null) {
        $db->execute('DELETE FROM notification_events WHERE id = :id', [':id' => $eventId]);
    }
    if ($boardEventId !== null) {
        $db->execute('DELETE FROM notification_events WHERE id = :id', [':id' => $boardEventId]);
    }
    if ($scheduledEventPrefix !== null) {
        $db->execute('DELETE FROM notification_events WHERE idempotency_key LIKE :key', [':key' => $scheduledEventPrefix . '%']);
    }
    if ($assignedUid !== null) {
        $db->execute('DELETE FROM notification_events WHERE idempotency_key LIKE :key',
            [':key' => 'tasks:board-assigned:' . $assignedUid . ':%']);
    }
    if ($ownerId !== null && $ownerId > 0) {
        $db->execute('DELETE FROM mutation_commands WHERE actor_key=:actor', [':actor' => 'user:' . $ownerId]);
        $db->execute('DELETE FROM users WHERE id = :id', [':id' => $ownerId]);
    }
    $db->execute('DELETE FROM mutation_commands WHERE actor_key = :actor', [':actor' => 'user:' . $userId]);
    $db->execute('DELETE FROM users WHERE id = :id', [':id' => $userId]);
    $db->execute("DELETE FROM notification_channel_configs WHERE channel='webhook' AND owner_user_id IS NULL AND label=:label",
        [':label' => $configLabel]);
    \Core\DatabaseManager::resetInstance();
}
