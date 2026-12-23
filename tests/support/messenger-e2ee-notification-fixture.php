<?php

declare(strict_types=1);

// Только одноразовая БД установленного браузерного профиля CI.
// Реальные Push-сервисы, подписанные сообщения и производственные ключи не используются.
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true'
    || getenv('DBHOST') !== '127.0.0.1' || getenv('DBNAME') !== 'ajax_browser_lifecycle'
    || getenv('DBPREFIX') !== '' || getenv('E2E_REALTIME_COHOST') !== '1') {
    throw new RuntimeException('Фикстура E2EE разрешена только в одноразовой БД CI');
}
$root = dirname(__DIR__, 2);
putenv('DBDRIVER=mysql');
// Тот же одноразовый .env, который использовал установленный HTTP-сервис CI.
require_once $root . '/core/Environment.php';
\Core\Environment::load($root . '/.env');
require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/notifications/PushSubscriptionService.php';

use App\Services\Notifications\PushSubscriptionService;
use App\Services\Notifications\WebPushCrypto;

$db = Core\DatabaseManager::getInstance();
$users = $db->fetchAll("SELECT id,uid,username FROM users
    WHERE username IN ('admin-lifecycle-user','admin-target-user') AND is_active=1 ORDER BY id");
if (count($users) !== 2) throw new RuntimeException('Нет двух синтетических пользователей CI');

$phase = $argv[1] ?? '';
if ($phase === 'prepare') {
    $subscription = new PushSubscriptionService($db);
    foreach ($users as $user) {
        $uid = (int) $user['id'];
        $browser = openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_EC,'curve_name'=>'prime256v1']);
        if (!$browser instanceof OpenSSLAsymmetricKey) throw new RuntimeException('Не создан временный ключ фикстуры');
        // Зарезервированный домен .test, только локальная регистрация через штатный service.
        // Внешний worker и сеть доставки не запускаются.
        $registered = $subscription->subscribe($uid, [
            'endpoint'=>'https://push.example.test/notes-ci/' . bin2hex(random_bytes(12)),
            'keys'=>[
                'p256dh'=>WebPushCrypto::base64url(WebPushCrypto::point($browser)),
                'auth'=>WebPushCrypto::base64url(random_bytes(16)),
            ],
        ]);
        if ($registered['active'] !== 1) throw new RuntimeException('Не зарегистрирована синтетическая подписка');
        $db->execute("INSERT INTO notification_subscriptions
            (user_id,category,enabled,in_app_enabled,browser_enabled)
            VALUES (:uid,'messenger.messages',1,1,1)
            ON DUPLICATE KEY UPDATE browser_enabled=1,enabled=1,in_app_enabled=1", [':uid'=>$uid]);
    }
} elseif (!in_array($phase, ['verify','positive'], true)) {
    throw new RuntimeException('Неизвестный этап фикстуры');
}
$snapshot = [
    'activePush'=>(int) $db->fetchValue('SELECT COUNT(*) FROM notification_push_subscriptions WHERE revoked_at IS NULL'),
    'browserPreferences'=>(int) $db->fetchValue("SELECT COUNT(*) FROM notification_subscriptions
        WHERE category='messenger.messages' AND enabled=1 AND browser_enabled=1"),
    'browserChannels'=>(int) $db->fetchValue("SELECT COUNT(*) FROM notification_channel_configs WHERE channel='browser' AND enabled=1"),
    'ordinaryMessages'=>(int) $db->fetchValue('SELECT COUNT(*) FROM messages'),
    'ordinaryOutbox'=>(int) $db->fetchValue('SELECT COUNT(*) FROM messenger_notification_outbox'),
    'messengerNotificationEvents'=>(int) $db->fetchValue("SELECT COUNT(*) FROM notification_events WHERE category='messenger.messages'"),
    'browserDeliveryJobs'=>(int) $db->fetchValue("SELECT COUNT(*) FROM notification_delivery_jobs WHERE channel='browser'"),
    'messengerDeliveryJobs'=>(int) $db->fetchValue("SELECT COUNT(*) FROM notification_delivery_jobs j
        JOIN notifications n ON n.id=j.notification_id JOIN notification_events e ON e.id=n.event_id
        WHERE e.category='messenger.messages'"),
];
echo 'С10 PUSH QUEUE ' . $phase . ' ' . json_encode($snapshot, JSON_THROW_ON_ERROR) . PHP_EOL;
if ($snapshot !== [
    'activePush'=>2,'browserPreferences'=>2,'browserChannels'=>2,
    'ordinaryMessages'=>0,'ordinaryOutbox'=>0,'messengerNotificationEvents'=>0,'browserDeliveryJobs'=>0,'messengerDeliveryJobs'=>0,
]) {
    throw new RuntimeException('Изменился ожидаемый контракт отдельного защищённого потока; нужна сверка результата');
}

if ($phase === 'positive') {
    // Только после проверки нулевой защищённой очереди: обычная отправка
    // через настоящий сервис, а не искусственная запись в notification_jobs.
    require_once $root . '/core/Uuid.php';
    require_once $root . '/modules/messenger/handlers/MessengerCrypto.php';
    require_once $root . '/modules/messenger/services/MessengerService.php';
    $byName = array_column($users, null, 'username');
    $sender = $byName['admin-lifecycle-user'];
    $recipient = $byName['admin-target-user'];
    $service = new \App\Services\MessengerService($db);
    $dialog = $service->createDialog((string)$sender['uid'], 'group', [(string)$recipient['uid']], 'Обычная группа CI');
    $ordinaryText = 'Синтетическое обычное сообщение CI';
    $message = $service->sendMessage((string)$sender['uid'], (string)$dialog['uid'], $ordinaryText);
    if (($message['message'] ?? null) !== $ordinaryText) {
        throw new RuntimeException('Штатный сервис не подтвердил обычную отправку');
    }
    $events = $db->fetchAll("SELECT id,payload_json FROM notification_events
        WHERE event_name='messenger.message_received' AND idempotency_key=:key",
        [':key'=>'message:' . $message['uid'] . ':batch-0']);
    if (count($events) !== 1) throw new RuntimeException('Нет ровно одного события обычного сообщения');
    $created = $db->fetchAll("SELECT n.recipient_user_id,n.title,n.body,j.channel
        FROM notifications n JOIN notification_delivery_jobs j ON j.notification_id=n.id
        WHERE n.event_id=:event AND j.channel='browser'", [':event'=>(int)$events[0]['id']]);
    if (count($created) !== 1 || (int)$created[0]['recipient_user_id'] !== (int)$recipient['id']
        || str_contains(json_encode([$events,$created], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE), $ordinaryText)
        || (int)$db->fetchValue('SELECT COUNT(*) FROM messenger_notification_outbox WHERE message_id=:id',
            [':id'=>(int)$message['id']]) !== 0) {
        throw new RuntimeException('Не подтверждён нейтральный обычный browser job для адресата');
    }
    echo "С10 PUSH QUEUE positive: ordinaryMessage=1 event=1 browserJob=1 recipient=1 outbox=0\n";
}
