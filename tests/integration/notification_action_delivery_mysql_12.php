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
deliveryActionSchema($mysql, $root . '/database/migrations/20261017_mutation_commands.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261020_notifications_max_channel.sql');
deliveryActionSchema($mysql, $root . '/database/migrations/20261021_notification_action_tokens.sql');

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
require_once $root . '/core/MutationCommandStore.php';
require_once $root . '/app/services/PermissionService.php';
require_once $root . '/modules/tasks/services/TaskVersionMutationService.php';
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
    foreach (['telegram', 'max'] as $channel) {
        $db->execute(
            'INSERT INTO notification_channel_configs
             (channel, owner_user_id, owner_scope, label, enabled, config_json)
             VALUES (:channel, :user, :scope, :label, 1, :config)',
            [
                ':channel' => $channel, ':user' => $userId, ':scope' => $userId,
                ':label' => 'smoke-' . $suffix,
                ':config' => json_encode(['recipient' => 'test'], JSON_THROW_ON_ERROR),
            ]
        );
    }
    $db->execute(
        'INSERT INTO notification_subscriptions
         (user_id, category, enabled, telegram_enabled, max_enabled)
         VALUES (:user, :category, 1, 1, 1)',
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
    deliveryActionAssert(count($rows) === 2, 'для двух персональных каналов нужны два задания');

    $telegram = new DeliveryActionCaptureChannel('telegram');
    $max = new DeliveryActionCaptureChannel('max');
    $telegram->failOnce = true;
    $tokens = new NotificationActionTokenStore($db);
    $worker = new NotificationDeliveryWorker(
        new DatabaseNotificationDeliveryQueue($db),
        [$telegram, $max],
        new NotificationDeliveryActionLinks($tokens, 'https://notes.example.test')
    );

    $ids = [];
    foreach ($rows as $row) {
        $ids[$row['channel']] = (int) $row['id'];
        deliveryActionAssert((int) $row['notification_id'] > 0, 'пустой идентификатор уведомления');
    }

    $first = $worker->runJob('smoke-telegram', $ids['telegram']);
    deliveryActionAssert($first['retry'] === 1, 'первый временный отказ должен дать повтор');
    $sent = $worker->runJob('smoke-max', $ids['max']);
    deliveryActionAssert($sent['sent'] === 1, 'независимый канал должен отправиться');

    // Отдельно проверяем, что очередь захватывает и возвращает notification_id,
    // а адаптер получает именно URL подтверждения для того же уведомления.
    $db->execute(
        "UPDATE notification_delivery_jobs SET next_attempt_at = UTC_TIMESTAMP() - INTERVAL 1 SECOND
         WHERE id = :id",
        [':id' => $ids['telegram']]
    );
    $retry = $worker->runJob('smoke-telegram-retry', $ids['telegram']);
    deliveryActionAssert($retry['sent'] === 1, 'повторная отправка должна завершиться');

    $firstJob = $telegram->received[0] ?? [];
    $retryJob = $telegram->received[1] ?? [];
    $maxJob = $max->received[0] ?? [];
    $expectedNotice = (int) $rows[0]['notification_id'];
    $urls = [];
    foreach ([$firstJob, $retryJob, $maxJob] as $job) {
        deliveryActionAssert((int) ($job['notification_id'] ?? 0) === $expectedNotice,
            'канал получил неверный идентификатор уведомления');
        $url = (string) ($job['action_url'] ?? '');
        deliveryActionAssert(str_starts_with(
            $url, 'https://notes.example.test/tasks/notification/' . $expectedNotice . '/preview#token='
        ), 'адаптер не получил рабочую ссылку');
        $secret = substr($url, strrpos($url, '=') + 1);
        deliveryActionAssert($tokens->inspect($userId, $secret, NotificationActionTokenStore::TASK_ACTIONS, 7) === $expectedNotice,
            'выданная ссылка не открывается для получателя');
        $urls[] = $secret;
    }
    deliveryActionAssert(count(array_unique($urls)) === 3, 'повтор и два канала должны иметь независимые ссылки');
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
    deliveryActionAssert($tokens->inspect($userId, $urls[1], NotificationActionTokenStore::TASK_ACTIONS, 8) === null
        && !$tokens->consume($userId, $expectedNotice, $urls[1], NotificationActionTokenStore::TASK_ACTIONS, 8)
        && !$tokens->consume($userId, $expectedNotice, $urls[2], NotificationActionTokenStore::TASK_ACTIONS, 8),
        'ссылки двух каналов должны устареть после изменения задачи');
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
         WHERE a.job_id IN (:a, :b)',
        [':a' => $ids['telegram'], ':b' => $ids['max']]
    );
    deliveryActionAssert(count($attempts) === 3, 'нужна история всех трёх попыток');
    foreach ($attempts as $attempt) {
        $logged = json_encode($attempt, JSON_THROW_ON_ERROR);
        foreach ($urls as $secret) {
            deliveryActionAssert(!str_contains($logged, $secret), 'секрет попал в журнал доставки');
        }
    }
    echo "Сквозная MySQL-проверка: очередь, повтор, два канала, ссылка и токен успешно\n";
} finally {
    if ($eventId !== null) {
        $db->execute('DELETE FROM notification_events WHERE id = :id', [':id' => $eventId]);
    }
    $db->execute('DELETE FROM mutation_commands WHERE actor_key = :actor', [':actor' => 'user:' . $userId]);
    $db->execute('DELETE FROM users WHERE id = :id', [':id' => $userId]);
    \Core\DatabaseManager::resetInstance();
}
