<?php

declare(strict_types=1);

// Использует только одноразовую MySQL-базу. Никакие реальные сообщения не отправляются.
$root = dirname(__DIR__, 2);
$host = getenv('TEST_DB_HOST') ?: '127.0.0.1';
$port = (int) (getenv('TEST_DB_PORT') ?: 3306);
$name = getenv('TEST_DB_NAME') ?: 'workspace_test';
$user = getenv('TEST_DB_USER') ?: 'workspace';
$pass = getenv('TEST_DB_PASS') ?: 'workspace';
if (!str_contains(strtolower($name), 'test')) {
    throw new RuntimeException('MySQL-тест Messenger разрешён только на отдельной тестовой БД');
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
require_once $root . '/core/PrefixMysqli.php';
$conn = new \Core\PrefixMysqli($host, $user, $pass, $name, $port);
$conn->set_charset('utf8mb4');

function messengerNoticeCheck(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('Messenger Notifications: ' . $message);
}
function messengerNoticeApply(\Core\PrefixMysqli $conn, string $path): void
{
    $contents = file_get_contents($path);
    if (!is_string($contents)) throw new RuntimeException('Невозможно прочитать тестовую схему');
    $contents = preg_replace('/^[ \t]*--[^\r\n]*(?:\r?\n|$)/m', '', $contents) ?? '';
    foreach (explode(';', $contents) as $part) {
        if (trim($part) !== '') $conn->schemaQuery(trim($part));
    }
}

messengerNoticeApply($conn, $root . '/database/core_identity_schema.sql');
messengerNoticeApply($conn, $root . '/database/access_control_schema.sql');
messengerNoticeApply($conn, $root . '/database/notifications_schema.sql');
messengerNoticeApply($conn, $root . '/database/messenger_module_schema.sql');

$suffix = bin2hex(random_bytes(6));
$insert = $conn->prepare(
    "INSERT INTO users(uid,username,email,password_hash,firstname,lastname,role,is_active,account_status)
     VALUES (?,?,?,'fixture','Тест','Messenger',888,?,'active')"
);
$ids = [];
$userUids = [];
foreach (['sender'=>1, 'recipient'=>1, 'muted'=>1, 'removed'=>1, 'inactive'=>0] as $role=>$active) {
    $uid = sprintf('bbbbbbbb-bbbb-4bbb-8bbb-%012d', random_int(1, 999999999999));
    $username = 'messenger-notice-' . $role . '-' . $suffix;
    $email = $username . '@example.test';
    $insert->bind_param('sssi',$uid,$username,$email,$active);
    $insert->execute();
    $ids[$role] = (int) $conn->insert_id;
    $userUids[$role] = $uid;
}
$insert->close();
$dialogUid = '9aa00000-0000-4000-8000-' . str_pad(substr($suffix, 0, 12), 12, '0');
$messageUid = '9bb00000-0000-4000-8000-' . str_pad(substr($suffix, 0, 12), 12, '0');
$conn->query("INSERT INTO dialogs(uid,type,name,created_by) VALUES ('" . $dialogUid .
    "','group','Тестовая группа'," . $ids['sender'] . ")");
$dialogId = (int) $conn->insert_id;
$stmt = $conn->prepare(
    "INSERT INTO user_to_dialogs(dialog_id,user_id,role,is_deleted,muted_until)
     VALUES (?,?, 'member', ?, ?)"
);
foreach ($ids as $role=>$userId) {
    $deleted = $role === 'removed' ? 1 : 0;
    $mutedUntil = $role === 'muted' ? '2035-10-20 00:00:00' : null;
    $stmt->bind_param('iiis',$dialogId,$userId,$deleted,$mutedUntil);
    $stmt->execute();
}
$stmt->close();

putenv('DBDRIVER=mysql');
putenv('DBHOST=' . $host);
putenv('DBPORT=' . $port);
putenv('DBNAME=' . $name);
putenv('DBUSER=' . $user);
putenv('DBPASS=' . $pass);
require_once $root . '/core/Config.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/modules/messenger/services/MessengerMessageNotificationPublisher.php';
require_once $root . '/app/services/notifications/NotificationDeliveryWorker.php';
require_once $root . '/modules/messenger/services/MessengerDialogStateService.php';

\Core\DatabaseManager::resetInstance();
$db = \Core\DatabaseManager::getInstance();
$publisher = new \App\Services\MessengerMessageNotificationPublisher($db);
foreach ($ids as $userId) {
    $db->execute("INSERT IGNORE INTO user_roles(user_id,role_id) SELECT :user,id FROM roles WHERE code='user'",
        [':user' => $userId]);
}
$db->execute("INSERT INTO notification_channel_configs(channel,owner_user_id,owner_scope,label,enabled,config_json,secret_ref)
    VALUES ('email',NULL,0,:label,1,JSON_OBJECT(),'env:TEST_FAKE_TRANSPORT')", [':label' => 'Messenger ' . $suffix]);
foreach ([$ids['recipient'], $ids['muted']] as $userId) {
    $db->execute("INSERT INTO notification_subscriptions(user_id,category,enabled,in_app_enabled,email_enabled)
        VALUES (:user,'messenger.messages',1,1,1)", [':user' => $userId]);
}
$saveMessage = static function (string $uid) use ($db, $dialogId, $ids): void {
    // Непрозрачное тестовое содержимое: ни публикация, ни проверка доставки не читают его.
    $db->execute("INSERT INTO messages(uid,dialog_id,from_user_id,message) VALUES (:uid,:dialog,:sender,:message)",
        [':uid' => $uid, ':dialog' => $dialogId, ':sender' => $ids['sender'], ':message' => 'Очень секретный текст']);
};
$saveMessage($messageUid);
$first = $publisher->publish($ids['sender'],$dialogId,$dialogUid,$messageUid);
messengerNoticeCheck($first === 1,'уведомить надо только активного незаглушенного получателя');
$events = $db->fetchAll(
    "SELECT id,idempotency_key,category,payload_json FROM notification_events
     WHERE event_name='messenger.message_received'
       AND idempotency_key=:key",
    [':key'=>'message:' . $messageUid . ':batch-0']
);
messengerNoticeCheck(count($events) === 1,'не создано событие Messenger');
$rows = $db->fetchAll(
    "SELECT n.recipient_user_id,n.title,n.body,n.target_path
     FROM notifications n WHERE n.event_id=:event_id",
    [':event_id'=>(int) $events[0]['id']]
);
messengerNoticeCheck(count($rows) === 1 && (int) $rows[0]['recipient_user_id'] === $ids['recipient'],
    'неверно отобраны адресаты');
messengerNoticeCheck(str_contains((string) $rows[0]['target_path'], $dialogUid)
    && str_contains((string) $rows[0]['target_path'], $messageUid),
    'по нажатию нужно открыть соответствующий диалог и сообщение');
$serialized = json_encode($events[0], JSON_THROW_ON_ERROR);
messengerNoticeCheck(!str_contains($serialized, 'Очень секретный текст')
    && !str_contains((string) $rows[0]['body'], 'Очень секретный текст'),
    'во внешней подсистеме запрещено передавать исходный текст');
messengerNoticeCheck($publisher->publish($ids['sender'],$dialogId,$dialogUid,$messageUid) === 1
    && (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id=:id',
       [':id'=>(int) $events[0]['id']]) === 1,
    'идемпотентность события сообщения не выдержана');

$db->execute('UPDATE user_to_dialogs SET muted_until=NULL WHERE dialog_id=:dialog AND user_id=:uid',
    [':dialog'=>$dialogId,':uid'=>$ids['muted']]);
$newUid = '9cc00000-0000-4000-8000-' . str_pad(substr($suffix, 0, 12), 12, '0');
$saveMessage($newUid);
messengerNoticeCheck($publisher->publish($ids['sender'],$dialogId,$dialogUid,$newUid) === 2,
    'после снятия заглушения второй пользователь должен получить уведомление');


$resolver = new \App\Services\Notifications\DatabaseNotificationRecipientResolver($db);
$jobFor = static function (string $message, int $userId) use ($db): array {
    $job = $db->fetchOne(
        "SELECT j.id,n.recipient_user_id,n.title,n.body,e.source_name,e.event_name,e.event_version,e.payload_json
         FROM notification_delivery_jobs j JOIN notifications n ON n.id=j.notification_id
         JOIN notification_events e ON e.id=n.event_id
         WHERE e.idempotency_key=:key AND n.recipient_user_id=:user AND j.channel='email'",
        [':key' => 'message:' . $message . ':batch-0', ':user' => $userId]);
    if ($job === null) throw new RuntimeException('Не создано внешнее задание Messenger');
    return $job;
};
$firstJob = $jobFor($messageUid, $ids['recipient']);
$nextJob = $jobFor($newUid, $ids['recipient']);
$peerJob = $jobFor($newUid, $ids['muted']);
messengerNoticeCheck($resolver->canDeliver($firstJob) && $resolver->canDeliver($nextJob)
    && $resolver->canDeliver($peerJob), 'незаглушённые участники сохраняют доступ к доставке');

$transport = new class implements \App\Services\Notifications\NotificationDeliveryChannel {
    public array $jobs = [];
    public function name(): string { return 'email'; }
    public function deliver(array $job): \App\Services\Notifications\NotificationDeliveryResult {
        $this->jobs[] = $job;
        return \App\Services\Notifications\NotificationDeliveryResult::sent('test_transport');
    }
};
$worker = new \App\Services\Notifications\NotificationDeliveryWorker(
    new \App\Services\Notifications\DatabaseNotificationDeliveryQueue($db),
    [$transport], null, $resolver->canDeliver(...)
);
$dialogState = new \App\Services\MessengerDialogStateService($db);
// Используем штатную операцию смены настройки после постановки задания.
$dialogState->setMuted($userUids['recipient'], $dialogUid, 3600);
messengerNoticeCheck(!$resolver->canDeliver($firstJob) && !$resolver->canDeliver($nextJob)
    && $resolver->canDeliver($peerJob), 'mute должен действовать только на выбранного получателя');
$muted = $worker->runJob('messenger-muted', (int) $firstJob['id']);
messengerNoticeCheck($muted['claimed'] === 1 && $muted['failed'] === 1 && $transport->jobs === [],
    'отложенное задание заглушённого диалога не должно вызывать транспорт');
messengerNoticeCheck($db->fetchValue('SELECT last_result_code FROM notification_delivery_jobs WHERE id=:id',
    [':id' => (int) $firstJob['id']]) === 'recipient_ineligible',
    'отзыв допуска должен фиксироваться существующим кодом результата');
messengerNoticeCheck((int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id=:event',
    [':event' => (int) $events[0]['id']]) === 1, 'история встроенных уведомлений не должна удаляться');
$peer = $worker->runJob('messenger-peer', (int) $peerJob['id']);
messengerNoticeCheck($peer['sent'] === 1 && count($transport->jobs) === 1,
    'другой участник продолжает получать уведомления');

$db->execute('UPDATE user_to_dialogs SET muted_until=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);
messengerNoticeCheck($resolver->canDeliver($nextJob), 'истёкшее заглушение не должно запрещать ещё ожидающее задание');
$db->execute('UPDATE user_to_dialogs SET muted_until=UTC_TIMESTAMP() WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);
messengerNoticeCheck($resolver->canDeliver($nextJob), 'граница срока mute считается истёкшей');
$dialogState->setMuted($userUids['recipient'], $dialogUid, 3600);
$dialogState->setMuted($userUids['recipient'], $dialogUid, null);
messengerNoticeCheck($resolver->canDeliver($nextJob), 'ручное включение уведомлений восстанавливает допуск');
$sent = $worker->runJob('messenger-unmuted', (int) $nextJob['id']);
messengerNoticeCheck($sent['sent'] === 1 && count($transport->jobs) === 2,
    'ещё ожидающее задание доставляется после включения уведомлений');
messengerNoticeCheck($worker->runJob('messenger-no-replay', (int) $firstJob['id'])['claimed'] === 0,
    'уже отклонённое задание не должно оживать после включения уведомлений');
foreach ($transport->jobs as $job) {
    $payload = json_decode((string) $job['payload_json'], true, 16, JSON_THROW_ON_ERROR);
    $keys = array_keys($payload);
    sort($keys);
    messengerNoticeCheck($keys === ['dialog_uid','message_uid']
        && !str_contains($job['title'] . $job['body'] . $job['payload_json'], 'Очень секретный текст'),
        'передача сообщения во внешний канал не должна раскрывать содержимое переписки');
}

$db->execute('UPDATE user_to_dialogs SET is_deleted=1 WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);
messengerNoticeCheck(!$resolver->canDeliver($nextJob), 'исключение из диалога по-прежнему запрещает доставку');
$db->execute('UPDATE user_to_dialogs SET is_deleted=0 WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);
$messageId = (int) $db->fetchValue('SELECT id FROM messages WHERE uid=:uid', [':uid' => $newUid]);
$db->execute('INSERT INTO message_user_deletions(message_id,user_id) VALUES (:message,:user)',
    [':message' => $messageId, ':user' => $ids['recipient']]);
messengerNoticeCheck(!$resolver->canDeliver($nextJob) && $resolver->canDeliver($peerJob), 'личное удаление не влияет на другого участника');
$db->execute('DELETE FROM message_user_deletions WHERE message_id=:message AND user_id=:user',
    [':message' => $messageId, ':user' => $ids['recipient']]);
$db->execute('UPDATE messages SET is_deleted=1 WHERE id=:id', [':id' => $messageId]);
messengerNoticeCheck(!$resolver->canDeliver($nextJob), 'удаление сообщения по-прежнему запрещает доставку');
$db->execute('UPDATE messages SET is_deleted=0 WHERE id=:id', [':id' => $messageId]);
$db->execute('DELETE FROM user_roles WHERE user_id=:user', [':user' => $ids['recipient']]);
messengerNoticeCheck(!$resolver->canDeliver($nextJob), 'отозванное messenger.use по-прежнему запрещает доставку');

$serviceSource = (string) file_get_contents($root . '/modules/messenger/services/MessengerService.php');
messengerNoticeCheck(str_contains($serviceSource,'new MessengerMessageNotificationPublisher($this->db)')
    && str_contains($serviceSource,'$this->db->endTransaction(true);'),
    'событие необходимо публиковать только после записи сообщения');
$ui = (string) file_get_contents($root . '/assets/js/notification-center.js');
messengerNoticeCheck(str_contains($ui,"'messenger.messages': 'Новые сообщения Messenger'"),
    'пользователь должен иметь возможность заранее включить сообщения в каналах доставки');

\Core\DatabaseManager::resetInstance();
$conn->close();
echo "Проверена доставка событий Messenger двум адресатам, права, mute, повтор и приватность\n";
