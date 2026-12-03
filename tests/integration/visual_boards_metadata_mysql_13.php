<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require_once $root . '/core/RuntimeAutoloader.php';
\Core\RuntimeAutoloader::register($root);
require_once $root . '/modules/boards/services/BoardMetadataService.php';

use Core\DatabaseManager;
use Core\PrefixPDO;
use Modules\Boards\Services\BoardMetadataService;

function checkBoard(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}
function rejectBoard(int $expected, callable $call): void
{
    try { $call(); }
    catch (DomainException $error) {
        checkBoard($error->getCode() === $expected, 'Неожиданный отказ: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException("Ожидался отказ $expected");
}

$database = getenv('TEST_DB_NAME') ?: '';
checkBoard(str_contains($database, 'test'), 'Нужна одноразовая база');
$dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', getenv('TEST_DB_HOST') ?: '127.0.0.1',
    (int) (getenv('TEST_DB_PORT') ?: 3306), $database);
$fresh = file_get_contents($root . '/database/boards_schema.sql');
$migration = file_get_contents($root . '/database/migrations/20261203_boards_metadata.sql');
checkBoard($fresh === $migration, 'Расхождение новой установки и миграции');
foreach (['', 'boards_'] as $prefix) {
    putenv('DBPREFIX=' . $prefix);
    $pdo = new PrefixPDO($dsn, getenv('TEST_DB_USER') ?: 'workspace', getenv('TEST_DB_PASS') ?: 'workspace',
        [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $pdo->exec("CREATE TABLE users(id INT PRIMARY KEY,is_active TINYINT DEFAULT 1,account_status VARCHAR(20) DEFAULT 'active');
        CREATE TABLE roles(id INT PRIMARY KEY,code VARCHAR(32));
        CREATE TABLE permissions(id INT AUTO_INCREMENT PRIMARY KEY,code VARCHAR(96) UNIQUE,module_id VARCHAR(64),description TEXT);
        CREATE TABLE user_roles(user_id INT,role_id INT);
        CREATE TABLE role_permissions(role_id INT,permission_id INT,UNIQUE KEY(role_id,permission_id));
        INSERT INTO roles VALUES(1,'user'),(2,'guest'); INSERT INTO users(id) VALUES(1),(2),(3);
        INSERT INTO user_roles VALUES(1,1),(2,1),(3,2)");
    try {
        $pdo->exec($prefix === '' ? $fresh : $migration);
        $pdo->exec(file_get_contents($root . '/database/migrations/20261017_mutation_commands.sql'));
        $db = DatabaseManager::forConnection($pdo);
        $service = new BoardMetadataService($db);
        $uid = str_repeat('a',32);
        $copy = str_repeat('b',32);
        $other = str_repeat('c',32);
        $add = fn() => $service->change(1,$uid,'create','boards-create-001',title:'План 100%');
        checkBoard($add()['version'] === 1 && $add()['replayed'] === true, 'Повтор создания не идемпотентен');
        $pdo->exec($migration);
        checkBoard($service->show(1,$uid)['title'] === 'План 100%' &&
            (int) $db->fetchValue("SELECT COUNT(*) FROM permissions WHERE code='boards.use'") === 1, 'Повтор схемы испортил запись');
        $service->change(2,$other,'create','boards-create-002',title:'План другого');
        rejectBoard(404, fn() => $service->show(2,$uid));
        rejectBoard(404, fn() => $service->change(2,$uid,'rename','boards-foreign-001',1,'Чужая'));
        rejectBoard(404, fn() => $service->change(1,$uid,'duplicate','boards-copy-collision',1,copyUid:$other));
        rejectBoard(403, fn() => $service->show(3,$uid));
        checkBoard(array_column($service->listing(1,'active','%')['items'],'uid') === [$uid]
            && $service->listing(2,'active','%')['items'] === [], 'Поиск раскрывает чужие строки или трактует % как шаблон');

        $rename = $service->change(1,$uid,'rename','boards-rename-001',1,'Новый план');
        checkBoard($rename['version'] === 2, 'Переименование не повышает версию');
        $conflict = fn() => $service->change(1,$uid,'archive','boards-stale-001',1);
        checkBoard($conflict()['current_version'] === 2 && $conflict()['replayed'], 'Потерян конфликт или его повтор');
        $duplicate = fn() => $service->change(1,$uid,'duplicate','boards-copy-001',2,copyUid:$copy);
        checkBoard($duplicate()['uid'] === $copy && $duplicate()['replayed']
            && $service->show(1,$copy)['title'] === 'Новый план'
            && $service->show(1,$uid)['version'] === 2, 'Копирование изменило источник или имя');
        checkBoard($service->change(1,$uid,'archive','boards-archive-001',2)['state'] === 'archived', 'Архив не установлен');
        rejectBoard(409, fn() => $service->change(1,$uid,'rename','boards-archive-read-only',3,'Нет'));
        rejectBoard(409, fn() => $service->change(1,$uid,'duplicate','boards-archive-duplicate',3,copyUid:str_repeat('d',32)));
        $delete = fn() => $service->change(1,$uid,'delete','boards-delete-001',3);
        checkBoard($delete()['state'] === 'deleted' && $delete()['replayed'], 'Мягкое удаление или повтор не сохранены');
        checkBoard(!in_array($uid,array_column($service->listing(1,'active')['items'],'uid'),true)
            && array_column($service->listing(1,'deleted')['items'],'uid') === [$uid], 'Корзина смешана со списком');
        checkBoard($service->change(1,$uid,'restore','boards-restore-001',4)['state'] === 'archived'
            && $service->change(1,$uid,'restore','boards-unarchive-001',5)['state'] === 'active',
            'Восстановление не сохранило прежнее состояние');
        $pdo->exec("UPDATE users SET is_active=0,account_status='deactivated' WHERE id=1");
        rejectBoard(403, $add);
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_boards WHERE owner_user_id=1') === 2, 'Деактивация уничтожила доску');
        $pdo->exec('DELETE FROM users WHERE id=2');
        checkBoard((int) $db->fetchValue('SELECT COUNT(*) FROM visual_boards WHERE owner_user_id=2') === 0, 'Каскад физического purge не сработал');
        echo '[OK] Личные визуальные доски, изоляция, повторы/конфликты, корзина/архив и политика аккаунта; DBPREFIX=' . $prefix . PHP_EOL;
    } finally {
        foreach (['visual_boards','mutation_commands','role_permissions','user_roles','permissions','roles','users'] as $table) {
            $pdo->exec('DROP TABLE IF EXISTS `' . $table . '`');
        }
    }
}
