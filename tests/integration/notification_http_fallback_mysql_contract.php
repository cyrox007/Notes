<?php

declare(strict_types=1);

use App\Services\Notifications\NotificationDeliveryRuntime;
use Core\DatabaseManager;
use Core\PrefixMysqli;
use App\Services\Notifications\DatabaseNotificationDeliveryQueue;
use App\Services\Notifications\NotificationDeliveryWorker;
use App\Services\Notifications\NotificationDeliveryChannel;
use App\Services\Notifications\NotificationDeliveryResult;

$root = dirname(__DIR__, 2);

function smsQuotaTestWorker(DatabaseManager $db): NotificationDeliveryWorker
{
    return new NotificationDeliveryWorker(new DatabaseNotificationDeliveryQueue($db), [
        new class implements NotificationDeliveryChannel {
            public function name(): string { return 'sms'; }
            public function deliver(array $job): NotificationDeliveryResult
            {
                usleep(150000);
                return NotificationDeliveryResult::sent('sms_test_accepted');
            }
        },
    ]);
}

if (($argv[1] ?? '') === 'sms-quota-worker') {
    $childDatabase = (string) getenv('DBNAME');
    if (!str_contains(strtolower($childDatabase), 'test') || $childDatabase !== getenv('TEST_DB_NAME')) {
        throw new RuntimeException('Дочерний worker разрешён только в указанной тестовой БД');
    }
    require_once $root . '/core/Config.php';
    require_once $root . '/app/services/notifications/NotificationDeliveryRuntime.php';
    echo json_encode(smsQuotaTestWorker(DatabaseManager::getInstance())->runJob(
        'sms-quota-' . getmypid(), (int) $argv[2]
    ), JSON_THROW_ON_ERROR);
    exit(0);
}
$dbHost = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$dbPort = (int) (getenv('TEST_DB_PORT') ?: 3306);
$dbName = getenv('TEST_DB_NAME') ?: 'workspace_test';
$dbUser = getenv('TEST_DB_USER') ?: 'workspace';
$dbPass = getenv('TEST_DB_PASS') ?: 'workspace';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (!str_contains(strtolower($dbName), 'test')) {
    throw new RuntimeException('Испытание разрешено только в тестовой БД');
}
require_once $root . '/core/PrefixMysqli.php';
$mysqli = new PrefixMysqli($dbHost, $dbUser, $dbPass, $dbName, $dbPort);
$mysqli->set_charset('utf8mb4');

function notificationHttpMysqlAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function notificationHttpMysqlApplySql(PrefixMysqli $db, string $path): void
{
    $sql = file_get_contents($path);
    if (!is_string($sql)) {
        throw new RuntimeException('Не удалось прочитать SQL: ' . $path);
    }

    $statements = preg_split('/;\s*(?:\R|$)/', $sql) ?: [];
    foreach ($statements as $index => $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }
        try {
            $db->schemaQuery($statement);
        } catch (mysqli_sql_exception $e) {
            throw new RuntimeException(
                'Ошибка SQL #' . ($index + 1) . ' в ' . basename($path) . ': ' . $e->getMessage(),
                0,
                $e
            );
        }
    }
}

notificationHttpMysqlApplySql($mysqli, $root . '/database/core_identity_schema.sql');
notificationHttpMysqlApplySql($mysqli, $root . '/database/migrations/20261010_notifications_foundation.sql');
notificationHttpMysqlApplySql($mysqli, $root . '/database/migrations/20261012_notifications_http_fallback.sql');
notificationHttpMysqlApplySql($mysqli, $root . '/database/migrations/20261201_notification_sms_quota.sql');
notificationHttpMysqlApplySql($mysqli, $root . '/database/migrations/20261201_notification_sms_quota.sql');

$mysqli->query('SET FOREIGN_KEY_CHECKS=0');
foreach ([
    'notification_delivery_attempts',
    'notification_delivery_jobs',
    'notifications',
    'notification_events',
    'notification_channel_configs',
    'notification_runtime_state',
    'notification_sms_quota',
] as $table) {
    $mysqli->query('TRUNCATE TABLE `' . $table . '`');
}
$mysqli->query('SET FOREIGN_KEY_CHECKS=1');

$username = 'notification-http-fallback-user';
$email = 'notification-http-fallback@example.test';
$uid = '50000000-0000-4000-8000-000000000001';
$stmt = $mysqli->prepare(
    "INSERT INTO users (uid, username, email, password_hash, firstname, lastname, role, is_active, account_status)\n"
    . "VALUES (?, ?, ?, 'hash', 'HTTP', 'Fallback', 888, 1, 'active')\n"
    . "ON DUPLICATE KEY UPDATE email = VALUES(email), is_active = 1, account_status = 'active'"
);
$stmt->bind_param('sss', $uid, $username, $email);
$stmt->execute();
$stmt->close();

$stmt = $mysqli->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
$stmt->bind_param('s', $username);
$stmt->execute();
$userId = (int) $stmt->get_result()->fetch_assoc()['id'];
$stmt->close();
notificationHttpMysqlAssert($userId > 0, 'Не удалось подготовить пользователя HTTP fallback');

$mysqli->query(
    "INSERT INTO notification_channel_configs (channel, owner_user_id, owner_scope, label, enabled, config_json, secret_ref)\n"
    . "VALUES ('unknown_test', NULL, 0, 'HTTP fallback test', 1, JSON_OBJECT(), NULL)"
);
$configId = (int) $mysqli->insert_id;

for ($index = 1; $index <= 5; $index++) {
    $key = 'http-fallback-' . $index;
    $title = 'HTTP fallback #' . $index;
    $stmt = $mysqli->prepare(
        "INSERT INTO notification_events (event_name, event_version, idempotency_key, source_name, category, importance, occurred_at, payload_json, created_at)\n"
        . "VALUES ('system.http_fallback_test', 1, ?, 'system', 'system.health', 'normal', UTC_TIMESTAMP(), JSON_OBJECT(), UTC_TIMESTAMP())"
    );
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $eventId = (int) $mysqli->insert_id;
    $stmt->close();

    $stmt = $mysqli->prepare(
        "INSERT INTO notifications (event_id, recipient_user_id, title, body, target_path, created_at)\n"
        . "VALUES (?, ?, ?, 'Проверка ограниченного резервного прохода', '/system', UTC_TIMESTAMP())"
    );
    $stmt->bind_param('iis', $eventId, $userId, $title);
    $stmt->execute();
    $notificationId = (int) $mysqli->insert_id;
    $stmt->close();

    $recipientRef = 'user:' . $userId;
    $stmt = $mysqli->prepare(
        "INSERT INTO notification_delivery_jobs\n"
        . "(notification_id, channel_config_id, channel, recipient_ref, state, attempts, max_attempts, next_attempt_at, created_at, updated_at)\n"
        . "VALUES (?, ?, 'unknown_test', ?, 'pending', 0, 5, '2000-01-01 00:00:00', UTC_TIMESTAMP(), UTC_TIMESTAMP())"
    );
    $stmt->bind_param('iis', $notificationId, $configId, $recipientRef);
    $stmt->execute();
    $stmt->close();
}

putenv('DBDRIVER=mysql');
putenv('DBHOST=' . $dbHost);
putenv('DBPORT=' . $dbPort);
putenv('DBNAME=' . $dbName);
putenv('TEST_DB_NAME=' . $dbName);
putenv('DBUSER=' . $dbUser);
putenv('DBPASS=' . $dbPass);
putenv('SITEURL=https://workspace.example.test');

require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/notifications/NotificationDeliveryRuntime.php';

DatabaseManager::resetInstance();
$runtime = new NotificationDeliveryRuntime(DatabaseManager::getInstance());
$utc = new DateTimeZone('UTC');
$start = new DateTimeImmutable('2030-01-01 12:00:00', $utc);

$first = $runtime->runHttpFallback($start);
notificationHttpMysqlAssert($first['claimed'] === 3, 'Первый HTTP-проход должен захватывать не более трёх заданий');
notificationHttpMysqlAssert($first['retry'] === 3, 'Неизвестный внешний канал должен безопасно перейти в retry');
notificationHttpMysqlAssert(!$first['locked'] && !$first['throttled'], 'Первый HTTP-проход не должен быть заблокирован');

$second = $runtime->runHttpFallback($start->modify('+30 seconds'));
notificationHttpMysqlAssert($second['throttled'], 'Повторный HTTP-проход раньше минуты должен быть подавлен');
notificationHttpMysqlAssert($second['claimed'] === 0, 'Throttle не должен захватывать задания');

$lockRow = $mysqli->query("SELECT GET_LOCK('workspace.notifications.delivery.http_fallback', 0) AS acquired")->fetch_assoc();
notificationHttpMysqlAssert((int) ($lockRow['acquired'] ?? 0) === 1, 'Не удалось занять тестовую advisory-блокировку');
$locked = $runtime->runHttpFallback($start->modify('+61 seconds'));
notificationHttpMysqlAssert($locked['locked'], 'Параллельный HTTP-проход должен завершаться без ожидания');
notificationHttpMysqlAssert($locked['claimed'] === 0, 'Занятая блокировка не должна захватывать задания');
$mysqli->query("SELECT RELEASE_LOCK('workspace.notifications.delivery.http_fallback')");

$last = $runtime->runHttpFallback($start->modify('+62 seconds'));
notificationHttpMysqlAssert($last['claimed'] === 2, 'Следующий разрешённый HTTP-проход должен забрать оставшиеся задания');
notificationHttpMysqlAssert($last['retry'] === 2, 'Оставшиеся задания должны перейти в контролируемый retry');

$jobState = $mysqli->query(
    "SELECT COUNT(*) AS total, SUM(state = 'retry') AS retried, SUM(attempts = 1) AS attempted_once FROM notification_delivery_jobs"
)->fetch_assoc();
notificationHttpMysqlAssert((int) $jobState['total'] === 5, 'Тест должен сохранить пять заданий');
notificationHttpMysqlAssert((int) $jobState['retried'] === 5, 'Все пять заданий должны быть обработаны ровно двумя проходами');
notificationHttpMysqlAssert((int) $jobState['attempted_once'] === 5, 'Fallback не должен дублировать попытки');

$attempts = (int) $mysqli->query('SELECT COUNT(*) AS total FROM notification_delivery_attempts')->fetch_assoc()['total'];
notificationHttpMysqlAssert($attempts === 5, 'Для пяти заданий должно быть ровно пять записей попыток');

$state = $mysqli->query(
    "SELECT last_http_run_at FROM notification_runtime_state WHERE state_key = 'delivery_http_fallback' LIMIT 1"
)->fetch_assoc();
notificationHttpMysqlAssert(
    ($state['last_http_run_at'] ?? null) === '2030-01-01 12:01:02',
    'Runtime должен сохранять время последнего разрешённого HTTP-прохода'
);

// Квота проверяется на двух независимых PHP-процессах, без сетевых/COM-отправок.
$db = DatabaseManager::getInstance();
$db->execute("INSERT INTO notification_channel_configs
    (channel,owner_user_id,owner_scope,label,enabled,config_json)
    VALUES ('sms',:user,:scope,'SMS quota test',1,JSON_OBJECT())",
    [':user' => $userId, ':scope' => $userId]);
$smsConfig = (int) $db->lastInsertId();
$db->execute("INSERT INTO notification_subscriptions(user_id,category,enabled,sms_enabled)
    VALUES(:user,'system.health',1,1) ON DUPLICATE KEY UPDATE enabled=1,sms_enabled=1",
    [':user' => $userId]);
$smsIds = [];
foreach ($db->fetchAll('SELECT id FROM notifications ORDER BY id') as $notice) {
    $db->execute("INSERT INTO notification_delivery_jobs
        (notification_id,channel_config_id,channel,recipient_ref,state,attempts,max_attempts,next_attempt_at,created_at,updated_at)
        VALUES (:notice,:config,'sms',:recipient,'pending',0,1,'2000-01-01 00:00:00',UTC_TIMESTAMP(),UTC_TIMESTAMP())",
        [':notice' => (int) $notice['id'], ':config' => $smsConfig, ':recipient' => 'user:' . $userId]);
    $smsIds[] = (int) $db->lastInsertId();
}
putenv('NOTIFICATION_SMS_DAILY_LIMIT=1');
$children = [];
foreach (array_slice($smsIds, 0, 2) as $smsId) {
    $process = proc_open([PHP_BINARY, __FILE__, 'sms-quota-worker', (string) $smsId],
        [0 => ['pipe','r'], 1 => ['pipe','w'], 2 => ['pipe','w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Не удалось запустить независимый worker');
    }
    fclose($pipes[0]);
    $children[] = [$process, $pipes[1], $pipes[2]];
}
$sent = 0;
$deferred = 0;
foreach ($children as [$process, $stdout, $stderr]) {
    $result = stream_get_contents($stdout);
    $error = stream_get_contents($stderr);
    fclose($stdout);
    fclose($stderr);
    notificationHttpMysqlAssert(proc_close($process) === 0, 'Ошибка дочернего worker: ' . $error);
    $stats = json_decode($result, true, 16, JSON_THROW_ON_ERROR);
    $sent += $stats['sent'];
    $deferred += $stats['retry'];
}
notificationHttpMysqlAssert($sent === 1 && $deferred === 1,
    'Два независимых worker не должны превысить квоту 1');
notificationHttpMysqlAssert((int) $db->fetchValue('SELECT attempts FROM notification_sms_quota WHERE id=1') === 1,
    'В общей квоте должна быть ровно одна зарезервированная попытка');
$waiting = $db->fetchOne("SELECT id,attempts,next_attempt_at,last_result_code
    FROM notification_delivery_jobs WHERE channel='sms' AND state='retry'");
notificationHttpMysqlAssert($waiting !== null && (int) $waiting['attempts'] === 0
    && $waiting['last_result_code'] === 'sms_quota_exhausted'
    && $waiting['next_attempt_at'] === $db->fetchValue("SELECT CONCAT(DATE_ADD(UTC_DATE(),INTERVAL 1 DAY),' 00:00:00')"),
    'Отложенная SMS ждёт следующие сутки и не расходует даже единственную попытку');
$waitingId = (int) $waiting['id'];
$worker = smsQuotaTestWorker($db);
notificationHttpMysqlAssert($worker->runJob('quota-too-early', $waitingId)['claimed'] === 0,
    'Повтор до восстановления квоты не допускается');
$db->execute('UPDATE notification_sms_quota SET quota_day=DATE_SUB(UTC_DATE(), INTERVAL 1 DAY) WHERE id=1');
$db->execute("UPDATE notification_delivery_jobs SET next_attempt_at='2000-01-01 00:00:00' WHERE id=:id",
    [':id' => $waitingId]);
notificationHttpMysqlAssert($worker->runJob('quota-next-day', $waitingId)['sent'] === 1
    && (int) $db->fetchValue('SELECT attempts FROM notification_sms_quota WHERE id=1') === 1,
    'Новые сутки восстанавливают квоту, отложенная SMS отправляется');
notificationHttpMysqlAssert((int) $db->fetchValue("SELECT COUNT(*) FROM notification_delivery_attempts a
    JOIN notification_delivery_jobs j ON j.id=a.job_id WHERE j.channel='sms'") === 2,
    'Отсрочка квоты не создаёт фиктивную попытку доставки');

putenv('NOTIFICATION_SMS_DAILY_LIMIT=0');
notificationHttpMysqlAssert($worker->runJob('quota-paused', $smsIds[2])['retry'] === 1
    && (int) $db->fetchValue('SELECT attempts FROM notification_delivery_jobs WHERE id=:id', [':id' => $smsIds[2]]) === 0,
    'Нулевая квота приостанавливает доставку без расходования попыток');
putenv('NOTIFICATION_SMS_DAILY_LIMIT=invalid');
notificationHttpMysqlAssert($worker->runJob('quota-invalid', $smsIds[3])['failed'] === 1
    && $db->fetchValue('SELECT last_result_code FROM notification_delivery_jobs WHERE id=:id', [':id' => $smsIds[3]]) === 'sms_quota_unavailable',
    'Ошибочная конфигурация закрывает доступ к шлюзу');
putenv('NOTIFICATION_SMS_DAILY_LIMIT=2');
$failureWorker = new NotificationDeliveryWorker(new DatabaseNotificationDeliveryQueue($db), [
    new class implements NotificationDeliveryChannel {
        public function name(): string { return 'sms'; }
        public function deliver(array $job): NotificationDeliveryResult
        {
            return NotificationDeliveryResult::failed('sms_test_uncertain', 'Имитированный неопределённый итог', false);
        }
    },
]);
notificationHttpMysqlAssert($failureWorker->runJob('quota-uncertain', $smsIds[4])['failed'] === 1
    && (int) $db->fetchValue('SELECT attempts FROM notification_sms_quota WHERE id=1') === 2,
    'Неопределённый результат не возвращает резерв квоты');
putenv('NOTIFICATION_SMS_DAILY_LIMIT');
notificationHttpMysqlAssert(DatabaseNotificationDeliveryQueue::smsDailyLimit() === 100,
    'Старые установки получают безопасный конечный лимит по умолчанию');

// Проверка актуальности подписки после постановки задания, до обращения к каналу.
$db->execute("INSERT INTO notification_channel_configs(channel,owner_user_id,owner_scope,label,enabled,config_json)
    VALUES('email',NULL,0,'Subscription test',1,JSON_OBJECT())");
$emailConfig = (int) $db->lastInsertId();
$db->execute("INSERT INTO notification_channel_configs(channel,owner_user_id,owner_scope,label,enabled,config_json)
    VALUES('browser',:user,:scope,'Device subscription test',1,JSON_OBJECT())",
    [':user' => $userId, ':scope' => $userId]);
$browserConfig = (int) $db->lastInsertId();
$makeNotice = static function (string $category, string $key) use ($db, $userId): int {
    $db->execute("INSERT INTO notification_events(event_name,event_version,idempotency_key,source_name,category,importance,occurred_at,payload_json)
        VALUES('system.subscription_test',1,:key,'system',:category,'normal',UTC_TIMESTAMP(),JSON_OBJECT())",
        [':key' => $key, ':category' => $category]);
    $eventId = (int) $db->lastInsertId();
    $db->execute("INSERT INTO notifications(event_id,recipient_user_id,title,body) VALUES(:event,:user,'Тест','Тест')",
        [':event' => $eventId, ':user' => $userId]);
    return (int) $db->lastInsertId();
};
$makeJob = static function (int $notice, int $config, string $channel) use ($db, $userId): int {
    $db->execute("INSERT INTO notification_delivery_jobs
        (notification_id,channel_config_id,channel,recipient_ref,state,next_attempt_at)
        VALUES(:notice,:config,:channel,:recipient,'pending','2000-01-01 00:00:00')",
        [':notice' => $notice, ':config' => $config, ':channel' => $channel, ':recipient' => 'user:' . $userId]);
    return (int) $db->lastInsertId();
};
$subscribe = static function (string $category) use ($db, $userId): void {
    $db->execute("INSERT INTO notification_subscriptions(user_id,category,enabled,email_enabled,browser_enabled,sms_enabled)
        VALUES(:user,:category,1,1,1,1)
        ON DUPLICATE KEY UPDATE enabled=1,email_enabled=1,browser_enabled=1,sms_enabled=1",
        [':user' => $userId, ':category' => $category]);
};
$channel = static fn (string $name) => new class($name) implements NotificationDeliveryChannel {
    public int $calls = 0;
    public function __construct(private string $channel) {}
    public function name(): string { return $this->channel; }
    public function deliver(array $job): NotificationDeliveryResult
    {
        ++$this->calls;
        return NotificationDeliveryResult::sent('test_transport');
    }
};
$mail = $channel('email');
$browser = $channel('browser');
$sms = $channel('sms');
$subscriptionWorker = new NotificationDeliveryWorker(new DatabaseNotificationDeliveryQueue($db), [$mail,$browser,$sms]);
$subscribe('system.subscription_test');
$notice = $makeNotice('system.subscription_test', 'subscription-channel-off');
$emailJob = $makeJob($notice, $emailConfig, 'email');
$browserJob = $makeJob($notice, $browserConfig, 'browser');
$smsJob = $makeJob($notice, $smsConfig, 'sms');
$db->execute("UPDATE notification_subscriptions SET email_enabled=0,sms_enabled=0
    WHERE user_id=:user AND category='system.subscription_test'", [':user' => $userId]);
$quotaBefore = (int) $db->fetchValue('SELECT attempts FROM notification_sms_quota WHERE id=1');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-mail-off',$emailJob)['failed'] === 1
    && $mail->calls === 0, 'Отключённый канал не вызывает транспорт');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-sms-off',$smsJob)['failed'] === 1
    && $sms->calls === 0 && (int) $db->fetchValue('SELECT attempts FROM notification_sms_quota WHERE id=1') === $quotaBefore,
    'Отозванная SMS не расходует квоту');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-browser-on',$browserJob)['sent'] === 1
    && $browser->calls === 1, 'Другой канал той же категории продолжает работать');
notificationHttpMysqlAssert($db->fetchValue('SELECT last_result_code FROM notification_delivery_jobs WHERE id=:id',
    [':id'=>$emailJob]) === 'subscription_revoked', 'Причина отзыва сохраняется в очереди');
notificationHttpMysqlAssert((int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE id=:id',
    [':id'=>$notice]) === 1, 'Встроенное уведомление сохраняется');

$subscribe('system.subscription_test');
$categoryJob = $makeJob($makeNotice('system.subscription_test','subscription-category-off'),$emailConfig,'email');
$db->execute("UPDATE notification_subscriptions SET enabled=0 WHERE user_id=:user AND category='system.subscription_test'",
    [':user'=>$userId]);
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-category-off',$categoryJob)['failed'] === 1
    && $mail->calls === 0, 'Отключение всей категории прекращает доставку');
$subscribe('system.subscription_test');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-no-replay',$categoryJob)['claimed'] === 0
    && $mail->calls === 0, 'Отклонённое задание не оживает при повторном включении');

$subscribe('diagnostics.email');
$diagnosticJob = $makeJob($makeNotice('diagnostics.email','subscription-diagnostic'),$emailConfig,'email');
$db->execute("DELETE FROM notification_subscriptions WHERE user_id=:user AND category='system.subscription_test'",
    [':user'=>$userId]);
$missingJob = $makeJob($makeNotice('system.subscription_test','subscription-missing'),$emailConfig,'email');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-missing',$missingJob)['failed'] === 1
    && $mail->calls === 0, 'Отсутствующая подписка запрещает доставку');
notificationHttpMysqlAssert($subscriptionWorker->runJob('subscription-diagnostic',$diagnosticJob)['sent'] === 1
    && $mail->calls === 1, 'Отдельная подписка диагностической отправки действует независимо');

// Проверяем смену настроек после захвата: callback имитирует изменение непосредственно перед проверкой подписки.
$subscribe('system.subscription_test');
$lateJob = $makeJob($makeNotice('system.subscription_test','subscription-after-claim'),$emailConfig,'email');
$lateWorker = new NotificationDeliveryWorker(new DatabaseNotificationDeliveryQueue($db),[$mail],null,
    static function (array $job) use ($db,$userId): bool {
        $db->execute("UPDATE notification_subscriptions SET enabled=0 WHERE user_id=:user AND category=:category",
            [':user'=>$userId, ':category'=>$job['category']]);
        return true;
    });
notificationHttpMysqlAssert($lateWorker->runJob('subscription-after-claim',$lateJob)['failed'] === 1
    && $mail->calls === 1, 'Проверка должна видеть отзыв после захвата задания');

DatabaseManager::resetInstance();
$mysqli->close();
fwrite(STDOUT, "[OK] MySQL HTTP fallback, квота SMS и актуальность подписок\n");
