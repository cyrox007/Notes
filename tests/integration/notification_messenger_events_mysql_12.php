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
messengerNoticeApply($conn, $root . '/database/core_settings_schema.sql');
messengerNoticeApply($conn, $root . '/database/access_control_schema.sql');
messengerNoticeApply($conn, $root . '/database/notifications_schema.sql');
messengerNoticeApply($conn, $root . '/database/messenger_module_schema.sql');
messengerNoticeApply($conn, $root . '/database/module_lifecycle_schema.sql');
messengerNoticeApply($conn, $root . '/database/migrations/20261201_messenger_notification_outbox.sql');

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
require_once $root . '/modules/messenger/services/MessengerService.php';
require_once $root . '/app/services/notifications/NotificationDeliveryRuntime.php';

\Core\DatabaseManager::resetInstance();
$db = \Core\DatabaseManager::getInstance();
// Профиль короткого тика Long Poll на той же одноразовой схеме.
require_once $root . '/modules/messenger/services/MessengerLongPollService.php';
$poll = new \App\Services\MessengerLongPollService($db, static fn (int $id): string => 'stable');
$readRevision = new ReflectionMethod($poll, 'revision');
$readActivity = new ReflectionMethod($poll, 'activityFingerprint');
$checkSignal = static function (int $userId) use ($db, $poll, $readRevision, $readActivity): string {
    $before = $db->getQueryStats()['total_queries'];
    $revision = $readRevision->invoke($poll);
    $activity = $readActivity->invoke($poll, $userId);
    messengerNoticeCheck($db->getQueryStats()['total_queries'] - $before === 2, 'исходный профиль двух чтений');
    $before = $db->getQueryStats()['total_queries'];
    $result = $poll->waitForChange($userId, 'stable', static fn (): bool => true, $revision, $activity);
    messengerNoticeCheck($db->getQueryStats()['total_queries'] - $before === 1
        && $result === ['cursor' => 'stable', 'changed' => false, 'revision' => $revision, 'activity_cursor' => $activity],
        'один SQL должен вернуть те же сигналы');
    return $activity;
};
$emptyActivity = hash('sha256', '[]');
$db->execute("DELETE FROM system_settings WHERE setting_key='messenger_realtime_revision'");
messengerNoticeCheck($checkSignal($ids['recipient']) === $emptyActivity, 'нет ревизии и активности');
$db->execute("INSERT INTO system_settings(setting_key,setting_value) VALUES('messenger_realtime_revision','7')");
try {
    $db->execute("INSERT INTO messenger_activity(dialog_id,user_id,activity,expires_at) VALUES
        (:dialog,:sender,'presence','2099-01-01 00:00:00'),
        (:dialog2,:sender2,'typing','2099-01-01 00:00:01'),
        (:dialog3,:sender3,'recording','2000-01-01 00:00:00')",
        [':dialog' => $dialogId, ':sender' => $ids['sender'], ':dialog2' => $dialogId, ':sender2' => $ids['sender'],
         ':dialog3' => $dialogId, ':sender3' => $ids['sender']]);
    $visible = $checkSignal($ids['recipient']);
    messengerNoticeCheck($visible !== $emptyActivity && $checkSignal($ids['removed']) === $emptyActivity,
        'активность доступна только участнику');
    $db->execute("UPDATE messenger_activity SET expires_at='2099-01-02 00:00:00' WHERE dialog_id=:dialog AND activity='presence'",
        [':dialog' => $dialogId]);
    messengerNoticeCheck($checkSignal($ids['recipient']) === $visible, 'heartbeat не меняет курсор присутствия');
    $db->execute("UPDATE messenger_activity SET expires_at='2000-01-01 00:00:00' WHERE dialog_id=:dialog", [':dialog' => $dialogId]);
    messengerNoticeCheck($checkSignal($ids['recipient']) === $emptyActivity, 'истечение активности');
} finally {
    $db->execute('DELETE FROM messenger_activity WHERE dialog_id=:dialog', [':dialog' => $dialogId]);
    $db->execute("DELETE FROM system_settings WHERE setting_key='messenger_realtime_revision'");
}
echo "Long Poll: короткий тик 2 → 1 SQL, курсоры, heartbeat, истечение и членство сохранены\n";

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
$saveMessage = static function (string $uid, bool $commit = true) use ($db, $dialogId, $ids, $publisher): int {
    $db->beginTransaction();
    try {
        $db->execute("INSERT INTO messages(uid,dialog_id,from_user_id,message) VALUES (:uid,:dialog,:sender,:message)",
            [':uid' => $uid, ':dialog' => $dialogId, ':sender' => $ids['sender'], ':message' => 'Очень секретный текст']);
        $messageId = (int) $db->lastInsertId();
        $publisher->enqueue($messageId);
        $db->endTransaction($commit);
        return $messageId;
    } catch (Throwable $error) {
        $db->endTransaction(false);
        throw $error;
    }
};
$pendingCount = static fn (int $id): int => (int) $db->fetchValue(
    'SELECT COUNT(*) FROM messenger_notification_outbox WHERE message_id=:message', [':message' => $id]);
$firstId = $saveMessage($messageUid);
messengerNoticeCheck($pendingCount($firstId) === 1, 'в транзакции должен сохраняться снимок только допустимых адресатов');
$first = $publisher->drain(20, $firstId);
messengerNoticeCheck($first['published'] === 1 && $pendingCount($firstId) === 0,
    'публикация должна погасить исходящее событие');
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
messengerNoticeCheck($publisher->drain(20, $firstId)['published'] === 0
    && (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id=:id',
       [':id'=>(int) $events[0]['id']]) === 1,
    'идемпотентность события сообщения не выдержана');

$db->execute('UPDATE user_to_dialogs SET muted_until=NULL WHERE dialog_id=:dialog AND user_id=:uid',
    [':dialog'=>$dialogId,':uid'=>$ids['muted']]);
$newUid = '9cc00000-0000-4000-8000-' . str_pad(substr($suffix, 0, 12), 12, '0');
$newId = $saveMessage($newUid);
messengerNoticeCheck($pendingCount($newId) === 2 && $publisher->drain(20, $newId)['published'] === 2,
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
$originalTimezone = date_default_timezone_get();
$originalDatabaseTimezone = (string) $db->fetchValue('SELECT @@session.time_zone');
$db->execute("SET SESSION time_zone = '+02:00'");
try {
    date_default_timezone_set('America/New_York');
    $mute = $dialogState->setMuted($userUids['recipient'], $dialogUid, 3600);
    $duration = (int) $db->fetchValue(
        'SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),muted_until) FROM user_to_dialogs
          WHERE dialog_id=:dialog AND user_id=:user',
        [':dialog' => $dialogId, ':user' => $ids['recipient']]);
    messengerNoticeCheck($duration >= 3595 && $duration <= 3600 && $mute['muted'] === true,
        'час отключения обязан сохраняться как UTC при локальном времени PHP и MySQL');

    date_default_timezone_set('Asia/Kolkata');
    $dialogs = new \App\Services\MessengerService($db);
    messengerNoticeCheck(($dialogState->listStates($userUids['recipient'], true)[0]['muted'] ?? null) === true
        && ($dialogs->listDialogs($userUids['recipient'], dialogUid: $dialogUid)[0]['muted'] ?? null) === true,
        'фильтр отключённых и список диалогов показывают один и тот же действующий срок');
    $duringMute = $saveMessage('9ee00000-0000-4000-8000-' . $suffix);
    messengerNoticeCheck($pendingCount($duringMute) === 1,
        'очередь новых уведомлений не включает отключившего уведомления участника');
    $db->execute('DELETE FROM messenger_notification_outbox WHERE message_id=:id', [':id' => $duringMute]);
    $db->execute('DELETE FROM messages WHERE id=:id', [':id' => $duringMute]);

    messengerNoticeCheck($dialogState->toggleMuted($userUids['recipient'], $dialogUid)['muted'] === false
        && $dialogState->listStates($userUids['recipient'], true) === [],
        'переключатель видит действующий срок и включает уведомления');
    $dialogState->setMuted($userUids['recipient'], $dialogUid, 3600);
} finally {
    date_default_timezone_set($originalTimezone);
    $db->execute('SET SESSION time_zone = :tz', [':tz' => $originalDatabaseTimezone]);
}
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
messengerNoticeCheck($resolver->canDeliver($nextJob)
    && $dialogState->listStates($userUids['recipient'], true) === []
    && ($dialogs->listDialogs($userUids['recipient'], dialogUid: $dialogUid)[0]['muted'] ?? null) === false,
    'граница срока mute считается истёкшей в доставке и состояниях диалога');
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

// Сбой между записью и публикацией: новое сообщение уже сохранено, адресаты неизменны.
$db->execute("INSERT IGNORE INTO user_roles(user_id,role_id) SELECT :user,id FROM roles WHERE code='user'",
    [':user' => $ids['recipient']]);
$db->execute('UPDATE user_to_dialogs SET muted_until=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['muted']]);
$rolledUid = '9dd00000-0000-4000-8000-' . $suffix;
$rolledId = $saveMessage($rolledUid, false);
messengerNoticeCheck($pendingCount($rolledId) === 0
    && $db->fetchValue('SELECT id FROM messages WHERE uid=:uid', [':uid' => $rolledUid]) === null,
    'откат сообщения должен откатить исходящее событие');
$recoveryUid = '9ee00000-0000-4000-8000-' . $suffix;
$recoveryId = $saveMessage($recoveryUid);
messengerNoticeCheck($pendingCount($recoveryId) === 1, 'исходящее событие должно пережить COMMIT без публикации');
$db->execute('UPDATE user_to_dialogs SET is_deleted=0 WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['removed']]);
$db->execute('UPDATE user_to_dialogs SET muted_until=NULL WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['muted']]);
$realStore = new \App\Services\Notifications\DatabaseNotificationStore($db);
$failingStore = new class($realStore) implements \App\Services\Notifications\NotificationStore {
    public function __construct(private \App\Services\Notifications\DatabaseNotificationStore $store) {}
    public function persist(\App\Services\Notifications\NotificationEvent $event): array
    {
        $this->store->persist($event);
        throw new RuntimeException('Имитация остановки до подтверждения публикации');
    }
};
$failingPublisher = new \App\Services\MessengerMessageNotificationPublisher(
    $db, new \App\Services\Notifications\NotificationService($failingStore)
);
$failure = $failingPublisher->drain(20, $recoveryId);
$recoveryKey = 'message:' . $recoveryUid . ':batch-0';
messengerNoticeCheck($failure['failed'] === 1 && $pendingCount($recoveryId) === 1
    && !$db->inTransaction()
    && $db->fetchValue('SELECT id FROM notification_events WHERE idempotency_key=:key', [':key' => $recoveryKey]) === null
    && (int) $db->fetchValue('SELECT attempts FROM messenger_notification_outbox WHERE message_id=:id',
        [':id' => $recoveryId]) === 1,
    'частичная публикация откатывается, событие остаётся с задержкой повтора');
messengerNoticeCheck($failingPublisher->drain(20, $recoveryId)['failed'] === 0,
    'до наступления срока повтор не выполняется');
$db->execute("INSERT INTO module_lifecycle(module_id,installed_version,manifest_hash,configured_state,effective_state)
    VALUES('messenger','test',:hash,'enabled','enabled')
    ON DUPLICATE KEY UPDATE configured_state='enabled',effective_state='enabled'", [':hash' => str_repeat('0',64)]);
$db->execute('UPDATE messenger_notification_outbox SET next_attempt_at=UTC_TIMESTAMP() WHERE message_id=:id',
    [':id' => $recoveryId]);
$runtime = new \App\Services\Notifications\NotificationDeliveryRuntime($db, $worker);
$recovered = $runtime->run('messenger-recovery', 20);
messengerNoticeCheck($recovered['sent'] === 1 && $pendingCount($recoveryId) === 0,
    'штатный проход должен восстановить публикацию и доставку без нового сообщения');
$recoveryEvent = (int) $db->fetchValue('SELECT id FROM notification_events WHERE idempotency_key=:key',
    [':key' => $recoveryKey]);
$recoveryRecipients = $db->fetchAll('SELECT recipient_user_id FROM notifications WHERE event_id=:event',
    [':event' => $recoveryEvent]);
messengerNoticeCheck(count($recoveryRecipients) === 1
    && (int) $recoveryRecipients[0]['recipient_user_id'] === $ids['recipient'],
    'новый участник и ранее заглушивший диалог не должны получать старое событие');
$recoveryJob = $jobFor($recoveryUid, $ids['recipient']);
// Повтор того же сохранённого конверта после сбоя подтверждения.
$db->execute('INSERT INTO messenger_notification_outbox(message_id,recipient_user_id,occurred_at,next_attempt_at)
    VALUES(:message,:user,UTC_TIMESTAMP(),UTC_TIMESTAMP())', [':message' => $recoveryId, ':user' => $ids['recipient']]);
$runtime->run('messenger-replay', 20);
messengerNoticeCheck($pendingCount($recoveryId) === 0
    && $jobFor($recoveryUid, $ids['recipient'])['id'] === $recoveryJob['id']
    && (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id=:event', [':event' => $recoveryEvent]) === 1
    && $runtime->run('messenger-empty', 20)['sent'] === 0,
    'повтор не создаёт новое уведомление и не возобновляет доставленное задание');

$db->execute('UPDATE user_to_dialogs SET is_deleted=1 WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['removed']]);
$db->execute('UPDATE user_to_dialogs SET muted_until=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['muted']]);
$discardUid = '9ff00000-0000-4000-8000-' . $suffix;
$discardId = $saveMessage($discardUid);
$db->execute('UPDATE user_to_dialogs SET muted_until=UTC_TIMESTAMP()+INTERVAL 1 DAY WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);
messengerNoticeCheck($publisher->drain(20, $discardId)['discarded'] === 1
    && $pendingCount($discardId) === 0
    && $db->fetchValue('SELECT id FROM notification_events WHERE idempotency_key=:key',
        [':key' => 'message:' . $discardUid . ':batch-0']) === null,
    'отключение уведомлений после COMMIT отзывает исходящее событие до публикации');
$db->execute('UPDATE user_to_dialogs SET muted_until=NULL WHERE dialog_id=:dialog AND user_id=:user',
    [':dialog' => $dialogId, ':user' => $ids['recipient']]);

// Проверка штатного сохранения, а не только тестового INSERT.
putenv('MSG_SECRET_KEY=' . bin2hex(random_bytes(32)));
require_once $root . '/core/Uuid.php';
require_once $root . '/modules/messenger/handlers/MessengerCrypto.php';
$service = new \App\Services\MessengerService($db);
$actualMessage = $service->sendMessage($userUids['sender'], $dialogUid, 'Штатная проверка исходящего события');
messengerNoticeCheck(($actualMessage['message'] ?? null) === 'Штатная проверка исходящего события'
    && $pendingCount((int) $actualMessage['id']) === 0,
    'штатная отправка сохраняет сообщение и выполняет быстрый проход');
$actualJob = $jobFor((string) $actualMessage['uid'], $ids['recipient']);
messengerNoticeCheck($resolver->canDeliver($actualJob)
    && !str_contains($actualJob['title'] . $actualJob['body'] . $actualJob['payload_json'], 'Штатная проверка исходящего события'),
    'штатный путь создаёт нейтральное задание доставки');

// Штатная пересылка публикует событие только для адресатов нового диалога.
require_once $root . '/modules/messenger/services/MessengerMediaService.php';
require_once $root . '/modules/messenger/services/MessengerSavedService.php';
require_once $root . '/modules/messenger/services/MessengerForwardService.php';
$targetUid = \Core\Uuid::v4();
$db->execute(
    "INSERT INTO dialogs(uid,type,name,created_by) VALUES (:uid,'group','Целевой диалог',:creator)",
    [':uid'=>$targetUid, ':creator'=>$ids['recipient']]
);
$targetId = (int) $db->lastInsertId();
foreach ([$ids['recipient'], $ids['muted']] as $participant) {
    $db->execute("INSERT INTO user_to_dialogs(dialog_id,user_id,role) VALUES (:dialog,:user,'member')",
        [':dialog'=>$targetId, ':user'=>$participant]);
}
$forwarder = new \App\Services\MessengerForwardService($db);
$forwarded = $forwarder->forward($userUids['recipient'], (string) $actualMessage['uid'], $targetUid);
$forwardedUid = (string) $forwarded['uid'];
$forwardKey = 'message:' . $forwardedUid . ':batch-0';
$forwardEvent = $db->fetchOne('SELECT id,payload_json FROM notification_events WHERE idempotency_key=:key', [':key'=>$forwardKey]);
messengerNoticeCheck(($forwarded['message'] ?? null) === 'Штатная проверка исходящего события'
    && $forwardEvent !== null && $pendingCount((int) $forwarded['id']) === 0,
    'пересылка должна сохранить сообщение и опубликовать исходящее событие');
$forwardRecipients = $db->fetchAll('SELECT recipient_user_id FROM notifications WHERE event_id=:event',
    [':event'=>(int) $forwardEvent['id']]);
$forwardPayload = json_decode((string) $forwardEvent['payload_json'], true, 16, JSON_THROW_ON_ERROR);
messengerNoticeCheck(count($forwardRecipients) === 1 && (int) $forwardRecipients[0]['recipient_user_id'] === $ids['muted']
    && count($forwardPayload) === 2 && ($forwardPayload['dialog_uid'] ?? null) === $targetUid
    && ($forwardPayload['message_uid'] ?? null) === $forwardedUid,
    'только получатель нового диалога, без метаданных исходного сообщения');
$forwardJob = $jobFor($forwardedUid, $ids['muted']);
$forwardSent = $worker->runJob('messenger-forward', (int) $forwardJob['id']);
$forwardDelivery = $transport->jobs[array_key_last($transport->jobs)] ?? [];
messengerNoticeCheck($forwardSent['sent'] === 1
    && ($forwardDelivery['target_path'] ?? '') === '/messenger?dialog=' . $targetUid . '&message=' . $forwardedUid
    && !str_contains($forwardDelivery['title'] . $forwardDelivery['body'] . $forwardDelivery['payload_json'],
        'Штатная проверка исходящего события')
    && $worker->runJob('messenger-forward-replay', (int) $forwardJob['id'])['claimed'] === 0,
    'имитатор получает нейтральное задание один раз и ссылку только на пересылку');
$saved = $forwarder->save($userUids['recipient'], (string) $actualMessage['uid']);
messengerNoticeCheck($pendingCount((int) $saved['id']) === 0
    && $db->fetchValue('SELECT id FROM notification_events WHERE idempotency_key=:key',
        [':key'=>'message:' . $saved['uid'] . ':batch-0']) === null,
    'сохранение в личный диалог не создаёт уведомление самому себе');

// Тестируем штатную отправку подготовленного файла и повтор записи.
require_once $root . '/core/PrivateStoragePath.php';
$fixtureRoot = sys_get_temp_dir() . '/notes-media-notice-' . $suffix;
mkdir($fixtureRoot . '/messenger', 0700, true);
putenv('PRIVATE_STORAGE_PATH=' . $fixtureRoot);
$media = new \App\Services\MessengerMediaService($db);
try {
    foreach (['file', 'voice', 'video'] as $kind) {
        $attachmentUid = \Core\Uuid::v4();
        $name = 'private-fixture-' . $kind . '.webm';
        $path = $fixtureRoot . '/messenger/' . $name;
        $mime = $kind === 'voice' ? 'audio/webm' : 'video/webm';
        file_put_contents($path, 'private-media-bytes');
        $db->execute(
            "INSERT INTO messenger_attachments(uid,dialog_id,uploader_user_id,original_name,stored_path,
                mime_type,extension,media_kind,size) VALUES (:uid,:dialog,:user,:name,:path,:mime,'webm',:kind,19)",
            [':uid'=>$attachmentUid, ':dialog'=>$targetId, ':user'=>$ids['recipient'],
             ':name'=>$name, ':path'=>$path, ':mime'=>$mime, ':kind'=>$kind]
        );
        $caption = 'Приватная подпись к вложению';
        if ($kind === 'file') {
            $before = (int) $db->fetchValue('SELECT COUNT(*) FROM messages WHERE dialog_id=:dialog',
                [':dialog' => $targetId]);
            // The first attachment update fails after the message INSERT in a real disposable transaction.
            $retryConnection = new class($host, $port, (string) getenv("DBNAME"), $user, $pass) extends PDO {
                private \Core\DatabasePrefix $prefix;
                public int $attachmentWrites = 0;

                public function __construct(string $host, int $port, string $db, string $user, string $pass)
                {
                    $this->prefix = new \Core\DatabasePrefix();
                    parent::__construct("mysql:host=$host;port=$port;dbname=$db;charset=utf8mb4", $user, $pass,
                        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                }

                public function prepare(string $query, array $options = []): PDOStatement|false
                {
                    if (str_starts_with($query, 'UPDATE messenger_attachments') && ++$this->attachmentWrites === 1) {
                        $error = new PDOException('Тестовый сбой записи вложения', 40001);
                        $error->errorInfo = ['40001', 1213, 'Тестовый сбой записи вложения'];
                        throw $error;
                    }
                    return parent::prepare($this->prefix->sql($query), $options);
                }
            };
            $retryDb = \Core\DatabaseManager::forConnection($retryConnection);
            $message = (new \App\Services\MessengerMediaService($retryDb))
                ->send($userUids['recipient'], $attachmentUid, $caption);
            messengerNoticeCheck($retryConnection->attachmentWrites === 2 && !$retryDb->inTransaction()
                && (int) $db->fetchValue('SELECT COUNT(*) FROM messages WHERE dialog_id=:dialog',
                    [':dialog' => $targetId]) === $before + 1
                && (int) $db->fetchValue('SELECT message_id FROM messenger_attachments WHERE uid=:uid',
                    [':uid' => $attachmentUid]) === (int) $message['id'],
                'после полного отката повтор обязан сохранить только одно сообщение и одну привязку');
        } else {
            $sent = $media->sendRecorded($ids['recipient'], $attachmentUid);
            messengerNoticeCheck(!$sent['already_sent'] && $media->sendRecorded($ids['recipient'], $attachmentUid)['already_sent'],
                'для записи повтор подтверждает прежнюю отправку');
            $message = $sent['message'];
        }
        $mediaUid = (string) $message['uid'];
        $mediaEvent = $db->fetchOne('SELECT id,payload_json FROM notification_events WHERE idempotency_key=:key',
            [':key'=>'message:' . $mediaUid . ':batch-0']);
        messengerNoticeCheck($mediaEvent !== null && $pendingCount((int) $message['id']) === 0,
            'отправленное вложение должно опубликовать уведомление');
        $mediaPayload = json_decode((string) $mediaEvent['payload_json'], true, 16, JSON_THROW_ON_ERROR);
        $mediaJob = $jobFor($mediaUid, $ids['muted']);
        $mediaSent = $worker->runJob('messenger-attachment', (int) $mediaJob['id']);
        $mediaDelivery = $transport->jobs[array_key_last($transport->jobs)] ?? [];
        $serializedMedia = $mediaDelivery['title'] . $mediaDelivery['body'] . $mediaDelivery['payload_json'];
        messengerNoticeCheck($mediaSent['sent'] === 1
            && $mediaPayload === ['dialog_uid'=>$targetUid, 'message_uid'=>$mediaUid]
            && !str_contains($serializedMedia, $caption) && !str_contains($serializedMedia, $name)
            && !str_contains($serializedMedia, $attachmentUid)
            && (int) $db->fetchValue('SELECT COUNT(*) FROM notifications WHERE event_id=:event',
                [':event'=>(int) $mediaEvent['id']]) === 1,
            'единственное нейтральное уведомление не раскрывает подпись, имя файла или адрес вложения');
    }
} finally {
    foreach (glob($fixtureRoot . '/messenger/*') ?: [] as $fixture) {
        unlink($fixture);
    }
    rmdir($fixtureRoot . '/messenger');
    rmdir($fixtureRoot);
    putenv('PRIVATE_STORAGE_PATH');
}

$serviceSource = (string) file_get_contents($root . '/modules/messenger/services/MessengerService.php');
$sendStart = strpos($serviceSource, 'public function sendMessage(');
$sendEnd = strpos($serviceSource, 'public function editMessage(', $sendStart);
$sendSource = substr($serviceSource, $sendStart, $sendEnd - $sendStart);
$enqueueAt = strpos($sendSource, '$publisher->enqueue($messageId);');
$commitAt = strpos($sendSource, '$this->db->endTransaction(true);');
$drainAt = strpos($sendSource, '$publisher->drain(20, $messageId);');
messengerNoticeCheck($enqueueAt !== false && $commitAt !== false && $drainAt !== false
    && $enqueueAt < $commitAt && $commitAt < $drainAt,
    'сохранение исходящего события должно предшествовать COMMIT, публикация выполняется после него');
$ui = (string) file_get_contents($root . '/assets/js/notification-center.js');
messengerNoticeCheck(str_contains($ui,"'messenger.messages': 'Новые сообщения Messenger'"),
    'пользователь должен иметь возможность заранее включить сообщения в каналах доставки');

\Core\DatabaseManager::resetInstance();
$conn->close();
echo "Проверена доставка событий Messenger двум адресатам, права, mute, повтор и приватность\n";
