<?php

declare(strict_types=1);

// Только одноразовый стенд, без доступа к произвольной рабочей БД.
$root = dirname(__DIR__, 2);
require_once $root . '/core/CliRuntime.php';
\Core\CliRuntime::loadEnvironment($root);
if (getenv('CI') !== 'true' || getenv('DBHOST') !== '127.0.0.1'
    || getenv('DBNAME') !== 'ajax_browser_lifecycle'
    || !in_array(getenv('DBPREFIX'), ['', 'test_'], true)
    || getenv('PRIVATE_STORAGE_PATH') !== '/tmp/workspace-ajax-browser') {
    throw new RuntimeException('Сценарий разрешён только на одноразовом браузерном стенде');
}
require_once $root . '/core/PrefixPDO.php';
require_once $root . '/core/Version.php';
$db = new \Core\PrefixPDO('mysql:host=127.0.0.1;port=' . (int) getenv('DBPORT')
    . ';dbname=ajax_browser_lifecycle;charset=utf8mb4', (string) getenv('DBUSER'),
    (string) getenv('DBPASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$dir = '/tmp/workspace-ajax-browser';
$file = $dir . '/backup-browser-probe.txt';
$mode = $argv[1] ?? '';
if ($mode === 'seed') {
    $stmt = $db->prepare('UPDATE users SET firstname=? WHERE username=?');
    $stmt->execute(['До восстановления', 'admin-target-user']);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Не подготовлена контрольная запись');
    if (file_put_contents($file, 'Исходный файл') === false) throw new RuntimeException('Не создан контрольный файл');
    $stmt = $db->prepare('INSERT INTO users (uid,username,email,password_hash,firstname,lastname,role,is_active,created_at,updated_at)
        SELECT ?,?,?,password_hash,?,?,111,1,NOW(),NOW() FROM users WHERE username=?');
    $stmt->execute(['ba5e0000-0000-4000-8000-000000000020', 'backup-regular-admin',
        'backup-regular-admin@example.test', 'Администратор', 'Стенд', 'admin-target-user']);
    if ($stmt->rowCount() !== 1) throw new RuntimeException('Не создан обычный администратор');
} elseif ($mode === 'mutate') {
    $stmt = $db->prepare('UPDATE users SET firstname=? WHERE username=?');
    $stmt->execute(['После копирования', 'admin-target-user']);
    if ($stmt->rowCount() !== 1 || !unlink($file)) throw new RuntimeException('Не изменены контрольные данные');
} elseif ($mode !== 'state') {
    throw new RuntimeException('Неизвестный режим стенда');
}
$stmt = $db->prepare('SELECT firstname FROM users WHERE username=?');
$stmt->execute(['admin-target-user']);
$names = [];
foreach (glob($dir . '/admin-backups/*/operator.json') ?: [] as $manifest) {
    $names[] = basename(dirname($manifest));
}
sort($names, SORT_STRING);
echo json_encode([
    'firstname' => $stmt->fetchColumn(),
    'file' => is_file($file) ? file_get_contents($file) : null,
    'backups' => $names,
    'version' => \Core\Version::VERSION,
    'version_hash' => hash_file('sha256', $root . '/core/Version.php'),
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) . PHP_EOL;
