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
require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/app/services/notifications/PushSubscriptionService.php';

use App\Services\Notifications\PushSubscriptionService;
use App\Services\Notifications\WebPushCrypto;

$db = Core\DatabaseManager::getInstance();
$users = $db->fetchAll("SELECT id,username FROM users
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
} elseif ($phase !== 'verify') {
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
