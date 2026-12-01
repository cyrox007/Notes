<?php

declare(strict_types=1);

$root = dirname(__DIR__, 2);
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('TEST_DB_PORT') ?: 3306);
$name = getenv('TEST_DB_NAME') ?: 'workspace_test';
$user = getenv('TEST_DB_USER') ?: 'workspace';
$pass = getenv('TEST_DB_PASS') ?: 'workspace';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
if (!str_contains(strtolower($name), 'test')) {
    throw new RuntimeException('Проверка Push разрешена только на отдельной тестовой БД');
}
require_once $root . '/core/PrefixMysqli.php';
$mysqli = new \Core\PrefixMysqli($host, $user, $pass, $name, $port);
$mysqli->set_charset('utf8mb4');

function pushMysqlCheck(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException('MySQL Web Push: ' . $message);
    }
}
function pushMysqlSchema(mysqli $db, string $filename): void
{
    $source = file_get_contents($filename);
    if (!is_string($source)) throw new RuntimeException('Не прочитана схема ' . $filename);
    $source = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $source) ?? '';
    foreach (explode(';', $source) as $part) {
        $statement = trim($part);
        if ($statement !== '') $db->schemaQuery($statement);
    }
}

pushMysqlSchema($mysqli, $root . '/database/core_identity_schema.sql');
pushMysqlSchema($mysqli, $root . '/database/notifications_schema.sql');
pushMysqlSchema($mysqli, $root . '/database/migrations/20261020_notifications_push_subscriptions.sql');

$suffix = bin2hex(random_bytes(6));
$insertUser = $mysqli->prepare(
    "INSERT INTO users(uid,username,email,password_hash,firstname,lastname,role,is_active,account_status)
     VALUES (?,?,?,'test','Push','Испытание',888,1,'active')"
);
$ids = [];
foreach ([1, 2] as $index) {
    $uid = sprintf('eeeeeeee-eeee-4eee-8eee-%012d', random_int(1, 999999999999));
    $username = 'push-test-' . $index . '-' . $suffix;
    $email = $username . '@example.test';
    $insertUser->bind_param('sss', $uid, $username, $email);
    $insertUser->execute();
    $ids[] = (int) $mysqli->insert_id;
}
$insertUser->close();
[$firstUser, $secondUser] = $ids;

putenv('DBDRIVER=mysql');
putenv('DBHOST=' . $host);
putenv('DBPORT=' . $port);
putenv('DBNAME=' . $name);
putenv('DBUSER=' . $user);
putenv('DBPASS=' . $pass);
putenv('NOTES_VAPID_CONTACT=mailto:push@example.test');
require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/notifications/PushSubscriptionService.php';
require_once $root . '/app/services/notifications/WebPushNotificationChannel.php';
require_once $root . '/app/services/notifications/NotificationService.php';
require_once $root . '/app/services/notifications/NotificationEvent.php';
require_once $root . '/app/services/notifications/DatabaseNotificationStore.php';
require_once $root . '/app/services/notifications/NotificationDeliveryWorker.php';
require_once $root . '/app/services/notifications/DatabaseNotificationDeliveryQueue.php';

use App\Services\Notifications\PushSubscriptionService;
use App\Services\Notifications\WebPushCrypto;
use App\Services\Notifications\WebPushHttpTransport;
use App\Services\Notifications\WebPushNotificationChannel;
use App\Services\Notifications\NotificationService;
use App\Services\Notifications\NotificationEvent;
use App\Services\Notifications\DatabaseNotificationStore;
use App\Services\Notifications\DatabaseNotificationDeliveryQueue;
use App\Services\Notifications\NotificationDeliveryWorker;

\Core\DatabaseManager::resetInstance();
$db = \Core\DatabaseManager::getInstance();


$private = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC, 'curve_name'=>'prime256v1']);
pushMysqlCheck($private instanceof OpenSSLAsymmetricKey, 'не создан VAPID-ключ');
openssl_pkey_export($private, $pem);
putenv('NOTES_VAPID_PRIVATE_KEY_BASE64=' . base64_encode($pem));

$browser = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC, 'curve_name'=>'prime256v1']);
pushMysqlCheck($browser instanceof OpenSSLAsymmetricKey, 'не создан браузерный ключ');
$deviceKeys = [
    'p256dh' => WebPushCrypto::base64url(WebPushCrypto::point($browser)),
    'auth' => WebPushCrypto::base64url(random_bytes(16)),
];
$endpoint1 = 'https://push.example.test/notify/' . $suffix . '/1';
$endpoint2 = 'https://push.example.test/notify/' . $suffix . '/2';
$service = new PushSubscriptionService($db);

$first = $service->subscribe($firstUser, ['endpoint'=>$endpoint1,'keys'=>$deviceKeys]);
$repeat = $service->subscribe($firstUser, ['endpoint'=>$endpoint1,'keys'=>$deviceKeys]);
pushMysqlCheck($first['id'] === $repeat['id'] && $repeat['active'] === 1,
    'повтор регистрации должен быть идемпотентным');
pushMysqlCheck($service->ownsHash($firstUser, $first['endpoint_hash']),
    'устройство не закреплено за пользователем');

$blocked = false;
try { $service->subscribe($secondUser, ['endpoint'=>$endpoint1,'keys'=>$deviceKeys]); }
catch (DomainException) { $blocked = true; }
pushMysqlCheck($blocked && !$service->ownsHash($secondUser, $first['endpoint_hash']),
    'чужая учётная запись не должна перехватывать endpoint');

$second = $service->subscribe($firstUser, ['endpoint'=>$endpoint2,'keys'=>$deviceKeys]);
pushMysqlCheck($second['active'] === 2, 'второе устройство не зарегистрировано');
$other = $service->subscribe($secondUser, [
    'endpoint'=>'https://push.example.test/notify/' . $suffix . '/other',
    'keys'=>$deviceKeys,
]);
pushMysqlCheck($other['active'] === 1, 'личные подписки не должны смешиваться');

$configIds = $db->fetchAll(
    "SELECT id FROM notification_channel_configs
     WHERE channel='browser' AND owner_user_id=:uid AND enabled=1 ORDER BY id",
    [':uid'=>$firstUser]
);
pushMysqlCheck(count($configIds) === 2, 'на каждое устройство нужен отдельный адрес доставки');

$db->execute(
    "INSERT INTO notification_subscriptions
     (user_id, category, enabled, in_app_enabled, browser_enabled)
     VALUES (:uid, 'tasks.deadlines', 1, 1, 1)
     ON DUPLICATE KEY UPDATE browser_enabled=1,enabled=1",
    [':uid'=>$firstUser]
);
$notificationService = new NotificationService(new DatabaseNotificationStore($db));
$event = fn (string $id): NotificationEvent => new NotificationEvent(
    name: 'tasks.push_test',
    version: 1,
    idempotencyKey: 'mysql-push:' . $suffix . ':' . $id,
    source: 'tasks',
    category: 'tasks.deadlines',
    importance: 'normal',
    title: 'Не раскрывать название',
    body: 'Не раскрывать содержимое задачи',
    recipientUserIds: [$firstUser],
    targetPath: '/tasks'
);
$publication = $notificationService->publish($event('one'));
$eventId = (int) $publication['event_id'];
$jobs = $db->fetchAll(
    "SELECT j.id,j.channel_config_id,j.notification_id
     FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
     WHERE n.event_id=:id AND j.channel='browser' ORDER BY j.id",
    [':id'=>$eventId]
);
pushMysqlCheck(count($jobs) === 2, 'два устройства должны получить два независимых задания');
pushMysqlCheck($jobs[0]['channel_config_id'] !== $jobs[1]['channel_config_id'],
    'очередь не должна объединять разные устройства');

final class WebPushMysqlHttp implements WebPushHttpTransport
{
    public int $code = 201;
    public ?array $last = null;
    public int $calls = 0;
    public function send(string $endpoint, string $body, array $headers): int
    {
        ++$this->calls;
        $this->last = compact('endpoint','body','headers');
        return $this->code;
    }
}
$http = new WebPushMysqlHttp();
$sender = new WebPushNotificationChannel($service, $http);
// Настоящая очередь и worker; заменён только внешний Push HTTP-сервис.
// Код 201 означает приём шлюзом, а не показ уведомления на устройстве.
$worker = new NotificationDeliveryWorker(new DatabaseNotificationDeliveryQueue($db), [$sender]);
$firstJob = (int) $jobs[0]['id'];
$secondJob = (int) $jobs[1]['id'];
$http->code = 429;
$retry = $worker->runJob('push-test-retry', $firstJob);
pushMysqlCheck($retry === ['claimed'=>1,'sent'=>0,'retry'=>1,'failed'=>0], '429 должен назначить повтор');
$row = $db->fetchOne(
    'SELECT state,last_result_code,attempts,next_attempt_at FROM notification_delivery_jobs WHERE id=:id',
    [':id'=>$firstJob]
);
pushMysqlCheck($row['state'] === 'retry' && $row['last_result_code'] === 'push_http_429'
    && (int) $row['attempts'] === 1 && strtotime($row['next_attempt_at'] . ' UTC') > time(),
    'повтор и задержка не сохранены');
pushMysqlCheck($worker->runJob('push-test-too-early', $firstJob)['claimed'] === 0 && $http->calls === 1,
    'повтор раньше срока недопустим');
pushMysqlCheck($http->last['endpoint'] === $endpoint1, 'задание направлено не тому устройству');
$http->code = 201;
$sent = $worker->runJob('push-test-second', $secondJob);
pushMysqlCheck($sent['sent'] === 1 && $http->last['endpoint'] === $endpoint2,
    'независимое устройство не получило доставку');
$db->execute('UPDATE notification_delivery_jobs SET next_attempt_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE id=:id',
    [':id'=>$firstJob]);
pushMysqlCheck($worker->runJob('push-test-due', $firstJob)['sent'] === 1
    && $http->last['endpoint'] === $endpoint1, 'повтор не завершился отправкой');
pushMysqlCheck($worker->runJob('push-test-duplicate', $firstJob)['claimed'] === 0 && $http->calls === 3,
    'успешная доставка повторно захвачена');
pushMysqlCheck(!str_contains((string) $http->last['body'], 'Не раскрывать')
    && strlen($http->last['body']) > 100
    && str_starts_with($http->last['headers']['Authorization'], 'vapid t='),
    'Web Push должен отправлять только шифротекст и VAPID');

// RFC 8291: независимый HKDF из PHP для фактического сообщения worker.
$cipher = $http->last['body'];
$senderPublic = substr($cipher, 21, 65);
$shared = openssl_pkey_derive(WebPushCrypto::publicFromBytes($senderPublic), $browser);
pushMysqlCheck(is_string($shared) && strlen($shared) === 32, 'ECDH не согласован');
$ikm = hash_hkdf('sha256', $shared, 32, "WebPush: info\0" . WebPushCrypto::point($browser) . $senderPublic,
    WebPushCrypto::decode64($deviceKeys['auth']));
$salt = substr($cipher, 0, 16);
$cek = hash_hkdf('sha256', $ikm, 16, "Content-Encoding: aes128gcm\0", $salt);
$nonce = hash_hkdf('sha256', $ikm, 12, "Content-Encoding: nonce\0", $salt);
$decoded = openssl_decrypt(substr($cipher, 86, -16), 'aes-128-gcm', $cek, OPENSSL_RAW_DATA, $nonce, substr($cipher, -16));
pushMysqlCheck(is_string($decoded) && str_ends_with($decoded, "\x02"), 'сообщение worker не расшифровывается');
$payload = json_decode(substr($decoded, 0, -1), true, 16, JSON_THROW_ON_ERROR);
$expectedPath = '/' . trim((string) (getenv('BASE_PATH') ?: ''), '/');
pushMysqlCheck($payload === ['id'=>(int) $jobs[0]['notification_id'],
    'path'=>($expectedPath === '/' ? '' : $expectedPath) . '/tasks'], 'неверный или избыточный payload');

$attempts = $db->fetchAll('SELECT result_state,result_code,error_summary FROM notification_delivery_attempts
    WHERE job_id=:id ORDER BY attempt_no', [':id'=>$firstJob]);
pushMysqlCheck(array_column($attempts, 'result_state') === ['retry','sent']
    && array_column($attempts, 'result_code') === ['push_http_429','push_accepted'],
    'история не различает отказ и приём шлюзом');
$logged = json_encode($attempts, JSON_THROW_ON_ERROR);
foreach ([$endpoint1,$endpoint2,$deviceKeys['auth'],$deviceKeys['p256dh']] as $secret) {
    pushMysqlCheck(!str_contains($logged, $secret), 'секрет подписки попал в журнал');
}
$denied = $sender->deliver(['recipient_user_id'=>$secondUser,'channel_config_id'=>(int) $jobs[0]['channel_config_id']]);
pushMysqlCheck(!$denied->success && $denied->code === 'push_subscription_revoked' && $http->calls === 3,
    'чужая конфигурация не должна вызывать отправку');

pushMysqlCheck($service->revoke($firstUser, $endpoint1), 'отзыв своего устройства не выполнился');
pushMysqlCheck(!$service->revoke($firstUser, $endpoint1), 'повторный отзыв должен быть безопасен');
pushMysqlCheck(!$service->ownsHash($firstUser, $first['endpoint_hash']),
    'отозванное устройство осталось активным');
pushMysqlCheck($service->ownsHash($firstUser, $second['endpoint_hash']),
    'отзыв одного устройства не должен блокировать другое');
pushMysqlCheck($service->subscriptionForJob($firstUser, (int) $configIds[0]['id']) === null,
    'старое задание нельзя доставить на отозванный endpoint');

// Событие, поставленное в очередь до отзыва, также не должно уйти.
$beforeRevoke = $notificationService->publish($event('queued-before-expiry'));
$beforeJobs = $db->fetchAll('SELECT j.id FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
    WHERE n.event_id=:id AND j.channel=\'browser\'', [':id'=>(int) $beforeRevoke['event_id']]);
pushMysqlCheck(count($beforeJobs) === 1, 'после отзыва осталось не одно устройство');
$next = $notificationService->publish($event('two'));
$activeJobs = (int) $db->fetchValue(
    "SELECT COUNT(*) FROM notification_delivery_jobs j
     JOIN notifications n ON n.id=j.notification_id
     WHERE n.event_id=:id AND j.channel='browser'",
    [':id'=>(int) $next['event_id']]
);
pushMysqlCheck($activeJobs === 1, 'после отзыва новое событие адресуется только живому устройству');

$http->code = 410;
$expired = $worker->runJob('push-test-expired', (int) $beforeJobs[0]['id']);
pushMysqlCheck($expired['failed'] === 1 && !$service->ownsHash($firstUser, $second['endpoint_hash'])
    && $http->calls === 4, '410 должен отозвать неподдерживаемое устройство без повтора');
$expiredRow = $db->fetchOne('SELECT state,last_result_code FROM notification_delivery_jobs WHERE id=:id',
    [':id'=>(int) $beforeJobs[0]['id']]);
pushMysqlCheck($expiredRow['state'] === 'failed' && $expiredRow['last_result_code'] === 'push_expired',
    '410 не сохранён как терминальный отказ');
$pendingId = (int) $db->fetchValue('SELECT j.id FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
    WHERE n.event_id=:id AND j.channel=\'browser\'', [':id'=>(int) $next['event_id']]);
pushMysqlCheck($worker->runJob('push-test-revoked', $pendingId)['failed'] === 1 && $http->calls === 4,
    'ранее поставленное задание отправлено после отзыва');
pushMysqlCheck($service->ownsHash($secondUser, $other['endpoint_hash']), 'отзыв затронул другого пользователя');

// Тестовая база одноразовая: данные остаются для диагностики состояния очереди.
\Core\DatabaseManager::resetInstance();
$mysqli->close();
echo "Web Push: MySQL-очередь и worker, RFC 8291, 429/повтор/201, 410, изоляция и отзыв — OK (тестовый HTTP-сервис)\n";
