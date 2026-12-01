<?php

declare(strict_types=1);

// Проверка работает только в одноразовой тестовой базе после браузерного сценария.
if (getenv('E2E_ENABLE_MESSENGER') !== '1') {
    throw new RuntimeException('Проверка WebSocket разрешена только в испытательном окружении');
}

require_once dirname(__DIR__, 2) . '/core/Environment.php';
require_once dirname(__DIR__, 2) . '/modules/messenger/handlers/MessengerCrypto.php';

\Core\Environment::load(dirname(__DIR__, 2) . '/.env');
$marker = trim((string) file_get_contents('/tmp/notes-messenger-12-marker'));
if ($marker === '' || !str_starts_with($marker, 'Messenger-12-')) {
    throw new RuntimeException('Нет маркера исходной браузерной проверки');
}

$prefix = (string) (\Core\Environment::get('DBPREFIX') ?: '');
if ($prefix !== '' && preg_match('/^[A-Za-z0-9_]+$/D', $prefix) !== 1) {
    throw new RuntimeException('Недопустимый префикс таблиц');
}
$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        \Core\Environment::get('DBHOST'),
        \Core\Environment::get('DBPORT') ?: '3306',
        \Core\Environment::get('DBNAME')),
    (string) \Core\Environment::get('DBUSER'),
    (string) \Core\Environment::get('DBPASS'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

// Изменение только одноразовых данных существующего стенда GitHub Actions.
$mode = $argv[1] ?? '';
if ($mode !== '') {
    if (getenv('GITHUB_ACTIONS') !== 'true'
        || \Core\Environment::get('DBHOST') !== '127.0.0.1'
        || \Core\Environment::get('DBNAME') !== 'ajax_browser_lifecycle'
        || !in_array($prefix, ['', 'test_'], true)) {
        throw new RuntimeException('Изменение данных разрешено только в одноразовой БД испытания');
    }
    if (in_array($mode, ['--block-target', '--restore-target'], true)) {
        $statement = $pdo->prepare('UPDATE ' . $prefix . 'users SET is_active=:active WHERE uid=:uid AND username=:name');
        $statement->execute([
            ':active' => $mode === '--block-target' ? 0 : 1,
            ':uid' => 'ba5e0000-0000-4000-8000-000000000019',
            ':name' => 'admin-target-user',
        ]);
        if ($statement->rowCount() !== 1) {
            throw new RuntimeException('Не удалось изменить состояние проверочного аккаунта');
        }
        exit(0);
    }
    if (!in_array($mode, ['--attachment-dialog', '--restore-attachment'], true)) {
        throw new RuntimeException('Неизвестный режим испытания');
    }
    $attachment = $pdo->query('SELECT a.id,m.dialog_id FROM ' . $prefix . 'messenger_attachments a '
        . 'JOIN ' . $prefix . 'messages m ON m.id=a.message_id '
        . 'JOIN ' . $prefix . 'users u ON u.id=a.uploader_user_id '
        . "WHERE u.username='admin-lifecycle-user' AND a.is_deleted=0")->fetchAll(PDO::FETCH_ASSOC);
    if (count($attachment) !== 1) {
        throw new RuntimeException('Ожидается одно проверочное вложение');
    }
    $dialogId = (int) $attachment[0]['dialog_id'];
    if ($mode === '--attachment-dialog') {
        $statement = $pdo->prepare('SELECT d.id FROM ' . $prefix . 'dialogs d JOIN ' . $prefix . 'users u ON u.id=d.created_by '
            . "WHERE d.uid=:uid AND d.type='group' AND u.username='admin-lifecycle-user'");
        $statement->execute([':uid' => $argv[2] ?? '']);
        $dialogId = (int) $statement->fetchColumn();
        if ($dialogId <= 0) {
            throw new RuntimeException('Проверочная группа не найдена');
        }
    }
    $statement = $pdo->prepare('UPDATE ' . $prefix . 'messenger_attachments SET dialog_id=:dialog WHERE id=:id');
    $statement->execute([':dialog' => $dialogId, ':id' => (int) $attachment[0]['id']]);
    if ($statement->rowCount() !== 1) {
        throw new RuntimeException('Не удалось изменить связь проверочного вложения');
    }
    exit(0);
}

$websocketMarker = trim((string) file_get_contents('/tmp/notes-messenger-12-websocket-marker'));
if ($marker !== $websocketMarker) {
    throw new RuntimeException('Браузерная проверка WebSocket не завершилась');
}

$rows = $pdo->query(
    'SELECT m.uid,m.message,m.message_type,m.dialog_id,u.username '
    . 'FROM ' . $prefix . 'messages m '
    . 'JOIN ' . $prefix . 'users u ON u.id=m.from_user_id'
)->fetchAll(PDO::FETCH_ASSOC);
if (count($rows) !== 4) {
    throw new RuntimeException('После WebSocket ожидаются ровно 4 сообщения, найдено ' . count($rows));
}

$expected = [
    $marker . '-отправитель' => ['admin-lifecycle-user', 'text'],
    $marker . '-адресат' => ['admin-target-user', 'text'],
    $marker . '-вложение' => ['admin-lifecycle-user', 'file'],
    $marker . '-websocket' => ['admin-lifecycle-user', 'text'],
];
$dialogIds = [];
foreach ($rows as $row) {
    if (!str_starts_with((string) $row['message'], 'v2:')) {
        throw new RuntimeException('Обнаружена незашифрованная запись Messenger');
    }
    $body = \App\Helpers\MessengerCrypto::decrypt((string) $row['message'], (string) $row['uid']);
    $pair = $expected[$body] ?? null;
    if ($pair === null || $pair !== [(string) $row['username'], (string) $row['message_type']]) {
        throw new RuntimeException('Неожиданное сообщение или попытка записи посторонним');
    }
    unset($expected[$body]);
    $dialogIds[] = (int) $row['dialog_id'];
}
if ($expected !== [] || count(array_unique($dialogIds)) !== 1) {
    throw new RuntimeException('Состав сообщений или диалог после WebSocket не совпадает с ожидаемым');
}

fwrite(STDOUT, "[OK] MySQL: живой WebSocket записал сообщение ровно один раз; чужие действия не создали записей; история зашифрована\n");
